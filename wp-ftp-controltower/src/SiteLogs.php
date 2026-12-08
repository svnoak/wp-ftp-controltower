<?php

// Reads a site's log files: the WordPress debug log and PHP error_log files.
// Only files inside the site folder are read, so a setting in wp-config.php cannot point the tool at other files.
class SiteLogs
{
    public const ERROR_LOG_NAMES = ['error_log', 'php_errorlog'];
    public const SHOWN_LINES = 200;
    public const SEARCH_BYTES = 50 * 1024 * 1024;
    public const MAX_QUERY_LENGTH = 200;
    private const ERROR_LOG_FOLDERS = ['', 'wp-admin', 'wp-content', 'wp-includes'];
    private const DEFAULT_DEBUG_LOG = 'wp-content/debug.log';
    private const TAIL_BYTES = 65536;

    private Site $site;
    private string $root;
    private string $realRoot;
    private int $searchBytes;

    public function __construct(Site $site, int $searchBytes = self::SEARCH_BYTES)
    {
        $this->site = $site;
        $this->root = rtrim($site->path(), '/');
        $this->realRoot = (string) realpath($site->path());
        $this->searchBytes = $searchBytes;
    }

    // $knownPaths are paths relative to the site folder, such as the error_log files the last health check found.
    // With a $query, each log holds the newest lines that contain it, searched in the newest SEARCH_BYTES of the file.
    public function read(array $knownPaths = [], string $query = ''): array
    {
        $notes = [];
        $logs = [];
        foreach ($this->located($knownPaths, $notes) as $real => $log) {
            $logs[] = $query === '' ? $this->tail($real, $log) : $this->search($real, $log, $query);
        }
        usort($logs, fn(array $a, array $b) => $b['modified'] <=> $a['modified']);
        return ['logs' => $logs, 'notes' => $notes];
    }

    // The real path of a log that read() would show, or null for any other file.
    public function locate(string $relative, array $knownPaths = []): ?string
    {
        $notes = [];
        foreach ($this->located($knownPaths, $notes) as $real => $log) {
            if ($log['path'] === $relative) {
                return $real;
            }
        }
        return null;
    }

    private function located(array $knownPaths, array &$notes): array
    {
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
        $found = [];
        foreach ($candidates as $relative => $kind) {
            $relative = (string) $relative;
            if (str_contains('/' . $relative . '/', '/../')) {
                continue;
            }
            $path = $this->root . '/' . $relative;
            if (!is_file($path) || !SiteFinder::isInside($path, $this->realRoot)) {
                continue;
            }
            $real = (string) realpath($path);
            if (!isset($found[$real])) {
                $found[$real] = ['path' => $relative, 'kind' => $kind, 'size' => (int) @filesize($real), 'modified' => (int) @filemtime($real)];
            }
        }
        return $found;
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

    private function tail(string $real, array $log): array
    {
        $size = $log['size'];
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            return $log + ['lines' => [], 'readable' => false, 'shortened' => false];
        }
        $length = min($size, self::TAIL_BYTES);
        if ($length > 0) {
            fseek($handle, -$length, SEEK_END);
        }
        $tail = $length > 0 ? (string) fread($handle, $length) : '';
        fclose($handle);
        $lines = $tail === '' ? [] : preg_split('/\r?\n/', rtrim($tail, "\r\n"));
        if ($size > self::TAIL_BYTES) {
            array_shift($lines);
        }
        $shortened = $size > self::TAIL_BYTES || count($lines) > self::SHOWN_LINES;
        return $log + ['lines' => array_slice($lines, -self::SHOWN_LINES), 'readable' => true, 'shortened' => $shortened];
    }

    private function search(string $real, array $log, string $query): array
    {
        $handle = @fopen($real, 'rb');
        if ($handle === false) {
            return $log + ['lines' => [], 'readable' => false, 'shortened' => false, 'matches' => 0, 'searched_all' => false];
        }
        $searchedAll = $log['size'] <= $this->searchBytes;
        if (!$searchedAll) {
            fseek($handle, -$this->searchBytes, SEEK_END);
            fgets($handle);
        }
        $lines = [];
        $matches = 0;
        while (($line = fgets($handle)) !== false) {
            if (stripos($line, $query) === false) {
                continue;
            }
            $matches++;
            $lines[] = rtrim($line, "\r\n");
            if (count($lines) > 2 * self::SHOWN_LINES) {
                $lines = array_slice($lines, -self::SHOWN_LINES);
            }
        }
        fclose($handle);
        return $log + [
            'lines' => array_slice($lines, -self::SHOWN_LINES),
            'readable' => true,
            'shortened' => $matches > self::SHOWN_LINES,
            'matches' => $matches,
            'searched_all' => $searchedAll,
        ];
    }
}
