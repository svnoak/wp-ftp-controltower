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
        $byKey = healthReportByKey($report->accountResults($account, [$known]));
        assertTrueValue(isset($byKey['leftover_installs']), 'leftover result present');
        assertSameValue('warning', $byKey['leftover_installs']->status());
        assertContainsText('old-copy', json_encode($byKey['leftover_installs']->value()), 'lists the folder');
        assertTrueValue(isset($byKey['unused_databases']), 'unused databases result present');
    },
];
