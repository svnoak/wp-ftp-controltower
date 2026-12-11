<?php

require_once __DIR__ . '/Site.php';

class SiteFinder
{
    private const MAX_DEPTH = 2;
    private const SKIPPED_FOLDERS = ['wp-admin', 'wp-content', 'wp-includes'];
    private const NOT_FOUND = 'The settings file wp-config.php was not found.';

    public static function find(string $publicFolder, ?string $toolFolder = null): array
    {
        $publicFolder = rtrim($publicFolder, '/');
        $root = realpath($publicFolder);
        $skipped = $toolFolder === null ? false : realpath($toolFolder);
        $sites = [];
        self::scan($publicFolder, '/', 0, $root, $sites, false, $skipped);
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

    private static function scan(string $path, string $name, int $depth, string $root, array &$sites, bool $insideSite, $skipped): void
    {
        $entries = @scandir($path);
        if ($entries === false) {
            $sites[] = new Site($path, $name, null, 'The folder could not be read.');
            return;
        }
        if (in_array('wp-load.php', $entries, true)) {
            $sites[] = self::site($path, $name);
            $insideSite = true;
        } elseif (in_array('configuration.php', $entries, true)) {
            $joomlaSite = self::joomlaSite($path, $name);
            if ($joomlaSite !== null) {
                $sites[] = $joomlaSite;
                $insideSite = true;
            }
        }
        if (!$insideSite && self::isStatic($entries)) {
            $sites[] = new Site($path, $name, null, null, 'static');
            $insideSite = true;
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
            if ($skipped !== false && realpath($child) === $skipped) {
                continue;
            }
            self::scan($child, $name === '/' ? $entry : $name . '/' . $entry, $depth + 1, $root, $sites, $insideSite, $skipped);
        }
    }

    private static function isStatic(array $entries): bool
    {
        return array_intersect(['index.html', 'index.htm'], $entries) !== []
            && array_intersect(['wp-load.php', 'wp-config.php', 'configuration.php'], $entries) === [];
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

    private static function joomlaSite(string $path, string $name): ?Site
    {
        $configPath = $path . '/configuration.php';
        $head = is_file($configPath) ? @file_get_contents($configPath, false, null, 0, 65536) : false;
        if ($head === false) {
            return new Site($path, $name, null, 'The file configuration.php could not be read. Check the file permissions.', 'joomla');
        }
        if (strpos($head, 'class JConfig') === false) {
            return null;
        }
        $source = @file_get_contents($configPath);
        if ($source === false) {
            return new Site($path, $name, null, 'The file configuration.php could not be read. Check the file permissions.', 'joomla');
        }
        $config = JoomlaConfig::parse($source);
        return new Site($path, $name, null, $config->problem(), 'joomla', $config);
    }
}
