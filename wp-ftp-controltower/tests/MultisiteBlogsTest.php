<?php

require_once __DIR__ . '/WordPressDatabase.php';

function multisiteConfigSource(array $fixture, string $extra = ''): string
{
    return "<?php\n"
        . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
        . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
        . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\n"
        . "define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n"
        . "\$table_prefix = '" . $fixture['prefix'] . "';\n"
        . "define('MULTISITE', true);\n"
        . $extra;
}

function multisiteInsertBlog(array $fixture, string $domain, string $path, int $deleted = 0, string $archived = '0', int $spam = 0): int
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $fixture['prefix'] . 'blogs` (site_id, domain, path, deleted, archived, spam) VALUES (1, ?, ?, ?, ?, ?)');
    $statement->bind_param('ssisi', $domain, $path, $deleted, $archived, $spam);
    $statement->execute();
    return (int) $fixture['db']->insert_id;
}

function multisiteInsertSiteUrl(array $fixture, string $optionsTable, string $url): void
{
    $statement = $fixture['db']->prepare('INSERT INTO `' . $optionsTable . '` (option_name, option_value) VALUES (\'siteurl\', ?)');
    $statement->bind_param('s', $url);
    $statement->execute();
}

return [
    'lists non-deleted blogs' => function () {
        $fixture = userStoreFixture();
        $config = WpConfig::parse(multisiteConfigSource($fixture));
        multisiteInsertBlog($fixture, 'example.com', '/');
        $archivedId = multisiteInsertBlog($fixture, 'example.com', '/archived/', 0, '1');
        $spamId = multisiteInsertBlog($fixture, 'example.com', '/spam/', 0, '0', 1);
        multisiteInsertBlog($fixture, 'example.com', '/gone/', 1);
        $blogs = MultisiteBlogs::list($config)['blogs'];
        assertSameValue([1, $archivedId, $spamId], array_column($blogs, 'blogId'));
        assertSameValue('example.com', $blogs[0]['domain']);
        assertSameValue('/archived/', $blogs[1]['path']);
        assertSameValue(false, $blogs[0]['archived']);
        assertSameValue(true, $blogs[1]['archived']);
        assertSameValue(true, $blogs[2]['spam']);
    },

    'blog URL from its options table' => function () {
        $fixture = userStoreFixture();
        $config = WpConfig::parse(multisiteConfigSource($fixture));
        $mainId = multisiteInsertBlog($fixture, 'example.com', '/');
        $subId = multisiteInsertBlog($fixture, 'example.com', '/shop/');
        createSubsiteOptionsTable($subId);
        multisiteInsertSiteUrl($fixture, $fixture['prefix'] . 'options', 'https://example.com');
        multisiteInsertSiteUrl($fixture, $fixture['prefix'] . $subId . '_options', 'https://example.com/shop');
        $blogs = MultisiteBlogs::list($config)['blogs'];
        assertSameValue($mainId, $blogs[0]['blogId']);
        assertSameValue('https://example.com', $blogs[0]['url']);
        assertSameValue('https://example.com/shop', $blogs[1]['url']);
    },

    'a config with another problem is still rejected' => function () {
        $source = "<?php\ndefine('DB_NAME', 'wordpress');\ndefine('MULTISITE', true);\n";
        $config = WpConfig::parse($source);
        assertSameValue(false, $config->allowsHealth());
    },

    'a multisite config with no other problem is accepted' => function () {
        $fixture = userStoreFixture();
        $config = WpConfig::parse(multisiteConfigSource($fixture));
        assertContainsText('multisite is not supported', $config->problem());
        assertSameValue(true, $config->allowsHealth());
    },

    'the list is cut at the limit and says so' => function () {
        $fixture = userStoreFixture();
        $config = WpConfig::parse(multisiteConfigSource($fixture));
        $fixture['db']->query('INSERT INTO `' . $fixture['prefix'] . "blogs` (site_id, domain, path) SELECT 1, 'example.com', CONCAT('/b', seq, '/') FROM seq_1_to_" . (MultisiteBlogs::LIMIT + 1));
        $result = MultisiteBlogs::list($config);
        assertSameValue(MultisiteBlogs::LIMIT, count($result['blogs']), 'listed');
        assertSameValue(true, $result['cut'], 'cut');
    },
];
