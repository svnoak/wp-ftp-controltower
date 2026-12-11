<?php

require_once __DIR__ . '/WordPressDatabase.php';

if (!class_exists('UserStoreWakeupProbe')) {
    class UserStoreWakeupProbe
    {
        public static int $wakeups = 0;

        public function __wakeup(): void
        {
            self::$wakeups++;
        }
    }
}

function userStoreFailureMessage(callable $action): string
{
    try {
        $action();
    } catch (UserStoreException $error) {
        return $error->getMessage();
    }
    throw new Exception('expected a UserStoreException');
}

function userStoreAssertPlainMessage(string $message, array $fixture): void
{
    assertTrueValue($message !== '', 'message is not empty');
    foreach (['mysqli', 'SQL', 'Exception', $fixture['users'], $fixture['meta'], $fixture['dbUser'], $fixture['dbPassword']] as $internal) {
        assertTrueValue(stripos($message, $internal) === false, 'message hides ' . $internal);
    }
}

return [
    'user store refuses a multisite config' => function () {
        $fixture = userStoreFixture();
        $config = WpConfig::parse("<?php\ndefine('DB_NAME', '" . $fixture['dbName'] . "');\ndefine('DB_USER', '" . $fixture['dbUser'] . "');\ndefine('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\ndefine('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\ndefine('MULTISITE', true);\n");
        userStoreFailureMessage(fn() => UserStore::connect($config));
    },

    'users returns each user with the role' => function () {
        $fixture = userStoreFixture();
        $editorId = userStoreInsertUser($fixture, 'edith', 'edith@example.com', 'editor');
        $adminId = userStoreInsertUser($fixture, 'adam', 'adam@example.com', 'administrator');
        $users = UserStore::connect($fixture['config'])->users();
        usort($users, fn($a, $b) => $a['id'] <=> $b['id']);
        assertSameValue([
            ['id' => $editorId, 'login' => 'edith', 'email' => 'edith@example.com', 'displayName' => 'edith', 'role' => 'editor', 'registered' => $users[0]['registered']],
            ['id' => $adminId, 'login' => 'adam', 'email' => 'adam@example.com', 'displayName' => 'adam', 'role' => 'administrator', 'registered' => $users[1]['registered']],
        ], $users);
    },

    'users() returns the registration date' => function () {
        $fixture = userStoreFixture();
        $id = userStoreInsertUser($fixture, 'dated', 'dated@example.com', 'editor');
        $fixture['db']->query('UPDATE `' . $fixture['users'] . "` SET user_registered = '2024-03-05 10:20:30' WHERE ID = " . $id);
        $users = UserStore::connect($fixture['config'])->users();
        assertSameValue('2024-03-05 10:20:30', $users[0]['registered']);
    },

    'roles reads the user_roles option' => function () {
        $fixture = userStoreFixture();
        $roles = UserStore::connect($fixture['config'])->roles();
        assertSameValue('Editor', $roles['editor']);
        assertSameValue('Shop manager', $roles['shop_manager']);
    },

    'resetPassword stores a portable hash and clears the session data' => function () {
        $fixture = userStoreFixture();
        $targetId = userStoreInsertUser($fixture, 'target', 'target@example.com', 'editor', 'activation-1');
        $otherId = userStoreInsertUser($fixture, 'other', 'other@example.com', 'author', 'activation-2');
        userStoreInsertMeta($fixture, $targetId, 'session_tokens', 'tokens-target');
        userStoreInsertMeta($fixture, $otherId, 'session_tokens', 'tokens-other');
        userStoreInsertMeta($fixture, $targetId, 'nickname', 'kept');
        $otherBefore = userStoreRows($fixture, 'SELECT * FROM `' . $fixture['users'] . '` WHERE ID = ' . $otherId);

        UserStore::connect($fixture['config'])->resetPassword($targetId, 'N3wPassword');

        $row = userStoreRows($fixture, 'SELECT user_pass, user_activation_key FROM `' . $fixture['users'] . '` WHERE ID = ' . $targetId)[0];
        assertSameValue(34, strlen($row['user_pass']));
        assertSameValue(PortableHash::withSetting('N3wPassword', substr($row['user_pass'], 0, 12)), $row['user_pass']);
        assertSameValue('', $row['user_activation_key']);
        $tokens = userStoreRows($fixture, 'SELECT user_id FROM `' . $fixture['meta'] . "` WHERE meta_key = 'session_tokens'");
        assertSameValue([['user_id' => (string) $otherId]], $tokens, 'only the other session tokens remain');
        $nickname = userStoreRows($fixture, 'SELECT meta_value FROM `' . $fixture['meta'] . '` WHERE user_id = ' . $targetId . " AND meta_key = 'nickname'");
        assertSameValue([['meta_value' => 'kept']], $nickname);
        assertSameValue($otherBefore, userStoreRows($fixture, 'SELECT * FROM `' . $fixture['users'] . '` WHERE ID = ' . $otherId));
    },

    'resetPassword with an unknown user ID throws' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'someone', 'someone@example.com', 'editor');
        $store = UserStore::connect($fixture['config']);
        $message = userStoreFailureMessage(fn() => $store->resetPassword(9999, 'N3wPassword'));
        userStoreAssertPlainMessage($message, $fixture);
    },

    'addUser writes the user row and the capability and level rows' => function () {
        $fixture = userStoreFixture();
        $store = UserStore::connect($fixture['config']);
        $id = $store->addUser('jane doe', 'jane@example.com', 'editor', 'Secret123');
        assertSameValue(true, is_int($id), 'returns an int');
        $row = userStoreRows($fixture, 'SELECT * FROM `' . $fixture['users'] . '` WHERE ID = ' . $id)[0];
        assertSameValue('jane doe', $row['user_login']);
        assertSameValue('jane@example.com', $row['user_email']);
        assertSameValue('jane doe', $row['display_name']);
        assertSameValue(PortableHash::withSetting('Secret123', substr($row['user_pass'], 0, 12)), $row['user_pass']);
        $registered = (new DateTime($row['user_registered'], new DateTimeZone('UTC')))->getTimestamp();
        assertTrueValue(abs(time() - $registered) < 30, 'user_registered is in UTC');
        $meta = userStoreRows($fixture, 'SELECT meta_key, meta_value FROM `' . $fixture['meta'] . '` WHERE user_id = ' . $id . ' ORDER BY meta_key');
        assertSameValue([
            ['meta_key' => 'wp_capabilities', 'meta_value' => 'a:1:{s:6:"editor";b:1;}'],
            ['meta_key' => 'wp_user_level', 'meta_value' => '7'],
        ], $meta);
    },

    'addUser stores the given display name; empty uses the login' => function () {
        $fixture = userStoreFixture();
        $store = UserStore::connect($fixture['config']);
        $id = $store->addUser('jane', 'jane@example.com', 'editor', 'Secret123', 'Jane Doe');
        $row = userStoreRows($fixture, 'SELECT display_name FROM `' . $fixture['users'] . '` WHERE ID = ' . $id)[0];
        assertSameValue('Jane Doe', $row['display_name'], 'display_name');
        $nameMeta = userStoreRows($fixture, 'SELECT meta_key FROM `' . $fixture['meta'] . "` WHERE user_id = " . $id . " AND meta_key IN ('first_name', 'last_name')");
        assertSameValue([], $nameMeta, 'no first_name or last_name usermeta');
        $secondId = $store->addUser('john', 'john@example.com', 'editor', 'Secret123', '');
        $second = userStoreRows($fixture, 'SELECT display_name FROM `' . $fixture['users'] . '` WHERE ID = ' . $secondId)[0];
        assertSameValue('john', $second['display_name'], 'empty name uses the login');
    },

    'addUser sets the user level from the role' => function () {
        $fixture = userStoreFixture();
        $store = UserStore::connect($fixture['config']);
        $levels = ['administrator' => '10', 'editor' => '7', 'author' => '2', 'contributor' => '1', 'subscriber' => '0', 'shop_manager' => '0'];
        $number = 0;
        foreach ($levels as $role => $level) {
            $number++;
            $id = $store->addUser('user' . $number, 'user' . $number . '@example.com', $role, 'Secret123');
            $rows = userStoreRows($fixture, 'SELECT meta_value FROM `' . $fixture['meta'] . '` WHERE user_id = ' . $id . " AND meta_key = 'wp_user_level'");
            assertSameValue([['meta_value' => $level]], $rows, $role);
        }
    },

    'addUser rejects invalid input with a plain message' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'taken', 'taken@example.com', 'editor');
        $store = UserStore::connect($fixture['config']);
        $before = userStoreSnapshot($fixture);
        $cases = [
            'empty login' => ['', 'a@example.com', 'editor'],
            'login over 60 characters' => [str_repeat('a', 61), 'b@example.com', 'editor'],
            'login with a forbidden character' => ['bad<login>', 'c@example.com', 'editor'],
            'login with a non ASCII letter' => ["j\u{00FC}rgen", 'd@example.com', 'editor'],
            'invalid email' => ['validlogin', 'not-an-email', 'editor'],
            'used login' => ['taken', 'e@example.com', 'editor'],
            'used email' => ['freshlogin', 'taken@example.com', 'editor'],
            'unknown role' => ['rolelogin', 'f@example.com', 'superuser'],
        ];
        foreach ($cases as $label => [$login, $email, $role]) {
            $message = userStoreFailureMessage(fn() => $store->addUser($login, $email, $role, 'Secret123'));
            userStoreAssertPlainMessage($message, $fixture);
        }
        assertSameValue($before, userStoreSnapshot($fixture), 'nothing was written');
    },

    'addUser accepts the allowed login characters' => function () {
        $fixture = userStoreFixture();
        $id = UserStore::connect($fixture['config'])->addUser('A b_c.d-e@f', 'abc@example.com', 'author', 'Secret123');
        assertTrueValue($id > 0);
    },

    'addUser gives a second equal nicename a number suffix' => function () {
        $fixture = userStoreFixture();
        $store = UserStore::connect($fixture['config']);
        $first = $store->addUser('john doe', 'john1@example.com', 'editor', 'Secret123');
        $second = $store->addUser('john-doe', 'john2@example.com', 'editor', 'Secret123');
        $nicename = fn(int $id) => userStoreRows($fixture, 'SELECT user_nicename FROM `' . $fixture['users'] . '` WHERE ID = ' . $id)[0]['user_nicename'];
        assertSameValue('john-doe', $nicename($first));
        assertSameValue('john-doe-2', $nicename($second));
    },

    'addUser keeps a nicename within 50 characters' => function () {
        $fixture = userStoreFixture();
        $store = UserStore::connect($fixture['config']);
        $first = $store->addUser(str_repeat('a', 60), 'long1@example.com', 'editor', 'Secret123');
        $second = $store->addUser(str_repeat('a', 55), 'long2@example.com', 'editor', 'Secret123');
        $nicename = fn(int $id) => userStoreRows($fixture, 'SELECT user_nicename FROM `' . $fixture['users'] . '` WHERE ID = ' . $id)[0]['user_nicename'];
        assertSameValue(str_repeat('a', 50), $nicename($first));
        assertSameValue(str_repeat('a', 48) . '-2', $nicename($second));
    },

    'addUser leaves no user row when the usermeta write fails on InnoDB tables' => function () {
        userStoreAssertRollback('InnoDB');
    },

    'addUser leaves no user row when the usermeta write fails on MyISAM tables' => function () {
        userStoreAssertRollback('MyISAM');
    },

    'roles creates no object from a serialized object' => function () {
        $fixture = userStoreFixture();
        userStoreSetRoleOption($fixture, serialize(['editor' => ['name' => 'Editor', 'capabilities' => new UserStoreWakeupProbe()]]));
        UserStoreWakeupProbe::$wakeups = 0;
        $roles = UserStore::connect($fixture['config'])->roles();
        assertSameValue(0, UserStoreWakeupProbe::$wakeups, 'no object was created');
        assertSameValue('Editor', $roles['editor']);
    },

    'custom user table names are used' => function () {
        $fixture = userStoreFixture(['prefix' => 'x_', 'usersTable' => 'shared_users', 'metaTable' => 'shared_meta']);
        $existing = userStoreInsertUser($fixture, 'shared', 'shared@example.com', 'author');
        $store = UserStore::connect($fixture['config']);
        assertSameValue('shared', $store->users()[0]['login']);
        $id = $store->addUser('newuser', 'new@example.com', 'editor', 'Secret123');
        $rows = userStoreRows($fixture, 'SELECT meta_key FROM `shared_meta` WHERE user_id = ' . $id . ' ORDER BY meta_key');
        assertSameValue([['meta_key' => 'x_capabilities'], ['meta_key' => 'x_user_level']], $rows);
        $store->resetPassword($existing, 'N3wPassword');
        $pass = userStoreRows($fixture, 'SELECT user_pass FROM `shared_users` WHERE ID = ' . $existing)[0]['user_pass'];
        assertSameValue(34, strlen($pass));
    },

    'SQL syntax in a login or a password changes nothing else' => function () {
        $fixture = userStoreFixture();
        $victim = userStoreInsertUser($fixture, 'victim', 'victim@example.com', 'editor');
        $store = UserStore::connect($fixture['config']);
        $victimBefore = userStoreRows($fixture, 'SELECT * FROM `' . $fixture['users'] . '` WHERE ID = ' . $victim);
        try {
            $store->addUser("x' OR '1'='1", 'inject@example.com', 'editor', 'Secret123');
        } catch (UserStoreException $error) {
        }
        $store->addUser('safe login', 'safe@example.com', 'editor', "pw'); DROP TABLE `" . $fixture['users'] . '`; --');
        try {
            $store->resetPassword($victim + 100, "pw' OR '1'='1");
        } catch (UserStoreException $error) {
        }
        assertSameValue($victimBefore, userStoreRows($fixture, 'SELECT * FROM `' . $fixture['users'] . '` WHERE ID = ' . $victim));
        assertSameValue('2', userStoreRows($fixture, 'SELECT COUNT(*) AS c FROM `' . $fixture['users'] . '`')[0]['c']);
    },

    'a wrong password throws within 5 seconds without secrets' => function () {
        $fixture = userStoreFixture();
        $config = userStoreConfig($fixture, ['password' => 'WrongPw']);
        $start = microtime(true);
        $message = userStoreFailureMessage(fn() => UserStore::connect($config));
        assertTrueValue(microtime(true) - $start < 5, 'within 5 seconds');
        assertSameValue('', implode('', array_filter([$fixture['dbUser'], 'WrongPw', '127.0.0.1'], fn($secret) => stripos($message, $secret) !== false)));
        assertTrueValue($message !== '');
    },

    'an unreachable host throws within 5 seconds without secrets' => function () {
        $fixture = userStoreFixture();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $closedPort = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        foreach (['127.0.0.1:' . $closedPort, '10.255.255.1:3306'] as $host) {
            $config = userStoreConfig($fixture, ['host' => $host]);
            $start = microtime(true);
            $message = userStoreFailureMessage(fn() => UserStore::connect($config));
            assertTrueValue(microtime(true) - $start < 5, 'within 5 seconds for ' . $host);
            assertTrueValue($message !== '');
            foreach ([$fixture['dbUser'], $fixture['dbPassword'], '127.0.0.1', '10.255.255.1'] as $secret) {
                assertTrueValue(stripos($message, $secret) === false, 'message hides ' . $secret);
            }
        }
    },

    'a login with a space at the start or the end is refused' => function () {
        $fixture = userStoreFixture();
        $store = UserStore::connect($fixture['config']);
        $before = userStoreSnapshot($fixture);
        foreach ([' carol', 'carol ', ' carol '] as $login) {
            $message = userStoreFailureMessage(fn() => $store->addUser($login, 'carol@example.com', 'editor', 'Secret123'));
            userStoreAssertPlainMessage($message, $fixture);
        }
        assertSameValue($before, userStoreSnapshot($fixture), 'tables are unchanged');
    },

    'the message for a failed connection tells the administrator to check that the site works' => function () {
        $fixture = userStoreFixture();
        $config = userStoreConfig($fixture, ['password' => 'WrongPw']);
        $message = userStoreFailureMessage(fn() => UserStore::connect($config));
        assertContainsText('check that the site itself works', $message);
    },

    'connect turns off local file loading even when PHP allows it' => function () {
        $fixture = userStoreFixture();
        $fixture['db']->query('SET GLOBAL local_infile = 1');
        $fixture['db']->query('CREATE TABLE infile_target (v varchar(40))');
        $dataFile = sys_get_temp_dir() . '/infile-' . bin2hex(random_bytes(6)) . '.txt';
        file_put_contents($dataFile, "local-file-line\n");
        $script = sys_get_temp_dir() . '/infile-' . bin2hex(random_bytes(6)) . '.php';
        $source = "<?php\n"
            . "define('DB_NAME', '" . $fixture['dbName'] . "');define('DB_USER', '" . $fixture['dbUser'] . "');"
            . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n";
        $child = $source
            . "spl_autoload_register(function (\$class) { \$path = " . var_export(dirname(__DIR__) . '/src/', true) . " . \$class . '.php'; if (is_file(\$path)) { require \$path; } });\n"
            . "\$config = WpConfig::parse(file_get_contents(__FILE__));\n"
            . "\$property = new ReflectionProperty(UserStore::class, 'db');\n"
            . "if (PHP_VERSION_ID < 80100) { \$property->setAccessible(true); }\n"
            . "\$control = mysqli_init();\n"
            . "\$control->options(MYSQLI_OPT_LOCAL_INFILE, 1);\n"
            . "\$control->real_connect('127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME, " . $fixture['port'] . ");\n"
            . "\$connections = ['store' => \$property->getValue(UserStore::connect(\$config)), 'control' => \$control];\n"
            . "\$rows = [];\n"
            . "foreach (\$connections as \$name => \$connection) {\n"
            . "    try { \$connection->query(\"LOAD DATA LOCAL INFILE '" . $dataFile . "' INTO TABLE infile_target\"); } catch (Throwable \$error) { }\n"
            . "    \$rows[\$name] = (int) \$connection->query('SELECT COUNT(*) FROM infile_target')->fetch_row()[0];\n"
            . "    \$connection->query('TRUNCATE TABLE infile_target');\n"
            . "}\n"
            . "echo json_encode(\$rows);\n";
        file_put_contents($script, $child);
        try {
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -d mysqli.allow_local_infile=1 ' . escapeshellarg($script) . ' 2>&1', $output);
            $rows = json_decode(implode("\n", $output), true);
            assertTrueValue(is_array($rows), 'the check script printed ' . implode(' ', $output));
            assertSameValue(1, $rows['control'], 'a connection with the option on loads the file');
            assertSameValue(0, $rows['store'], 'the store connection refuses the file');
        } finally {
            unlink($dataFile);
            unlink($script);
        }
    },

    'administrators returns only administrators with login and registration date' => function () {
        $fixture = userStoreFixture();
        $id = userStoreInsertUser($fixture, 'adam', 'adam@example.com', 'administrator');
        userStoreInsertUser($fixture, 'edith', 'edith@example.com', 'editor');
        $fixture['db']->query('UPDATE `' . $fixture['users'] . "` SET user_registered = '2024-03-05 10:20:30' WHERE ID = " . $id);
        assertSameValue([['login' => 'adam', 'registered' => '2024-03-05 10:20:30']], UserStore::connect($fixture['config'])->administrators());
    },

    'hasLogin finds an exact login only' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'admin', 'admin@example.com', 'editor');
        userStoreInsertUser($fixture, 'administrator2', 'a2@example.com', 'editor');
        $store = UserStore::connect($fixture['config']);
        assertSameValue(true, $store->hasLogin('admin'));
        assertSameValue(false, $store->hasLogin('adm'));
    },

    'count matches the users list' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'edith', 'edith@example.com', 'editor');
        userStoreInsertUser($fixture, 'adam', 'adam@example.com', 'administrator');
        $store = UserStore::connect($fixture['config']);
        assertSameValue(count($store->users()), $store->count());
    },

    'count uses the custom user table' => function () {
        $fixture = userStoreFixture(['prefix' => 'x_', 'usersTable' => 'shared_users', 'metaTable' => 'shared_meta']);
        userStoreInsertUser($fixture, 'one', 'one@example.com', 'author');
        userStoreInsertUser($fixture, 'two', 'two@example.com', 'editor');
        userStoreInsertUser($fixture, 'three', 'three@example.com', 'contributor');
        assertSameValue(3, UserStore::connect($fixture['config'])->count());
    },
];

function userStoreAssertRollback(string $engine): void
{
    $fixture = userStoreFixture(['engine' => $engine]);
    $fixture['db']->query('CREATE TRIGGER fail_level BEFORE INSERT ON `' . $fixture['meta'] . "` FOR EACH ROW BEGIN IF NEW.meta_key = 'wp_user_level' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'; END IF; END");
    userStoreInsertUser($fixture, 'existing', 'existing@example.com', 'author');
    $before = userStoreSnapshot($fixture);
    $store = UserStore::connect($fixture['config']);
    $message = userStoreFailureMessage(fn() => $store->addUser('newcomer', 'newcomer@example.com', 'editor', 'Secret123'));
    userStoreAssertPlainMessage($message, $fixture);
    assertSameValue($before, userStoreSnapshot($fixture), $engine . ' tables are unchanged');
}
