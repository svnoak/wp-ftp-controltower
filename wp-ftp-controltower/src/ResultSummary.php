<?php

class ResultSummary
{
    private const CATEGORIES = [
        'Security' => [
            'salts', 'config_mode', 'debug_log', 'disallow_file_edit', 'admin_username',
            'administrator_count', 'new_administrators', 'open_registration', 'leftover_files',
            'uploads_php', 'htaccess', 'joomla_version', 'risky_files', 'unknown_plugin_folders',
        ],
        'Updates' => ['core_update', 'plugin_updates', 'theme_updates', 'maintenance', 'updates'],
        'Configuration' => [
            'wp_debug', 'search_engines', 'smtp_plugin', 'backup_plugin', 'newest_backup',
            'overdue_cron', 'database', 'walk', 'unreadable_folders', 'user_checks', 'config',
            'site_files', 'overview', 'settings',
        ],
        'Performance' => [
            'autoload_size', 'expired_transients', 'revisions', 'spam_comments', 'error_logs',
            'leftover_installs', 'core_changed', 'database_bloat', 'unused_databases',
        ],
        'Details' => [
            'site_url', 'wordpress_version', 'plugins', 'themes', 'database_size', 'disk_use',
            'admin_email',
        ],
    ];

    private const UPDATE_KEYS = ['core_update', 'plugin_updates', 'theme_updates'];

    /** @var CheckResult[] */
    private array $results;

    private array $acceptedKeys;

    public function __construct(array $results, array $acceptedKeys = [])
    {
        $this->results = $results;
        $this->acceptedKeys = $acceptedKeys;
    }

    /** @return CheckResult[] */
    public function accepted(): array
    {
        return array_values(array_filter($this->results, fn ($result) => $this->isAccepted($result)));
    }

    public function problems(): int
    {
        return $this->count('problem');
    }

    public function warnings(): int
    {
        return $this->count('warning');
    }

    public function passed(): int
    {
        return $this->count('ok');
    }

    public function unknown(): int
    {
        return $this->count('unknown');
    }

    public function worst(): string
    {
        foreach (['problem', 'warning'] as $status) {
            if ($this->count($status) > 0) {
                return $status;
            }
        }
        return 'ok';
    }

    public function pendingUpdates(): int
    {
        $total = 0;
        foreach ($this->results as $result) {
            if (in_array($result->key(), self::UPDATE_KEYS, true)) {
                $total += count($result->value()['updates'] ?? []);
            }
        }
        return $total;
    }

    public function isPartial(): bool
    {
        foreach ($this->results as $result) {
            if ($result->isPartial()) {
                return true;
            }
        }
        return false;
    }

    public function line(): string
    {
        $problems = $this->problems();
        $warnings = $this->warnings();
        $line = $problems . ($problems === 1 ? ' problem' : ' problems')
            . ' · ' . $warnings . ($warnings === 1 ? ' warning' : ' warnings')
            . ' · ' . $this->passed() . ' passed';
        if ($this->unknown() > 0) {
            $line .= ' · ' . $this->unknown() . ' not checked';
        }
        return $line;
    }

    public function groups(): array
    {
        $groups = ['Security' => [], 'Updates' => [], 'Configuration' => [], 'Performance' => []];
        foreach ($this->results as $result) {
            $category = self::categoryOf($result->key());
            if ($category !== 'Details' && !$this->isAccepted($result)) {
                $groups[$category][] = $result;
            }
        }
        return $groups;
    }

    public static function categoryOf(string $key): ?string
    {
        if (str_starts_with($key, 'htaccess_')) {
            return 'Security';
        }
        foreach (self::CATEGORIES as $category => $keys) {
            if (in_array($key, $keys, true)) {
                return $category;
            }
        }
        return 'Configuration';
    }

    private function count(string $status): int
    {
        $count = 0;
        foreach ($this->results as $result) {
            if ($result->status() === $status && !$this->isAccepted($result)) {
                $count++;
            }
        }
        return $count;
    }

    private function isAccepted(CheckResult $result): bool
    {
        return in_array($result->key(), $this->acceptedKeys, true)
            && in_array($result->status(), ['warning', 'problem'], true);
    }
}
