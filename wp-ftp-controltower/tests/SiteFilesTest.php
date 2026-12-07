<?php

require_once __DIR__ . '/TemporaryFolder.php';

function siteFilesWrite(string $path, string $content, ?int $modified = null): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
    if ($modified !== null) {
        touch($path, $modified);
    }
}

function siteFilesResults(string $root, int $now = 1000000): array
{
    $walk = new SiteWalk($root, new Budget());
    $files = new SiteFiles($root, $walk, $now);
    $walk->run();
    return $files->results();
}

return [
    'error_log size, date and last lines' => function () {
        $root = temporaryTestFolder() . '/site';
        $lines = [];
        for ($number = 1; $number <= 8; $number++) {
            $lines[] = 'line ' . $number;
        }
        $content = implode("\n", $lines) . "\n";
        siteFilesWrite($root . '/wp-content/error_log', $content, 900000);
        $results = siteFilesResults($root);
        $result = $results['error_logs'];
        assertSameValue('warning', $result->status(), 'status');
        $entries = $result->value();
        assertSameValue(1, count($entries), 'entries');
        assertSameValue('wp-content/error_log', $entries[0]['path'], 'path');
        assertSameValue(strlen($content), $entries[0]['size'], 'size');
        assertSameValue(900000, $entries[0]['modified'], 'modified');
        assertSameValue(['line 4', 'line 5', 'line 6', 'line 7', 'line 8'], $entries[0]['last_lines'], 'last lines');
    },

    'stuck .maintenance older than 10 minutes flagged' => function () {
        $root = temporaryTestFolder() . '/site';
        siteFilesWrite($root . '/.maintenance', '<?php $upgrading = ' . (1000000 - 600) . '; ?>');
        $results = siteFilesResults($root, 1000000);
        assertSameValue('problem', $results['maintenance']->status(), 'status');
    },

    'fresh .maintenance ok' => function () {
        $root = temporaryTestFolder() . '/site';
        siteFilesWrite($root . '/.maintenance', '<?php $upgrading = ' . (1000000 - 599) . '; ?>');
        $results = siteFilesResults($root, 1000000);
        assertSameValue('ok', $results['maintenance']->status(), 'status');
    },

    'newest backup file date' => function () {
        $root = temporaryTestFolder() . '/site';
        siteFilesWrite($root . '/wp-content/updraft/old.zip', 'a', 100000);
        siteFilesWrite($root . '/wp-content/ai1wm-backups/new.wpress', 'b', 800000);
        siteFilesWrite($root . '/wp-content/uploads/photo.jpg', 'c', 900000);
        $results = siteFilesResults($root);
        assertSameValue('ok', $results['newest_backup']->status(), 'status');
        assertSameValue(800000, $results['newest_backup']->value(), 'value');
        $empty = temporaryTestFolder() . '/empty';
        siteFilesWrite($empty . '/index.php', '<?php');
        $none = siteFilesResults($empty)['newest_backup'];
        assertSameValue('unknown', $none->status(), 'status without backups');
        assertContainsText('No backup files were found in the site folder', $none->message());
    },

    'disk use sums files' => function () {
        $root = temporaryTestFolder() . '/site';
        siteFilesWrite($root . '/a.txt', str_repeat('x', 100));
        siteFilesWrite($root . '/wp-content/b.txt', str_repeat('y', 250));
        $results = siteFilesResults($root);
        assertSameValue('ok', $results['disk_use']->status(), 'status');
        assertSameValue(350, $results['disk_use']->value(), 'value');
        assertSameValue(false, $results['disk_use']->isPartial(), 'partial');
    },

    'leftover install folder found' => function () {
        $account = temporaryTestFolder();
        siteFilesWrite($account . '/public_html/wp-config.php', '<?php');
        siteFilesWrite($account . '/old-site/wp-config.php', '<?php');
        siteFilesWrite($account . '/archive/2019/wp-includes/version.php', '<?php');
        siteFilesWrite($account . '/plain/index.php', '<?php');
        $result = SiteFiles::leftoverInstalls($account, [$account . '/public_html']);
        assertSameValue('warning', $result->status(), 'status');
        $found = $result->value();
        sort($found);
        assertSameValue([$account . '/archive/2019', $account . '/old-site'], $found, 'folders');
    },

    'a known site path written differently is not a leftover' => function () {
        $account = temporaryTestFolder();
        siteFilesWrite($account . '/public_html/wp-config.php', '<?php');
        $result = SiteFiles::leftoverInstalls($account, [$account . '/./public_html']);
        assertSameValue('ok', $result->status());
    },
];
