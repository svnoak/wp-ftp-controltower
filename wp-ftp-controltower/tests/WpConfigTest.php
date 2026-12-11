<?php

function configSource(string $body): string
{
    return "<?php\n" . $body . "\n";
}

function baseDefines(): string
{
    return "define('DB_NAME', 'site_db');\n"
        . "define('DB_USER', 'site_user');\n"
        . "define('DB_PASSWORD', 'secret');\n"
        . "define('DB_HOST', 'localhost');\n";
}

return [
    'reads single quoted values' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "define('DB_CHARSET', 'latin1');\n\$table_prefix = 'wp_';"));
        assertSameValue('site_db', $config->databaseName());
        assertSameValue('site_user', $config->databaseUser());
        assertSameValue('secret', $config->databasePassword());
        assertSameValue('localhost', $config->databaseHost());
        assertSameValue('latin1', $config->databaseCharset());
        assertSameValue(null, $config->problem());
    },

    'reads double quoted values and loose spacing' => function () {
        $source = configSource("define(\"DB_NAME\",\"dq_db\");\ndefine (  'DB_USER' ,   \"dq_user\"  );\n"
            . "define( 'DB_PASSWORD',\t'pw' );\ndefine('DB_HOST','db.example.com');");
        $config = WpConfig::parse($source);
        assertSameValue('dq_db', $config->databaseName());
        assertSameValue('dq_user', $config->databaseUser());
        assertSameValue('pw', $config->databasePassword());
        assertSameValue('db.example.com', $config->databaseHost());
    },

    'ignores a commented out define' => function () {
        $source = configSource("// define('DB_NAME', 'old_db');\n/* define('DB_USER', 'old_user'); */\n# define('DB_HOST', 'old_host');\n"
            . "define('DB_NAME', 'new_db');\ndefine('DB_USER', 'new_user');\ndefine('DB_PASSWORD', 'p');\ndefine('DB_HOST', 'localhost');");
        $config = WpConfig::parse($source);
        assertSameValue('new_db', $config->databaseName());
        assertSameValue('new_user', $config->databaseUser());
        assertSameValue('localhost', $config->databaseHost());
    },

    'decodes escaped quotes in a password' => function () {
        $single = WpConfig::parse(configSource("define('DB_NAME','d');define('DB_USER','u');define('DB_HOST','h');define('DB_PASSWORD', 'it\\'s a \\\\ test');"));
        assertSameValue("it's a \\ test", $single->databasePassword());
        $double = WpConfig::parse(configSource("define('DB_NAME','d');define('DB_USER','u');define('DB_HOST','h');define('DB_PASSWORD', \"say \\\"hi\\\"\");"));
        assertSameValue('say "hi"', $double->databasePassword());
    },

    'defaults the charset to utf8mb4' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "\$table_prefix = 'wp_';"));
        assertSameValue('utf8mb4', $config->databaseCharset());
    },

    'defaults the table prefix to wp_' => function () {
        $config = WpConfig::parse(configSource(baseDefines()));
        assertSameValue('wp_', $config->tablePrefix());
        assertSameValue('wp_users', $config->usersTable());
        assertSameValue('wp_usermeta', $config->userMetaTable());
    },

    'accepts an uppercase prefix' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "\$table_prefix = 'WP9_';"));
        assertSameValue('WP9_', $config->tablePrefix());
        assertSameValue(null, $config->problem());
    },

    'reports a getenv password as a problem naming the setting' => function () {
        $config = WpConfig::parse(configSource("define('DB_NAME','d');define('DB_USER','u');define('DB_HOST','h');define('DB_PASSWORD', getenv('DB_PASSWORD'));"));
        assertContainsText('DB_PASSWORD', $config->problem());
        assertTrueValue($config->databasePassword() === null || $config->databasePassword() === '');
    },

    'reports a concatenated value as a problem naming the setting' => function () {
        $config = WpConfig::parse(configSource("define('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','h');define('DB_NAME', 'prefix_' . 'name');"));
        assertContainsText('DB_NAME', $config->problem());
        assertTrueValue($config->databaseName() !== 'prefix_name');
    },

    'reports an invalid prefix character as a problem' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "\$table_prefix = 'wp-1;';"));
        assertContainsText('table_prefix', $config->problem());
    },

    'parses host forms' => function () {
        assertSameValue(['host' => 'localhost', 'port' => null, 'socket' => null], WpConfig::parseHost('localhost'));
        assertSameValue(['host' => 'host', 'port' => 3307, 'socket' => null], WpConfig::parseHost('host:3307'));
        assertSameValue(['host' => 'localhost', 'port' => null, 'socket' => '/path/mysqld.sock'], WpConfig::parseHost('localhost:/path/mysqld.sock'));
        assertSameValue(['host' => '::1', 'port' => 3306, 'socket' => null], WpConfig::parseHost('[::1]:3306'));
    },

    'reads custom user tables' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "\$table_prefix = 'x_';\ndefine('CUSTOM_USER_TABLE', 'shared_users');\ndefine('CUSTOM_USER_META_TABLE', 'shared_meta');"));
        assertSameValue('shared_users', $config->usersTable());
        assertSameValue('shared_meta', $config->userMetaTable());
    },

    'derives user tables from the prefix' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "\$table_prefix = 'x_';"));
        assertSameValue('x_users', $config->usersTable());
        assertSameValue('x_usermeta', $config->userMetaTable());
    },

    'reports multisite as a problem' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "define('MULTISITE', true);"));
        assertContainsText('multisite is not supported', $config->problem());
    },

    'accepts MULTISITE set to false' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "define('MULTISITE', false);"));
        assertSameValue(null, $config->problem());
    },

    'never executes the source' => function () {
        $marker = sys_get_temp_dir() . '/wpconfig-executed-' . uniqid();
        $source = configSource("file_put_contents('" . $marker . "', 'ran');\n" . baseDefines() . "die('executed');");
        $config = WpConfig::parse($source);
        assertTrueValue(!file_exists($marker), 'marker file');
        assertSameValue('site_db', $config->databaseName());
    },

    'reports each missing database setting as a problem naming it' => function () {
        $defines = [
            'DB_NAME' => 'site_db',
            'DB_USER' => 'site_user',
            'DB_PASSWORD' => 'secret',
            'DB_HOST' => 'localhost',
        ];
        foreach (array_keys($defines) as $missing) {
            $body = '';
            foreach ($defines as $name => $value) {
                if ($name !== $missing) {
                    $body .= "define('" . $name . "', '" . $value . "');\n";
                }
            }
            $config = WpConfig::parse(configSource($body));
            assertContainsText($missing, $config->problem(), 'missing ' . $missing);
        }
    },

    'reports an empty table prefix as a problem' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "\$table_prefix = '';"));
        assertContainsText('table_prefix', $config->problem());
    },

    'accepts an empty password' => function () {
        $config = WpConfig::parse(configSource("define('DB_NAME','d');define('DB_USER','u');define('DB_HOST','h');define('DB_PASSWORD', '');"));
        assertSameValue('', $config->databasePassword());
        assertSameValue(null, $config->problem());
    },

    'reads define with a third argument' => function () {
        $config = WpConfig::parse(configSource("define('DB_NAME','n');define('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST', 'x', true);"));
        assertSameValue('x', $config->databaseHost());
        assertSameValue(null, $config->problem());
    },

    'reads a const statement' => function () {
        $config = WpConfig::parse(configSource("const DB_NAME = 'x';\ndefine('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','h');"));
        assertSameValue('x', $config->databaseName());
        assertSameValue(null, $config->problem());
    },

    'reads a define with a leading backslash' => function () {
        $config = WpConfig::parse(configSource("\\define('DB_NAME', 'x');\ndefine('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','h');"));
        assertSameValue('x', $config->databaseName());
        assertSameValue(null, $config->problem());
    },

    'reports a setting defined twice with different values as a problem naming it' => function () {
        foreach (['DB_NAME', 'DB_HOST'] as $name) {
            $source = "define('DB_NAME','n');define('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','h');\n"
                . "if (\$_SERVER['X']) { define('" . $name . "', 'test_value'); } else { define('" . $name . "', 'live_value'); }";
            $config = WpConfig::parse(configSource($source));
            assertContainsText($name, $config->problem(), $name);
        }
    },

    'accepts a setting defined twice with the same value' => function () {
        $source = "define('DB_NAME','n');define('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','h');\n"
            . "if (\$_SERVER['X']) { define('DB_NAME', 'n'); } else { define('DB_NAME', 'n'); }";
        $config = WpConfig::parse(configSource($source));
        assertSameValue(null, $config->problem());
        assertSameValue('n', $config->databaseName());
    },

    'reports a table prefix with a trailing newline as a problem' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . '$table_prefix = "wp_\\n";'));
        assertTrueValue($config->problem() !== null, 'problem');
    },

    'reports a custom table name with a trailing newline as a problem naming it' => function () {
        foreach (['CUSTOM_USER_TABLE', 'CUSTOM_USER_META_TABLE'] as $name) {
            $config = WpConfig::parse(configSource(baseDefines() . "define('" . $name . "', \"wp_users\\n\");"));
            assertContainsText($name, $config->problem(), $name);
        }
    },

    'reports an empty custom table name as a problem naming it' => function () {
        foreach (['CUSTOM_USER_TABLE', 'CUSTOM_USER_META_TABLE'] as $name) {
            $config = WpConfig::parse(configSource(baseDefines() . "define('" . $name . "', '');"));
            assertContainsText($name, $config->problem(), $name);
        }
    },

    'reads WP_DEBUG, DISALLOW_FILE_EDIT and a salt' => function () {
        $config = WpConfig::parse(configSource(baseDefines()
            . "define('WP_DEBUG', true);\ndefine('DISALLOW_FILE_EDIT', true);\ndefine('AUTH_KEY', 'salt value');"));
        assertSameValue(true, $config->healthDefine('WP_DEBUG'));
        assertSameValue(true, $config->healthDefine('DISALLOW_FILE_EDIT'));
        assertSameValue('salt value', $config->healthDefine('AUTH_KEY'));
        assertSameValue(false, $config->isHealthDefineUnreadable('WP_DEBUG'));
        assertSameValue(null, $config->healthDefine('NONCE_SALT'));
        assertSameValue(false, $config->isHealthDefineUnreadable('NONCE_SALT'));
        assertSameValue(null, $config->problem());
    },

    'getenv WP_DEBUG leaves problem null' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "define('WP_DEBUG', getenv('WP_DEBUG'));"));
        assertSameValue(null, $config->problem());
        assertSameValue(null, $config->healthDefine('WP_DEBUG'));
        assertSameValue(true, $config->isHealthDefineUnreadable('WP_DEBUG'));
    },

    'concatenated WP_HOME leaves problem null' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "define('WP_HOME', 'https://' . \$_SERVER['HTTP_HOST']);"));
        assertSameValue(null, $config->problem());
        assertSameValue(true, $config->isHealthDefineUnreadable('WP_HOME'));
    },

    'define in an if branch is unreadable' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "if (\$_SERVER['X']) { define('WP_DEBUG', true); }"));
        assertSameValue(null, $config->problem());
        assertSameValue(null, $config->healthDefine('WP_DEBUG'));
        assertSameValue(true, $config->isHealthDefineUnreadable('WP_DEBUG'));
    },

    'WP_DEBUG_LOG path read' => function () {
        $config = WpConfig::parse(configSource(baseDefines() . "define('WP_DEBUG_LOG', '/var/log/site-debug.log');"));
        assertSameValue('/var/log/site-debug.log', $config->healthDefine('WP_DEBUG_LOG'));
        assertSameValue(null, $config->problem());
    },

    'isMultisite true for MULTISITE true' => function () {
        $multisite = WpConfig::parse(configSource(baseDefines() . "define('MULTISITE', true);"));
        assertSameValue(true, $multisite->isMultisite());
        $single = WpConfig::parse(configSource(baseDefines()));
        assertSameValue(false, $single->isMultisite());
    },

    'WpConfig implements SiteDatabaseSettings' => function () {
        $config = WpConfig::parse(configSource(baseDefines()));
        assertTrueValue($config instanceof SiteDatabaseSettings);
    },
];
