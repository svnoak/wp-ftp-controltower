<?php

require_once __DIR__ . '/TemporaryFolder.php';
require_once __DIR__ . '/WordPressDatabase.php';
require_once __DIR__ . '/JoomlaDatabase.php';

const SITE_SCAN_NOW = 1800000000;

function siteScanSite(string $root, string $configSource, ?string $problem = null): Site
{
    mkdir($root . '/wp-content/uploads', 0777, true);
    file_put_contents($root . '/wp-load.php', "<?php\n");
    file_put_contents($root . '/wp-config.php', $configSource);
    return new Site($root, basename($root), WpConfig::parse($configSource), $problem);
}

function siteScanUnusableDatabaseSource(): string
{
    return "<?php\ndefine('DB_NAME', 'missing');\ndefine('DB_USER', 'nobody');\n"
        . "define('DB_PASSWORD', 'wrong');\ndefine('DB_HOST', '127.0.0.1:1');\n\$table_prefix = 'wp_';\n";
}

function siteScanConfigSource(array $fixture, string $extra = ''): string
{
    return "<?php\n"
        . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
        . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
        . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\n"
        . "define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n"
        . "\$table_prefix = '" . $fixture['prefix'] . "';\n" . $extra;
}

function siteScanBuild(string $dataFolder): SiteScan
{
    return new SiteScan(
        function () { return SITE_SCAN_NOW; },
        new ResultStore($dataFolder),
        new HealthReport(function () { return SITE_SCAN_NOW; })
    );
}

function siteScanKeys(array $record): array
{
    return array_map(function (CheckResult $result) {
        return $result->key();
    }, $record['results']);
}

return [
    'saves a record with the clock time' => function () {
        $account = temporaryTestFolder();
        $site = siteScanSite($account . '/shop', siteScanUnusableDatabaseSource());
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        $record = (new ResultStore($account . '/data'))->site('shop');
        assertTrueValue($record !== null, 'record saved');
        assertSameValue(SITE_SCAN_NOW, $record['checked_at'], 'clock time');
        assertSameValue(null, $record['problem'], 'no problem');
        assertTrueValue(count($record['results']) > 0, 'results saved');
        assertTrueValue(is_array($record['summary']), 'summary saved');
    },

    'a site with a config problem is saved with its reason and the file checks' => function () {
        $account = temporaryTestFolder();
        $site = siteScanSite($account . '/broken', "<?php\n", 'The settings file could not be read.');
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        $record = (new ResultStore($account . '/data'))->site('broken');
        assertSameValue('The settings file could not be read.', $record['problem'], 'reason');
        assertSameValue(null, $record['users'], 'users');
        assertTrueValue(in_array('error_logs', siteScanKeys($record), true), 'file check saved');
    },

    'a rescan after the fix clears the problem' => function () {
        $account = temporaryTestFolder();
        $scan = siteScanBuild($account . '/data');
        $broken = siteScanSite($account . '/shop', "<?php\n", 'The settings file could not be read.');
        $scan->scanSite($broken, [$broken], $account);
        assertSameValue('The settings file could not be read.', (new ResultStore($account . '/data'))->site('shop')['problem'], 'before');
        $fixed = new Site($account . '/shop', 'shop', WpConfig::parse(siteScanUnusableDatabaseSource()), null);
        $scan->scanSite($fixed, [$fixed], $account);
        assertSameValue(null, (new ResultStore($account . '/data'))->site('shop')['problem'], 'after');
    },

    'multisite saves users null' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'one', 'one@example.com', 'administrator');
        $account = temporaryTestFolder();
        $site = siteScanSite($account . '/network', siteScanConfigSource($fixture, "define('MULTISITE', true);\n"));
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        assertSameValue(null, (new ResultStore($account . '/data'))->site('network')['users'], 'users');
    },

    'users count saved' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'one', 'one@example.com', 'administrator');
        userStoreInsertUser($fixture, 'two', 'two@example.com', 'editor');
        userStoreInsertUser($fixture, 'three', 'three@example.com', 'author');
        $account = temporaryTestFolder();
        $site = siteScanSite($account . '/blog', siteScanConfigSource($fixture));
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        assertSameValue(3, (new ResultStore($account . '/data'))->site('blog')['users'], 'users');
    },

    'a Joomla site saves its user count' => function () {
        $fixture = joomlaFixture('4');
        joomlaInsertUser($fixture, 'one', 'one@example.com', [2]);
        joomlaInsertUser($fixture, 'two', 'two@example.com', [2]);
        $account = temporaryTestFolder();
        $site = new Site($account . '/news', 'news', null, null, 'joomla', $fixture['config']);
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        assertSameValue(2, (new ResultStore($account . '/data'))->site('news')['users'], 'users');
    },

    'a static site saves no user count' => function () {
        $account = temporaryTestFolder();
        mkdir($account . '/brochure', 0777, true);
        $site = new Site($account . '/brochure', 'brochure', null, null, 'static');
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        assertSameValue(null, (new ResultStore($account . '/data'))->site('brochure')['users'], 'users');
    },

    'a failed users count saves null and keeps the results' => function () {
        $account = temporaryTestFolder();
        $site = siteScanSite($account . '/blog', siteScanUnusableDatabaseSource());
        siteScanBuild($account . '/data')->scanSite($site, [$site], $account);
        $record = (new ResultStore($account . '/data'))->site('blog');
        assertSameValue(null, $record['users'], 'users');
        assertSameValue(null, $record['problem'], 'problem');
        assertTrueValue(in_array('database', siteScanKeys($record), true), 'database result kept');
        assertTrueValue(in_array('error_logs', siteScanKeys($record), true), 'file check kept');
    },

    'account scan saves the account record' => function () {
        $account = temporaryTestFolder();
        mkdir($account . '/old-copy', 0777, true);
        file_put_contents($account . '/old-copy/wp-load.php', "<?php\n");
        file_put_contents($account . '/old-copy/wp-config.php', "<?php\n");
        $site = siteScanSite($account . '/known', siteScanUnusableDatabaseSource());
        siteScanBuild($account . '/data')->scanAccount($account, [$site], $account . '/tool');
        $record = (new ResultStore($account . '/data'))->account();
        assertTrueValue($record !== null, 'account record saved');
        assertSameValue(SITE_SCAN_NOW, $record['checked_at'], 'clock time');
        assertTrueValue(in_array('leftover_installs', siteScanKeys($record), true), 'leftover result saved');
    },

    'a write failure propagates RuntimeException' => function () {
        $account = temporaryTestFolder();
        $site = siteScanSite($account . '/shop', siteScanUnusableDatabaseSource());
        file_put_contents($account . '/not-a-folder', 'file');
        $thrown = null;
        try {
            siteScanBuild($account . '/not-a-folder/data')->scanSite($site, [$site], $account);
        } catch (RuntimeException $error) {
            $thrown = $error;
        }
        assertTrueValue($thrown instanceof RuntimeException, 'RuntimeException thrown');
    },
];
