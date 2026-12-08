<?php

class ConfigCheck
{
    private const SALTS = [
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    ];
    private const DEFAULT_SALT_TEXT = 'put your unique phrase here';

    public function run(Site $site, string $configPath): array
    {
        $config = $site->config();
        return [
            $this->debug($config),
            $this->debugLog($site, $config),
            $this->disallowFileEdit($config),
            $this->salts($config),
            $this->mode($configPath),
        ];
    }

    private function debug(WpConfig $config): CheckResult
    {
        if ($config->isHealthDefineUnreadable('WP_DEBUG')) {
            return $this->unreadable('wp_debug', 'WP_DEBUG');
        }
        if ($config->healthDefine('WP_DEBUG') === true) {
            return new CheckResult('wp_debug', 'warning', true, 'Debug mode is on. Turn it off on a live site, because it can show error details to visitors.');
        }
        return new CheckResult('wp_debug', 'ok', false, 'Debug mode is off.');
    }

    private function debugLog(Site $site, WpConfig $config): CheckResult
    {
        if ($config->isHealthDefineUnreadable('WP_DEBUG_LOG')) {
            return $this->unreadable('debug_log', 'WP_DEBUG_LOG');
        }
        $setting = $config->healthDefine('WP_DEBUG_LOG');
        $logPath = is_string($setting) ? $setting : $site->path() . '/wp-content/debug.log';
        if (!str_starts_with($logPath, rtrim($site->path(), '/') . '/')) {
            return new CheckResult('debug_log', 'ok', null, 'The debug log is stored outside the site folder.');
        }
        if (!is_file($logPath)) {
            return new CheckResult('debug_log', 'ok', null, 'No debug log file was found.');
        }
        $htaccessPath = dirname($logPath) . '/.htaccess';
        $htaccess = is_file($htaccessPath) ? (string) file_get_contents($htaccessPath) : '';
        if (HtaccessCheck::denies($htaccess, basename($logPath))) {
            return new CheckResult('debug_log', 'ok', null, 'A debug log file exists, and a rule in .htaccess denies access to it.');
        }
        $value = ['path' => $logPath, 'bytes' => filesize($logPath), 'date' => date('Y-m-d', filemtime($logPath))];
        return new CheckResult('debug_log', 'problem', $value, 'A debug log file exists at ' . $logPath . ', and no rule in .htaccess denies access to it. Delete the file or add a rule that denies access.');
    }

    private function disallowFileEdit(WpConfig $config): CheckResult
    {
        if ($config->isHealthDefineUnreadable('DISALLOW_FILE_EDIT')) {
            return $this->unreadable('disallow_file_edit', 'DISALLOW_FILE_EDIT');
        }
        if ($config->healthDefine('DISALLOW_FILE_EDIT') === true) {
            return new CheckResult('disallow_file_edit', 'ok', true, 'The file editor in the dashboard is turned off.');
        }
        return new CheckResult('disallow_file_edit', 'ok', false, 'The file editor is on, which is the WordPress default. To limit what a stolen administrator login can do, turn it off in wp-config.php.');
    }

    private function salts(WpConfig $config): CheckResult
    {
        $unreadable = [];
        foreach (self::SALTS as $name) {
            if ($config->isHealthDefineUnreadable($name)) {
                $unreadable[] = $name;
                continue;
            }
            $salt = $config->healthDefine($name);
            if (!is_string($salt) || trim($salt) === '' || str_contains($salt, self::DEFAULT_SALT_TEXT)) {
                return new CheckResult('salts', 'problem', $name, 'A security key is empty or has the default text. Replace all the security keys in wp-config.php with new random values.');
            }
        }
        if ($unreadable !== []) {
            return $this->unreadable('salts', $unreadable[0]);
        }
        return new CheckResult('salts', 'ok', null, 'All security keys have a value.');
    }

    private function mode(string $configPath): CheckResult
    {
        $permissions = @fileperms($configPath);
        if ($permissions === false) {
            return new CheckResult('config_mode', 'unknown', null, 'The permissions of wp-config.php could not be read. Check that the file exists and the folder can be read.');
        }
        $mode = $permissions & 0777;
        $value = sprintf('%04o', $mode);
        if ($mode & 0002) {
            return new CheckResult('config_mode', 'problem', $value, 'Any user on the server can change wp-config.php. Set its permissions to 600 or 640.');
        }
        if ($mode & 0004) {
            return new CheckResult('config_mode', 'warning', $value, 'Any user on the server can read wp-config.php. Set its permissions to 600 or 640.');
        }
        return new CheckResult('config_mode', 'ok', $value, 'Only the owner and the group can read wp-config.php.');
    }

    private function unreadable(string $key, string $setting): CheckResult
    {
        return new CheckResult($key, 'unknown', null, 'The setting ' . $setting . ' could not be read from wp-config.php, because its value is not plain text.');
    }
}
