<?php

class AtomicFile
{
    public static function ensureFolder(string $folder): bool
    {
        if (is_dir($folder)) {
            return true;
        }
        if (!@mkdir($folder, 0700, true) && !is_dir($folder)) {
            return false;
        }
        chmod($folder, 0700);
        return true;
    }

    public static function write(string $path, string $contents): bool
    {
        $temporaryPath = @tempnam(dirname($path), 'tmp');
        if ($temporaryPath === false) {
            return false;
        }
        chmod($temporaryPath, 0600);
        if (file_put_contents($temporaryPath, $contents) !== strlen($contents) || !@rename($temporaryPath, $path)) {
            @unlink($temporaryPath);
            return false;
        }
        return true;
    }
}
