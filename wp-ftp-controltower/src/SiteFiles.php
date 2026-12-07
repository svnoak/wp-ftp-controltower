<?php

class SiteFiles
{
    private const LOG_NAMES = ['error_log', 'php_errorlog'];
    private const BACKUP_FOLDERS = [
        'wp-content/updraft/',
        'wp-content/ai1wm-backups/',
        'wp-content/backups-dup-lite/',
        'wp-content/backup-db/',
        'wp-content/uploads/backwpup',
    ];
    private const TAIL_BYTES = 4096;
    private const TAIL_LINES = 5;
    private const MAINTENANCE_SECONDS = 600;
    private const LEFTOVER_DEPTH = 2;

    private string $root;
    private SiteWalk $walk;
    private int $now;
    private int $bytes = 0;
    private array $logs = [];
    private ?int $newestBackup = null;
    private ?int $maintenanceStarted = null;
    private bool $hasMaintenance = false;

    public function __construct(string $root, SiteWalk $walk, ?int $now = null)
    {
        $this->root = rtrim($root, '/');
        $this->walk = $walk;
        $this->now = $now ?? time();
        $walk->onFile(function (SplFileInfo $file): void {
            $this->inspect($file);
        });
    }

    public function results(): array
    {
        return [
            'disk_use' => new CheckResult('disk_use', 'ok', $this->bytes, 'The disk space that the site files use is shown below.', $this->walk->isPartial()),
            'error_logs' => $this->errorLogs(),
            'newest_backup' => $this->newestBackup(),
            'maintenance' => $this->maintenance(),
        ];
    }

    public static function leftoverInstalls(string $accountRoot, array $knownSitePaths): CheckResult
    {
        $found = [];
        self::scanForInstalls(rtrim($accountRoot, '/'), 1, array_map('realpath', $knownSitePaths), $found);
        $message = $found === []
            ? 'No unused WordPress folders were found.'
            : 'These folders hold a WordPress install that is not a site in this account. Delete them if you no longer need them.';
        return new CheckResult('leftover_installs', $found === [] ? 'ok' : 'warning', $found, $message);
    }

    private static function scanForInstalls(string $folder, int $depth, array $knownSitePaths, array &$found): void
    {
        $realRoot = realpath($folder);
        foreach ((array) @scandir($folder) as $entry) {
            $path = $folder . '/' . $entry;
            if ($entry === '.' || $entry === '..' || !is_dir($path) || !SiteFinder::isInside($path, $realRoot)) {
                continue;
            }
            $isInstall = is_file($path . '/wp-config.php') || is_file($path . '/wp-includes/version.php');
            if ($isInstall && !in_array(realpath($path), $knownSitePaths, true)) {
                $found[] = $path;
            }
            if ($depth < self::LEFTOVER_DEPTH) {
                self::scanForInstalls($path, $depth + 1, $knownSitePaths, $found);
            }
        }
    }

    private function inspect(SplFileInfo $file): void
    {
        $size = (int) $file->getSize();
        $modified = (int) $file->getMTime();
        $relative = substr($file->getPathname(), strlen($this->root) + 1);
        $this->bytes += $size;
        if (in_array($file->getFilename(), self::LOG_NAMES, true)) {
            $this->logs[] = ['path' => $relative, 'size' => $size, 'modified' => $modified, 'last_lines' => $this->lastLines($file->getPathname(), $size)];
        }
        foreach (self::BACKUP_FOLDERS as $folder) {
            if (strpos($relative, $folder) === 0) {
                $this->newestBackup = max($this->newestBackup ?? 0, $modified);
            }
        }
        if ($relative === '.maintenance') {
            $this->hasMaintenance = true;
            $source = (string) @file_get_contents($file->getPathname());
            if (preg_match('/\$upgrading\s*=\s*(\d+)/', $source, $match)) {
                $this->maintenanceStarted = (int) $match[1];
            }
        }
    }

    private function lastLines(string $path, int $size): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }
        $length = min($size, self::TAIL_BYTES);
        fseek($handle, -$length, SEEK_END);
        $tail = $length > 0 ? (string) fread($handle, $length) : '';
        fclose($handle);
        $lines = preg_split('/\r?\n/', rtrim($tail, "\r\n"));
        return array_slice($lines, -self::TAIL_LINES);
    }

    private function errorLogs(): CheckResult
    {
        if ($this->logs === []) {
            return new CheckResult('error_logs', 'ok', [], 'No error log files were found.', $this->walk->isPartial());
        }
        return new CheckResult('error_logs', 'warning', $this->logs, 'Error log files exist. Read the last lines, fix the cause, then delete the files.', $this->walk->isPartial());
    }

    private function newestBackup(): CheckResult
    {
        if ($this->newestBackup === null) {
            return new CheckResult('newest_backup', 'unknown', null, 'No backup files were found in the site folder. If backups are stored elsewhere, ignore this. Otherwise set up regular backups.', $this->walk->isPartial());
        }
        return new CheckResult('newest_backup', 'ok', $this->newestBackup, 'The newest backup file in the site folder is dated ' . date('Y-m-d', $this->newestBackup) . '.', $this->walk->isPartial());
    }

    private function maintenance(): CheckResult
    {
        $stuck = $this->hasMaintenance
            && $this->maintenanceStarted !== null
            && $this->now - $this->maintenanceStarted >= self::MAINTENANCE_SECONDS;
        if ($stuck) {
            return new CheckResult('maintenance', 'problem', $this->maintenanceStarted, 'The site shows a maintenance page after a failed update. Delete the file .maintenance in the site folder.');
        }
        return new CheckResult('maintenance', 'ok', $this->maintenanceStarted, 'The site is not stuck in maintenance mode.');
    }
}
