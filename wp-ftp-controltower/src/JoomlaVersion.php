<?php

final class JoomlaVersion
{
    private const FILES = [
        'libraries/src/Version.php',
        'libraries/cms/version/version.php',
        'libraries/joomla/version.php',
    ];
    private const MAX_BYTES = 65536;

    public static function read(string $sitePath): ?string
    {
        foreach (self::FILES as $relativePath) {
            $file = $sitePath . '/' . $relativePath;
            if (!is_file($file)) {
                continue;
            }
            $source = file_get_contents($file, false, null, 0, self::MAX_BYTES);
            if ($source === false) {
                return null;
            }
            return self::versionFrom($source);
        }
        return null;
    }

    private static function versionFrom(string $source): ?string
    {
        $major = self::constantValue($source, 'MAJOR_VERSION');
        $minor = self::constantValue($source, 'MINOR_VERSION');
        $patch = self::constantValue($source, 'PATCH_VERSION');
        if ($major !== null && $minor !== null && $patch !== null) {
            return $major . '.' . $minor . '.' . $patch;
        }

        $release = self::constantValue($source, 'RELEASE');
        $devLevel = self::constantValue($source, 'DEV_LEVEL');
        if ($release === null || $devLevel === null) {
            return null;
        }
        return $release . '.' . $devLevel;
    }

    private static function constantValue(string $source, string $name): ?string
    {
        $pattern = '/(?:const\s+|(?:public|var)\s+\$)' . $name . '\s*=\s*\'?([0-9.]+)\'?\s*;/';
        return preg_match($pattern, $source, $matches) === 1 ? $matches[1] : null;
    }
}
