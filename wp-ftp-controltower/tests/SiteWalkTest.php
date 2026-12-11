<?php

require_once __DIR__ . '/TemporaryFolder.php';

function siteWalkCollect(SiteWalk $walk): array
{
    $names = [];
    $walk->onFile(function (SplFileInfo $file) use (&$names) {
        $names[] = $file->getFilename();
    });
    $walk->run();
    sort($names);
    return $names;
}

function siteWalkFile(string $path): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, "<?php\n");
}

return [
    'callbacks receive every file once' => function () {
        $root = temporaryTestFolder() . '/site';
        siteWalkFile($root . '/index.php');
        siteWalkFile($root . '/wp-content/themes/a.php');
        siteWalkFile($root . '/wp-content/plugins/b.php');
        $walk = new SiteWalk($root, new Budget());
        $first = [];
        $second = [];
        $walk->onFile(function (SplFileInfo $file) use (&$first) {
            $first[] = $file->getFilename();
        });
        $walk->onFile(function (SplFileInfo $file) use (&$second) {
            $second[] = $file->getFilename();
        });
        $walk->run();
        sort($first);
        sort($second);
        assertSameValue(['a.php', 'b.php', 'index.php'], $first, 'first callback');
        assertSameValue(['a.php', 'b.php', 'index.php'], $second, 'second callback');
        assertSameValue(false, $walk->isPartial(), 'partial');
    },

    'a later check returns partial once an earlier check used the budget' => function () {
        $root = temporaryTestFolder() . '/site';
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            siteWalkFile($root . '/' . $name . '.php');
        }
        $budget = new Budget(10, 3, function () {
            return 100;
        });
        $earlier = new SiteWalk($root, $budget);
        $seen = siteWalkCollect($earlier);
        assertSameValue(3, count($seen), 'files seen by the earlier walk');
        assertSameValue(true, $earlier->isPartial(), 'earlier walk partial');
        $later = new SiteWalk($root, $budget);
        assertSameValue([], siteWalkCollect($later), 'files seen by the later walk');
        assertSameValue(true, $later->isPartial(), 'later walk partial');
    },

    'symlink leaving the root is skipped' => function () {
        $base = temporaryTestFolder();
        siteWalkFile($base . '/outside/secret.php');
        siteWalkFile($base . '/site/inside.php');
        symlink($base . '/outside', $base . '/site/linked');
        symlink($base . '/outside/secret.php', $base . '/site/linked.php');
        $walk = new SiteWalk($base . '/site', new Budget());
        assertSameValue(['inside.php'], siteWalkCollect($walk));
        assertSameValue(false, $walk->isPartial(), 'partial');
    },

    'unreadable folder gives an unknown result and the walk continues' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $root = temporaryTestFolder() . '/site';
        siteWalkFile($root . '/good/one.php');
        siteWalkFile($root . '/locked/hidden.php');
        chmod($root . '/locked', 0000);
        try {
            $walk = new SiteWalk($root, new Budget());
            assertSameValue(['one.php'], siteWalkCollect($walk));
            assertSameValue([$root . '/locked'], $walk->unreadableFolders(), 'unreadable folders');
        } finally {
            chmod($root . '/locked', 0777);
        }
    },

    'a file that disappears during the walk is skipped' => function () {
        $root = temporaryTestFolder() . '/site';
        siteWalkFile($root . '/a.php');
        siteWalkFile($root . '/b.php');
        $walk = new SiteWalk($root, new Budget());
        $seen = [];
        $walk->onFile(function (SplFileInfo $file) {
            if ($file->getFilename() === 'a.php') {
                throw new RuntimeException('gone');
            }
        });
        $walk->onFile(function (SplFileInfo $file) use (&$seen) {
            $seen[] = $file->getFilename();
        });
        $walk->run();
        assertSameValue(['b.php'], $seen);
    },

    'the walk is partial only when it stopped with files left' => function () {
        $root = temporaryTestFolder() . '/site';
        foreach (['a', 'b', 'c'] as $name) {
            siteWalkFile($root . '/' . $name . '.php');
        }
        $exact = new SiteWalk($root, new Budget(10, 3, function () { return 100; }));
        siteWalkCollect($exact);
        assertSameValue(false, $exact->isPartial(), 'cap reached exactly');
        $short = new SiteWalk($root, new Budget(10, 2, function () { return 100; }));
        siteWalkCollect($short);
        assertSameValue(true, $short->isPartial(), 'files left');
    },

    'stops at once after the budget is exhausted' => function () {
        $root = temporaryTestFolder() . '/site';
        siteWalkFile($root . '/a/one.php');
        siteWalkFile($root . '/a/b/two.php');
        siteWalkFile($root . '/a/b/c/three.php');
        siteWalkFile($root . '/z.php');
        $walk = new SiteWalk($root, new Budget(10, 1, function () {
            return 100;
        }));
        $seenAfterExhaustion = 0;
        $exhausted = false;
        $walk->onFile(function (SplFileInfo $file) use (&$seenAfterExhaustion, &$exhausted) {
            if ($exhausted) {
                $seenAfterExhaustion++;
            }
            $exhausted = true;
        });
        $walk->run();
        assertSameValue(0, $seenAfterExhaustion, 'files reported after exhaustion');
        assertSameValue(true, $walk->isPartial(), 'walk stopped early');
    },

    'onFolder returning false skips that folder' => function () {
        $root = temporaryTestFolder() . '/site';
        siteWalkFile($root . '/skip/hidden.php');
        siteWalkFile($root . '/keep/shown.php');
        $walk = new SiteWalk($root, new Budget());
        $walk->onFolder(function (string $folder) {
            return basename($folder) !== 'skip';
        });
        assertSameValue(['shown.php'], siteWalkCollect($walk), 'files reported');
    },
];
