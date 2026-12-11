<?php

require_once __DIR__ . '/TemporaryFolder.php';
require_once __DIR__ . '/../src/JoomlaVersion.php';

function joomlaVersionSite(): string
{
    return temporaryTestFolder() . '/site';
}

function joomlaVersionWrite(string $sitePath, string $relativePath, string $contents): void
{
    $file = $sitePath . '/' . $relativePath;
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $contents);
}

return [
    'a 3.10 version file in libraries/src gives the release and dev level' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/src/Version.php', <<<'PHP'
<?php

namespace Joomla\CMS\Version;

defined('_JEXEC') or die;

/**
 * Version information
 *
 * @since  1.0
 */
final class Version
{
    /**
     * Product name.
     *
     * @var    string
     * @since  3.5
     */
    const PRODUCT = 'Joomla!';

    /**
     * Release number.
     *
     * @var    string
     * @since  3.5
     */
    const RELEASE = '3.10';

    /**
     * Development level.
     *
     * @var    string
     * @since  3.5
     */
    const DEV_LEVEL = '12';

    /**
     * Returns the long version string.
     *
     * @return  string
     */
    public function getLongVersion()
    {
        return self::PRODUCT . ' ' . self::RELEASE . '.' . self::DEV_LEVEL;
    }
}
PHP);
        assertSameValue('3.10.12', JoomlaVersion::read($site), 'version');
    },

    'a 4 or 5 version file in libraries/src gives the major, minor and patch numbers' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/src/Version.php', <<<'PHP'
<?php

namespace Joomla\CMS\Version;

defined('_JEXEC') or die;

/**
 * Version information
 *
 * @since  1.0
 */
final class Version
{
    /**
     * Product name.
     *
     * @var    string
     * @since  4.0.0
     */
    const PRODUCT = 'Joomla!';

    /**
     * Major release version.
     *
     * @var    integer
     * @since  4.0.0
     */
    const MAJOR_VERSION = 5;

    /**
     * Minor release version.
     *
     * @var    integer
     * @since  4.0.0
     */
    const MINOR_VERSION = 2;

    /**
     * Patch release version.
     *
     * @var    integer
     * @since  4.0.0
     */
    const PATCH_VERSION = 0;

    /**
     * Returns the short version string.
     *
     * @return  string
     */
    public function getShortVersion()
    {
        return self::MAJOR_VERSION . '.' . self::MINOR_VERSION . '.' . self::PATCH_VERSION;
    }
}
PHP);
        assertSameValue('5.2.0', JoomlaVersion::read($site), 'version');
    },

    'a 2.5 version file in libraries/cms/version gives the release and dev level' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/cms/version/version.php', <<<'PHP'
<?php

defined('JPATH_PLATFORM') or die;

/**
 * Version information class for the Joomla CMS.
 *
 * @since  1.0
 */
class JVersion
{
	/** @var  string  Product name. */
	public $PRODUCT = 'Joomla!';

	/** @var  string  Release version. */
	public $RELEASE = '2.5';

	/** @var  string  Maintenance version. */
	public $DEV_LEVEL = '28';

	/** @var  string  Development status. */
	public $DEV_STATUS = 'Stable';

	/** @var  string  Code name. */
	public $CODENAME = 'Wojtek';

	/** @var  string  Release date. */
	public $RELDATE = '19-June-2012';

	/**
	 * Returns the short version number.
	 *
	 * @return  string
	 */
	public function getShortVersion()
	{
		return $this->RELEASE . '.' . $this->DEV_LEVEL;
	}
}
PHP);
        assertSameValue('2.5.28', JoomlaVersion::read($site), 'version');
    },

    'a 3.2 version file in libraries/cms/version gives a patch number of zero' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/cms/version/version.php', <<<'PHP'
<?php

defined('JPATH_PLATFORM') or die;

/**
 * Version information class for the Joomla CMS.
 *
 * @since  1.0
 */
class JVersion
{
	/** @var  string  Product name. */
	public $PRODUCT = 'Joomla!';

	/** @var  string  Release version. */
	public $RELEASE = '3.2';

	/** @var  string  Maintenance version. */
	public $DEV_LEVEL = '0';

	/** @var  string  Development status. */
	public $DEV_STATUS = 'Stable';

	/** @var  string  Code name. */
	public $CODENAME = 'Ember';

	/**
	 * Returns the short version number.
	 *
	 * @return  string
	 */
	public function getShortVersion()
	{
		return $this->RELEASE . '.' . $this->DEV_LEVEL;
	}
}
PHP);
        assertSameValue('3.2.0', JoomlaVersion::read($site), 'version');
    },

    'a 1.5 version file in libraries/joomla gives the release and dev level' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/joomla/version.php', <<<'PHP'
<?php

defined('JPATH_BASE') or die;

/**
 * Version information class for the Joomla CMS.
 *
 * @package	Joomla.Framework
 * @since	1.5
 */
class JVersion
{
	/** @var string Product name */
	var $PRODUCT = 'Joomla!';

	/** @var string Release version */
	var $RELEASE = '1.5';

	/** @var string Maintenance version */
	var $DEV_LEVEL = '26';

	/** @var string Development status */
	var $DEV_STATUS = 'Stable';

	/**
	 * Returns the version.
	 *
	 * @return	string
	 */
	function getLongVersion()
	{
		return $this->PRODUCT . ' ' . $this->RELEASE . '.' . $this->DEV_LEVEL;
	}
}
PHP);
        assertSameValue('1.5.26', JoomlaVersion::read($site), 'version');
    },

    'a 1.7 version file in libraries/joomla gives the release and dev level' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/joomla/version.php', <<<'PHP'
<?php

defined('JPATH_PLATFORM') or die;

/**
 * Version information class for the Joomla Platform.
 *
 * @since  11.1
 */
class JVersion
{
	/** @var  string  Product name. */
	public $PRODUCT = 'Joomla!';

	/** @var  string  Release version. */
	public $RELEASE = '1.7';

	/** @var  string  Maintenance version. */
	public $DEV_LEVEL = '3';

	/** @var  string  Development status. */
	public $DEV_STATUS = 'Stable';

	/**
	 * Returns the short version number.
	 *
	 * @return  string
	 */
	public function getShortVersion()
	{
		return $this->RELEASE . '.' . $this->DEV_LEVEL;
	}
}
PHP);
        assertSameValue('1.7.3', JoomlaVersion::read($site), 'version');
    },

    'a site without a version file has no version' => function () {
        $site = joomlaVersionSite();
        mkdir($site, 0777, true);
        assertSameValue(null, JoomlaVersion::read($site), 'version');
    },

    'a version file without the version values has no version' => function () {
        $site = joomlaVersionSite();
        joomlaVersionWrite($site, 'libraries/cms/version/version.php', <<<'PHP'
<?php

defined('JPATH_PLATFORM') or die;

class JVersion
{
	/** @var  string  Product name. */
	public $PRODUCT = 'Joomla!';

	/** @var  string  Development status. */
	public $DEV_STATUS = 'Stable';
}
PHP);
        assertSameValue(null, JoomlaVersion::read($site), 'version');
    },
];
