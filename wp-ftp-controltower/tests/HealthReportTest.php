<?php

require_once __DIR__ . '/TemporaryFolder.php';
require_once __DIR__ . '/WordPressDatabase.php';

const HEALTH_REPORT_NOW = 1800000000;

function healthReportSite(string $root, string $configSource): Site
{
    mkdir($root . '/wp-content/uploads', 0777, true);
    file_put_contents($root . '/wp-load.php', "<?php\n");
    file_put_contents($root . '/wp-config.php', $configSource);
    return new Site($root, 'site', WpConfig::parse($configSource), null);
}

function healthReportConfigSource(array $fixture, string $extra = ''): string
{
    return "<?php\n"
        . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
        . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
        . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\n"
        . "define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n"
        . "\$table_prefix = '" . $fixture['prefix'] . "';\n" . $extra;
}

function healthReportByKey(array $results): array
{
    $byKey = [];
    foreach ($results as $result) {
        $byKey[$result->key()] = $result;
    }
    return $byKey;
}

function healthReportUnusableDatabaseSite(string $root): Site
{
    $source = "<?php\ndefine('DB_NAME', 'missing');\ndefine('DB_USER', 'nobody');\n"
        . "define('DB_PASSWORD', 'wrong');\ndefine('DB_HOST', '127.0.0.1:1');\n\$table_prefix = 'wp_';\n";
    return healthReportSite($root, $source);
}

function assertOnlyFileChecks(array $byKey): void
{
    assertTrueValue(isset($byKey['site_files']) || isset($byKey['leftover_files']) || isset($byKey['error_logs']), 'file checks present');
    assertTrueValue(!isset($byKey['database']), 'no database result');
    assertTrueValue(!isset($byKey['config']), 'no config result');
    foreach (array_keys($byKey) as $key) {
        assertTrueValue(strpos($key, 'htaccess_') !== 0, 'no htaccess result: ' . $key);
    }
}

function healthReportJoomlaSite(string $root, ?string $versionFile = null, ?string $versionSource = null): Site
{
    mkdir($root, 0777, true);
    file_put_contents($root . '/index.php', "<?php\n");
    $source = "<?php\nclass JConfig {\n    public \$host = '127.0.0.1:1';\n    public \$user = 'nobody';\n"
        . "    public \$password = 'wrong';\n    public \$db = 'missing';\n    public \$dbprefix = 'jos_';\n"
        . "    public \$dbtype = 'mysqli';\n}\n";
    file_put_contents($root . '/configuration.php', $source);
    if ($versionFile !== null) {
        mkdir(dirname($root . '/' . $versionFile), 0777, true);
        file_put_contents($root . '/' . $versionFile, $versionSource);
    }
    return new Site($root, 'site', null, null, 'joomla', JoomlaConfig::parse($source));
}

return [
    'a throwing check becomes an unknown result and others still run' => function () {
        $root = temporaryTestFolder() . '/site';
        $site = healthReportUnusableDatabaseSite($root);
        $thrower = function (Site $site, Budget $budget, SiteWalk $walk): array {
            throw new RuntimeException('secret internal detail');
        };
        $steady = function (Site $site, Budget $budget, SiteWalk $walk): array {
            return [new CheckResult('steady', 'ok', 1, 'Fine.')];
        };
        $report = new HealthReport(function () { return HEALTH_REPORT_NOW; }, ['thrower' => $thrower, 'steady' => $steady]);
        $results = healthReportByKey($report->run($site, [$site], dirname($root)));
        assertSameValue('unknown', $results['thrower']->status(), 'thrower status');
        assertTrueValue(stripos($results['thrower']->message(), 'secret internal detail') === false, 'no exception text');
        assertSameValue('ok', $results['steady']->status(), 'other check ran');
    },

    'database problem still returns file results' => function () {
        $root = temporaryTestFolder() . '/site';
        $site = healthReportUnusableDatabaseSite($root);
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        $byKey = healthReportByKey($results);
        assertSameValue('unknown', $byKey['database']->status(), 'database status');
        assertContainsText('database', $byKey['database']->message(), 'database message');
        assertTrueValue(isset($byKey['error_logs']), 'file check present');
    },

    'multisite config is accepted' => function () {
        $fixture = userStoreFixture();
        $root = temporaryTestFolder() . '/site';
        $site = healthReportSite($root, healthReportConfigSource($fixture, "define('MULTISITE', true);\n"));
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        $byKey = healthReportByKey($results);
        assertTrueValue(!isset($byKey['database']), 'database was read');
        assertSameValue('unknown', $byKey['user_checks']->status(), 'user checks status');
        assertContainsText('multisite', $byKey['user_checks']->message(), 'user checks message');
    },

    'problems sort first' => function () {
        $root = temporaryTestFolder() . '/site';
        $site = healthReportUnusableDatabaseSite($root);
        $makeCheck = function (string $key, string $status) {
            return function (Site $site, Budget $budget, SiteWalk $walk) use ($key, $status): array {
                return [new CheckResult($key, $status, null, 'Message.')];
            };
        };
        $report = new HealthReport(function () { return HEALTH_REPORT_NOW; }, [
            'a' => $makeCheck('a', 'ok'), 'b' => $makeCheck('b', 'unknown'),
            'c' => $makeCheck('c', 'warning'), 'd' => $makeCheck('d', 'problem'),
        ]);
        $order = ['problem' => 0, 'warning' => 1, 'unknown' => 2, 'ok' => 3];
        $ranks = array_map(function (CheckResult $result) use ($order) {
            return $order[$result->status()];
        }, $report->run($site, [$site], dirname($root)));
        $sorted = $ranks;
        sort($sorted);
        assertSameValue($sorted, $ranks, 'order');
        assertSameValue(0, $ranks[0], 'first is a problem');
        assertSameValue(3, $ranks[count($ranks) - 1], 'last is ok');
    },

    'htaccess findings appear as results' => function () {
        $root = temporaryTestFolder() . '/site';
        $site = healthReportUnusableDatabaseSite($root);
        file_put_contents($root . '/.htaccess', "Options +Indexes\n");
        file_put_contents($root . '/wp-content/uploads/.htaccess', "# empty\n");
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        $problems = array_filter($results, function (CheckResult $result) {
            return $result->status() === 'problem' && stripos($result->message(), 'browse') !== false;
        });
        assertTrueValue(count($problems) >= 1, 'indexes finding');
        $uploads = array_filter($results, function (CheckResult $result) {
            return $result->status() === 'problem' && stripos($result->message(), 'uploads') !== false;
        });
        assertTrueValue(count($uploads) >= 1, 'uploads finding');
    },

    'two sites on one database get the shared database note' => function () {
        $fixture = userStoreFixture();
        $source = healthReportConfigSource($fixture);
        $account = temporaryTestFolder();
        $first = healthReportSite($account . '/first', $source);
        $second = healthReportSite($account . '/second', $source);
        $report = new HealthReport(function () { return HEALTH_REPORT_NOW; });
        $byKey = healthReportByKey($report->run($first, [$first, $second], $account));
        assertContainsText('another site', $byKey['database_size']->message(), 'shared note');
    },

    'account results list leftover installs' => function () {
        $account = temporaryTestFolder();
        mkdir($account . '/known', 0777, true);
        mkdir($account . '/old-copy', 0777, true);
        file_put_contents($account . '/old-copy/wp-load.php', "<?php\n");
        file_put_contents($account . '/old-copy/wp-config.php', "<?php\n");
        $known = healthReportUnusableDatabaseSite($account . '/known');
        $report = new HealthReport(function () { return HEALTH_REPORT_NOW; });
        $byKey = healthReportByKey($report->accountResults($account, [$known], $account . '/tool'));
        assertTrueValue(isset($byKey['leftover_installs']), 'leftover result present');
        assertSameValue('warning', $byKey['leftover_installs']->status());
        assertContainsText('old-copy', json_encode($byKey['leftover_installs']->value()), 'lists the folder');
        assertTrueValue(isset($byKey['unused_databases']), 'unused databases result present');
    },

    'a static site gets only the file checks' => function () {
        $root = temporaryTestFolder() . '/site';
        mkdir($root, 0777, true);
        file_put_contents($root . '/index.html', '<p>Hello</p>');
        file_put_contents($root . '/.htaccess', "Options +Indexes\n");
        $site = new Site($root, 'site', null, null, 'static');
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        assertOnlyFileChecks(healthReportByKey($results));
    },

    'a Joomla site gets only the file checks' => function () {
        $root = temporaryTestFolder() . '/site';
        mkdir($root, 0777, true);
        file_put_contents($root . '/index.php', "<?php\n");
        file_put_contents($root . '/.htaccess', "Options +Indexes\n");
        $source = "<?php\nclass JConfig {\n    public \$host = '127.0.0.1:1';\n    public \$user = 'nobody';\n"
            . "    public \$password = 'wrong';\n    public \$db = 'missing';\n    public \$dbprefix = 'jos_';\n"
            . "    public \$dbtype = 'mysqli';\n}\n";
        file_put_contents($root . '/configuration.php', $source);
        $site = new Site($root, 'site', null, null, 'joomla', JoomlaConfig::parse($source));
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        assertOnlyFileChecks(healthReportByKey($results));
    },

    'a Joomla 2.5.28 site gets a problem finding with the upgrade advice' => function () {
        $root = temporaryTestFolder() . '/site';
        $site = healthReportJoomlaSite($root, 'libraries/cms/version/version.php',
            "<?php\nclass JVersion\n{\n    public \$RELEASE = '2.5';\n    public \$DEV_LEVEL = '28';\n}\n");
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        $byKey = healthReportByKey($results);
        assertTrueValue(isset($byKey['joomla_version']), 'joomla_version result present');
        assertSameValue('problem', $byKey['joomla_version']->status(), 'version status');
        assertSameValue('This site runs Joomla 2.5.28, which no longer receives security fixes. Back up the site, then upgrade to a current Joomla version.', $byKey['joomla_version']->message(), 'version message');
    },

    'Joomla 3.2.0 and 4.4.0 sites get no joomla_version result' => function () {
        $current = healthReportJoomlaSite(temporaryTestFolder() . '/site', 'libraries/cms/version/version.php',
            "<?php\nclass JVersion\n{\n    public \$RELEASE = '3.2';\n    public \$DEV_LEVEL = '0';\n}\n");
        $latest = healthReportJoomlaSite(temporaryTestFolder() . '/site', 'libraries/src/Version.php',
            "<?php\nfinal class Version\n{\n    public const MAJOR_VERSION = 4;\n    public const MINOR_VERSION = 4;\n    public const PATCH_VERSION = 0;\n}\n");
        foreach ([$current, $latest] as $site) {
            $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($site->path()));
            assertTrueValue(!isset(healthReportByKey($results)['joomla_version']), 'no joomla_version result for ' . $site->path());
        }
    },

    'a Joomla site without a version file gets no joomla_version result' => function () {
        $site = healthReportJoomlaSite(temporaryTestFolder() . '/site');
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($site->path()));
        assertTrueValue(!isset(healthReportByKey($results)['joomla_version']), 'no joomla_version result');
    },

    'a static site still reports phpinfo.php' => function () {
        $root = temporaryTestFolder() . '/site';
        mkdir($root, 0777, true);
        file_put_contents($root . '/index.html', '<p>Hello</p>');
        file_put_contents($root . '/phpinfo.php', "<?php phpinfo();\n");
        $site = new Site($root, 'site', null, null, 'static');
        $results = (new HealthReport(function () { return HEALTH_REPORT_NOW; }))->run($site, [$site], dirname($root));
        $byKey = healthReportByKey($results);
        assertSameValue('problem', $byKey['leftover_files']->status(), 'risky file status');
        assertContainsText('phpinfo.php', json_encode($byKey['leftover_files']->value()), 'lists phpinfo.php');
    },

    'account results include public files and skip the tool folder' => function () {
        $account = temporaryTestFolder();
        mkdir($account . '/tool', 0777, true);
        file_put_contents($account . '/dump.sql', "x\n");
        file_put_contents($account . '/tool/own.sql', "x\n");
        $report = new HealthReport(function () { return HEALTH_REPORT_NOW; });
        $byKey = healthReportByKey($report->accountResults($account, [], $account . '/tool'));
        assertTrueValue(isset($byKey['public_files']), 'public files result present');
        $text = json_encode($byKey['public_files']->value());
        assertContainsText('dump.sql', $text, 'account file listed');
        assertTrueValue(strpos($text, 'own.sql') === false, 'tool folder skipped');
    },

    'a failing account check keeps the public files result' => function () {
        $account = temporaryTestFolder();
        file_put_contents($account . '/dump.sql', "x\n");
        $failing = new class ($account . '/site', 'site', null, null) extends Site {
            public function databaseSettings(): ?SiteDatabaseSettings
            {
                throw new RuntimeException('broken');
            }
        };
        $report = new HealthReport(function () { return HEALTH_REPORT_NOW; });
        $byKey = healthReportByKey($report->accountResults($account, [$failing], $account . '/tool'));
        assertTrueValue(isset($byKey['public_files']), 'public files result kept');
        assertTrueValue(isset($byKey['unused_databases']), 'failed check reports unknown');
        assertSameValue('unknown', $byKey['unused_databases']->status());
    },
];
