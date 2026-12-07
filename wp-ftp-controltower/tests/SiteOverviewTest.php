<?php

require_once __DIR__ . '/WordPressDatabase.php';
require_once __DIR__ . '/TemporaryFolder.php';

function siteOverviewConfig(array $fixture, string $extra = ''): WpConfig
{
    return WpConfig::parse("<?php\n"
        . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
        . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
        . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\n"
        . "define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n"
        . "\$table_prefix = '" . $fixture['prefix'] . "';\n"
        . $extra);
}

function siteOverviewInsertOption(array $fixture, string $name, string $value): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'options` (option_name, option_value) VALUES (?, ?)');
    $statement->bind_param('ss', $name, $value);
    $statement->execute();
}

function siteOverviewRoot(?string $versionSource): string
{
    $root = temporaryTestFolder();
    if ($versionSource !== null) {
        mkdir($root . '/wp-includes');
        file_put_contents($root . '/wp-includes/version.php', $versionSource);
    }
    return $root;
}

function siteOverviewRun(string $root, WpConfig $config): array
{
    $results = [];
    foreach ((new SiteOverview($root, $config, SiteDatabase::connect($config)))->run() as $result) {
        $results[$result->key()] = $result;
    }
    return $results;
}

return [
    'url from siteurl and home' => function () {
        $fixture = userStoreFixture();
        siteOverviewInsertOption($fixture, 'home', 'https://example.com');
        siteOverviewInsertOption($fixture, 'siteurl', 'https://example.com/wp');
        $result = siteOverviewRun(siteOverviewRoot(null), siteOverviewConfig($fixture))['site_url'];
        assertSameValue('ok', $result->status());
        assertSameValue('https://example.com', $result->value()['home']);
        assertSameValue('https://example.com/wp', $result->value()['siteurl']);
    },

    'WP_HOME overrides the option' => function () {
        $fixture = userStoreFixture();
        siteOverviewInsertOption($fixture, 'home', 'https://old.example.com');
        siteOverviewInsertOption($fixture, 'siteurl', 'https://old.example.com');
        $config = siteOverviewConfig($fixture, "define('WP_HOME', 'https://new.example.com');\n");
        $result = siteOverviewRun(siteOverviewRoot(null), $config)['site_url'];
        assertSameValue('https://new.example.com', $result->value()['home']);
        assertSameValue('https://old.example.com', $result->value()['siteurl']);
        assertContainsText('wp-config', $result->message());
    },

    'version from version.php' => function () {
        $fixture = userStoreFixture();
        $root = siteOverviewRoot("<?php\n\$wp_version = '6.5.2';\n");
        $result = siteOverviewRun($root, siteOverviewConfig($fixture))['wordpress_version'];
        assertSameValue('ok', $result->status());
        assertSameValue('6.5.2', $result->value());
    },

    'unreadable version.php gives unknown' => function () {
        $fixture = userStoreFixture();
        $missing = siteOverviewRun(siteOverviewRoot(null), siteOverviewConfig($fixture))['wordpress_version'];
        assertSameValue('unknown', $missing->status());
        $empty = siteOverviewRun(siteOverviewRoot("<?php\n"), siteOverviewConfig($fixture))['wordpress_version'];
        assertSameValue('unknown', $empty->status());
    },

    'multisite lists subsites' => function () {
        $fixture = userStoreFixture();
        $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'blogs` (site_id, domain, path, deleted, archived, spam) VALUES (1, ?, ?, 0, \'0\', 0)');
        foreach ([['example.com', '/'], ['example.com', '/shop/']] as [$domain, $path]) {
            $statement->bind_param('ss', $domain, $path);
            $statement->execute();
        }
        siteOverviewInsertOption($fixture, 'home', 'https://example.com');
        siteOverviewInsertOption($fixture, 'siteurl', 'https://example.com');
        $config = siteOverviewConfig($fixture, "define('MULTISITE', true);\n");
        $result = siteOverviewRun(siteOverviewRoot(null), $config)['site_url'];
        assertContainsText('/shop/', json_encode($result->value(), JSON_UNESCAPED_SLASHES));
    },

    'a cut subsite list is reported in the message' => function () {
        $fixture = userStoreFixture();
        $fixture['db']->query('INSERT INTO `' . $fixture['prefix'] . "blogs` (site_id, domain, path) SELECT 1, 'example.com', CONCAT('/b', seq, '/') FROM seq_1_to_" . (MultisiteBlogs::LIMIT + 1));
        $config = siteOverviewConfig($fixture, "define('MULTISITE', true);\n");
        $result = siteOverviewRun(siteOverviewRoot(null), $config)['site_url'];
        assertContainsText((string) MultisiteBlogs::LIMIT, $result->message());
        assertSameValue(MultisiteBlogs::LIMIT, count($result->value()['subsites']));
    },
];
