<?php

require_once __DIR__ . '/TemporaryFolder.php';

const SITE_TABLE_NOW = 1700000000;
const SITE_TABLE_DAY = 86400;

function siteTableSite(string $name, ?string $problem = null, bool $multisite = false): Site
{
    $source = "<?php\ndefine('DB_NAME','d');define('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','localhost');\n"
        . ($multisite ? "define('MULTISITE', true);\n" : '');
    return new Site('/sites/' . $name, $name, $problem === null ? WpConfig::parse($source) : null, $problem);
}

function siteTableResults(array $statuses = [], string $version = '6.5', string $url = 'https://example.com'): array
{
    $results = [
        new CheckResult('wordpress_version', 'ok', $version, 'Version ' . $version . '.'),
        new CheckResult('site_url', 'ok', ['home' => $url], 'Address.'),
    ];
    foreach ($statuses as $index => $status) {
        $results[] = new CheckResult('check_' . $index, $status, null, 'Message.');
    }
    return $results;
}

function siteTableSave(ResultStore $store, string $name, array $statuses, ?int $checkedAt = null, ?int $users = 3, ?string $problem = null, string $url = 'https://example.com'): void
{
    $store->saveSite($name, $checkedAt ?? SITE_TABLE_NOW, $users, $problem, [], siteTableResults($statuses, '6.5', $url));
}

function siteTableRows(array $sites, ResultStore $store, string $search = '', string $filter = 'all'): array
{
    return SiteTable::rows($sites, $store, SITE_TABLE_NOW, $search, $filter);
}

function siteTableRowsWithRisks(array $sites, ResultStore $store, AcceptedRisks $risks, string $filter = 'all'): array
{
    return SiteTable::rows($sites, $store, SITE_TABLE_NOW, '', $filter, $risks);
}

function siteTableNames(array $rows): array
{
    return array_map(function ($row) {
        return $row['name'];
    }, $rows);
}

return [
    'sorts needs attention first' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'fine', ['ok']);
        siteTableSave($store, 'warned', ['warning']);
        siteTableSave($store, 'broken', ['problem']);
        siteTableSave($store, 'unsure', ['unknown']);
        siteTableSave($store, 'locked', [], null, null, 'Cannot read the database.');
        $sites = [
            siteTableSite('fine'), siteTableSite('warned'), siteTableSite('broken'),
            siteTableSite('unsure'), siteTableSite('locked'), siteTableSite('new'),
            siteTableSite('alpha-new'),
        ];

        $rows = siteTableRows($sites, $store);

        assertSameValue(['broken', 'locked', 'warned', 'alpha-new', 'new', 'fine', 'unsure'], siteTableNames($rows));
        assertSameValue('unreadable', $rows[1]['status']);
        assertSameValue('problem', $rows[0]['status']);
        assertSameValue('unchecked', $rows[4]['status']);
        assertSameValue('ok', $rows[6]['status']);
    },

    'record older than 7 days is out of date' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'old', ['ok'], SITE_TABLE_NOW - 8 * SITE_TABLE_DAY);
        siteTableSave($store, 'recent', ['ok'], SITE_TABLE_NOW - 6 * SITE_TABLE_DAY);

        $rows = siteTableRows([siteTableSite('old'), siteTableSite('recent')], $store);
        $byName = array_column($rows, null, 'name');

        assertSameValue(true, $byName['old']['out_of_date']);
        assertSameValue(false, $byName['recent']['out_of_date']);
        assertSameValue(SITE_TABLE_NOW - 8 * SITE_TABLE_DAY, $byName['old']['checked_at']);
    },

    'filter attention includes unreadable, problem and warning' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'fine', ['ok']);
        siteTableSave($store, 'warned', ['warning']);
        siteTableSave($store, 'broken', ['problem']);
        siteTableSave($store, 'unsure', ['unknown']);
        siteTableSave($store, 'locked', [], null, null, 'Cannot read the database.');
        $sites = [
            siteTableSite('fine'), siteTableSite('warned'), siteTableSite('broken'),
            siteTableSite('unsure'), siteTableSite('locked'), siteTableSite('new'),
        ];

        $rows = siteTableRows($sites, $store, '', 'attention');

        assertSameValue(['broken', 'locked', 'warned'], siteTableNames($rows));
    },

    'filter unchecked' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'fine', ['ok']);

        $rows = siteTableRows([siteTableSite('fine'), siteTableSite('new')], $store, '', 'unchecked');

        assertSameValue(['new'], siteTableNames($rows));
    },

    'search matches name and url case-insensitively' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'Shop', ['ok'], null, 3, null, 'https://one.example.com');
        siteTableSave($store, 'blog', ['ok'], null, 3, null, 'https://Two.Example.com');

        $sites = [siteTableSite('Shop'), siteTableSite('blog')];

        assertSameValue(['Shop'], siteTableNames(siteTableRows($sites, $store, 'shop')));
        assertSameValue(['blog'], siteTableNames(siteTableRows($sites, $store, 'TWO.example')));
    },

    'unreadable row shows the saved reason' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'locked', [], null, null, 'Cannot read the database.');

        $row = siteTableRows([siteTableSite('locked')], $store)[0];

        assertSameValue('unreadable', $row['status']);
        assertSameValue('Cannot read the database.', $row['reason']);
    },

    'never checked site with a live problem shows the live reason' => function () {
        $store = new ResultStore(temporaryTestFolder());

        $row = siteTableRows([siteTableSite('broken', 'The settings file was not found.')], $store)[0];

        assertSameValue('unreadable', $row['status']);
        assertSameValue('The settings file was not found.', $row['reason']);
        assertSameValue(null, $row['checked_at']);
    },

    'multisite users is null' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'network', ['ok'], null, null);
        siteTableSave($store, 'single', ['ok'], null, 12);

        $rows = siteTableRows([siteTableSite('network', null, true), siteTableSite('single')], $store);
        $byName = array_column($rows, null, 'name');

        assertSameValue(null, $byName['network']['users']);
        assertSameValue(12, $byName['single']['users']);
    },

    'findings count is problems plus warnings' => function () {
        $store = new ResultStore(temporaryTestFolder());
        siteTableSave($store, 'busy', ['problem', 'problem', 'warning', 'ok', 'unknown']);

        $row = siteTableRows([siteTableSite('busy')], $store)[0];

        assertSameValue(3, $row['findings']);
        assertSameValue('problem', $row['status']);
        assertSameValue('6.5', $row['version']);
        assertSameValue('https://example.com', $row['url']);
    },

    'orphan record is ignored' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        siteTableSave($store, 'example.com', ['problem']);
        $file = function (string $name) use ($folder) {
            return $folder . '/results/' . hash('sha256', $name) . '.php';
        };
        copy($file('example.com'), $file('other.com'));

        $row = siteTableRows([siteTableSite('other.com')], $store)[0];

        assertSameValue('unchecked', $row['status']);
        assertSameValue(null, $row['checked_at']);
    },

    'an accepted finding lowers the status and the findings count' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        siteTableSave($store, 'warned', ['warning']);
        $risks = new AcceptedRisks($folder);
        $risks->accept('check_0', 'site', 'warned', 'Known.', 'Alice', SITE_TABLE_NOW);

        $row = siteTableRowsWithRisks([siteTableSite('warned')], $store, $risks)[0];

        assertSameValue('ok', $row['status']);
        assertSameValue(0, $row['findings']);
    },

    'an all sites acceptance applies to every row' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        siteTableSave($store, 'one', ['warning']);
        siteTableSave($store, 'two', ['warning']);
        $risks = new AcceptedRisks($folder);
        $risks->accept('check_0', 'all', '', 'Known.', 'Alice', SITE_TABLE_NOW);

        $rows = siteTableRowsWithRisks([siteTableSite('one'), siteTableSite('two')], $store, $risks);

        assertSameValue(['ok', 'ok'], array_column($rows, 'status'));
        assertSameValue([0, 0], array_column($rows, 'findings'));
    },

    'the needs attention filter leaves out a site whose findings are all accepted' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        siteTableSave($store, 'accepted', ['warning']);
        siteTableSave($store, 'open', ['warning']);
        $risks = new AcceptedRisks($folder);
        $risks->accept('check_0', 'site', 'accepted', 'Known.', 'Alice', SITE_TABLE_NOW);

        $rows = siteTableRowsWithRisks([siteTableSite('accepted'), siteTableSite('open')], $store, $risks, 'attention');

        assertSameValue(['open'], siteTableNames($rows));
    },

    'an accepted public file does not change a site summary' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        siteTableSave($store, 'warned', ['warning']);
        $risks = new AcceptedRisks($folder);
        $before = siteTableRowsWithRisks([siteTableSite('warned')], $store, $risks)[0];
        $risks->accept('public_file:/backup.sql|2048|1700000000', 'all', '', 'Known.', 'Alice', SITE_TABLE_NOW);

        $after = siteTableRowsWithRisks([siteTableSite('warned')], $store, $risks)[0];

        assertSameValue([$before['status'], $before['findings']], [$after['status'], $after['findings']]);
    },
];
