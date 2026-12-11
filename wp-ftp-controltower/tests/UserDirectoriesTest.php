<?php

require_once __DIR__ . '/WordPressDatabase.php';
require_once __DIR__ . '/JoomlaDatabase.php';
require_once __DIR__ . '/TemporaryFolder.php';

function userDirectoriesVersionSite(string $relativePath, string $source): string
{
    $folder = temporaryTestFolder();
    mkdir(dirname($folder . '/' . $relativePath), 0700, true);
    file_put_contents($folder . '/' . $relativePath, $source);
    return $folder;
}

return [
    'a static site has no user store' => function () {
        $site = new Site('/a', 'a', null, null, 'static');
        assertSameValue(null, UserDirectories::forSite($site));
    },

    'a WordPress site gets the WordPress store' => function () {
        $fixture = userStoreFixture();
        $site = new Site('/a', 'a', userStoreConfig($fixture), null, 'wordpress');
        assertTrueValue(UserDirectories::forSite($site) instanceof UserStore, 'WordPress store');
    },

    'a Joomla site gets the Joomla store' => function () {
        $fixture = joomlaFixture('4');
        $site = new Site('/a', 'a', null, null, 'joomla', $fixture['config']);
        assertTrueValue(UserDirectories::forSite($site) instanceof JoomlaUserStore, 'Joomla store');
    },

    'a Joomla 1.5 site gets the 1.5 store' => function () {
        $fixture = joomlaFixture('15');
        $path = userDirectoriesVersionSite('libraries/joomla/version.php', "<?php\nclass JVersion\n{\n    var \$RELEASE = '1.5';\n    var \$DEV_LEVEL = '26';\n}\n");
        $site = new Site($path, 'a', null, null, 'joomla', $fixture['config']);
        assertTrueValue(UserDirectories::forSite($site) instanceof Joomla15UserStore, 'Joomla 1.5 store');
    },

    'a Joomla 2.5 site gets the Joomla store' => function () {
        $fixture = joomlaFixture('25');
        $path = userDirectoriesVersionSite('libraries/cms/version/version.php', "<?php\nclass JVersion\n{\n    public \$RELEASE = '2.5';\n    public \$DEV_LEVEL = '28';\n}\n");
        $site = new Site($path, 'a', null, null, 'joomla', $fixture['config']);
        assertTrueValue(UserDirectories::forSite($site) instanceof JoomlaUserStore, 'Joomla 2.5 store');
    },

    'a site with a problem is refused' => function () {
        $site = new Site('/a', 'a', null, 'The site is broken.', 'wordpress');
        try {
            UserDirectories::forSite($site);
        } catch (UserStoreException $error) {
            assertSameValue('The site is broken.', $error->getMessage());
            return;
        }
        throw new Exception('expected UserStoreException');
    },
];
