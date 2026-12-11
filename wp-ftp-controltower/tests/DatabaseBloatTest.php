<?php

require_once __DIR__ . '/WordPressDatabase.php';

function databaseBloatSite(array $fixture, string $name = 'site'): Site
{
    return new Site('/home/' . $name, $name, $fixture['config'], null);
}

function databaseBloatResults(array $fixture, array $otherSites = []): array
{
    $site = databaseBloatSite($fixture);
    $results = [];
    foreach ((new DatabaseBloat())->run($site, array_merge([$site], $otherSites)) as $result) {
        $results[$result->key()] = $result;
    }
    return $results;
}

function databaseBloatInsertRows(array $fixture, string $table, string $columns, string $values, int $count): void
{
    $fixture['db']->query('INSERT INTO `' . $fixture['prefix'] . $table . '` (' . $columns . ') SELECT ' . $values . ' FROM seq_1_to_' . $count);
}

return [
    'autoload size' => function () {
        $fixture = userStoreFixture();
        $before = databaseBloatResults($fixture)['autoload_size'];
        assertSameValue('ok', $before->status());
        $statement = $fixture['db']->prepare('INSERT INTO `wp_options` (option_name, option_value, autoload) VALUES (?, ?, ?)');
        $name = 'big_option';
        $value = str_repeat('x', DatabaseBloat::AUTOLOAD_BYTES_LIMIT + 1);
        $autoload = 'on';
        $statement->bind_param('sss', $name, $value, $autoload);
        $statement->execute();
        $after = databaseBloatResults($fixture)['autoload_size'];
        assertSameValue('warning', $after->status());
        assertTrueValue($after->value() > DatabaseBloat::AUTOLOAD_BYTES_LIMIT);
    },

    'expired transients' => function () {
        $fixture = userStoreFixture();
        assertSameValue('ok', databaseBloatResults($fixture)['expired_transients']->status());
        databaseBloatInsertRows($fixture, 'options', 'option_name, option_value', "CONCAT('_transient_timeout_', seq), '1'", DatabaseBloat::EXPIRED_TRANSIENTS_LIMIT + 1);
        $result = databaseBloatResults($fixture)['expired_transients'];
        assertSameValue('warning', $result->status());
        assertSameValue(DatabaseBloat::EXPIRED_TRANSIENTS_LIMIT + 1, $result->value());
    },

    'revisions' => function () {
        $fixture = userStoreFixture();
        assertSameValue('ok', databaseBloatResults($fixture)['revisions']->status());
        databaseBloatInsertRows($fixture, 'posts', 'post_type', "'revision'", DatabaseBloat::REVISIONS_LIMIT + 1);
        $result = databaseBloatResults($fixture)['revisions'];
        assertSameValue('warning', $result->status());
        assertSameValue(DatabaseBloat::REVISIONS_LIMIT + 1, $result->value());
    },

    'spam comments' => function () {
        $fixture = userStoreFixture();
        assertSameValue('ok', databaseBloatResults($fixture)['spam_comments']->status());
        databaseBloatInsertRows($fixture, 'comments', 'comment_approved', "'spam'", DatabaseBloat::SPAM_COMMENTS_LIMIT + 1);
        $result = databaseBloatResults($fixture)['spam_comments'];
        assertSameValue('warning', $result->status());
        assertSameValue(DatabaseBloat::SPAM_COMMENTS_LIMIT + 1, $result->value());
    },

    'own database size' => function () {
        $fixture = userStoreFixture();
        $expected = 0;
        foreach (userStoreRows($fixture, "SHOW TABLE STATUS LIKE 'wp\\_%'") as $row) {
            $expected += (int) $row['Data_length'] + (int) $row['Index_length'];
        }
        $result = databaseBloatResults($fixture)['database_size'];
        assertSameValue('ok', $result->status());
        assertSameValue($expected, $result->value());
    },

    'one visible schema gives cannot determine' => function () {
        $fixture = userStoreFixture();
        $result = (new DatabaseBloat())->unusedDatabases([databaseBloatSite($fixture)]);
        assertSameValue('unknown', $result->status());
        assertContainsText('only one database', $result->message());
    },

    'unused database listed with a second granted database' => function () {
        $fixture = userStoreFixture();
        $second = grantSecondDatabase();
        $fixture['db']->query('CREATE TABLE `' . $second . '`.`wp_options` (option_id int)');
        $result = (new DatabaseBloat())->unusedDatabases([databaseBloatSite($fixture)]);
        assertSameValue('warning', $result->status());
        assertSameValue([$second], $result->value());
    },

    'a Joomla site\'s database is not unused' => function () {
        $fixture = userStoreFixture();
        $second = grantSecondDatabase();
        $fixture['db']->query('CREATE TABLE `' . $second . '`.`wp_options` (option_id int)');
        $source = "<?php\nclass JConfig {\n"
            . "    public \$host = '127.0.0.1:" . $fixture['port'] . "';\n"
            . "    public \$user = '" . $fixture['dbUser'] . "';\n"
            . "    public \$password = '" . $fixture['dbPassword'] . "';\n"
            . "    public \$db = '" . $fixture['dbName'] . "';\n"
            . "    public \$dbprefix = 'jos_';\n"
            . "    public \$dbtype = 'mysqli';\n}\n";
        $joomlaSite = new Site('/home/joomla', 'joomla', null, null, 'joomla', JoomlaConfig::parse($source));
        $result = (new DatabaseBloat())->unusedDatabases([$joomlaSite]);
        assertSameValue('warning', $result->status());
        assertSameValue([$second], $result->value());
    },

    'two sites on one database get the note' => function () {
        $fixture = userStoreFixture();
        $other = databaseBloatSite($fixture, 'other');
        $note = databaseBloatResults($fixture, [$other])['database_size']->message();
        assertContainsText('another site', $note);
        assertTrueValue(stripos(databaseBloatResults($fixture)['database_size']->message(), 'another site') === false);
    },

    'autoload size counts auto and auto-on values' => function () {
        $fixture = userStoreFixture();
        $statement = $fixture['db']->prepare('INSERT INTO `wp_options` (option_name, option_value, autoload) VALUES (?, ?, ?)');
        $name = 'big_option';
        $value = str_repeat('x', DatabaseBloat::AUTOLOAD_BYTES_LIMIT + 1);
        $autoload = 'auto';
        $statement->bind_param('sss', $name, $value, $autoload);
        $statement->execute();
        assertSameValue('warning', databaseBloatResults($fixture)['autoload_size']->status());
    },

    'a multisite site gets database results' => function () {
        $fixture = userStoreFixture();
        $config = WpConfig::parse("<?php\n"
            . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
            . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
            . "define('DB_PASSWORD', '" . $fixture['dbPassword'] . "');\n"
            . "define('DB_HOST', '127.0.0.1:" . $fixture['port'] . "');\n"
            . "\$table_prefix = '" . $fixture['prefix'] . "';\n"
            . "define('MULTISITE', true);\n");
        $site = new Site('/home/site', 'site', $config, null);
        $results = (new DatabaseBloat())->run($site, [$site]);
        assertSameValue('ok', $results[0]->status());
    },

    'the same site listed twice gets no shared database note' => function () {
        $fixture = userStoreFixture();
        $message = databaseBloatResults($fixture, [databaseBloatSite($fixture)])['database_size']->message();
        assertTrueValue(stripos($message, 'another site') === false);
    },
];
