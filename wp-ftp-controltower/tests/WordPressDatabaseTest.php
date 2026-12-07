<?php

require_once __DIR__ . '/WordPressDatabase.php';

return [
    'fixture creates posts, comments, blogs, site and sitemeta tables' => function () {
        $fixture = userStoreFixture();
        $tables = array_column(
            userStoreRows($fixture, 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()'),
            'name'
        );
        foreach (['posts', 'comments', 'blogs', 'site', 'sitemeta'] as $table) {
            assertTrueValue(in_array($fixture['prefix'] . $table, $tables, true), 'table ' . $fixture['prefix'] . $table . ' exists');
        }
    },

    'fixture can create {prefix}{id}_options' => function () {
        $fixture = userStoreFixture();
        createSubsiteOptionsTable(2);
        $tables = array_column(
            userStoreRows($fixture, 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()'),
            'name'
        );
        assertTrueValue(in_array($fixture['prefix'] . '2_options', $tables, true), 'table ' . $fixture['prefix'] . '2_options exists');
    },

    'fixture can grant a second database' => function () {
        $fixture = userStoreFixture();
        $secondDatabase = grantSecondDatabase();
        $connection = new mysqli('127.0.0.1', $fixture['dbUser'], $fixture['dbPassword'], '', $fixture['port']);
        $databases = array_column($connection->query('SHOW DATABASES')->fetch_all(MYSQLI_ASSOC), 'Database');
        assertTrueValue(in_array($secondDatabase, $databases, true), 'database ' . $secondDatabase . ' is visible to the test user');
    },
];
