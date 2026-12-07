<?php

class PluginInventory
{
    private const HEADER_BYTES = 8192;
    private const SMTP_FOLDERS = ['wp-mail-smtp', 'post-smtp', 'easy-wp-smtp', 'fluent-smtp', 'smtp-mailer', 'gmail-smtp'];
    private const BACKUP_FOLDERS = ['updraftplus', 'backwpup', 'all-in-one-wp-migration', 'duplicator', 'backup-backup', 'jetpack', 'wpvivid-backuprestore'];

    private string $siteRoot;
    private string $realRoot;
    private SiteDatabase $database;
    private WpConfig $config;

    public function __construct(string $siteRoot, SiteDatabase $database, WpConfig $config)
    {
        $this->siteRoot = $siteRoot;
        $this->realRoot = (string) realpath($siteRoot);
        $this->database = $database;
        $this->config = $config;
    }

    public function results(): array
    {
        $active = $this->activePlugins();
        $unknownFolders = [];
        $plugins = $this->pluginEntries($active, $unknownFolders);

        return [
            'plugins' => new CheckResult('plugins', 'ok', $plugins, ''),
            'themes' => new CheckResult('themes', 'ok', $this->themes(), ''),
            'smtp_plugin' => $this->detected(
                'smtp_plugin',
                $plugins,
                self::SMTP_FOLDERS,
                'No email plugin is active, so emails may not arrive reliably. Install and set up an SMTP plugin.'
            ),
            'backup_plugin' => $this->detected(
                'backup_plugin',
                $plugins,
                self::BACKUP_FOLDERS,
                'No backup plugin is active. Install a backup plugin and schedule regular backups.'
            ),
            'unknown_plugin_folders' => $unknownFolders === []
                ? new CheckResult('unknown_plugin_folders', 'ok', [], '')
                : new CheckResult(
                    'unknown_plugin_folders',
                    'warning',
                    $unknownFolders,
                    'Some plugin folders have no plugin name in their files. Check that you recognise them and delete the ones you do not use.'
                ),
        ];
    }

    private function activePlugins(): array
    {
        $active = $this->decodeList($this->database->option('active_plugins'));
        if ($this->config->isMultisite()) {
            $active = array_merge($active, array_keys($this->decodeList($this->database->siteMeta('active_sitewide_plugins'))));
        }
        return $active;
    }

    private function decodeList(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }
        $decoded = SiteDatabase::decode($raw);
        return $decoded['status'] === 'ok' && is_array($decoded['value']) ? $decoded['value'] : [];
    }

    private function pluginEntries(array $active, array &$unknownFolders): array
    {
        $directory = $this->siteRoot . '/wp-content/plugins';
        $entries = [];
        foreach (@scandir($directory) ?: [] as $item) {
            if ($item[0] === '.') {
                continue;
            }
            $path = $directory . '/' . $item;
            if (!SiteFinder::isInside($path, $this->realRoot)) {
                continue;
            }
            $files = is_dir($path) ? array_map(fn ($name) => $item . '/' . $name, $this->phpFiles($path)) : [$item];
            $found = false;
            foreach ($files as $file) {
                $headers = $this->headers($directory . '/' . $file, 'Plugin Name');
                if ($headers !== null) {
                    $found = true;
                    $entries[] = ['file' => $file, 'name' => $headers['name'], 'version' => $headers['version'], 'active' => in_array($file, $active, true)];
                }
            }
            if (!$found && is_dir($path)) {
                $unknownFolders[] = $item;
            }
        }
        return $entries;
    }

    private function phpFiles(string $folder): array
    {
        return array_values(array_filter(scandir($folder) ?: [], fn ($name) => str_ends_with($name, '.php')));
    }

    private function themes(): array
    {
        $directory = $this->siteRoot . '/wp-content/themes';
        $activeFolders = [$this->database->option('stylesheet'), $this->database->option('template')];
        $themes = [];
        foreach (@scandir($directory) ?: [] as $folder) {
            $headers = $folder[0] === '.' || !SiteFinder::isInside($directory . '/' . $folder, $this->realRoot) ? null : $this->headers($directory . '/' . $folder . '/style.css', 'Theme Name');
            if ($headers !== null) {
                $themes[] = ['folder' => $folder, 'name' => $headers['name'], 'version' => $headers['version'], 'active' => in_array($folder, $activeFolders, true)];
            }
        }
        return $themes;
    }

    private function headers(string $path, string $nameLabel): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $text = file_get_contents($path, false, null, 0, self::HEADER_BYTES);
        if (!preg_match('/^[ \t\/*#@]*' . $nameLabel . ':(.*)$/mi', $text, $name)) {
            return null;
        }
        preg_match('/^[ \t\/*#@]*Version:(.*)$/mi', $text, $version);
        return ['name' => trim($name[1]), 'version' => trim($version[1] ?? '')];
    }

    private function detected(string $key, array $plugins, array $folders, string $warning): CheckResult
    {
        foreach ($plugins as $plugin) {
            if ($plugin['active'] && in_array(explode('/', $plugin['file'])[0], $folders, true)) {
                return new CheckResult($key, 'ok', $plugin['name'], '');
            }
        }
        return new CheckResult($key, 'warning', null, $warning);
    }
}
