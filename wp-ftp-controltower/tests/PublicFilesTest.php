<?php

require_once __DIR__ . '/TemporaryFolder.php';

function publicFilesWrite(string $path): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, "x\n");
}

function publicFilesSite(string $path, string $type): Site
{
    return new Site($path, basename($path), null, null, $type);
}

function publicFilesCheck(string $root, array $sites = [], string $toolFolder = ''): CheckResult
{
    return PublicFiles::check($root, $sites, $toolFolder, new Budget());
}

function publicFilesPaths(CheckResult $result): array
{
    $paths = array_map(function (array $finding) {
        return $finding['path'];
    }, $result->value()['files']);
    sort($paths);
    return $paths;
}

return [
    'each kind is flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        $expected = [
            'a.eml' => 'mail', 'a.PST' => 'mail',
            'a.zip' => 'archive', 'a.bak' => 'archive', 'a.tar.gz' => 'archive',
            'a.sql' => 'database', 'a.sqlite' => 'database',
            '.env' => 'secret', 'id_rsa' => 'secret', 'a.pem' => 'secret', 'a.key' => 'secret',
            'a.swp' => 'leftover',
            'a.docx' => 'document', 'a.csv' => 'document', 'a.pdf' => 'document',
        ];
        foreach ($expected as $name => $kind) {
            publicFilesWrite($root . '/' . $name);
            touch($root . '/' . $name, 1700000000);
        }
        $result = publicFilesCheck($root);
        assertSameValue('public_files', $result->key(), 'key');
        assertSameValue('warning', $result->status(), 'status');
        $byPath = [];
        foreach ($result->value()['files'] as $finding) {
            $byPath[$finding['path']] = $finding;
        }
        assertSameValue(count($expected), count($byPath), 'finding count');
        foreach ($expected as $name => $kind) {
            assertSameValue($kind, $byPath[$name]['kind'], $name . ' kind');
            assertSameValue(2, $byPath[$name]['size'], $name . ' size');
            assertSameValue(1700000000, $byPath[$name]['modified'], $name . ' modified');
            assertTrueValue($byPath[$name]['reason'] !== '', $name . ' reason');
            assertSameValue('public_file:' . $name . '|2|1700000000', $byPath[$name]['key'], $name . ' key');
        }
        assertSameValue(false, $result->value()['more'], 'more');
        assertSameValue([], $result->value()['unreadable'], 'unreadable');
    },

    '.git and .svn are one finding each' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/.git/config');
        publicFilesWrite($root . '/.git/objects/a.zip');
        publicFilesWrite($root . '/sub/.svn/entries');
        $result = publicFilesCheck($root);
        assertSameValue(['.git', 'sub/.svn'], publicFilesPaths($result), 'paths');
        assertSameValue('secret', $result->value()['files'][0]['kind'], 'kind');
    },

    'a file ending in ~ is flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/index.php~');
        $result = publicFilesCheck($root);
        assertSameValue(['index.php~'], publicFilesPaths($result), 'paths');
        assertSameValue('leftover', $result->value()['files'][0]['kind'], 'kind');
    },

    'system files are not flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        foreach (['Thumbs.db', 'desktop.ini', '.DS_Store'] as $name) {
            publicFilesWrite($root . '/' . $name);
        }
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'documents in media folders are not flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/wp/wp-content/uploads/a.pdf');
        publicFilesWrite($root . '/jm/images/a.pdf');
        publicFilesWrite($root . '/static/images/a.pdf');
        $sites = [
            publicFilesSite($root . '/wp', 'wordpress'),
            publicFilesSite($root . '/jm', 'joomla'),
            publicFilesSite($root . '/static', 'static'),
        ];
        assertSameValue(['static/images/a.pdf'], publicFilesPaths(publicFilesCheck($root, $sites)), 'paths');
    },

    'code folders are not scanned' => function () {
        $root = temporaryTestFolder() . '/public_html';
        foreach (['vendor', 'node_modules', 'wp/wp-content/plugins', 'wp/wp-content/themes',
                  'wp/wp-admin', 'wp/wp-includes', 'jm/libraries'] as $folder) {
            publicFilesWrite($root . '/' . $folder . '/a.zip');
        }
        $sites = [publicFilesSite($root . '/wp', 'wordpress'), publicFilesSite($root . '/jm', 'joomla')];
        $result = publicFilesCheck($root, $sites);
        assertSameValue([], publicFilesPaths($result), 'paths');
        assertSameValue('ok', $result->status(), 'status');
    },

    'backups inside a WordPress site are flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/wp/wp-content/updraft/x.zip');
        publicFilesWrite($root . '/wp/wp-config.php.bak');
        $sites = [publicFilesSite($root . '/wp', 'wordpress')];
        assertSameValue(
            ['wp/wp-config.php.bak', 'wp/wp-content/updraft/x.zip'],
            publicFilesPaths(publicFilesCheck($root, $sites)),
            'paths'
        );
    },

    'the tool folder is skipped' => function () {
        $base = temporaryTestFolder();
        $root = $base . '/public_html';
        publicFilesWrite($root . '/tool/a.zip');
        publicFilesWrite($root . '/other/a.zip');
        symlink($root, $base . '/link');
        assertSameValue(['other/a.zip'], publicFilesPaths(publicFilesCheck($root, [], $root . '/tool')), 'direct');
        assertSameValue(['other/a.zip'], publicFilesPaths(publicFilesCheck($root, [], $base . '/link/tool')), 'symlinked');
    },

    'no findings gives ok' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/index.php');
        $result = publicFilesCheck($root);
        assertSameValue('ok', $result->status(), 'status');
        assertSameValue([], $result->value()['files'], 'files');
    },

    'a Files deny in the parent hides the file' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/sub/.env');
        file_put_contents($root . '/.htaccess', "<Files \".env\">\nRequire all denied\n</Files>\n");
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a folder-wide deny hides its files' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/sub/a.sql');
        file_put_contents($root . '/sub/.htaccess', "Require all denied\n");
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a parent deny hides a nested file' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/a/b/c/x.zip');
        file_put_contents($root . '/a/.htaccess', "Deny from all\n");
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a child grant overrides a parent deny' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/a/b/x.zip');
        file_put_contents($root . '/a/.htaccess', "Deny from all\n");
        file_put_contents($root . '/a/b/.htaccess', "Require all granted\n");
        assertSameValue(['a/b/x.zip'], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a .git folder is hidden by a deny on .git' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/.git/config');
        file_put_contents($root . '/.htaccess', "<FilesMatch \"^\\.git\">\nRequire all denied\n</FilesMatch>\n");
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'each .htaccess is read once per scan' => function () {
        $root = temporaryTestFolder() . '/public_html';
        foreach (['a.zip', 'b.zip', 'c.sql'] as $name) {
            publicFilesWrite($root . '/sub/' . $name);
        }
        file_put_contents($root . '/sub/.htaccess', "# no access rules\n");
        $reads = 0;
        $reader = function (string $path) use (&$reads) {
            if (str_ends_with($path, '/sub/.htaccess')) {
                $reads++;
            }
            return file_get_contents($path);
        };
        $result = PublicFiles::check($root, [], '', new Budget(), $reader);
        assertSameValue(3, count($result->value()['files']), 'files');
        assertSameValue(1, $reads, 'reads of sub/.htaccess');
    },

    'the list keeps at most 500 files' => function () {
        $root = temporaryTestFolder() . '/public_html';
        for ($number = 1; $number <= 501; $number++) {
            publicFilesWrite($root . '/file' . $number . '.bak');
        }
        $result = publicFilesCheck($root);
        assertSameValue(500, count($result->value()['files']), 'files');
        assertSameValue(true, $result->value()['more'], 'more');
    },

    'a short list has no more flag' => function () {
        $root = temporaryTestFolder() . '/public_html';
        foreach (['a.bak', 'b.bak', 'c.bak'] as $name) {
            publicFilesWrite($root . '/' . $name);
        }
        $result = publicFilesCheck($root);
        assertSameValue(3, count($result->value()['files']), 'files');
        assertSameValue(false, $result->value()['more'], 'more');
    },

    'an exhausted budget gives a partial result' => function () {
        $root = temporaryTestFolder() . '/public_html';
        foreach (['a.bak', 'b.bak', 'c.bak'] as $name) {
            publicFilesWrite($root . '/' . $name);
        }
        $result = PublicFiles::check($root, [], '', new Budget(10, 1));
        assertSameValue(true, $result->isPartial(), 'partial');
    },

    'an unreadable folder is listed' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/locked/a.zip');
        chmod($root . '/locked', 0000);
        try {
            $result = publicFilesCheck($root);
            assertSameValue(['locked'], $result->value()['unreadable'], 'unreadable');
        } finally {
            chmod($root . '/locked', 0755);
        }
    },

    'a script calling eval is flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        $sources = [
            'a.php' => '<?php eval($_POST["x"]);',
            'b.php' => '<?php base64_decode ($data);',
            'c.php' => '<?php system("ls");',
            'd.php' => "<?php preg_replace('/x/e', 'y', \$z);",
        ];
        mkdir($root, 0777, true);
        foreach ($sources as $name => $source) {
            file_put_contents($root . '/' . $name, $source);
        }
        $result = publicFilesCheck($root);
        assertSameValue(['a.php', 'b.php', 'c.php', 'd.php'], publicFilesPaths($result), 'paths');
        foreach ($result->value()['files'] as $finding) {
            assertSameValue('script', $finding['kind'], $finding['path'] . ' kind');
        }
    },

    'method calls and longer names are not flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.php', '<?php $x->system(); Foo::exec(); ecosystem(1);');
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a plain script is not flagged' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.php', '<?php echo "hello";');
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a script inside a WordPress site is not read' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root . '/wp', 0777, true);
        file_put_contents($root . '/wp/a.php', '<?php eval($x);');
        $sites = [publicFilesSite($root . '/wp', 'wordpress')];
        assertSameValue([], publicFilesPaths(publicFilesCheck($root, $sites)), 'paths');
    },

    'a blocked script is not read' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.php', '<?php eval($x);');
        file_put_contents($root . '/.htaccess', "<Files \"a.php\">\nRequire all denied\n</Files>\n");
        $phpReads = 0;
        $reader = function (string $path) use (&$phpReads) {
            if (str_ends_with($path, '.php')) {
                $phpReads++;
            }
            return file_get_contents($path);
        };
        $result = PublicFiles::check($root, [], '', new Budget(), $reader);
        assertSameValue([], publicFilesPaths($result), 'paths');
        assertSameValue(0, $phpReads, 'reads of .php files');
    },

    'a script over 512 KB is reported as too large to check' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/big.php', '<?php ' . str_repeat('x', 512 * 1024 + 1));
        $result = publicFilesCheck($root);
        assertSameValue(['big.php'], publicFilesPaths($result), 'paths');
        $finding = $result->value()['files'][0];
        assertSameValue('script', $finding['kind'], 'kind');
        assertContainsText('too large', $finding['reason']);
    },

    'no script is read after the deadline' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/a.php', '<?php eval($x);');
        file_put_contents($root . '/.htaccess', "# no access rules\n");
        $now = 0.0;
        $phpReads = 0;
        $reader = function (string $path) use (&$now, &$phpReads) {
            if (str_ends_with($path, '.htaccess')) {
                $now = 100.0;
            }
            if (str_ends_with($path, '.php')) {
                $phpReads++;
            }
            return file_get_contents($path);
        };
        $result = PublicFiles::check($root, [], '', new Budget(10, 20000, function () use (&$now) {
            return $now;
        }), $reader);
        assertSameValue(0, $phpReads, 'reads of .php files');
        assertSameValue([], publicFilesPaths($result), 'paths');
    },

    'a symlinked folder is not followed' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/real/a.zip');
        symlink($root . '/real', $root . '/link');
        assertSameValue(['real/a.zip'], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a .git folder is hidden by a deny inside the folder' => function () {
        $root = temporaryTestFolder() . '/public_html';
        publicFilesWrite($root . '/.git/config');
        file_put_contents($root . '/.git/.htaccess', "Require all denied\n");
        assertSameValue([], publicFilesPaths(publicFilesCheck($root)), 'paths');
    },

    'a script over the size limit says what to do' => function () {
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/big.php', '<?php ' . str_repeat('x', 512 * 1024 + 1));
        assertContainsText('Open it and look for code you did not write.', publicFilesCheck($root)->value()['files'][0]['reason']);
    },

    'an unreadable script does not stop the scan' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $root = temporaryTestFolder() . '/public_html';
        mkdir($root, 0777, true);
        file_put_contents($root . '/locked.php', '<?php eval($x);');
        file_put_contents($root . '/open.php', '<?php eval($x);');
        chmod($root . '/locked.php', 0000);
        try {
            $result = publicFilesCheck($root);
            assertTrueValue(in_array('open.php', publicFilesPaths($result), true), 'open.php listed');
        } finally {
            chmod($root . '/locked.php', 0644);
        }
    },

    'deadlineSeconds follows the time limit' => function () {
        assertSameValue(10, PublicFiles::deadlineSeconds(0));
        assertSameValue(4, PublicFiles::deadlineSeconds(8));
        assertSameValue(10, PublicFiles::deadlineSeconds(60));
    },
];
