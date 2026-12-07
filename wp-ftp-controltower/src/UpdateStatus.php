<?php

class UpdateStatus
{
    private const OUTDATED_AFTER_SECONDS = 7 * 86400;

    private SiteDatabase $database;
    private WpConfig $config;
    private int $now;

    public function __construct(SiteDatabase $database, WpConfig $config, int $now)
    {
        $this->database = $database;
        $this->config = $config;
        $this->now = $now;
    }

    public function run(): array
    {
        return [
            $this->check('core_update', 'update_core', 'WordPress core', [$this, 'coreUpdates']),
            $this->check('plugin_updates', 'update_plugins', 'plugins', [$this, 'listedUpdates']),
            $this->check('theme_updates', 'update_themes', 'themes', [$this, 'listedUpdates']),
        ];
    }

    private function check(string $key, string $name, string $label, callable $collect): CheckResult
    {
        $transientName = '_site_transient_' . $name;
        $raw = $this->config->isMultisite() ? $this->database->siteMeta($transientName) : $this->database->option($transientName);
        if ($raw === null) {
            return new CheckResult($key, 'unknown', null, 'WordPress has not checked for updates yet.');
        }
        $decoded = SiteDatabase::decode($raw);
        if ($decoded['status'] !== 'ok' || !is_array($decoded['value'])) {
            return new CheckResult($key, 'unknown', null, 'The update data could not be read.');
        }
        $transient = $decoded['value'];
        $lastChecked = (int) ($transient['last_checked'] ?? 0);
        $updates = $collect($transient);
        $message = $updates === []
            ? 'No updates are pending for ' . $label . '.'
            : count($updates) . ' pending for ' . $label . '. Update them in the WordPress dashboard.';
        if ($this->now - $lastChecked > self::OUTDATED_AFTER_SECONDS) {
            $message .= ' The update data is outdated.';
        }
        return new CheckResult(
            $key,
            $updates === [] ? 'ok' : 'warning',
            ['last_checked' => $lastChecked, 'updates' => $updates],
            $message
        );
    }

    private function coreUpdates(array $transient): array
    {
        $updates = [];
        foreach ($transient['updates'] ?? [] as $offer) {
            if (($offer['response'] ?? '') === 'upgrade') {
                $updates[] = ['current' => $transient['version_checked'] ?? null, 'offered' => $offer['version'] ?? null];
            }
        }
        return $updates;
    }

    private function listedUpdates(array $transient): array
    {
        $updates = [];
        foreach ($transient['response'] ?? [] as $file => $entry) {
            $updates[] = [
                'name' => (string) $file,
                'installed' => $transient['checked'][$file] ?? null,
                'new' => $entry['new_version'] ?? null,
            ];
        }
        return $updates;
    }
}
