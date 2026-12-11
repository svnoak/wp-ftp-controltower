<?php

require_once __DIR__ . '/Joomla15UserStore.php';
require_once __DIR__ . '/JoomlaVersion.php';
require_once __DIR__ . '/Site.php';
require_once __DIR__ . '/UserDirectory.php';

class UserDirectories
{
    public static function forSite(Site $site): ?UserDirectory
    {
        if ($site->problem() !== null) {
            throw new UserStoreException($site->problem());
        }
        return match ($site->type()) {
            'static' => null,
            'joomla' => self::joomlaStore($site->joomlaConfig(), JoomlaVersion::read($site->path())),
            default => UserStore::connect($site->config()),
        };
    }

    private static function joomlaStore(?JoomlaConfig $config, ?string $version): UserDirectory
    {
        if (str_starts_with($version ?? '', '1.5.')) {
            return Joomla15UserStore::connect($config);
        }
        return JoomlaUserStore::connect($config, $version);
    }
}
