<?php

require_once __DIR__ . '/TemporaryFolder.php';

function resultStoreSampleResults(): array
{
    return [
        new CheckResult('file_permissions', 'warning', ['checked' => 500], 'Some folders are writable by everyone.', true),
        new CheckResult('core_version', 'ok', '6.5', 'WordPress is up to date.'),
    ];
}

function resultStoreFile(string $folder, string $name): string
{
    return $folder . '/results/' . hash('sha256', $name) . '.php';
}

return [
    'round trips a site record' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com', 1700000000, 12, 'One check failed.', ['ok' => 1, 'warning' => 1], resultStoreSampleResults());

        $record = $store->site('example.com');
        assertSameValue('example.com', $record['name']);
        assertSameValue(1700000000, $record['checked_at']);
        assertSameValue(12, $record['users']);
        assertSameValue('One check failed.', $record['problem']);
        assertSameValue(['ok' => 1, 'warning' => 1], $record['summary']);
        assertSameValue(2, count($record['results']));
        $first = $record['results'][0];
        assertTrueValue($first instanceof CheckResult, 'result type');
        assertSameValue('file_permissions', $first->key());
        assertSameValue('warning', $first->status());
        assertSameValue(['checked' => 500], $first->value());
        assertSameValue('Some folders are writable by everyone.', $first->message());
        assertSameValue(true, $first->isPartial());
        assertSameValue(false, $record['results'][1]->isPartial());
    },

    'file starts with the guard and has mode 0600' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com', 1700000000, null, null, [], []);

        $path = resultStoreFile($folder, 'example.com');
        assertTrueValue(is_file($path), 'file exists');
        assertSameValue(0, strpos(file_get_contents($path), AdminStore::GUARD), 'guard');
        assertSameValue('0600', substr(sprintf('%o', fileperms($path)), -4));
    },

    'results folder mode is 0700' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com', 1700000000, null, null, [], []);

        assertSameValue('0700', substr(sprintf('%o', fileperms($folder . '/results')), -4));
    },

    'missing file returns null' => function () {
        $store = new ResultStore(temporaryTestFolder());
        assertSameValue(null, $store->site('example.com'));
        assertSameValue(null, $store->account());
    },

    'name mismatch returns null' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com', 1700000000, null, null, [], []);
        copy(resultStoreFile($folder, 'example.com'), resultStoreFile($folder, 'other.com'));

        assertSameValue(null, $store->site('other.com'));
    },

    'unknown format version returns null' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com', 1700000000, null, null, [], []);
        $path = resultStoreFile($folder, 'example.com');
        $data = json_decode(substr(file_get_contents($path), strlen(AdminStore::GUARD)), true);
        $data['version'] = 2;
        file_put_contents($path, AdminStore::GUARD . json_encode($data));

        assertSameValue(null, $store->site('example.com'));
    },

    'a site name with a slash gets its own file' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com/blog', 1700000000, 3, null, [], []);

        assertTrueValue(is_file(resultStoreFile($folder, 'example.com/blog')), 'file exists');
        assertSameValue(3, $store->site('example.com/blog')['users']);
        assertSameValue(null, $store->site('example.com'));
    },

    'account record round trips' => function () {
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveAccount(1700000500, resultStoreSampleResults());

        assertTrueValue(is_file($folder . '/results/account.php'), 'file exists');
        $record = $store->account();
        assertSameValue(1700000500, $record['checked_at']);
        assertSameValue(2, count($record['results']));
        assertSameValue('core_version', $record['results'][1]->key());
    },

    'failed write throws RuntimeException' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $folder = temporaryTestFolder();
        $store = new ResultStore($folder);
        $store->saveSite('example.com', 1700000000, null, null, [], []);
        chmod($folder . '/results', 0500);

        try {
            $store->saveSite('example.com', 1700000001, null, null, [], []);
            $thrown = false;
        } catch (RuntimeException $error) {
            $thrown = true;
        } finally {
            chmod($folder . '/results', 0700);
        }
        assertSameValue(true, $thrown, 'RuntimeException thrown');
        assertSameValue([], glob($folder . '/results/tmp*'), 'no temporary file remains');
    },
];
