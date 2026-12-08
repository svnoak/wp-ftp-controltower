<?php

// Reads the newest lines of a site's log files: the WordPress debug log and PHP error_log files.
// Only files inside the site folder are read, so a setting in wp-config.php cannot point the tool at other files.
class SiteLogs
{
    public const ERROR_LOG_NAMES = ['error_log', 'php_errorlog'];
    private const ERROR_LOG_FOLDERS = ['', 'wp-admin', 'wp-content', 'wp-includes'];
    private const DEFAULT_DEBUG_LOG = 'wp-content/debug.log';
    private const TAIL_BYTES = 65536;
    private const TAIL_LINES = 200;

    private Site $site;
    private string $root;
    private string $realRoot;

    public function __construct(Site $site)
    {
        $this->site = $site;
        $this->root = rtrim($site->path(), '/');
        $this->realRoot = (string) realpath($site->path());
    }

    // $knownPaths are paths relative to the site folder, such as the error_log files the last health check found.
    public function read(array $knownPaths = []): array
    {
        $notes = [];
        $candidates = [$this->debugLogPath($notes) => 'debug'];
        foreach (self::ERROR_LOG_FOLDERS as $folder) {
            foreach (self::ERROR_LOG_NAMES as $name) {
                $candidates[ltrim($folder . '/' . $name, '/')] = 'error';
            }
        }
        foreach ($knownPaths as $path) {
            if (is_string($path) && in_array(basename($path), self::ERROR_LOG_NAMES, true)) {
                $candidates[$path] = 'error';
            }
        }
        unset($candidates['']);
        $logs = [];
        $seen = [];
        foreach ($candidates as $relative => $kind) {
            $log = $this->readLog((string) $relative, $kind);
            if ($log !== null && !isset($seen[$log['real']])) {
                $seen[$log['real']] = true;
                unset($log['real']);
                $logs[] = $log;
            }
        }
        usort($logs, fn(array $a, array $b) => $b['modified'] <=> $a['modified']);
        return ['logs' => $logs, 'notes' => $notes];
    }

    private function debugLogPath(array &$notes): string
    {
        $config = $this->site->config();
        if ($config === null || $config->isHealthDefineUnreadable('WP_DEBUG_LOG')) {
            return self::DEFAULT_DEBUG_LOG;
        }
        $setting = $config->healthDefine('WP_DEBUG_LOG');
        if (!is_string($setting) || $setting === '') {
            return self::DEFAULT_DEBUG_LOG;
        }
        if (!str_starts_with($setting, $this->root . '/')) {
            $notes[] = 'The debug log of this site is set to ' . $setting . ', outside the site folder. The tool only reads files inside the site folder.';
            return '';
        }
        return substr($setting, strlen($this->root) + 1);
    }

    private function readLog(string $relative, string $kind): ?array
    {
        if ($relative === '' || str_contains('/' . $relative . '/', '/../')) {
            return null;
        }
        $path = $this->root . '/' . $relative;
        if (!is_file($path) || !SiteFinder::isInside($path, $this->realRoot)) {
            return null;
        }
        $size = (int) @filesize($path);
        $tail = $this->tail($path, $size);
        if ($tail === null) {
            return ['real' => realpath($path), 'path' => $relative, 'kind' => $kind, 'size' => $size, 'modified' => (int) @filemtime($path), 'lines' => [], 'readable' => false, 'shortened' => false];
        }
        $lines = $tail === '' ? [] : preg_split('/\r?\n/', rtrim($tail, "\r\n"));
        if ($size > self::TAIL_BYTES) {
            array_shift($lines);
        }
        $shortened = $size > self::TAIL_BYTES || count($lines) > self::TAIL_LINES;
        return [
            'real' => realpath($path),
            'path' => $relative,
            'kind' => $kind,
            'size' => $size,
            'modified' => (int) @filemtime($path),
            'lines' => array_slice($lines, -self::TAIL_LINES),
            'readable' => true,
            'shortened' => $shortened,
        ];
    }

    private function tail(string $path, int $size): ?string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $length = min($size, self::TAIL_BYTES);
        if ($length > 0) {
            fseek($handle, -$length, SEEK_END);
        }
        $tail = $length > 0 ? (string) fread($handle, $length) : '';
        fclose($handle);
        return $tail;
    }
}
