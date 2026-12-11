<?php

function makeTree(): string
{
    $root = sys_get_temp_dir() . '/sitefinder-' . uniqid();
    mkdir($root . '/public', 0777, true);
    return $root;
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    chmod($path, 0777);
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . '/' . $entry);
        }
    }
    rmdir($path);
}

function makeFile(string $path, string $contents = "<?php\n"): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

function siteNames(array $sites): array
{
    $names = array_map(function ($site) {
        return $site->name();
    }, $sites);
    sort($names);
    return $names;
}

function siteNamed(array $sites, string $name)
{
    foreach ($sites as $site) {
        if ($site->name() === $name) {
            return $site;
        }
    }
    throw new Exception('no site named ' . $name . ' in ' . json_encode(siteNames($sites)));
}

function withTree(callable $build, callable $check): void
{
    $root = makeTree();
    try {
        $build($root . '/public', $root);
        $check(SiteFinder::find($root . '/public'), $root . '/public');
    } finally {
        removeTree($root);
    }
}

$validConfig = "<?php\ndefine('DB_NAME','d');define('DB_USER','u');define('DB_PASSWORD','p');define('DB_HOST','localhost');\n";

return [
    'a folder is a site only with wp-load.php' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/blog/wp-load.php');
            makeFile($public . '/blog/wp-config.php', $validConfig);
            makeFile($public . '/plain/index.php');
        }, function ($sites) {
            assertSameValue(['blog'], siteNames($sites));
        });
    },

    'the public folder itself is a site' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/wp-load.php');
            makeFile($public . '/wp-config.php', $validConfig);
        }, function ($sites, $public) {
            assertSameValue(['/'], siteNames($sites));
            assertSameValue($public, rtrim(siteNamed($sites, '/')->path(), '/'));
        });
    },

    'finds sites at depth 1 and 2 but not depth 3' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            foreach (['one', 'a/two', 'a/b/three'] as $dir) {
                makeFile($public . '/' . $dir . '/wp-load.php');
                makeFile($public . '/' . $dir . '/wp-config.php', $validConfig);
            }
        }, function ($sites) {
            assertSameValue(['a/two', 'one'], siteNames($sites));
        });
    },

    'skips wp-admin, wp-content and wp-includes' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            foreach (['wp-admin', 'wp-content', 'wp-includes'] as $dir) {
                makeFile($public . '/' . $dir . '/wp-load.php');
                makeFile($public . '/' . $dir . '/wp-config.php', $validConfig);
            }
            makeFile($public . '/real/wp-load.php');
            makeFile($public . '/real/wp-config.php', $validConfig);
        }, function ($sites) {
            assertSameValue(['real'], siteNames($sites));
        });
    },

    'a site uses the parent config when the parent has no wp-settings.php' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/wp-config.php', $validConfig);
            makeFile($public . '/blog/wp-load.php');
        }, function ($sites) {
            $site = siteNamed($sites, 'blog');
            assertSameValue(null, $site->problem());
            assertTrueValue($site->config() instanceof WpConfig, 'config object');
            assertSameValue('d', $site->config()->databaseName());
        });
    },

    'a site has a problem when the parent has wp-settings.php' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/wp-config.php', $validConfig);
            makeFile($public . '/wp-settings.php');
            makeFile($public . '/blog/wp-load.php');
        }, function ($sites) {
            $site = siteNamed($sites, 'blog');
            assertSameValue(null, $site->config());
            assertContainsText('not found', $site->problem());
        });
    },

    'does not follow a symlink to a folder outside the public folder' => function () use ($validConfig) {
        withTree(function ($public, $root) use ($validConfig) {
            makeFile($root . '/outside/wp-load.php');
            makeFile($root . '/outside/wp-config.php', $validConfig);
            symlink($root . '/outside', $public . '/linked');
        }, function ($sites) {
            assertSameValue([], siteNames($sites));
        });
    },

    'lists an unreadable folder with a problem and still finds other sites' => function () use ($validConfig) {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $root = makeTree();
        $public = $root . '/public';
        try {
            makeFile($public . '/good/wp-load.php');
            makeFile($public . '/good/wp-config.php', $validConfig);
            makeFile($public . '/locked/wp-load.php');
            chmod($public . '/locked', 0000);
            $sites = SiteFinder::find($public);
            assertTrueValue(in_array('good', siteNames($sites), true), 'good site found');
            assertSameValue(null, siteNamed($sites, 'good')->problem());
            assertTrueValue(siteNamed($sites, 'locked')->problem() !== null, 'locked has a problem');
        } finally {
            chmod($public . '/locked', 0777);
            removeTree($root);
        }
    },

    'the public folder uses the config one folder above when it has no wp-settings.php' => function () use ($validConfig) {
        withTree(function ($public, $root) use ($validConfig) {
            makeFile($root . '/wp-config.php', $validConfig);
            makeFile($public . '/wp-load.php');
        }, function ($sites) {
            $site = siteNamed($sites, '/');
            assertSameValue(null, $site->problem());
            assertSameValue('d', $site->config()->databaseName());
        });
    },

    'the public folder has a problem when the folder above has wp-settings.php' => function () use ($validConfig) {
        withTree(function ($public, $root) use ($validConfig) {
            makeFile($root . '/wp-config.php', $validConfig);
            makeFile($root . '/wp-settings.php');
            makeFile($public . '/wp-load.php');
        }, function ($sites) {
            $site = siteNamed($sites, '/');
            assertSameValue(null, $site->config());
            assertContainsText('not found', $site->problem());
        });
    },

    'a configuration.php with class JConfig is a Joomla site' => function () {
        withTree(function ($public) {
            makeFile($public . '/shop/configuration.php', "<?php\nclass JConfig {\n public \$host = 'localhost';\n public \$user = 'u';\n public \$password = 'p';\n public \$db = 'joomladb';\n public \$dbprefix = 'jos_';\n}\n");
        }, function ($sites) {
            $site = siteNamed($sites, 'shop');
            assertSameValue('joomla', $site->type());
            assertSameValue(null, $site->problem());
            assertSameValue(null, $site->config());
            assertTrueValue($site->joomlaConfig() instanceof JoomlaConfig, 'joomla config object');
            assertSameValue('joomladb', $site->joomlaConfig()->databaseName());
        });
    },

    'a configuration.php without class JConfig is not a site' => function () {
        withTree(function ($public) {
            makeFile($public . '/other/configuration.php', "<?php\n\$settings = [];\n");
        }, function ($sites) {
            assertSameValue([], siteNames($sites));
        });
    },

    'a WordPress site has type wordpress' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/blog/wp-load.php');
            makeFile($public . '/blog/wp-config.php', $validConfig);
        }, function ($sites) {
            assertSameValue('wordpress', siteNamed($sites, 'blog')->type());
        });
    },

    'a Joomla site with a broken configuration carries a problem' => function () {
        withTree(function ($public) {
            makeFile($public . '/shop/configuration.php', "<?php\nclass JConfig {\n public \$host = 'localhost';\n}\n");
        }, function ($sites) {
            $site = siteNamed($sites, 'shop');
            assertSameValue('joomla', $site->type());
            assertTrueValue($site->problem() !== null, 'site has a problem');
        });
    },

    'an unreadable configuration.php gives a site with a problem' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $root = makeTree();
        $public = $root . '/public';
        try {
            makeFile($public . '/shop/configuration.php', "<?php\nclass JConfig {\n public \$db = 'd';\n}\n");
            chmod($public . '/shop/configuration.php', 0000);
            $sites = SiteFinder::find($public);
            assertTrueValue(siteNamed($sites, 'shop')->problem() !== null, 'site has a problem');
        } finally {
            chmod($public . '/shop/configuration.php', 0666);
            removeTree($root);
        }
    },

    'index.html makes a static site' => function () {
        withTree(function ($public) {
            makeFile($public . '/promo/index.html', '<html></html>');
        }, function ($sites) {
            assertSameValue(['promo'], siteNames($sites));
            assertSameValue('static', siteNamed($sites, 'promo')->type());
        });
    },

    'index.htm makes a static site' => function () {
        withTree(function ($public) {
            makeFile($public . '/promo/index.htm', '<html></html>');
        }, function ($sites) {
            assertSameValue('static', siteNamed($sites, 'promo')->type());
        });
    },

    'index.html beside wp-load.php is only a WordPress site' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/blog/wp-load.php');
            makeFile($public . '/blog/wp-config.php', $validConfig);
            makeFile($public . '/blog/index.html', '<html></html>');
        }, function ($sites) {
            assertSameValue(['blog'], siteNames($sites));
            assertSameValue('wordpress', siteNamed($sites, 'blog')->type());
        });
    },

    "Joomla's blank index.html files are not static sites" => function () {
        withTree(function ($public) {
            makeFile($public . '/shop/configuration.php', "<?php\nclass JConfig {\n public \$host = 'localhost';\n public \$user = 'u';\n public \$password = 'p';\n public \$db = 'joomladb';\n public \$dbprefix = 'jos_';\n}\n");
            makeFile($public . '/shop/administrator/index.html', '<html></html>');
            makeFile($public . '/shop/media/index.html', '<html></html>');
        }, function ($sites) {
            assertSameValue(['shop'], siteNames($sites));
        });
    },

    'a WordPress site below a static root is found' => function () use ($validConfig) {
        withTree(function ($public) use ($validConfig) {
            makeFile($public . '/index.html', '<html></html>');
            makeFile($public . '/blog/wp-load.php');
            makeFile($public . '/blog/wp-config.php', $validConfig);
        }, function ($sites) {
            assertSameValue(['/', 'blog'], siteNames($sites));
            assertSameValue('static', siteNamed($sites, '/')->type());
            assertSameValue('wordpress', siteNamed($sites, 'blog')->type());
        });
    },

    'a Joomla site below a static root is found' => function () {
        withTree(function ($public) {
            makeFile($public . '/index.html', '<html></html>');
            makeFile($public . '/shop/configuration.php', "<?php\nclass JConfig {\n public \$host = 'localhost';\n public \$user = 'u';\n public \$password = 'p';\n public \$db = 'joomladb';\n public \$dbprefix = 'jos_';\n}\n");
        }, function ($sites) {
            assertSameValue(['/', 'shop'], siteNames($sites));
            assertSameValue('joomla', siteNamed($sites, 'shop')->type());
        });
    },

    'folders inside a static site are not separate sites' => function () {
        withTree(function ($public) {
            makeFile($public . '/index.html', '<html></html>');
            makeFile($public . '/about/index.html', '<html></html>');
            makeFile($public . '/css/index.html', '<html></html>');
        }, function ($sites) {
            assertSameValue(['/'], siteNames($sites));
        });
    },

    'the root can be a static site' => function () {
        withTree(function ($public) {
            makeFile($public . '/index.html', '<html></html>');
        }, function ($sites) {
            assertSameValue('static', siteNamed($sites, '/')->type());
        });
    },

    'the tool folder is skipped' => function () {
        $root = makeTree();
        $public = $root . '/public';
        try {
            makeFile($public . '/tool/index.html', '<html></html>');
            makeFile($public . '/promo/index.html', '<html></html>');
            $sites = SiteFinder::find($public, $public . '/tool');
            assertSameValue(['promo'], siteNames($sites));
        } finally {
            removeTree($root);
        }
    },
];
