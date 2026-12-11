<?php

require_once __DIR__ . '/JoomlaDatabase.php';

return [
    'old Joomla fixtures use MyISAM tables and no user keys table' => function () {
        $expectedTables = [
            '25' => ['jx_session' => 'MyISAM', 'jx_user_usergroup_map' => 'MyISAM', 'jx_usergroups' => 'MyISAM', 'jx_users' => 'MyISAM'],
            '15' => ['jx_core_acl_aro' => 'MyISAM', 'jx_core_acl_aro_groups' => 'MyISAM', 'jx_core_acl_groups_aro_map' => 'MyISAM', 'jx_session' => 'MyISAM', 'jx_users' => 'MyISAM'],
        ];
        foreach ($expectedTables as $variant => $expected) {
            $fixture = joomlaFixture($variant);
            $rows = $fixture['db']->query('SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE()')->fetch_all(MYSQLI_ASSOC);
            $actual = array_column($rows, 'engine', 'table_name');
            ksort($actual);
            ksort($expected);
            assertSameValue($expected, $actual, "tables of Joomla $variant");
        }
    },
];
