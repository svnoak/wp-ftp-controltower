<?php

// Starts one MariaDB container on first use and removes it when the process ends.

function userStoreServer(): array
{
    static $server = null;
    if ($server !== null) {
        return $server;
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $name = 'wpua-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
    register_shutdown_function(function () use ($name) {
        exec('docker rm -f ' . escapeshellarg($name) . ' > /dev/null 2>&1');
    });
    $command = 'docker run -d --rm --name ' . escapeshellarg($name)
        . ' -p 127.0.0.1:' . $port . ':3306 -e MARIADB_ROOT_PASSWORD=rootpw mariadb:10.11 --default-time-zone=+09:00 2>&1';
    exec($command, $output, $status);
    if ($status !== 0) {
        throw new Exception('docker run failed: ' . implode(' ', $output));
    }
    $root = null;
    for ($attempt = 0; $attempt < 120 && $root === null; $attempt++) {
        try {
            $root = @new mysqli('127.0.0.1', 'root', 'rootpw', '', $port);
        } catch (Throwable $error) {
            $root = null;
            sleep(1);
        }
    }
    if ($root === null) {
        throw new Exception('the database container did not become ready');
    }
    $server = ['port' => $port, 'root' => $root, 'counter' => 0];
    return $server;
}

// Options: engine, prefix, usersTable, metaTable. Returns the root connection, the config and the table names.
function userStoreFixture(array $options = []): array
{
    $server = &userStoreServerState();
    $number = ++$server['counter'];
    $engine = $options['engine'] ?? 'InnoDB';
    $prefix = $options['prefix'] ?? 'wp_';
    $usersTable = $options['usersTable'] ?? $prefix . 'users';
    $metaTable = $options['metaTable'] ?? $prefix . 'usermeta';
    $optionsTable = $prefix . 'options';
    $database = 'wptest' . $number;
    $user = 'siteuser' . $number;
    $password = 'Pw' . $number . 'secret';
    $root = $server['root'];
    $root->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
    $root->query("CREATE USER '$user'@'%' IDENTIFIED BY '$password'");
    $root->query("GRANT ALL ON `$database`.* TO '$user'@'%'");
    $root->select_db($database);
    $root->query("CREATE TABLE `$usersTable` (
        ID bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        user_login varchar(60) NOT NULL DEFAULT '',
        user_pass varchar(255) NOT NULL DEFAULT '',
        user_nicename varchar(50) NOT NULL DEFAULT '',
        user_email varchar(100) NOT NULL DEFAULT '',
        user_url varchar(100) NOT NULL DEFAULT '',
        user_registered datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        user_activation_key varchar(255) NOT NULL DEFAULT '',
        user_status int(11) NOT NULL DEFAULT 0,
        display_name varchar(250) NOT NULL DEFAULT '',
        PRIMARY KEY (ID), KEY user_login_key (user_login), KEY user_nicename (user_nicename), KEY user_email (user_email)
    ) ENGINE=$engine");
    $root->query("CREATE TABLE `$metaTable` (
        umeta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        user_id bigint(20) unsigned NOT NULL DEFAULT 0,
        meta_key varchar(255) DEFAULT NULL,
        meta_value longtext,
        PRIMARY KEY (umeta_id), KEY user_id (user_id), KEY meta_key (meta_key(191))
    ) ENGINE=$engine");
    $root->query("CREATE TABLE `$optionsTable` (
        option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        option_name varchar(191) NOT NULL DEFAULT '',
        option_value longtext NOT NULL,
        autoload varchar(20) NOT NULL DEFAULT 'yes',
        PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)
    ) ENGINE=$engine");
    $fixture = [
        'db' => $root, 'prefix' => $prefix, 'users' => $usersTable, 'meta' => $metaTable,
        'port' => $server['port'], 'dbUser' => $user, 'dbPassword' => $password, 'dbName' => $database,
        'custom' => isset($options['usersTable']),
    ];
    userStoreSetRoles($fixture, [
        'administrator' => 'Administrator', 'editor' => 'Editor', 'author' => 'Author',
        'contributor' => 'Contributor', 'subscriber' => 'Subscriber', 'shop_manager' => 'Shop manager',
    ]);
    $fixture['config'] = userStoreConfig($fixture);
    return $fixture;
}

function &userStoreServerState(): array
{
    static $state = null;
    if ($state === null) {
        $state = userStoreServer();
    }
    return $state;
}

function userStoreConfig(array $fixture, array $override = []): WpConfig
{
    $values = $override + [
        'name' => $fixture['dbName'], 'user' => $fixture['dbUser'], 'password' => $fixture['dbPassword'],
        'host' => '127.0.0.1:' . $fixture['port'],
    ];
    $source = "<?php\n"
        . "define('DB_NAME', '" . $values['name'] . "');\n"
        . "define('DB_USER', '" . $values['user'] . "');\n"
        . "define('DB_PASSWORD', '" . $values['password'] . "');\n"
        . "define('DB_HOST', '" . $values['host'] . "');\n"
        . "\$table_prefix = '" . $fixture['prefix'] . "';\n";
    if ($fixture['custom']) {
        $source .= "define('CUSTOM_USER_TABLE', '" . $fixture['users'] . "');\n"
            . "define('CUSTOM_USER_META_TABLE', '" . $fixture['meta'] . "');\n";
    }
    return WpConfig::parse($source);
}

function userStoreSetRoles(array $fixture, array $roles): void
{
    $stored = [];
    foreach ($roles as $slug => $name) {
        $stored[$slug] = ['name' => $name, 'capabilities' => []];
    }
    userStoreSetRoleOption($fixture, serialize($stored));
}

function userStoreSetRoleOption(array $fixture, string $serialized): void
{
    $statement = $fixture['db']->prepare('REPLACE INTO `' . $fixture['prefix'] . 'options` (option_name, option_value) VALUES (?, ?)');
    $name = $fixture['prefix'] . 'user_roles';
    $statement->bind_param('ss', $name, $serialized);
    $statement->execute();
}

function userStoreInsertUser(array $fixture, string $login, string $email, string $role, string $activationKey = ''): int
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['users'] . '` (user_login, user_pass, user_nicename, user_email, user_activation_key, display_name) VALUES (?, ?, ?, ?, ?, ?)');
    $oldHash = 'old-hash-of-' . $login;
    $nicename = strtolower($login);
    $statement->bind_param('ssssss', $login, $oldHash, $nicename, $email, $activationKey, $login);
    $statement->execute();
    $id = (int) $fixture['db']->insert_id;
    userStoreInsertMeta($fixture, $id, $fixture['prefix'] . 'capabilities', serialize([$role => true]));
    return $id;
}

function userStoreInsertMeta(array $fixture, int $userId, string $key, string $value): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['meta'] . '` (user_id, meta_key, meta_value) VALUES (?, ?, ?)');
    $statement->bind_param('iss', $userId, $key, $value);
    $statement->execute();
}

function userStoreRows(array $fixture, string $sql): array
{
    return $fixture['db']->query($sql)->fetch_all(MYSQLI_ASSOC);
}

function userStoreSnapshot(array $fixture): array
{
    return [
        userStoreRows($fixture, 'SELECT * FROM `' . $fixture['users'] . '` ORDER BY ID'),
        userStoreRows($fixture, 'SELECT * FROM `' . $fixture['meta'] . '` ORDER BY umeta_id'),
    ];
}
