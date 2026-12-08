<?php

require_once __DIR__ . '/TemporaryFolder.php';

function configCheckSalts(string $value = 'unique value'): string
{
    $names = ['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'];
    $text = '';
    foreach ($names as $name) {
        $text .= "define('" . $name . "', '" . $value . ' ' . $name . "');\n";
    }
    return $text;
}

function configCheckRun(string $body, ?callable $prepare = null, int $mode = 0600): array
{
    $root = temporaryTestFolder() . '/site';
    mkdir($root . '/wp-content', 0777, true);
    $configPath = $root . '/wp-config.php';
    file_put_contents($configPath, "<?php\n" . $body . "\n");
    chmod($configPath, $mode);
    if ($prepare !== null) {
        $prepare($root);
    }
    $site = new Site($root, 'site', WpConfig::parse(file_get_contents($configPath)), null);
    $results = [];
    foreach ((new ConfigCheck())->run($site, $configPath) as $result) {
        $results[$result->key()] = $result;
    }
    return $results;
}

function configCheckStatuses(array $results): array
{
    return array_map(function (CheckResult $result) {
        return $result->status();
    }, $results);
}

function configCheckAnyWithStatus(array $results, string $status): bool
{
    return in_array($status, configCheckStatuses($results), true);
}

return [
    'WP_DEBUG on flagged' => function () {
        $results = configCheckRun(configCheckSalts() . "define('DISALLOW_FILE_EDIT', true);\ndefine('WP_DEBUG', true);");
        assertSameValue('warning', $results['wp_debug']->status());
    },

    'debug.log present and not denied flagged' => function () {
        $logText = 'error line';
        $results = configCheckRun(configCheckSalts() . "define('WP_DEBUG_LOG', true);", function ($root) use ($logText) {
            file_put_contents($root . '/wp-content/debug.log', $logText);
        });
        assertSameValue('problem', $results['debug_log']->status());
        assertContainsText('exists', $results['debug_log']->message());
        assertContainsText('no rule', $results['debug_log']->message());
        assertContainsText((string) strlen($logText), json_encode($results['debug_log']->value()));
    },

    'debug.log denied by .htaccess is ok' => function () {
        $results = configCheckRun(configCheckSalts() . "define('WP_DEBUG_LOG', true);", function ($root) {
            file_put_contents($root . '/wp-content/debug.log', 'error line');
            file_put_contents($root . '/wp-content/.htaccess', "<Files debug.log>\nRequire all denied\n</Files>\n");
        });
        assertSameValue('ok', $results['debug_log']->status());
    },

    'custom debug log path checked' => function () {
        $logPath = null;
        $results = configCheckRun('', function ($root) use (&$logPath) {
            $logPath = $root . '/logs/custom.log';
            mkdir($root . '/logs');
            file_put_contents($logPath, 'x');
            file_put_contents($root . '/wp-config.php', "<?php\n" . configCheckSalts() . "define('WP_DEBUG_LOG', '" . $logPath . "');\n");
        });
        assertSameValue('problem', $results['debug_log']->status());
    },

    'file editor on reports ok with a tip' => function () {
        $results = configCheckRun(configCheckSalts());
        assertSameValue('ok', $results['disallow_file_edit']->status());
        assertSameValue(false, $results['disallow_file_edit']->value());
        assertContainsText('WordPress default', $results['disallow_file_edit']->message());
        assertContainsText('administrator', $results['disallow_file_edit']->message());
        assertContainsText('turn it off in wp-config.php', $results['disallow_file_edit']->message());
    },

    'default salt text flagged' => function () {
        $salts = str_replace("define('AUTH_KEY', 'unique value AUTH_KEY');", "define('AUTH_KEY', 'put your unique phrase here');", configCheckSalts());
        $results = configCheckRun($salts);
        assertSameValue('problem', $results['salts']->status());
    },

    'config mode 0666 flagged' => function () {
        $results = configCheckRun(configCheckSalts(), null, 0666);
        assertSameValue('problem', $results['config_mode']->status());
    },

    'unreadable WP_DEBUG gives unknown' => function () {
        $results = configCheckRun(configCheckSalts() . "define('WP_DEBUG', getenv('WP_DEBUG'));");
        assertSameValue('unknown', $results['wp_debug']->status());
        assertContainsText('could not be read', $results['wp_debug']->message());
    },

    'a debug log outside the site folder is ok' => function () {
        $results = configCheckRun(configCheckSalts() . "define('WP_DEBUG_LOG', '/var/log/outside-debug.log');");
        assertSameValue('ok', $results['debug_log']->status());
        assertContainsText('outside the site folder', $results['debug_log']->message());
    },

    'unreadable permissions of wp-config.php give unknown' => function () {
        $root = temporaryTestFolder() . '/site';
        mkdir($root);
        $site = new Site($root, 'site', WpConfig::parse("<?php\n"), null);
        $results = [];
        foreach ((new ConfigCheck())->run($site, $root . '/missing-config.php') as $result) {
            $results[$result->key()] = $result;
        }
        assertSameValue('unknown', $results['config_mode']->status());
    },
];
