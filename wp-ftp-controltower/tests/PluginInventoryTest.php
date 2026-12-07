<?php

require_once __DIR__ . '/WordPressDatabase.php';
require_once __DIR__ . '/TemporaryFolder.php';

function pluginInventoryWrite(string $path, string $content): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
}

function pluginInventoryOption(array $fixture, string $name, string $value): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'options` (option_name, option_value) VALUES (?, ?)');
    $statement->bind_param('ss', $name, $value);
    $statement->execute();
}

function pluginInventoryHeader(string $name, string $version): string
{
    return "<?php\n/*\nPlugin Name: " . $name . "\nVersion: " . $version . "\n*/\n";
}

function pluginInventoryResults(array $fixture, string $root): array
{
    $database = SiteDatabase::connect($fixture['config']);
    return (new PluginInventory($root, $database, $fixture['config']))->results();
}

return [
    'active flag and version from the header' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        pluginInventoryWrite($root . '/wp-content/plugins/akismet/akismet.php', pluginInventoryHeader('Akismet', '5.3'));
        pluginInventoryWrite($root . '/wp-content/plugins/hello/hello.php', pluginInventoryHeader('Hello Dolly', '1.7'));
        pluginInventoryOption($fixture, 'active_plugins', serialize(['akismet/akismet.php']));
        $result = pluginInventoryResults($fixture, $root)['plugins'];
        assertSameValue('ok', $result->status(), 'status');
        $byFile = [];
        foreach ($result->value() as $entry) {
            $byFile[$entry['file']] = $entry;
        }
        assertSameValue('Akismet', $byFile['akismet/akismet.php']['name'], 'name');
        assertSameValue('5.3', $byFile['akismet/akismet.php']['version'], 'version');
        assertSameValue(true, $byFile['akismet/akismet.php']['active'], 'active');
        assertSameValue(false, $byFile['hello/hello.php']['active'], 'inactive');
    },

    'theme version from style.css' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        pluginInventoryWrite($root . '/wp-content/themes/twentytwentyfour/style.css', "/*\nTheme Name: Twenty Twenty-Four\nVersion: 1.2\n*/\n");
        pluginInventoryWrite($root . '/wp-content/themes/other/style.css', "/*\nTheme Name: Other\nVersion: 2.0\n*/\n");
        pluginInventoryOption($fixture, 'stylesheet', 'twentytwentyfour');
        pluginInventoryOption($fixture, 'template', 'twentytwentyfour');
        $result = pluginInventoryResults($fixture, $root)['themes'];
        assertSameValue('ok', $result->status(), 'status');
        $byFolder = [];
        foreach ($result->value() as $entry) {
            $byFolder[$entry['folder']] = $entry;
        }
        assertSameValue('Twenty Twenty-Four', $byFolder['twentytwentyfour']['name'], 'name');
        assertSameValue('1.2', $byFolder['twentytwentyfour']['version'], 'version');
        assertSameValue(true, $byFolder['twentytwentyfour']['active'], 'active');
        assertSameValue(false, $byFolder['other']['active'], 'inactive');
    },

    'smtp plugin detected' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        pluginInventoryWrite($root . '/wp-content/plugins/wp-mail-smtp/wp_mail_smtp.php', pluginInventoryHeader('WP Mail SMTP', '4.0'));
        pluginInventoryOption($fixture, 'active_plugins', serialize(['wp-mail-smtp/wp_mail_smtp.php']));
        $result = pluginInventoryResults($fixture, $root)['smtp_plugin'];
        assertSameValue('ok', $result->status(), 'status');
        assertSameValue('WP Mail SMTP', $result->value(), 'value');
    },

    'no smtp plugin gives a warning' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        pluginInventoryWrite($root . '/wp-content/plugins/akismet/akismet.php', pluginInventoryHeader('Akismet', '5.3'));
        pluginInventoryOption($fixture, 'active_plugins', serialize(['akismet/akismet.php']));
        $result = pluginInventoryResults($fixture, $root)['smtp_plugin'];
        assertSameValue('warning', $result->status(), 'status');
        assertContainsText('emails may not arrive reliably', $result->message());
    },

    'backup plugin detected' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        pluginInventoryWrite($root . '/wp-content/plugins/updraftplus/updraftplus.php', pluginInventoryHeader('UpdraftPlus', '1.23'));
        pluginInventoryOption($fixture, 'active_plugins', serialize(['updraftplus/updraftplus.php']));
        $results = pluginInventoryResults($fixture, $root);
        assertSameValue('ok', $results['backup_plugin']->status(), 'status');
        assertSameValue('UpdraftPlus', $results['backup_plugin']->value(), 'value');
    },

    'unknown plugin folder flagged' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        pluginInventoryWrite($root . '/wp-content/plugins/akismet/akismet.php', pluginInventoryHeader('Akismet', '5.3'));
        pluginInventoryWrite($root . '/wp-content/plugins/mystery/mystery.php', "<?php\necho 'no header';\n");
        pluginInventoryWrite($root . '/wp-content/plugins/late-header/late.php', "<?php\n" . str_repeat('/' . str_repeat('x', 98) . "\n", 90) . "/* Plugin Name: Late */\n");
        $result = pluginInventoryResults($fixture, $root)['unknown_plugin_folders'];
        assertSameValue('warning', $result->status(), 'status');
        $folders = $result->value();
        sort($folders);
        assertSameValue(['late-header', 'mystery'], $folders, 'folders');
    },

    'plugin and theme folders that lead outside the site are skipped' => function () {
        $fixture = userStoreFixture();
        $base = temporaryTestFolder();
        $root = $base . '/site';
        pluginInventoryWrite($root . '/wp-content/plugins/akismet/akismet.php', pluginInventoryHeader('Akismet', '5.3'));
        pluginInventoryWrite($base . '/outside/plugin.php', pluginInventoryHeader('Outside', '1.0'));
        pluginInventoryWrite($base . '/outside-theme/style.css', "/*\nTheme Name: Outside\n*/\n");
        symlink($base . '/outside', $root . '/wp-content/plugins/linked');
        mkdir($root . '/wp-content/themes');
        symlink($base . '/outside-theme', $root . '/wp-content/themes/linked');
        $results = pluginInventoryResults($fixture, $root);
        assertSameValue(['akismet/akismet.php'], array_column($results['plugins']->value(), 'file'), 'plugins');
        assertSameValue([], $results['themes']->value(), 'themes');
    },
];
