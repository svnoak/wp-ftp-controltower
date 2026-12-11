<?php

require_once __DIR__ . '/DatabaseGuard.php';
require_once __DIR__ . '/JoomlaConfig.php';
require_once __DIR__ . '/JoomlaPassword.php';
require_once __DIR__ . '/SiteConnection.php';
require_once __DIR__ . '/UserDirectory.php';
require_once __DIR__ . '/UserInput.php';
require_once __DIR__ . '/UserStoreException.php';

final class Joomla15UserStore implements UserDirectory
{
    use DatabaseGuard;

    private const ASSIGNABLE_GROUP_IDS = '18, 19, 20, 21, 23, 24, 25';

    private mysqli $db;
    private JoomlaConfig $config;

    private function __construct(mysqli $db, JoomlaConfig $config)
    {
        $this->db = $db;
        $this->config = $config;
    }

    public static function connect(JoomlaConfig $config): Joomla15UserStore
    {
        $db = SiteConnection::open($config);
        return new Joomla15UserStore($db, $config);
    }

    public function users(): array
    {
        return $this->guard(function () {
            $prefix = $this->config->tablePrefix();
            $statement = $this->db->prepare(
                'SELECT u.id, u.username, u.email, u.name, u.registerDate, COALESCE(g.name, u.usertype) FROM `' . $prefix . 'users` u'
                . ' LEFT JOIN `' . $prefix . 'core_acl_aro_groups` g ON g.id = u.gid ORDER BY u.id'
            );
            $statement->execute();
            $users = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_NUM) as [$id, $login, $email, $displayName, $registered, $role]) {
                $users[] = [
                    'id' => (int) $id, 'login' => $login, 'email' => $email,
                    'displayName' => $displayName, 'role' => (string) $role, 'registered' => $registered,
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
            $statement = $this->db->prepare(
                'SELECT id, name FROM `' . $this->config->tablePrefix() . 'core_acl_aro_groups` WHERE id IN (' . self::ASSIGNABLE_GROUP_IDS . ') ORDER BY id'
            );
            $statement->execute();
            $roles = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_NUM) as [$id, $name]) {
                $roles[(int) $id] = $name;
            }
            return $roles;
        });
    }

    public function resetPassword(int $userId, string $newPassword): void
    {
        $this->guard(function () use ($userId, $newPassword) {
            $prefix = $this->config->tablePrefix();
            $find = $this->db->prepare('SELECT 1 FROM `' . $prefix . 'users` WHERE id = ?');
            $find->bind_param('i', $userId);
            $find->execute();
            if ($find->get_result()->fetch_row() === null) {
                throw new UserStoreException('The password was not changed. Check that the user exists and try again.');
            }
            $sessions = $this->db->prepare('DELETE FROM `' . $prefix . 'session` WHERE userid = ?');
            $sessions->bind_param('i', $userId);
            $sessions->execute();
            $hash = JoomlaPassword::saltedMd5($newPassword);
            $update = $this->db->prepare('UPDATE `' . $prefix . 'users` SET password = ? WHERE id = ?');
            $update->bind_param('si', $hash, $userId);
            $update->execute();
            $read = $this->db->prepare('SELECT password FROM `' . $prefix . 'users` WHERE id = ?');
            $read->bind_param('i', $userId);
            $read->execute();
            $stored = $read->get_result()->fetch_row();
            if ($stored === null || !JoomlaPassword::verifiesSaltedMd5($newPassword, $stored[0])) {
                throw new UserStoreException('The new password could not be confirmed. Log in with it to check, or reset the password again.');
            }
        });
    }

    public function addUser(string $login, string $email, string $role, string $password, string $displayName = ''): int
    {
        return $this->guard(function () use ($login, $email, $role, $password, $displayName) {
            UserInput::validate($login, $email);
            $displayName = UserInput::displayName($displayName, $login);
            UserInput::requireBasicCharacters($login, $displayName);
            $roles = $this->roles();
            if (!ctype_digit($role) || !array_key_exists((int) $role, $roles)) {
                throw new UserStoreException('The group does not exist on this site.');
            }
            if ($this->exists('username', $login)) {
                throw new UserStoreException('This login is already in use.');
            }
            if ($this->exists('email', $email)) {
                throw new UserStoreException('This email address is already in use.');
            }
            $prefix = $this->config->tablePrefix();
            $hash = JoomlaPassword::saltedMd5($password);
            $registered = gmdate('Y-m-d H:i:s');
            $groupId = (int) $role;
            $groupName = $roles[$groupId];
            $userId = null;
            $aroId = null;
            try {
                $insert = $this->db->prepare('INSERT INTO `' . $prefix . 'users` (name, username, email, password, usertype, block, sendEmail, gid, registerDate, lastvisitDate, activation, params) VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?, \'0000-00-00 00:00:00\', \'\', \'\')');
                $insert->bind_param('sssssis', $displayName, $login, $email, $hash, $groupName, $groupId, $registered);
                $insert->execute();
                $userId = (int) $this->db->insert_id;
                $value = (string) $userId;
                $this->deleteAroRows($prefix, $value);
                $aro = $this->db->prepare('INSERT INTO `' . $prefix . 'core_acl_aro` (section_value, value, order_value, name, hidden) VALUES (\'users\', ?, 0, ?, 0)');
                $aro->bind_param('ss', $value, $displayName);
                $aro->execute();
                $aroId = (int) $this->db->insert_id;
                $map = $this->db->prepare('INSERT INTO `' . $prefix . 'core_acl_groups_aro_map` (group_id, section_value, aro_id) VALUES (?, \'\', ?)');
                $map->bind_param('ii', $groupId, $aroId);
                $map->execute();
            } catch (Throwable $error) {
                try {
                    $this->undo($prefix, $userId, $aroId);
                } catch (Throwable $ignored) {
                }
                throw $error;
            }
            return $userId;
        });
    }

    private function deleteAroRows(string $prefix, string $value): void
    {
        $map = $this->db->prepare('DELETE FROM `' . $prefix . 'core_acl_groups_aro_map` WHERE aro_id IN (SELECT id FROM `' . $prefix . 'core_acl_aro` WHERE section_value = \'users\' AND value = ?)');
        $map->bind_param('s', $value);
        $map->execute();
        $aro = $this->db->prepare('DELETE FROM `' . $prefix . 'core_acl_aro` WHERE section_value = \'users\' AND value = ?');
        $aro->bind_param('s', $value);
        $aro->execute();
    }

    private function undo(string $prefix, ?int $userId, ?int $aroId): void
    {
        if ($aroId !== null) {
            $this->deleteById($prefix . 'core_acl_aro', 'id', $aroId);
        }
        if ($userId !== null) {
            $this->deleteById($prefix . 'users', 'id', $userId);
        }
    }

    private function deleteById(string $table, string $column, int $id): void
    {
        $statement = $this->db->prepare('DELETE FROM `' . $table . '` WHERE ' . $column . ' = ?');
        $statement->bind_param('i', $id);
        $statement->execute();
    }
}
