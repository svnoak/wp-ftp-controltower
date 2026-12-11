<?php

function joomlaSource(string $properties): string
{
    return "<?php\nclass JConfig {\n" . $properties . "\n}\n";
}

function joomlaProperties(array $overrides = []): string
{
    $values = array_merge([
        'host' => "'localhost'",
        'user' => "'u'",
        'password' => "'p'",
        'db' => "'d'",
        'dbprefix' => "'jos_'",
        'dbtype' => "'mysqli'",
        'session_handler' => "'database'",
    ], $overrides);
    $lines = '';
    foreach ($values as $name => $literal) {
        if ($literal !== null) {
            $lines .= "    public \$$name = $literal;\n";
        }
    }
    return $lines;
}

return [
    'reads single quoted values' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties()));
        assertSameValue('localhost', $config->databaseHost());
        assertSameValue('u', $config->databaseUser());
        assertSameValue('p', $config->databasePassword());
        assertSameValue('d', $config->databaseName());
        assertSameValue('jos_', $config->tablePrefix());
        assertSameValue(null, $config->problem());
    },

    'reads double quoted values' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties([
            'host' => '"h"', 'user' => '"du"', 'password' => '"dp"', 'db' => '"dd"', 'dbprefix' => '"x_"',
        ])));
        assertSameValue('h', $config->databaseHost());
        assertSameValue('du', $config->databaseUser());
        assertSameValue('dp', $config->databasePassword());
        assertSameValue('dd', $config->databaseName());
        assertSameValue('x_', $config->tablePrefix());
    },

    'reads a typed property' => function () {
        $source = joomlaSource(str_replace('public $db = ', 'public string $db = ', joomlaProperties(['db' => "'x'"])));
        assertSameValue('x', JoomlaConfig::parse($source)->databaseName());
    },

    'decodes an escaped quote and backslash in a password' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['password' => "'p\\'a\\\\ss'"])));
        assertSameValue("p'a\\ss", $config->databasePassword());
    },

    'reports a missing database name' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['db' => null])));
        assertTrueValue(is_string($config->problem()));
    },

    'reports a missing table prefix' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['dbprefix' => null])));
        assertContainsText('dbprefix was not found', $config->problem());
    },

    'reports a table prefix with an unsafe character' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['dbprefix' => "'jos-x_'"])));
        assertTrueValue(is_string($config->problem()));
    },

    'accepts mysql database types and rejects pgsql' => function () {
        foreach (['mysqli', 'mysql', 'pdomysql'] as $type) {
            $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['dbtype' => "'$type'"])));
            assertSameValue(null, $config->problem());
        }
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['dbtype' => "'pgsql'"])));
        assertTrueValue(is_string($config->problem()));
    },

    'detects sessions stored in the database' => function () {
        $database = JoomlaConfig::parse(joomlaSource(joomlaProperties(['session_handler' => "'database'"])));
        assertSameValue(true, $database->sessionsInDatabase());
        $none = JoomlaConfig::parse(joomlaSource(joomlaProperties(['session_handler' => "'none'"])));
        assertSameValue(false, $none->sessionsInDatabase());
    },

    'ignores an assignment outside the JConfig class' => function () {
        $source = "<?php\n\$host = 'evil';\n" . joomlaSource(joomlaProperties());
        assertSameValue('localhost', JoomlaConfig::parse($source)->databaseHost());
    },

    'reports a source without the JConfig class' => function () {
        $config = JoomlaConfig::parse("<?php\n\$host = 'localhost';\n");
        assertTrueValue(is_string($config->problem()));
    },

    'returns a host with a port as given' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties(['host' => "'localhost:3307'"])));
        assertSameValue('localhost:3307', $config->databaseHost());
    },

    'parses a Joomla 1.5 var-style configuration' => function () {
        $source = "<?php\nclass JConfig {\n"
            . "\tvar \$offline = '0';\n"
            . "\tvar \$dbtype = 'mysql';\n"
            . "\tvar \$host = 'localhost';\n"
            . "\tvar \$user = 'u';\n"
            . "\tvar \$password = 'p\\'w';\n"
            . "\tvar \$db = 'd';\n"
            . "\tvar \$dbprefix = 'jos_';\n"
            . "\tvar \$session_handler = 'database';\n"
            . "}\n?>";
        $config = JoomlaConfig::parse($source);
        assertSameValue('localhost', $config->databaseHost());
        assertSameValue('u', $config->databaseUser());
        assertSameValue("p'w", $config->databasePassword());
        assertSameValue('d', $config->databaseName());
        assertSameValue('jos_', $config->tablePrefix());
        assertSameValue(null, $config->problem());
    },

    'uses the utf8mb4 charset' => function () {
        $config = JoomlaConfig::parse(joomlaSource(joomlaProperties()));
        assertSameValue('utf8mb4', $config->databaseCharset());
    },
];
