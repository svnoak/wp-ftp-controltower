<?php

class ResultStore
{
    private const VERSION = 1;

    private string $folder;

    public function __construct(string $dataFolder)
    {
        $this->folder = $dataFolder . '/results';
    }

    public function saveSite(string $name, int $checkedAt, ?int $users, ?string $problem, array $summary, array $results): void
    {
        $this->save($this->siteFile($name), [
            'version' => self::VERSION,
            'name' => $name,
            'checked_at' => $checkedAt,
            'users' => $users,
            'problem' => $problem,
            'summary' => $summary,
            'results' => $results,
        ]);
    }

    public function site(string $name): ?array
    {
        $data = $this->load($this->siteFile($name));
        return $data !== null && ($data['name'] ?? null) === $name ? $data : null;
    }

    public function saveAccount(int $checkedAt, array $results): void
    {
        $this->save($this->accountFile(), [
            'version' => self::VERSION,
            'checked_at' => $checkedAt,
            'results' => $results,
        ]);
    }

    public function account(): ?array
    {
        return $this->load($this->accountFile());
    }

    private function siteFile(string $name): string
    {
        return $this->folder . '/' . hash('sha256', $name) . '.php';
    }

    private function accountFile(): string
    {
        return $this->folder . '/account.php';
    }

    private function save(string $file, array $data): void
    {
        $data['results'] = array_map(fn (CheckResult $result) => $result->toArray(), $data['results']);
        if (!AtomicFile::ensureFolder($this->folder)) {
            throw new RuntimeException('The results folder could not be created.');
        }
        if (!AtomicFile::write($file, AdminStore::GUARD . json_encode($data))) {
            throw new RuntimeException('The results could not be written.');
        }
    }

    private function load(string $file): ?array
    {
        $contents = @file_get_contents($file);
        if ($contents === false || strpos($contents, AdminStore::GUARD) !== 0) {
            return null;
        }
        $data = json_decode(substr($contents, strlen(AdminStore::GUARD)), true);
        if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION || !is_array($data['results'] ?? null)) {
            return null;
        }
        $data['results'] = array_map(fn (array $result) => CheckResult::fromArray($result), $data['results']);
        return $data;
    }
}
