<?php

require_once __DIR__ . '/WordPressDatabase.php';

const UPDATE_STATUS_NOW = 1700100000;

function updateStatusStore(array $fixture, string $table, string $name, object $transient): void
{
    $valueColumn = $table === 'sitemeta' ? 'meta_value' : 'option_value';
    $keyColumn = $table === 'sitemeta' ? 'meta_key' : 'option_name';
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . $table . '` (' . $keyColumn . ', ' . $valueColumn . ') VALUES (?, ?)');
    $key = '_site_transient_' . $name;
    $value = serialize($transient);
    $statement->bind_param('ss', $key, $value);
    $statement->execute();
}

function updateStatusCoreTransient(): object
{
    $offer = new stdClass();
    $offer->response = 'upgrade';
    $offer->version = '6.5';
    $offer->current = '6.5';
    $offer->locale = 'en_US';
    $transient = new stdClass();
    $transient->updates = [$offer];
    $transient->last_checked = UPDATE_STATUS_NOW - 3600;
    $transient->version_checked = '6.4';
    return $transient;
}

function updateStatusPluginTransient(int $lastChecked): object
{
    $plugin = new stdClass();
    $plugin->slug = 'akismet';
    $plugin->plugin = 'akismet/akismet.php';
    $plugin->new_version = '5.4';
    $transient = new stdClass();
    $transient->last_checked = $lastChecked;
    $transient->checked = ['akismet/akismet.php' => '5.3'];
    $transient->response = ['akismet/akismet.php' => $plugin];
    $transient->no_update = [];
    $transient->translations = [];
    return $transient;
}

function updateStatusThemeTransient(): object
{
    $transient = new stdClass();
    $transient->last_checked = UPDATE_STATUS_NOW - 3600;
    $transient->checked = ['twentytwentyfour' => '1.0'];
    $transient->response = ['twentytwentyfour' => [
        'theme' => 'twentytwentyfour',
        'new_version' => '1.1',
        'url' => 'https://wordpress.org/themes/twentytwentyfour/',
        'package' => 'https://downloads.wordpress.org/theme/twentytwentyfour.1.1.zip',
    ]];
    $transient->no_update = [];
    $transient->translations = [];
    return $transient;
}

function updateStatusRun(array $fixture, ?WpConfig $config = null): array
{
    $config = $config ?? $fixture['config'];
    $results = [];
    foreach ((new UpdateStatus(SiteDatabase::connect($config), $config, UPDATE_STATUS_NOW))->run() as $result) {
        $results[$result->key()] = $result;
    }
    return $results;
}

return [
    'core upgrade offered' => function () {
        $fixture = userStoreFixture();
        updateStatusStore($fixture, 'options', 'update_core', updateStatusCoreTransient());
        $result = updateStatusRun($fixture)['core_update'];
        assertSameValue('warning', $result->status());
        assertContainsText('6.4', json_encode($result->value(), JSON_UNESCAPED_SLASHES));
        assertContainsText('6.5', json_encode($result->value(), JSON_UNESCAPED_SLASHES));
    },

    'plugin update count with last_checked' => function () {
        $fixture = userStoreFixture();
        updateStatusStore($fixture, 'options', 'update_plugins', updateStatusPluginTransient(UPDATE_STATUS_NOW - 3600));
        $result = updateStatusRun($fixture)['plugin_updates'];
        assertSameValue('warning', $result->status());
        $encoded = json_encode($result->value(), JSON_UNESCAPED_SLASHES);
        assertContainsText('akismet/akismet.php', $encoded);
        assertContainsText('5.3', $encoded);
        assertContainsText('5.4', $encoded);
        assertContainsText((string) (UPDATE_STATUS_NOW - 3600), $encoded);
    },

    'theme update (array entries) counted' => function () {
        $fixture = userStoreFixture();
        updateStatusStore($fixture, 'options', 'update_themes', updateStatusThemeTransient());
        $result = updateStatusRun($fixture)['theme_updates'];
        assertSameValue('warning', $result->status());
        $encoded = json_encode($result->value(), JSON_UNESCAPED_SLASHES);
        assertContainsText('twentytwentyfour', $encoded);
        assertContainsText('1.0', $encoded);
        assertContainsText('1.1', $encoded);
    },

    'no transient gives unknown' => function () {
        $fixture = userStoreFixture();
        $results = updateStatusRun($fixture);
        foreach (['core_update', 'plugin_updates', 'theme_updates'] as $key) {
            assertSameValue('unknown', $results[$key]->status());
            assertContainsText('has not checked for updates yet', $results[$key]->message());
        }
    },

    'last_checked older than 7 days notes outdated data' => function () {
        $fixture = userStoreFixture();
        updateStatusStore($fixture, 'options', 'update_plugins', updateStatusPluginTransient(UPDATE_STATUS_NOW - 8 * 86400));
        assertContainsText('outdated', updateStatusRun($fixture)['plugin_updates']->message());
    },

    'multisite reads sitemeta' => function () {
        $fixture = userStoreFixture();
        updateStatusStore($fixture, 'sitemeta', 'update_plugins', updateStatusPluginTransient(UPDATE_STATUS_NOW - 3600));
        $source = "<?php\n"
            . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
            . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
            . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\n"
            . "define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n"
            . "define('MULTISITE', true);\n"
            . "\$table_prefix = '" . $fixture['prefix'] . "';\n";
        $result = updateStatusRun($fixture, WpConfig::parse($source))['plugin_updates'];
        assertSameValue('warning', $result->status());
        assertContainsText('akismet/akismet.php', json_encode($result->value(), JSON_UNESCAPED_SLASHES));
    },
];
