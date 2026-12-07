<?php

class RiskyFiles
{
    private const LEFTOVER_PATTERN = '/^(?:wp-config\.(?!php$).*|phpinfo\.php|adminer\.php)$/i';
    private const ARCHIVE_PATTERN = '/\.(?:sql|sql\.gz|zip|tar\.gz)$/i';
    private const RECENT_SECONDS = 14 * 86400;

    private SiteWalk $walk;
    private string $root;
    private $clock;
    private array $leftovers = [];
    private array $uploadsPhp = [];
    private array $coreChanged = [];
    private array $gitFolders = [];

    public function __construct(SiteWalk $walk, string $root, ?callable $clock = null)
    {
        $this->walk = $walk;
        $this->root = rtrim($root, '/');
        $this->clock = $clock ?? 'time';
        $walk->onFile(function (SplFileInfo $file): void {
            $this->inspect($file);
        });
    }

    public function results(): array
    {
        $partial = $this->walk->isPartial();
        return [
            $this->result('leftover_files', 'problem', $this->leftovers, 'These files should not be on a live site. Delete them or move them out of the site folder.', $partial),
            $this->result('uploads_php', 'problem', $this->uploadsPhp, 'PHP files in the uploads folder can run attacker code. Delete them unless you know why they are there.', $partial),
            $this->result('core_changed', 'warning', $this->coreChanged, 'WordPress core files changed in the last 14 days. If you did not update WordPress, reinstall the core files.', $partial),
        ];
    }

    private function inspect(SplFileInfo $file): void
    {
        $path = substr($file->getPathname(), strlen($this->root) + 1);
        $segments = explode('/', $path);
        $name = array_pop($segments);

        $gitIndex = array_search('.git', $segments, true);
        if ($gitIndex !== false) {
            $gitFolder = implode('/', array_slice($segments, 0, $gitIndex + 1));
            if (!isset($this->gitFolders[$gitFolder])) {
                $this->gitFolders[$gitFolder] = true;
                $this->leftovers[] = $path;
            }
            return;
        }
        $isArchiveFolder = $segments === [] || $segments === ['wp-content'];
        if (preg_match(self::LEFTOVER_PATTERN, $name) || ($isArchiveFolder && preg_match(self::ARCHIVE_PATTERN, $name))) {
            $this->leftovers[] = $path;
        }
        if (str_starts_with($path, 'wp-content/uploads/') && strtolower($file->getExtension()) === 'php') {
            $this->uploadsPhp[] = $path;
        }
        if (($segments[0] ?? '') === 'wp-admin' || ($segments[0] ?? '') === 'wp-includes') {
            if ($file->getMTime() >= ($this->clock)() - self::RECENT_SECONDS) {
                $this->coreChanged[] = $path;
            }
        }
    }

    private function result(string $key, string $status, array $paths, string $message, bool $partial): CheckResult
    {
        if ($paths === []) {
            return new CheckResult($key, 'ok', [], 'No problem found.', $partial);
        }
        return new CheckResult($key, $status, $paths, $message, $partial);
    }
}
