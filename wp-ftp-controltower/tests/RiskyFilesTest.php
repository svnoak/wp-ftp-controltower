<?php

require_once __DIR__ . '/TemporaryFolder.php';

function riskyFilesWrite(string $path, ?int $modifiedAt = null): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, "x\n");
    if ($modifiedAt !== null) {
        touch($path, $modifiedAt);
    }
}

function riskyFilesResults(string $root, ?Budget $budget = null, int $now = 2000000000): array
{
    $walk = new SiteWalk($root, $budget ?? new Budget());
    $risky = new RiskyFiles($walk, $root, function () use ($now) {
        return $now;
    });
    $walk->run();
    $byKey = [];
    foreach ($risky->results() as $result) {
        $byKey[$result->key()] = $result;
    }
    return $byKey;
}

return [
    'config backup, .sql, .zip, phpinfo.php, adminer.php and .git found' => function () {
        $root = temporaryTestFolder() . '/site';
        $leftovers = [
            'wp-config.php.bak',
            'wp-config.php.old',
            'wp-config.php~',
            'wp-config.php.save',
            'wp-config.txt',
            'dump.sql',
            'dump.sql.gz',
            'site.zip',
            'site.tar.gz',
            'phpinfo.php',
            'adminer.php',
            '.git/config',
        ];
        foreach ($leftovers as $path) {
            riskyFilesWrite($root . '/' . $path);
        }
        riskyFilesWrite($root . '/index.php');
        $results = riskyFilesResults($root);
        $found = $results['leftover_files'];
        assertSameValue('problem', $found->status(), 'status');
        $listed = $found->value();
        sort($listed);
        sort($leftovers);
        assertSameValue($leftovers, $listed, 'listed paths');
    },

    'php file in uploads flagged' => function () {
        $root = temporaryTestFolder() . '/site';
        riskyFilesWrite($root . '/wp-content/uploads/2024/shell.php');
        riskyFilesWrite($root . '/wp-content/uploads/2024/photo.jpg');
        $results = riskyFilesResults($root);
        assertSameValue('problem', $results['uploads_php']->status(), 'status');
        assertSameValue('ok', $results['leftover_files']->status(), 'leftover status');
    },

    'file in wp-admin changed in 14 days flagged' => function () {
        $root = temporaryTestFolder() . '/site';
        $now = 2000000000;
        riskyFilesWrite($root . '/wp-admin/index.php', $now - 3 * 86400);
        $results = riskyFilesResults($root, null, $now);
        assertSameValue('warning', $results['core_changed']->status(), 'status');
    },

    'old core file is ok' => function () {
        $root = temporaryTestFolder() . '/site';
        $now = 2000000000;
        riskyFilesWrite($root . '/wp-includes/load.php', $now - 60 * 86400);
        $results = riskyFilesResults($root, null, $now);
        assertSameValue('ok', $results['core_changed']->status(), 'core status');
        assertSameValue('ok', $results['leftover_files']->status(), 'leftover status');
        assertSameValue('ok', $results['uploads_php']->status(), 'uploads status');
    },

    'partial when the budget is spent' => function () {
        $root = temporaryTestFolder() . '/site';
        foreach (['a', 'b', 'c', 'd'] as $name) {
            riskyFilesWrite($root . '/' . $name . '.php');
        }
        $budget = new Budget(10, 2, function () {
            return 100;
        });
        $results = riskyFilesResults($root, $budget);
        foreach (['leftover_files', 'uploads_php', 'core_changed'] as $key) {
            assertSameValue(true, $results[$key]->isPartial(), $key . ' partial');
        }
    },

    'archives are flagged only in the site root and directly in wp-content' => function () {
        $root = temporaryTestFolder() . '/site';
        foreach (['dump.sql', 'wp-content/site.zip', 'wp-content/plugins/x/wp-config.php.bak'] as $path) {
            riskyFilesWrite($root . '/' . $path);
        }
        foreach (['wp-content/plugins/x/lib.zip', 'wp-content/themes/y/data.sql', 'wp-content/plugins/x/lib.tar.gz', 'wp-content/uploads/a.sql.gz'] as $path) {
            riskyFilesWrite($root . '/' . $path);
        }
        $listed = riskyFilesResults($root)['leftover_files']->value();
        sort($listed);
        assertSameValue(['dump.sql', 'wp-content/plugins/x/wp-config.php.bak', 'wp-content/site.zip'], $listed);
    },
];
