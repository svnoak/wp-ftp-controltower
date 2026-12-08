<?php

class AcceptedRisks
{
    private const VERSION = 1;

    private string $folder;

    public function __construct(string $dataFolder)
    {
        $this->folder = $dataFolder;
    }

    public function accept(string $key, string $scope, string $siteName, string $reason, string $admin, int $time): void
    {
        $site = $scope === 'all' ? '' : $siteName;
        $this->locked(function () use ($key, $scope, $site, $reason, $admin, $time) {
            $entries = $this->without($key, $scope, $site);
            $entries[] = ['key' => $key, 'scope' => $scope, 'site' => $site, 'reason' => $reason, 'admin' => $admin, 'time' => $time];
            $this->save($entries);
        });
    }

    public function undo(string $key, string $scope, string $siteName): bool
    {
        return $this->locked(function () use ($key, $scope, $siteName) {
            $before = $this->load();
            $after = $this->without($key, $scope, $scope === 'all' ? '' : $siteName);
            if (count($after) === count($before)) {
                return false;
            }
            $this->save($after);
            return true;
        });
    }

    private function locked(callable $change): mixed
    {
        if (!AtomicFile::ensureFolder($this->folder)) {
            throw new RuntimeException('The accepted risks folder could not be created.');
        }
        $lockPath = $this->folder . '/accepted.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('The accepted risks are locked and could not be changed.');
        }
        try {
            chmod($lockPath, 0600);
            return $change();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function forSite(string $siteName): array
    {
        $accepted = [];
        foreach ($this->load() as $entry) {
            if ($entry['scope'] === 'all' && !isset($accepted[$entry['key']])) {
                $accepted[$entry['key']] = $this->details($entry);
            } elseif ($entry['scope'] === 'site' && $entry['site'] === $siteName) {
                $accepted[$entry['key']] = $this->details($entry);
            }
        }
        return $accepted;
    }

    private function details(array $entry): array
    {
        return [
            'reason' => $entry['reason'],
            'admin' => $entry['admin'],
            'time' => $entry['time'],
            'scope' => $entry['scope'],
        ];
    }

    private function without(string $key, string $scope, string $site): array
    {
        return array_values(array_filter(
            $this->load(),
            fn (array $entry) => !($entry['key'] === $key && $entry['scope'] === $scope && $entry['site'] === $site)
        ));
    }

    private function file(): string
    {
        return $this->folder . '/accepted.php';
    }

    private function save(array $entries): void
    {
        if (!AtomicFile::ensureFolder($this->folder)) {
            throw new RuntimeException('The accepted risks folder could not be created.');
        }
        $data = ['version' => self::VERSION, 'entries' => $entries];
        if (!AtomicFile::write($this->file(), AdminStore::GUARD . json_encode($data))) {
            throw new RuntimeException('The accepted risks could not be written.');
        }
    }

    private function load(): array
    {
        $contents = @file_get_contents($this->file());
        if ($contents === false || strpos($contents, AdminStore::GUARD) !== 0) {
            return [];
        }
        $data = json_decode(substr($contents, strlen(AdminStore::GUARD)), true);
        if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION || !is_array($data['entries'] ?? null)) {
            return [];
        }
        return $data['entries'];
    }
}
