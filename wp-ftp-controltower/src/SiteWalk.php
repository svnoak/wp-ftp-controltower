<?php

class SiteWalk
{
    private string $root;
    private string $realRoot;
    private Budget $budget;
    private array $callbacks = [];
    private $folderCallback = null;
    private array $unreadableFolders = [];
    private bool $stoppedEarly = false;

    public function __construct(string $root, Budget $budget)
    {
        $this->root = rtrim($root, '/');
        $this->realRoot = (string) realpath($root);
        $this->budget = $budget;
    }

    public function onFile(callable $callback): void
    {
        $this->callbacks[] = $callback;
    }

    public function onFolder(callable $callback): void
    {
        $this->folderCallback = $callback;
    }

    public function run(): void
    {
        $this->walk($this->root);
    }

    public function isPartial(): bool
    {
        return $this->stoppedEarly;
    }

    public function unreadableFolders(): array
    {
        return $this->unreadableFolders;
    }

    private function walk(string $folder): void
    {
        $entries = @scandir($folder);
        if ($entries === false) {
            $this->unreadableFolders[] = $folder;
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($this->budget->isExhausted()) {
                $this->stoppedEarly = true;
                return;
            }
            $path = $folder . '/' . $entry;
            if (!SiteFinder::isInside($path, $this->realRoot)) {
                continue;
            }
            if (is_dir($path)) {
                if ($this->folderCallback !== null && !($this->folderCallback)($path)) {
                    continue;
                }
                $this->walk($path);
                continue;
            }
            $this->budget->spendFiles(1);
            $file = new SplFileInfo($path);
            try {
                foreach ($this->callbacks as $callback) {
                    $callback($file);
                }
            } catch (RuntimeException $error) {
                continue;
            }
        }
    }
}
