<?php

require_once __DIR__ . '/TemporaryFolder.php';

function siteLogsWrite(string $path, string $content, ?int $modified = null): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
    if ($modified !== null) {
        touch($path, $modified);
    }
}

function siteLogsSite(string $root, string $configExtra = ''): Site
{
    $source = "<?php\ndefine('DB_NAME', 'wp');\ndefine('DB_USER', 'wp');\ndefine('DB_PASSWORD', 'secret');\ndefine('DB_HOST', 'localhost');\n\$table_prefix = 'wp_';\n" . $configExtra;
    siteLogsWrite($root . '/wp-config.php', $source);
    return new Site($root, 'site', WpConfig::parse($source), null);
}

return [
    'reads the default debug log and error_log files, newest first' => function () {
        $root = temporaryTestFolder() . '/site';
        siteLogsWrite($root . '/wp-content/debug.log', "[08-Dec-2026] PHP Notice: one\n[08-Dec-2026] PHP Fatal error: two\n", 2000);
        siteLogsWrite($root . '/error_log', "root error\n", 3000);
        siteLogsWrite($root . '/wp-admin/error_log', "admin error\n", 1000);
        $found = (new SiteLogs(siteLogsSite($root)))->read();
        $paths = array_map(fn($log) => $log['path'], $found['logs']);
        assertSameValue(['error_log', 'wp-content/debug.log', 'wp-admin/error_log'], $paths, 'paths');
        assertSameValue('debug', $found['logs'][1]['kind'], 'kind');
        assertSameValue(['[08-Dec-2026] PHP Notice: one', '[08-Dec-2026] PHP Fatal error: two'], $found['logs'][1]['lines'], 'lines');
        assertSameValue(false, $found['logs'][1]['shortened'], 'not shortened');
        assertSameValue([], $found['notes'], 'notes');
    },

    'keeps only the newest 200 lines of a long log' => function () {
        $root = temporaryTestFolder() . '/site';
        $lines = [];
        for ($number = 1; $number <= 250; $number++) {
            $lines[] = 'line ' . $number;
        }
        siteLogsWrite($root . '/wp-content/debug.log', implode("\n", $lines) . "\n");
        $log = (new SiteLogs(siteLogsSite($root)))->read()['logs'][0];
        assertSameValue(200, count($log['lines']), 'count');
        assertSameValue('line 51', $log['lines'][0], 'first line');
        assertSameValue('line 250', $log['lines'][199], 'last line');
        assertSameValue(true, $log['shortened'], 'shortened');
    },

    'drops the cut first line of a big log' => function () {
        $root = temporaryTestFolder() . '/site';
        siteLogsWrite($root . '/wp-content/debug.log', str_repeat('x', 70000) . "\nlast\n");
        $log = (new SiteLogs(siteLogsSite($root)))->read()['logs'][0];
        assertSameValue(['last'], $log['lines'], 'lines');
        assertSameValue(true, $log['shortened'], 'shortened');
    },

    'follows a WP_DEBUG_LOG path inside the site folder' => function () {
        $root = temporaryTestFolder() . '/site';
        siteLogsWrite($root . '/wp-content/logs/custom.log', "custom\n");
        $site = siteLogsSite($root, "define('WP_DEBUG_LOG', '" . $root . "/wp-content/logs/custom.log');\n");
        $logs = (new SiteLogs($site))->read()['logs'];
        assertSameValue('wp-content/logs/custom.log', $logs[0]['path'] ?? null, 'path');
        assertSameValue(['custom'], $logs[0]['lines'], 'lines');
    },

    'refuses a WP_DEBUG_LOG path outside the site folder' => function () {
        $base = temporaryTestFolder();
        $root = $base . '/site';
        siteLogsWrite($base . '/secret.txt', "secret\n");
        $site = siteLogsSite($root, "define('WP_DEBUG_LOG', '" . $base . "/secret.txt');\n");
        $found = (new SiteLogs($site))->read();
        assertSameValue([], $found['logs'], 'logs');
        assertContainsText('outside the site folder', $found['notes'][0] ?? '', 'note');
    },

    'refuses a WP_DEBUG_LOG path that climbs out of the site folder' => function () {
        $base = temporaryTestFolder();
        $root = $base . '/site';
        siteLogsWrite($base . '/secret.txt', "secret\n");
        $site = siteLogsSite($root, "define('WP_DEBUG_LOG', '" . $root . "/../secret.txt');\n");
        assertSameValue([], (new SiteLogs($site))->read()['logs'], 'logs');
    },

    'refuses a log that is a link to a file outside the site folder' => function () {
        $base = temporaryTestFolder();
        $root = $base . '/site';
        siteLogsWrite($base . '/secret.txt', "secret\n");
        mkdir($root . '/wp-content', 0777, true);
        symlink($base . '/secret.txt', $root . '/wp-content/debug.log');
        assertSameValue([], (new SiteLogs(siteLogsSite($root)))->read()['logs'], 'logs');
    },

    'reads error_log files from the last health check, but no other files' => function () {
        $root = temporaryTestFolder() . '/site';
        siteLogsWrite($root . '/wp-content/plugins/shop/error_log', "plugin error\n");
        siteLogsWrite($root . '/wp-config-backup.txt', "secret\n");
        $found = (new SiteLogs(siteLogsSite($root)))->read(['wp-content/plugins/shop/error_log', 'wp-config-backup.txt', 'wp-config.php', '../error_log']);
        $paths = array_map(fn($log) => $log['path'], $found['logs']);
        assertSameValue(['wp-content/plugins/shop/error_log'], $paths, 'paths');
    },

    'lists the same file once' => function () {
        $root = temporaryTestFolder() . '/site';
        siteLogsWrite($root . '/wp-content/error_log', "once\n");
        $found = (new SiteLogs(siteLogsSite($root)))->read(['wp-content/error_log', 'wp-content//error_log']);
        assertSameValue(1, count($found['logs']), 'count');
    },

    'logs page escapes log lines and marks errors' => function () {
        $logs = [[
            'path' => 'wp-content/debug.log', 'kind' => 'debug', 'size' => 10, 'modified' => 0, 'readable' => true, 'shortened' => false,
            'lines' => ['PHP Fatal error: <script>alert(1)</script>', 'PHP Warning: careful', "bad \xff byte"],
        ]];
        $html = Pages::siteLogs('main', $logs, [], '', 'token');
        assertSameValue(false, str_contains($html, '<script>alert'), 'escaped');
        assertContainsText('<span class="log-problem">PHP Fatal error: &lt;script&gt;', $html, 'problem line');
        assertContainsText('<span class="log-warning">PHP Warning: careful', $html, 'warning line');
        assertContainsText('bad', $html, 'bad byte line kept');
        assertContainsText('aria-current="page" href="?site=main&amp;tab=logs"', $html, 'current tab');
    },

    'logs page explains when no log exists' => function () {
        $html = Pages::siteLogs('main', [], [], '', 'token');
        assertContainsText('No log files were found', $html, 'empty state');
    },

    'search finds matching lines anywhere in the file, ignoring case' => function () {
        $root = temporaryTestFolder() . '/site';
        $lines = ['PHP Fatal error: early one'];
        for ($number = 1; $number <= 5000; $number++) {
            $lines[] = 'PHP Notice: filler ' . $number;
        }
        $lines[] = 'php fatal ERROR: late one';
        siteLogsWrite($root . '/wp-content/debug.log', implode("\n", $lines) . "\n");
        $log = (new SiteLogs(siteLogsSite($root)))->read([], 'Fatal Error')['logs'][0];
        assertSameValue(['PHP Fatal error: early one', 'php fatal ERROR: late one'], $log['lines'], 'lines');
        assertSameValue(2, $log['matches'], 'matches');
        assertSameValue(true, $log['searched_all'], 'searched all');
        assertSameValue(false, $log['shortened'], 'shortened');
    },

    'search keeps the newest 200 matches and counts all of them' => function () {
        $root = temporaryTestFolder() . '/site';
        $lines = [];
        for ($number = 1; $number <= 1000; $number++) {
            $lines[] = 'hit ' . $number;
        }
        siteLogsWrite($root . '/wp-content/debug.log', implode("\n", $lines) . "\n");
        $log = (new SiteLogs(siteLogsSite($root)))->read([], 'hit')['logs'][0];
        assertSameValue(1000, $log['matches'], 'matches');
        assertSameValue(200, count($log['lines']), 'shown');
        assertSameValue('hit 801', $log['lines'][0], 'first shown');
        assertSameValue('hit 1000', $log['lines'][199], 'last shown');
        assertSameValue(true, $log['shortened'], 'shortened');
    },

    'search reads only the newest part of a huge file' => function () {
        $root = temporaryTestFolder() . '/site';
        siteLogsWrite($root . '/wp-content/debug.log', "needle old\n" . str_repeat("filler\n", 100) . "needle new\n");
        $log = (new SiteLogs(siteLogsSite($root), 50))->read([], 'needle')['logs'][0];
        assertSameValue(['needle new'], $log['lines'], 'lines');
        assertSameValue(false, $log['searched_all'], 'searched all');
    },

    'locate gives only files the logs tab shows' => function () {
        $base = temporaryTestFolder();
        $root = $base . '/site';
        siteLogsWrite($root . '/wp-content/debug.log', "debug\n");
        siteLogsWrite($root . '/wp-content/plugins/shop/error_log', "plugin\n");
        siteLogsWrite($base . '/secret.txt', "secret\n");
        $logs = new SiteLogs(siteLogsSite($root));
        assertSameValue(realpath($root . '/wp-content/debug.log'), $logs->locate('wp-content/debug.log'), 'debug log');
        assertSameValue(null, $logs->locate('wp-content/plugins/shop/error_log'), 'unknown error_log without a health check');
        assertSameValue(realpath($root . '/wp-content/plugins/shop/error_log'), $logs->locate('wp-content/plugins/shop/error_log', ['wp-content/plugins/shop/error_log']), 'error_log from the health check');
        foreach (['wp-config.php', '../secret.txt', '/etc/passwd', 'wp-content/../wp-config.php', ''] as $path) {
            assertSameValue(null, $logs->locate($path, [$path]), 'refused ' . $path);
        }
    },

    'logs page marks search hits and escapes them' => function () {
        $logs = [[
            'path' => 'error_log', 'kind' => 'error', 'size' => 10, 'modified' => 0, 'readable' => true, 'shortened' => false,
            'matches' => 1, 'searched_all' => true, 'lines' => ['a <b>Shop</b> shop'],
        ]];
        $html = Pages::siteLogs('my site', $logs, [], 'shop', 'token');
        assertContainsText('a &lt;b&gt;<mark>Shop</mark>&lt;/b&gt; <mark>shop</mark>', $html, 'highlighted');
        assertContainsText('1 matching line.', $html, 'count');
        assertContainsText('value="shop"', $html, 'query kept in the form');
        assertContainsText('href="?site=my%20site&amp;tab=logs&amp;download=error_log" download>Download full log</a>', $html, 'download link');
    },
];
