<?php

require_once __DIR__ . '/DatabaseGuard.php';
require_once __DIR__ . '/JoomlaPassword.php';
require_once __DIR__ . '/UserDirectory.php';
require_once __DIR__ . '/UserInput.php';

class JoomlaUserStore implements UserDirectory
{
    use DatabaseGuard;

    private mysqli $db;
    private JoomlaConfig $config;
    private ?string $version;

    private function __construct(mysqli $db, JoomlaConfig $config, ?string $version)
    {
        $this->db = $db;
        $this->config = $config;
        $this->version = $version;
    }

    public static function connect(JoomlaConfig $config, ?string $version): JoomlaUserStore
    {
        $db = SiteConnection::open($config);
        return new JoomlaUserStore($db, $config, $version);
    }

    private function requireVersion(): string
    {
        if ($this->version === null) {
            throw new UserStoreException('The Joomla version of this site could not be read, so users cannot be changed. Check that the Joomla files are complete.');
        }
        return $this->version;
    }

    private function usesBcrypt(): bool
    {
        return version_compare($this->requireVersion(), '3.2', '>=');
    }

    private function hashPassword(string $password): string
    {
        return $this->usesBcrypt() ? password_hash($password, PASSWORD_BCRYPT) : JoomlaPassword::saltedMd5($password);
    }

    private function verifiesPassword(string $password, string $stored): bool
    {
        return $this->usesBcrypt() ? password_verify($password, $stored) : JoomlaPassword::verifiesSaltedMd5($password, $stored);
    }

    public function users(): array
    {
        return $this->guard(function () {
            $prefix = $this->config->tablePrefix();
            $statement = $this->db->prepare(
                'SELECT u.id, u.username, u.email, u.name, u.registerDate, GROUP_CONCAT(g.title ORDER BY g.id SEPARATOR \', \') FROM `' . $prefix . 'users` u'
                . ' LEFT JOIN `' . $prefix . 'user_usergroup_map` m ON m.user_id = u.id'
                . ' LEFT JOIN `' . $prefix . 'usergroups` g ON g.id = m.group_id GROUP BY u.id ORDER BY u.id'
            );
            $statement->execute();
            $users = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_NUM) as [$id, $login, $email, $displayName, $registered, $groups]) {
                $users[] = [
                    'id' => (int) $id, 'login' => $login, 'email' => $email,
                    'displayName' => $displayName, 'role' => (string) $groups, 'registered' => $registered,
                ];
            }
            return $users;
        });
    }

    public function count(): int
    {
        return $this->guard(function () {
            $statement = $this->db->prepare('SELECT COUNT(*) FROM `' . $this->config->tablePrefix() . 'users`');
            $statement->execute();
            return (int) $statement->get_result()->fetch_row()[0];
        });
    }

    public function roles(): array
    {
        return $this->guard(function () {
            $statement = $this->db->prepare('SELECT id, title FROM `' . $this->config->tablePrefix() . 'usergroups` ORDER BY id');
            $statement->execute();
            $roles = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_NUM) as [$id, $title]) {
                $roles[(int) $id] = $title;
            }
            return $roles;
        });
    }

    public function resetPassword(int $userId, string $newPassword): void
    {
        $this->requireVersion();
        $this->guard(function () use ($userId, $newPassword) {
            $prefix = $this->config->tablePrefix();
            $find = $this->db->prepare('SELECT username FROM `' . $prefix . 'users` WHERE id = ?');
            $find->bind_param('i', $userId);
            $find->execute();
            $row = $find->get_result()->fetch_row();
            if ($row === null) {
                throw new UserStoreException('The password was not changed. Check that the user exists and try again.');
            }
            $username = $row[0];
            $hash = $this->hashPassword($newPassword);
            $this->db->begin_transaction();
            try {
                $sessions = $this->db->prepare('DELETE FROM `' . $prefix . 'session` WHERE userid = ?');
                $sessions->bind_param('i', $userId);
                $sessions->execute();
                if ($this->usesBcrypt()) {
                    $keys = $this->db->prepare('DELETE FROM `' . $prefix . 'user_keys` WHERE user_id = ?');
                    $keys->bind_param('s', $username);
                    $keys->execute();
                }
                $update = $this->db->prepare('UPDATE `' . $prefix . 'users` SET password = ? WHERE id = ?');
                $update->bind_param('si', $hash, $userId);
                $update->execute();
                $read = $this->db->prepare('SELECT password FROM `' . $prefix . 'users` WHERE id = ?');
                $read->bind_param('i', $userId);
                $read->execute();
                $stored = $read->get_result()->fetch_row();
                if ($stored === null || !$this->verifiesPassword($newPassword, $stored[0])) {
                    throw new UserStoreException('The new password could not be confirmed. Log in with it to check, or reset the password again.');
                }
                $this->db->commit();
            } catch (Throwable $error) {
                $this->db->rollback();
                throw $error;
            }
        });
    }

    public function addUser(string $login, string $email, string $role, string $password, string $displayName = ''): int
    {
        $this->requireVersion();
        return $this->guard(function () use ($login, $email, $role, $password, $displayName) {
            UserInput::validate($login, $email);
            $displayName = UserInput::displayName($displayName, $login);
            if (version_compare($this->version, '3.5', '<')) {
                UserInput::requireBasicCharacters($login, $displayName);
            }
            if (!ctype_digit($role) || !array_key_exists((int) $role, $this->roles())) {
                throw new UserStoreException('The group does not exist on this site.');
            }
            if ($this->exists('username', $login)) {
                throw new UserStoreException('This login is already in use.');
            }
            if ($this->exists('email', $email)) {
                throw new UserStoreException('This email address is already in use.');
            }
            $prefix = $this->config->tablePrefix();
            $hash = $this->hashPassword($password);
            $registered = gmdate('Y-m-d H:i:s');
            $groupId = (int) $role;
            $id = null;
            $this->db->begin_transaction();
            try {
                $insert = $this->db->prepare('INSERT INTO `' . $prefix . 'users` (name, username, email, password, block, sendEmail, registerDate, activation, params) VALUES (?, ?, ?, ?, 0, 0, ?, \'\', \'\')');
                $insert->bind_param('sssss', $displayName, $login, $email, $hash, $registered);
                $insert->execute();
                $id = (int) $this->db->insert_id;
                $stale = $this->db->prepare('DELETE FROM `' . $prefix . 'user_usergroup_map` WHERE user_id = ?');
                $stale->bind_param('i', $id);
                $stale->execute();
                $map = $this->db->prepare('INSERT INTO `' . $prefix . 'user_usergroup_map` (user_id, group_id) VALUES (?, ?)');
                $map->bind_param('ii', $id, $groupId);
                $map->execute();
                $this->db->commit();
            } catch (Throwable $error) {
                try {
                    $this->db->rollback();
                    if ($id !== null) {
                        $delete = $this->db->prepare('DELETE FROM `' . $prefix . 'users` WHERE id = ?');
                        $delete->bind_param('i', $id);
                        $delete->execute();
                    }
                } catch (Throwable $ignored) {
                }
                throw $error;
            }
            return $id;
        });
    }
}
