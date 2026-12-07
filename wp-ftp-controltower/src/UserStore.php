<?php

class UserStore
{
    private const NICENAME_LIMIT = 50;
    private const USER_LEVELS = ['administrator' => 10, 'editor' => 7, 'author' => 2, 'contributor' => 1];

    private mysqli $db;
    private WpConfig $config;

    private function __construct(mysqli $db, WpConfig $config)
    {
        $this->db = $db;
        $this->config = $config;
    }

    public static function connect(WpConfig $config): UserStore
    {
        $db = SiteConnection::open($config);
        return new UserStore($db, $config);
    }

    public function users(): array
    {
        return $this->guard(function () {
            $statement = $this->db->prepare(
                'SELECT u.ID, u.user_login, u.user_email, u.display_name, u.user_registered, m.meta_value FROM `' . $this->config->usersTable() . '` u'
                . ' LEFT JOIN `' . $this->config->userMetaTable() . '` m ON m.user_id = u.ID AND m.meta_key = ? ORDER BY u.ID'
            );
            $key = $this->config->tablePrefix() . 'capabilities';
            $statement->bind_param('s', $key);
            $statement->execute();
            $users = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_NUM) as [$id, $login, $email, $displayName, $registered, $capabilities]) {
                $users[] = [
                    'id' => (int) $id, 'login' => $login, 'email' => $email,
                    'displayName' => $displayName, 'role' => self::roleFrom($capabilities), 'registered' => $registered,
                ];
            }
            return $users;
        });
    }

    public function count(): int
    {
        return $this->guard(function () {
            $statement = $this->db->prepare('SELECT COUNT(*) FROM `' . $this->config->usersTable() . '`');
            $statement->execute();
            return (int) $statement->get_result()->fetch_row()[0];
        });
    }

    public function administrators(): array
    {
        return $this->guard(function () {
            $statement = $this->db->prepare(
                'SELECT u.user_login, u.user_registered FROM `' . $this->config->usersTable() . '` u'
                . ' JOIN `' . $this->config->userMetaTable() . '` m ON m.user_id = u.ID AND m.meta_key = ? AND m.meta_value LIKE ? ORDER BY u.ID'
            );
            $key = $this->config->tablePrefix() . 'capabilities';
            $pattern = '%"administrator";b:1;%';
            $statement->bind_param('ss', $key, $pattern);
            $statement->execute();
            $administrators = [];
            foreach ($statement->get_result()->fetch_all(MYSQLI_NUM) as [$login, $registered]) {
                $administrators[] = ['login' => $login, 'registered' => $registered];
            }
            return $administrators;
        });
    }

    public function hasLogin(string $login): bool
    {
        return $this->guard(function () use ($login) {
            $statement = $this->db->prepare('SELECT 1 FROM `' . $this->config->usersTable() . '` WHERE user_login = ? LIMIT 1');
            $statement->bind_param('s', $login);
            $statement->execute();
            return $statement->get_result()->fetch_row() !== null;
        });
    }

    public function roles(): array
    {
        return $this->guard(function () {
            $statement = $this->db->prepare('SELECT option_value FROM `' . $this->config->tablePrefix() . 'options` WHERE option_name = ?');
            $name = $this->config->tablePrefix() . 'user_roles';
            $statement->bind_param('s', $name);
            $statement->execute();
            $row = $statement->get_result()->fetch_row();
            $stored = $row === null ? false : unserialize($row[0], ['allowed_classes' => false]);
            $roles = [];
            foreach (is_array($stored) ? $stored : [] as $slug => $role) {
                if (is_array($role) && is_string($role['name'] ?? null)) {
                    $roles[(string) $slug] = $role['name'];
                }
            }
            return $roles;
        });
    }

    public function resetPassword(int $userId, string $newPassword): void
    {
        $this->guard(function () use ($userId, $newPassword) {
            $hash = PortableHash::make($newPassword);
            $users = $this->config->usersTable();
            $update = $this->db->prepare('UPDATE `' . $users . '` SET user_pass = ?, user_activation_key = \'\' WHERE ID = ?');
            $update->bind_param('si', $hash, $userId);
            $update->execute();
            $delete = $this->db->prepare('DELETE FROM `' . $this->config->userMetaTable() . '` WHERE user_id = ? AND meta_key = \'session_tokens\'');
            $delete->bind_param('i', $userId);
            $delete->execute();
            $read = $this->db->prepare('SELECT user_pass FROM `' . $users . '` WHERE ID = ?');
            $read->bind_param('i', $userId);
            $read->execute();
            $row = $read->get_result()->fetch_row();
            if ($row === null || $row[0] !== $hash) {
                throw new UserStoreException('The password was not changed. Check that the user exists and try again.');
            }
        });
    }

    public function addUser(string $login, string $email, string $role, string $password): int
    {
        return $this->guard(function () use ($login, $email, $role, $password) {
            $this->validateNewUser($login, $email, $role);
            $users = $this->config->usersTable();
            $meta = $this->config->userMetaTable();
            $prefix = $this->config->tablePrefix();
            $hash = PortableHash::make($password);
            $nicename = $this->freeNicename($login);
            $registered = gmdate('Y-m-d H:i:s');
            $capabilities = serialize([$role => true]);
            $level = (string) (self::USER_LEVELS[$role] ?? 0);
            $id = null;
            $this->db->begin_transaction();
            try {
                $insert = $this->db->prepare('INSERT INTO `' . $users . '` (user_login, user_pass, user_nicename, user_email, user_registered, display_name) VALUES (?, ?, ?, ?, ?, ?)');
                $insert->bind_param('ssssss', $login, $hash, $nicename, $email, $registered, $login);
                $insert->execute();
                $id = (int) $this->db->insert_id;
                $insertMeta = $this->db->prepare('INSERT INTO `' . $meta . '` (user_id, meta_key, meta_value) VALUES (?, ?, ?)');
                foreach ([[$prefix . 'capabilities', $capabilities], [$prefix . 'user_level', $level]] as [$key, $value]) {
                    $insertMeta->bind_param('iss', $id, $key, $value);
                    $insertMeta->execute();
                }
                $this->db->commit();
            } catch (Throwable $error) {
                $this->db->rollback();
                if ($id !== null) {
                    $this->deleteUserRows($id);
                }
                throw $error;
            }
            return $id;
        });
    }

    private function validateNewUser(string $login, string $email, string $role): void
    {
        if (preg_match('/^[A-Za-z0-9_.@-]([A-Za-z0-9 _.@-]{0,58}[A-Za-z0-9_.@-])?\z/', $login) !== 1) {
            throw new UserStoreException('The login must have 1 to 60 letters, digits, spaces, or the characters _ . @ -. It cannot start or end with a space.');
        }
        if (strlen($email) > 100 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserStoreException('The email address is not valid.');
        }
        if (!array_key_exists($role, $this->roles())) {
            throw new UserStoreException('The role does not exist on this site.');
        }
        if ($this->exists('user_login', $login)) {
            throw new UserStoreException('This login is already in use.');
        }
        if ($this->exists('user_email', $email)) {
            throw new UserStoreException('This email address is already in use.');
        }
    }

    private function exists(string $column, string $value): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM `' . $this->config->usersTable() . '` WHERE ' . $column . ' = ? LIMIT 1');
        $statement->bind_param('s', $value);
        $statement->execute();
        return $statement->get_result()->fetch_row() !== null;
    }

    private function freeNicename(string $login): string
    {
        $base = substr(preg_replace('/[^a-z0-9-]/', '-', strtolower($login)), 0, self::NICENAME_LIMIT);
        $candidate = $base;
        for ($number = 2; $this->exists('user_nicename', $candidate); $number++) {
            $suffix = '-' . $number;
            $candidate = substr($base, 0, self::NICENAME_LIMIT - strlen($suffix)) . $suffix;
        }
        return $candidate;
    }

    private function deleteUserRows(int $id): void
    {
        $meta = $this->db->prepare('DELETE FROM `' . $this->config->userMetaTable() . '` WHERE user_id = ?');
        $meta->bind_param('i', $id);
        $meta->execute();
        $user = $this->db->prepare('DELETE FROM `' . $this->config->usersTable() . '` WHERE ID = ?');
        $user->bind_param('i', $id);
        $user->execute();
    }

    private static function roleFrom(?string $capabilities): string
    {
        $stored = $capabilities === null ? false : unserialize($capabilities, ['allowed_classes' => false]);
        foreach (is_array($stored) ? $stored : [] as $role => $granted) {
            if ($granted) {
                return (string) $role;
            }
        }
        return '';
    }

    private function guard(callable $work)
    {
        try {
            return $work();
        } catch (mysqli_sql_exception $error) {
            throw new UserStoreException('The site database could not complete the request. Try again later.');
        }
    }
}
