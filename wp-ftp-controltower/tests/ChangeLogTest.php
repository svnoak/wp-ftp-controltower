<?php

require_once __DIR__ . '/TemporaryFolder.php';

return [
    'append writes the guard line once, then one JSON line per entry, with mode 0600' => function () {
        $path = temporaryTestFolder() . '/data/changes.log.php';
        $log = new ChangeLog($path);
        $log->append(100, 'Alice', 'plugin updated', 'example.org', 'editor');
        $log->append(200, 'Bob', 'admin removed');
        $lines = explode("\n", rtrim(file_get_contents($path), "\n"));
        assertSameValue(rtrim(AdminStore::GUARD, "\n"), $lines[0], 'guard line');
        assertSameValue(3, count($lines), 'line count');
        assertTrueValue(is_array(json_decode($lines[1], true)) && is_array(json_decode($lines[2], true)), 'JSON lines');
        assertSameValue(0600, fileperms($path) & 0777, 'mode');
    },

    'newest returns entries newest first up to the limit' => function () {
        $log = new ChangeLog(temporaryTestFolder() . '/changes.log.php');
        $log->append(100, 'Alice', 'first', 'example.org', 'editor');
        $log->append(200, 'Bob', 'second');
        $log->append(300, 'Carol', 'third');
        assertSameValue([
            ['time' => 300, 'admin' => 'Carol', 'action' => 'third', 'site' => '', 'login' => ''],
            ['time' => 200, 'admin' => 'Bob', 'action' => 'second', 'site' => '', 'login' => ''],
        ], $log->newest(2), 'newest two');
        assertSameValue(3, count($log->newest(10)), 'limit above the entry count');
    },

    'newest skips a damaged line' => function () {
        $path = temporaryTestFolder() . '/changes.log.php';
        $log = new ChangeLog($path);
        $log->append(100, 'Alice', 'first');
        file_put_contents($path, "damaged\n", FILE_APPEND);
        $log->append(200, 'Bob', 'second');
        assertSameValue([200, 100], array_column($log->newest(10), 'time'), 'entries');
    },

    'newest is empty when the file is missing' => function () {
        $log = new ChangeLog(temporaryTestFolder() . '/missing.log.php');
        assertSameValue([], $log->newest(5));
    },

    'canWrite creates the missing folder and file and returns true' => function () {
        $path = temporaryTestFolder() . '/new/changes.log.php';
        assertSameValue(true, (new ChangeLog($path))->canWrite(), 'canWrite');
        assertSameValue(true, is_file($path), 'file exists');
        assertSameValue(AdminStore::GUARD, file_get_contents($path), 'guard only');
    },

    'canWrite returns false when the path is a folder' => function () {
        assertSameValue(false, (new ChangeLog(temporaryTestFolder()))->canWrite());
    },

    'append throws a RuntimeException when it cannot write' => function () {
        $log = new ChangeLog(temporaryTestFolder());
        try {
            @$log->append(100, 'Alice', 'plugin updated');
        } catch (RuntimeException $error) {
            assertTrueValue($error->getMessage() !== '', 'message');
            return;
        }
        throw new Exception('expected a RuntimeException');
    },

    'the change log keeps only the newest entries' => function () {
        $path = temporaryTestFolder() . '/changes.log.php';
        $log = new ChangeLog($path);
        $total = ChangeLog::MAXIMUM_ENTRIES + 5;
        for ($number = 0; $number < $total; $number++) {
            $log->append($number, 'Alice', 'a' . $number);
        }
        $lines = explode("\n", rtrim(file_get_contents($path), "\n"));
        assertSameValue(rtrim(AdminStore::GUARD, "\n"), $lines[0], 'guard line');
        assertSameValue(ChangeLog::MAXIMUM_ENTRIES, count($lines) - 1, 'entry line count');
        assertSameValue('a5', json_decode($lines[1], true)['action'], 'oldest kept entry');
        assertSameValue('a' . ($total - 1), $log->newest(1)[0]['action'], 'newest entry');
    },

    'trimming keeps the file readable by the existing reader' => function () {
        $log = new ChangeLog(temporaryTestFolder() . '/changes.log.php');
        for ($number = 0; $number < ChangeLog::MAXIMUM_ENTRIES + 5; $number++) {
            $log->append($number, 'Alice', 'a' . $number);
        }
        assertSameValue(ChangeLog::MAXIMUM_ENTRIES, count($log->newest(ChangeLog::MAXIMUM_ENTRIES + 10)), 'entries');
    },

    'append stores a detail' => function () {
        $log = new ChangeLog(temporaryTestFolder() . '/changes.log.php');
        $log->append(100, 'Alice', 'Accepted risk', 'example.org', '', 'Security keys: Known.');
        assertSameValue('Security keys: Known.', $log->newest(1)[0]['detail'] ?? null, 'detail');
    },

    'entries without a detail still read' => function () {
        $path = temporaryTestFolder() . '/changes.log.php';
        $log = new ChangeLog($path);
        $log->append(100, 'Alice', 'first');
        file_put_contents($path, json_encode(['time' => 50, 'admin' => 'Old', 'action' => 'older', 'site' => '', 'login' => '']) . "\n", FILE_APPEND);
        $log->append(200, 'Bob', 'second', '', '', 'Some detail');
        assertSameValue([200, 50, 100], array_column($log->newest(10), 'time'), 'entries');
        assertSameValue(null, $log->newest(10)[1]['detail'] ?? null, 'older entry has no detail');
    },
];
