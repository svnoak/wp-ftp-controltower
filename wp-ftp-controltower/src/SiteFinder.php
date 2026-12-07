<?php

class SiteFinder
{
    private const MAX_DEPTH = 2;
    private const SKIPPED_FOLDERS = ['wp-admin', 'wp-content', 'wp-includes'];
    private const NOT_FOUND = 'The settings file wp-config.php was not found.';

    public static function find(string $publicFolder): array
    {
        $publicFolder = rtrim($publicFolder, '/');
        $root = realpath($publicFolder);
        $sites = [];
        self::scan($publicFolder, '/', 0, $root, $sites);
        return $sites;
    }

    public static function isInside(string $path, string $root): bool
    {
        $real = realpath($path);
        return $real !== false && ($real === $root || strpos($real, $root . '/') === 0);
    }

    public static function configPath(string $sitePath): string
    {
        $configPath = $sitePath . '/wp-config.php';
        if (!is_file($configPath)) {
            $parent = dirname($sitePath);
            $configPath = is_file($parent . '/wp-settings.php') ? '' : $parent . '/wp-config.php';
        }
        return $configPath;
    }

    private static function scan(string $path, string $name, int $depth, string $root, array &$sites): void
    {
        $entries = @scandir($path);
        if ($entries === false) {
            $sites[] = new Site($path, $name, null, 'The folder could not be read.');
            return;
        }
        if (in_array('wp-load.php', $entries, true)) {
            $sites[] = self::site($path, $name);
        }
        if ($depth === self::MAX_DEPTH) {
            return;
        }
        foreach ($entries as $entry) {
            $child = $path . '/' . $entry;
            if ($entry === '.' || $entry === '..' || in_array($entry, self::SKIPPED_FOLDERS, true) || !is_dir($child)) {
                continue;
            }
            if (!self::isInside($child, $root)) {
                continue;
            }
            self::scan($child, $name === '/' ? $entry : $name . '/' . $entry, $depth + 1, $root, $sites);
        }
    }

    private static function site(string $path, string $name): Site
    {
        $configPath = self::configPath($path);
        $source = is_file($configPath) ? @file_get_contents($configPath) : false;
        if ($source === false) {
            return new Site($path, $name, null, self::NOT_FOUND);
        }
        $config = WpConfig::parse($source);
        return new Site($path, $name, $config, $config->problem());
    }
}
