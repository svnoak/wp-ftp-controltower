<?php

require_once __DIR__ . '/TemporaryFolder.php';

function checkAllAccount(array $siteNames): string
{
    $account = temporaryTestFolder();
    $tool = $account . '/wp-ftp-controltower';
    mkdir($tool);
    foreach (['index.php', 'src', 'lib', 'bin'] as $entry) {
        exec('cp -R ' . escapeshellarg(dirname(__DIR__) . '/' . $entry) . ' ' . escapeshellarg($tool . '/' . $entry));
    }
    foreach ($siteNames as $name) {
        mkdir($account . '/' . $name . '/wp-content/uploads', 0777, true);
        file_put_contents($account . '/' . $name . '/wp-load.php', "<?php\n");
        file_put_contents($account . '/' . $name . '/wp-config.php', "<?php\n"
            . "define('DB_NAME', 'missing');\ndefine('DB_USER', 'nobody');\ndefine('DB_PASSWORD', 'wrong');\n"
            . "define('DB_HOST', '127.0.0.1:1');\n\$table_prefix = 'wp_';\n");
    }
    return $account;
}

function checkAllRun(string $account): array
{
    $output = [];
    exec('cd ' . escapeshellarg(sys_get_temp_dir()) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg($account . '/wp-ftp-controltower/bin/check-all.php') . ' 2>&1', $output, $status);
    return [implode("\n", $output), $status];
}

return [
    'saves a record for each site and the account' => function () {
        $account = checkAllAccount(['shop']);
        [$output, $status] = checkAllRun($account);
        $store = new ResultStore($account . '/wp-ftp-controltower/data');
        assertTrueValue($store->site('shop') !== null, 'site record saved: ' . $output);
        assertTrueValue($store->account() !== null, 'account record saved: ' . $output);
        assertContainsText('shop', $output, 'output names the site');
    },

    'continues after a failed site and exits non-zero' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $account = checkAllAccount(['alpha', 'beta']);
        mkdir($account . '/wp-ftp-controltower/data/results', 0700, true);
        chmod($account . '/wp-ftp-controltower/data/results', 0500);
        [$output, $status] = checkAllRun($account);
        chmod($account . '/wp-ftp-controltower/data/results', 0700);
        assertSameValue(1, $status, 'exit status: ' . $output);
        assertContainsText('alpha', $output, 'first site reported');
        assertContainsText('beta', $output, 'second site reported');
    },

    'exits zero when all succeed' => function () {
        $account = checkAllAccount(['shop']);
        [$output, $status] = checkAllRun($account);
        assertSameValue(0, $status, 'exit status: ' . $output);
    },
];
