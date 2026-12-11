<?php

require_once __DIR__ . '/WordPressDatabase.php';

// Variant '15' has the Joomla 1.5 table shape, '25' the Joomla 2.5 shape, '3' the Joomla 3.10 shape and '4' the Joomla 4 and 5 shape.
// Returns the root connection, the prefix, the variant, the Joomla version and the config.
function joomlaFixture(string $variant = '4', string $prefix = 'jx_'): array
{
    $versions = ['15' => '1.5.26', '25' => '2.5.28', '3' => '3.10.12', '4' => '4.4.0'];
    $server = &userStoreServerState();
    $number = ++$server['counter'];
    $database = 'jmtest' . $number;
    $user = 'joomlauser' . $number;
    $password = 'Pw' . $number . 'secret';
    $root = $server['root'];
    $root->query("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
    $root->query("CREATE USER '$user'@'%' IDENTIFIED BY '$password'");
    $root->query("GRANT ALL ON `$database`.* TO '$user'@'%'");
    $root->select_db($database);
    $root->query("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
    if ($variant === '15') {
        joomla15CreateTables($root, $prefix);
    } elseif ($variant === '25') {
        joomla25CreateTables($root, $prefix);
    } else {
        joomlaCreateCurrentTables($root, $prefix, $variant);
    }
    $source = "<?php\nclass JConfig {\n"
        . "    public \$host = '127.0.0.1:" . $server['port'] . "';\n"
        . "    public \$user = '$user';\n"
        . "    public \$password = '$password';\n"
        . "    public \$db = '$database';\n"
        . "    public \$dbprefix = '$prefix';\n"
        . "    public \$dbtype = 'mysqli';\n"
        . "    public \$session_handler = 'database';\n}\n";
    return ['db' => $root, 'prefix' => $prefix, 'variant' => $variant, 'version' => $versions[$variant], 'config' => JoomlaConfig::parse($source)];
}

function joomlaCreateCurrentTables(mysqli $root, string $prefix, string $variant): void
{
    if ($variant === '3') {
        $dates = "registerDate datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            lastvisitDate datetime NOT NULL DEFAULT '0000-00-00 00:00:00',";
        $reset = "lastResetTime datetime NOT NULL DEFAULT '0000-00-00 00:00:00',";
        $invalid = 'invalid tinyint NOT NULL,';
    } else {
        $dates = 'registerDate datetime NOT NULL, lastvisitDate datetime,';
        $reset = 'lastResetTime datetime,';
        $invalid = '';
    }
    $root->query("CREATE TABLE `{$prefix}users` (
        id int NOT NULL AUTO_INCREMENT,
        name varchar(400) NOT NULL DEFAULT '',
        username varchar(150) NOT NULL DEFAULT '',
        email varchar(100) NOT NULL DEFAULT '',
        password varchar(100) NOT NULL DEFAULT '',
        block tinyint NOT NULL DEFAULT 0,
        sendEmail tinyint DEFAULT 0,
        $dates
        activation varchar(100) NOT NULL DEFAULT '',
        params text NOT NULL,
        $reset
        resetCount int NOT NULL DEFAULT 0,
        otpKey varchar(1000) NOT NULL DEFAULT '',
        otep varchar(1000) NOT NULL DEFAULT '',
        requireReset tinyint NOT NULL DEFAULT 0,
        authProvider varchar(100) NOT NULL DEFAULT '',
        PRIMARY KEY (id), UNIQUE KEY username (username)
    ) ENGINE=InnoDB");
    joomlaCreateGroupTables($root, $prefix, 'InnoDB');
    $root->query("INSERT INTO `{$prefix}usergroups` (id, title) VALUES (1, 'Public'), (2, 'Registered'), (6, 'Manager'), (8, 'Super Users')");
    $root->query("CREATE TABLE `{$prefix}user_keys` (
        id int unsigned NOT NULL AUTO_INCREMENT,
        user_id varchar(150) NOT NULL,
        token varchar(255) NOT NULL,
        series varchar(191) NOT NULL,
        time varchar(200) NOT NULL,
        $invalid
        uastring varchar(255) NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY series (series)
    ) ENGINE=InnoDB");
}

function joomlaCreateGroupTables(mysqli $root, string $prefix, string $engine): void
{
    $root->query("CREATE TABLE `{$prefix}user_usergroup_map` (
        user_id int unsigned NOT NULL DEFAULT 0,
        group_id int unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (user_id, group_id)
    ) ENGINE=$engine");
    $root->query("CREATE TABLE `{$prefix}usergroups` (
        id int unsigned NOT NULL AUTO_INCREMENT,
        parent_id int unsigned NOT NULL DEFAULT 0,
        lft int NOT NULL DEFAULT 0,
        rgt int NOT NULL DEFAULT 0,
        title varchar(100) NOT NULL DEFAULT '',
        PRIMARY KEY (id)
    ) ENGINE=$engine");
    $root->query("CREATE TABLE `{$prefix}session` (
        session_id varbinary(192) NOT NULL,
        client_id tinyint unsigned DEFAULT NULL,
        guest tinyint unsigned DEFAULT 1,
        time int NOT NULL DEFAULT 0,
        data mediumtext,
        userid int DEFAULT 0,
        username varchar(150) DEFAULT '',
        PRIMARY KEY (session_id)
    ) ENGINE=$engine");
}

function joomla25CreateTables(mysqli $root, string $prefix): void
{
    $root->query("CREATE TABLE `{$prefix}users` (
        id int NOT NULL AUTO_INCREMENT,
        name varchar(255) NOT NULL DEFAULT '',
        username varchar(150) NOT NULL DEFAULT '',
        email varchar(100) NOT NULL DEFAULT '',
        password varchar(100) NOT NULL DEFAULT '',
        usertype varchar(25) NOT NULL DEFAULT '',
        block tinyint(4) NOT NULL DEFAULT 0,
        sendEmail tinyint(4) DEFAULT 0,
        registerDate datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        lastvisitDate datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        activation varchar(100) NOT NULL DEFAULT '',
        params text NOT NULL,
        lastResetTime datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        resetCount int NOT NULL DEFAULT 0,
        PRIMARY KEY (id), KEY username (username)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8");
    joomlaCreateGroupTables($root, $prefix, 'MyISAM');
    $root->query("INSERT INTO `{$prefix}usergroups` (id, title) VALUES (1, 'Public'), (2, 'Registered'), (3, 'Author'), (4, 'Editor'), (5, 'Publisher'), (6, 'Manager'), (7, 'Administrator'), (8, 'Super Users')");
}

function joomla15CreateTables(mysqli $root, string $prefix): void
{
    $root->query("CREATE TABLE `{$prefix}users` (
        id int NOT NULL AUTO_INCREMENT,
        name varchar(255) NOT NULL DEFAULT '',
        username varchar(150) NOT NULL DEFAULT '',
        email varchar(100) NOT NULL DEFAULT '',
        password varchar(100) NOT NULL DEFAULT '',
        usertype varchar(25) NOT NULL DEFAULT '',
        block tinyint(4) NOT NULL DEFAULT 0,
        sendEmail tinyint(4) DEFAULT 0,
        gid tinyint(3) unsigned NOT NULL DEFAULT 1,
        registerDate datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        lastvisitDate datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
        activation varchar(100) NOT NULL DEFAULT '',
        params text NOT NULL,
        PRIMARY KEY (id), KEY username (username)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8");
    $root->query("CREATE TABLE `{$prefix}core_acl_aro_groups` (
        id int unsigned NOT NULL AUTO_INCREMENT,
        parent_id int unsigned NOT NULL DEFAULT 0,
        name varchar(255) NOT NULL DEFAULT '',
        lft int unsigned NOT NULL DEFAULT 0,
        rgt int unsigned NOT NULL DEFAULT 0,
        value varchar(255) NOT NULL DEFAULT '',
        PRIMARY KEY (id), UNIQUE KEY value (value)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8");
    $root->query("INSERT INTO `{$prefix}core_acl_aro_groups` (id, parent_id, name, value) VALUES
        (17, 0, 'ROOT', 'ROOT'), (28, 17, 'USERS', 'USERS'), (29, 28, 'Public Frontend', 'Public Frontend'),
        (18, 29, 'Registered', 'Registered'), (19, 18, 'Author', 'Author'), (20, 19, 'Editor', 'Editor'),
        (21, 20, 'Publisher', 'Publisher'), (30, 28, 'Public Backend', 'Public Backend'), (23, 30, 'Manager', 'Manager'),
        (24, 23, 'Administrator', 'Administrator'), (25, 24, 'Super Administrator', 'Super Administrator')");
    $root->query("CREATE TABLE `{$prefix}core_acl_aro` (
        id int NOT NULL AUTO_INCREMENT,
        section_value varchar(240) NOT NULL DEFAULT '0',
        value varchar(240) NOT NULL DEFAULT '',
        order_value int NOT NULL DEFAULT 0,
        name varchar(255) NOT NULL DEFAULT '',
        hidden int NOT NULL DEFAULT 0,
        PRIMARY KEY (id), UNIQUE KEY section_value_value (section_value, value)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8");
    $root->query("CREATE TABLE `{$prefix}core_acl_groups_aro_map` (
        group_id int NOT NULL DEFAULT 0,
        section_value varchar(240) NOT NULL DEFAULT '',
        aro_id int NOT NULL DEFAULT 0,
        UNIQUE KEY group_section_aro (group_id, section_value, aro_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8");
    $root->query("CREATE TABLE `{$prefix}session` (
        username varchar(150) DEFAULT '',
        time varchar(14) DEFAULT '',
        session_id varchar(200) NOT NULL DEFAULT '',
        guest tinyint(4) DEFAULT 1,
        userid int DEFAULT 0,
        usertype varchar(50) DEFAULT '',
        gid tinyint(3) unsigned DEFAULT 0,
        client_id tinyint(3) unsigned DEFAULT 0,
        data longtext,
        PRIMARY KEY (session_id)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8");
}

function joomlaInsertUser(array $fixture, string $username, string $email, array $groupIds, string $name = ''): int
{
    $table = $fixture['prefix'] . 'users';
    $name = $name === '' ? $username : $name;
    $statement = $fixture['db']->prepare("INSERT INTO `$table` (name, username, email, password, registerDate, params) VALUES (?, ?, ?, ?, '2024-03-05 10:20:30', '')");
    $hash = 'old-hash-of-' . $username;
    $statement->bind_param('ssss', $name, $username, $email, $hash);
    $statement->execute();
    $id = (int) $fixture['db']->insert_id;
    $map = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'user_usergroup_map` (user_id, group_id) VALUES (?, ?)');
    foreach ($groupIds as $groupId) {
        $map->bind_param('ii', $id, $groupId);
        $map->execute();
    }
    return $id;
}

function joomla15InsertUser(array $fixture, int $id, string $username, string $email, int $gid, string $name = ''): void
{
    $db = $fixture['db'];
    $prefix = $fixture['prefix'];
    $name = $name === '' ? $username : $name;
    $group = $db->query('SELECT name FROM `' . $prefix . 'core_acl_aro_groups` WHERE id = ' . $gid)->fetch_row()[0];
    $statement = $db->prepare('INSERT INTO `' . $prefix . "users` (id, name, username, email, password, usertype, gid, registerDate, params) VALUES (?, ?, ?, ?, ?, ?, ?, '2024-03-05 10:20:30', '')");
    $hash = 'old-hash-of-' . $username;
    $statement->bind_param('isssssi', $id, $name, $username, $email, $hash, $group, $gid);
    $statement->execute();
    $aro = $db->prepare('INSERT INTO `' . $prefix . "core_acl_aro` (section_value, value, order_value, name, hidden) VALUES ('users', ?, 0, ?, 0)");
    $idText = (string) $id;
    $aro->bind_param('ss', $idText, $name);
    $aro->execute();
    $aroId = (int) $db->insert_id;
    $map = $db->prepare('INSERT INTO `' . $prefix . "core_acl_groups_aro_map` (group_id, section_value, aro_id) VALUES (?, '', ?)");
    $map->bind_param('ii', $gid, $aroId);
    $map->execute();
}

function joomla15InsertSession(array $fixture, string $sessionId, int $userId, string $username): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'session` (session_id, guest, time, data, userid, username) VALUES (?, 0, \'0\', \'\', ?, ?)');
    $statement->bind_param('sis', $sessionId, $userId, $username);
    $statement->execute();
}

function joomlaInsertSession(array $fixture, string $sessionId, int $userId, string $username, int $time = 0): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'session` (session_id, client_id, guest, time, data, userid, username) VALUES (?, 0, 0, ?, \'\', ?, ?)');
    $statement->bind_param('siis', $sessionId, $time, $userId, $username);
    $statement->execute();
}

function joomlaInsertUserKey(array $fixture, string $username, string $series): void
{
    $invalid = $fixture['variant'] === '3' ? ', invalid' : '';
    $invalidValue = $fixture['variant'] === '3' ? ', 0' : '';
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . "user_keys` (user_id, token, series, time, uastring$invalid) VALUES (?, 'token', ?, '0', 'agent'$invalidValue)");
    $statement->bind_param('ss', $username, $series);
    $statement->execute();
}
