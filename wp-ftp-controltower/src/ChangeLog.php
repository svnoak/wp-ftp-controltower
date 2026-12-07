<?php

class ChangeLog
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function canWrite(): bool
    {
        try {
            fclose($this->open());
        } catch (RuntimeException $error) {
            return false;
        }
        return true;
    }

    public function append(int $time, string $admin, string $action, string $site = '', string $login = ''): void
    {
        $handle = $this->open();
        $line = json_encode(
            ['time' => $time, 'admin' => $admin, 'action' => $action, 'site' => $site, 'login' => $login],
            JSON_INVALID_UTF8_SUBSTITUTE
        ) . "\n";
        $written = fwrite($handle, $line);
        fclose($handle);
        if ($written !== strlen($line)) {
            throw new RuntimeException('The change log could not be written.');
        }
    }

    public function newest(int $limit): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $lines = array_slice(explode("\n", rtrim(file_get_contents($this->path), "\n")), 1);
        $entries = array_filter(array_map(fn (string $line) => json_decode($line, true), array_reverse($lines)), 'is_array');
        return array_slice(array_values($entries), 0, $limit);
    }

    private function open()
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('The change log folder could not be created.');
        }
        $handle = @fopen($this->path, 'a');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('The change log could not be opened.');
        }
        chmod($this->path, 0600);
        if (fstat($handle)['size'] === 0) {
            fwrite($handle, AdminStore::GUARD);
        }
        return $handle;
    }
}
