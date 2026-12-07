<?php

require_once __DIR__ . '/WordPressDatabase.php';

function siteDatabaseInsert(array $fixture, string $table, string $keyColumn, string $key, string $value): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . $table . '` (' . $keyColumn . ', ' . ($table === 'sitemeta' ? 'meta_value' : 'option_value') . ') VALUES (?, ?)');
    $statement->bind_param('ss', $key, $value);
    $statement->execute();
}

function siteDatabaseUpdatePluginsValue(): object
{
    $plugin = new stdClass();
    $plugin->slug = 'akismet';
    $plugin->plugin = 'akismet/akismet.php';
    $plugin->new_version = '5.4';
    $plugin->url = 'https://wordpress.org/plugins/akismet/';
    $plugin->package = 'https://downloads.wordpress.org/plugin/akismet.5.4.zip';
    $transient = new stdClass();
    $transient->last_checked = 1700000000;
    $transient->checked = ['akismet/akismet.php' => '5.3'];
    $transient->response = ['akismet/akismet.php' => $plugin];
    $transient->no_update = [];
    $transient->translations = [];
    return $transient;
}

return [
    'option returns a string' => function () {
        $fixture = userStoreFixture();
        siteDatabaseInsert($fixture, 'options', 'option_name', 'blogname', 'My site');
        $database = SiteDatabase::connect($fixture['config']);
        assertSameValue('My site', $database->option('blogname'));
        assertSameValue(null, $database->option('missing_option'));
    },

    'update_plugins transient fixture unserializes to nested arrays' => function () {
        $fixture = userStoreFixture();
        siteDatabaseInsert($fixture, 'options', 'option_name', '_site_transient_update_plugins', serialize(siteDatabaseUpdatePluginsValue()));
        $database = SiteDatabase::connect($fixture['config']);
        $decoded = SiteDatabase::decode($database->option('_site_transient_update_plugins'));
        assertSameValue('ok', $decoded['status']);
        assertSameValue([
            'last_checked' => 1700000000,
            'checked' => ['akismet/akismet.php' => '5.3'],
            'response' => ['akismet/akismet.php' => [
                'slug' => 'akismet',
                'plugin' => 'akismet/akismet.php',
                'new_version' => '5.4',
                'url' => 'https://wordpress.org/plugins/akismet/',
                'package' => 'https://downloads.wordpress.org/plugin/akismet.5.4.zip',
            ]],
            'no_update' => [],
            'translations' => [],
        ], $decoded['value']);
    },

    'stored false b:0; is distinguished from malformed' => function () {
        $stored = SiteDatabase::decode('b:0;');
        assertSameValue('ok', $stored['status']);
        assertSameValue(false, $stored['value']);
        $broken = SiteDatabase::decode('a:2:{s:3:"abc";');
        assertSameValue('malformed', $broken['status']);
    },

    'value over the length cap returns unreadable' => function () {
        $tooLarge = SiteDatabase::decode(serialize(str_repeat('x', 1000001)));
        assertSameValue('tooLarge', $tooLarge['status']);
        $plain = SiteDatabase::decode('plain text');
        assertSameValue('ok', $plain['status']);
        assertSameValue('plain text', $plain['value']);
    },

    'siteMeta reads a multisite value' => function () {
        $fixture = userStoreFixture();
        siteDatabaseInsert($fixture, 'sitemeta', 'meta_key', 'site_name', 'My network');
        $database = SiteDatabase::connect($fixture['config']);
        assertSameValue('My network', $database->siteMeta('site_name'));
        assertSameValue(null, $database->siteMeta('missing_meta'));
    },

    'a value over the length cap is not loaded whole' => function () {
        $fixture = userStoreFixture();
        siteDatabaseInsert($fixture, 'options', 'option_name', 'huge', str_repeat('x', 2000000));
        siteDatabaseInsert($fixture, 'sitemeta', 'meta_key', 'huge', str_repeat('x', 2000000));
        $database = SiteDatabase::connect($fixture['config']);
        assertSameValue(1000001, strlen($database->option('huge')), 'option length');
        assertSameValue('tooLarge', SiteDatabase::decode($database->option('huge'))['status'], 'option status');
        assertSameValue(1000001, strlen($database->siteMeta('huge')), 'meta length');
    },
];
