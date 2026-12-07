<?php

function temporaryTestFolder(): string
{
    $folder = sys_get_temp_dir() . '/admin-test-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700, true);
    register_shutdown_function(function () use ($folder) {
        temporaryTestRemove($folder);
    });
    return $folder;
}

function temporaryTestRemove(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                temporaryTestRemove($path . '/' . $entry);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}
