<?php

require_once __DIR__ . '/WordPressDatabase.php';

const SETTINGS_CHECK_NOW = 1800000000;

function settingsCheckSetOption(array $fixture, string $name, string $value): void
{
    $statement = $fixture['db']->prepare('REPLACE INTO `' . $fixture['prefix'] . 'options` (option_name, option_value) VALUES (?, ?)');
    $statement->bind_param('ss', $name, $value);
    $statement->execute();
}

function settingsCheckRegister(array $fixture, int $userId, int $timestamp): void
{
    $registered = gmdate('Y-m-d H:i:s', $timestamp);
    $fixture['db']->query('UPDATE `' . $fixture['users'] . "` SET user_registered = '" . $registered . "' WHERE ID = " . $userId);
}

function settingsCheckRun(array $fixture): array
{
    $results = [];
    $check = new SettingsCheck();
    foreach ($check->run(UserStore::connect($fixture['config']), SiteDatabase::connect($fixture['config']), SETTINGS_CHECK_NOW) as $result) {
        $results[$result->key()] = $result;
    }
    return $results;
}

return [
    'user named admin flagged' => function () {
        $fixture = userStoreFixture();
        userStoreInsertUser($fixture, 'admin', 'admin@example.com', 'administrator');
        $results = settingsCheckRun($fixture);
        assertSameValue('warning', $results['admin_username']->status());
    },

    'administrator count' => function () {
        $fixture = userStoreFixture();
        foreach (['a', 'b', 'c', 'd'] as $login) {
            userStoreInsertUser($fixture, $login, $login . '@example.com', 'administrator');
        }
        userStoreInsertUser($fixture, 'writer', 'writer@example.com', 'editor');
        $results = settingsCheckRun($fixture);
        assertSameValue(4, $results['administrator_count']->value());
        assertSameValue('warning', $results['administrator_count']->status());
    },

    'administrator registered in 30 days flagged' => function () {
        $fixture = userStoreFixture();
        $recent = userStoreInsertUser($fixture, 'recent', 'recent@example.com', 'administrator');
        $old = userStoreInsertUser($fixture, 'veteran', 'veteran@example.com', 'administrator');
        settingsCheckRegister($fixture, $recent, SETTINGS_CHECK_NOW - 5 * 86400);
        settingsCheckRegister($fixture, $old, SETTINGS_CHECK_NOW - 90 * 86400);
        $results = settingsCheckRun($fixture);
        assertSameValue('warning', $results['new_administrators']->status());
        assertContainsText('recent', $results['new_administrators']->message());
        assertTrueValue(stripos($results['new_administrators']->message(), 'veteran') === false, 'old administrator is not listed');
    },

    'custom user table honoured' => function () {
        $fixture = userStoreFixture(['prefix' => 'x_', 'usersTable' => 'shared_users', 'metaTable' => 'shared_meta']);
        userStoreInsertUser($fixture, 'admin', 'admin@example.com', 'administrator');
        $results = settingsCheckRun($fixture);
        assertSameValue('warning', $results['admin_username']->status());
        assertSameValue(1, $results['administrator_count']->value());
    },

    'blog_public 0 flagged' => function () {
        $fixture = userStoreFixture();
        settingsCheckSetOption($fixture, 'blog_public', '0');
        $results = settingsCheckRun($fixture);
        assertSameValue('problem', $results['search_engines']->status());
    },

    'open registration with administrator default role flagged' => function () {
        $fixture = userStoreFixture();
        settingsCheckSetOption($fixture, 'users_can_register', '1');
        settingsCheckSetOption($fixture, 'default_role', 'administrator');
        assertSameValue('problem', settingsCheckRun($fixture)['open_registration']->status());
        settingsCheckSetOption($fixture, 'default_role', 'subscriber');
        assertSameValue('warning', settingsCheckRun($fixture)['open_registration']->status());
    },

    'overdue cron events counted' => function () {
        $fixture = userStoreFixture();
        $cron = [
            SETTINGS_CHECK_NOW - 7200 => ['old_hook' => [md5('a') => ['schedule' => false, 'args' => []]]],
            SETTINGS_CHECK_NOW - 10800 => ['oldest_hook' => [md5('b') => ['schedule' => 'hourly', 'args' => [], 'interval' => 3600]]],
            SETTINGS_CHECK_NOW - 600 => ['recent_hook' => [md5('c') => ['schedule' => false, 'args' => []]]],
            SETTINGS_CHECK_NOW + 600 => ['future_hook' => [md5('d') => ['schedule' => false, 'args' => []]]],
            'version' => 2,
        ];
        settingsCheckSetOption($fixture, 'cron', serialize($cron));
        $result = settingsCheckRun($fixture)['overdue_cron'];
        assertSameValue('warning', $result->status());
        assertSameValue(['count' => 2, 'oldestHook' => 'oldest_hook'], $result->value());
    },

    'admin email shown' => function () {
        $fixture = userStoreFixture();
        settingsCheckSetOption($fixture, 'admin_email', 'owner@example.com');
        $result = settingsCheckRun($fixture)['admin_email'];
        assertSameValue('ok', $result->status());
        assertSameValue('owner@example.com', $result->value());
    },
];
