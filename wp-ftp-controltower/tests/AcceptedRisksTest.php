<?php

require_once __DIR__ . '/TemporaryFolder.php';

return [
    'accept then forSite returns the reason, admin and time' => function () {
        $risks = new AcceptedRisks(temporaryTestFolder());
        $risks->accept('file_permissions', 'site', 'example.com', 'Managed by the host.', 'kim', 1700000000);

        assertSameValue(
            ['file_permissions' => ['reason' => 'Managed by the host.', 'admin' => 'kim', 'time' => 1700000000, 'scope' => 'site']],
            $risks->forSite('example.com')
        );
        assertSameValue([], $risks->forSite('other.com'));
    },

    'all sites scope applies to every site' => function () {
        $risks = new AcceptedRisks(temporaryTestFolder());
        $risks->accept('core_version', 'all', 'ignored.com', 'Known issue.', 'kim', 1700000000);

        assertSameValue('all', $risks->forSite('example.com')['core_version']['scope']);
        assertSameValue('Known issue.', $risks->forSite('other.com')['core_version']['reason']);
    },

    'a site acceptance wins over an all sites one' => function () {
        $risks = new AcceptedRisks(temporaryTestFolder());
        $risks->accept('core_version', 'all', '', 'Everywhere.', 'kim', 1700000000);
        $risks->accept('core_version', 'site', 'example.com', 'Only here.', 'lee', 1700000100);

        $entry = $risks->forSite('example.com')['core_version'];
        assertSameValue('Only here.', $entry['reason']);
        assertSameValue('site', $entry['scope']);
        assertSameValue('Everywhere.', $risks->forSite('other.com')['core_version']['reason']);
    },

    'undo removes only that entry' => function () {
        $risks = new AcceptedRisks(temporaryTestFolder());
        $risks->accept('core_version', 'site', 'example.com', 'One.', 'kim', 1700000000);
        $risks->accept('core_version', 'all', '', 'Two.', 'kim', 1700000000);
        $risks->accept('file_permissions', 'site', 'example.com', 'Three.', 'kim', 1700000000);
        $risks->undo('core_version', 'site', 'example.com');

        $entries = $risks->forSite('example.com');
        assertSameValue('all', $entries['core_version']['scope']);
        assertSameValue('Three.', $entries['file_permissions']['reason']);
    },

    'accepting again replaces the reason' => function () {
        $risks = new AcceptedRisks(temporaryTestFolder());
        $risks->accept('core_version', 'site', 'example.com', 'First.', 'kim', 1700000000);
        $risks->accept('core_version', 'site', 'example.com', 'Second.', 'lee', 1700000200);

        $entries = $risks->forSite('example.com');
        assertSameValue(1, count($entries));
        assertSameValue('Second.', $entries['core_version']['reason']);
        assertSameValue('lee', $entries['core_version']['admin']);
        assertSameValue(1700000200, $entries['core_version']['time']);
    },

    'reload from the guarded file' => function () {
        $folder = temporaryTestFolder();
        (new AcceptedRisks($folder))->accept('core_version', 'site', 'example.com', 'Kept.', 'kim', 1700000000);

        assertSameValue('Kept.', (new AcceptedRisks($folder))->forSite('example.com')['core_version']['reason']);
        assertTrueValue(is_file($folder . '/accepted.php'), 'file exists');
        assertSameValue(0, strpos(file_get_contents($folder . '/accepted.php'), AdminStore::GUARD), 'guard');
    },

    'an invalid file reads as no acceptances' => function () {
        $folder = temporaryTestFolder();
        file_put_contents($folder . '/accepted.php', AdminStore::GUARD . 'not json');

        assertSameValue([], (new AcceptedRisks($folder))->forSite('example.com'));
    },

    'undo of an entry that is not accepted returns false' => function () {
        $risks = new AcceptedRisks(temporaryTestFolder());
        $risks->accept('core_version', 'site', 'example.com', 'One.', 'kim', 1700000000);
        assertSameValue(false, $risks->undo('file_permissions', 'site', 'example.com'), 'not accepted');
        assertSameValue(true, $risks->undo('core_version', 'site', 'example.com'), 'removed');
    },

    'write failure throws RuntimeException' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        $folder = temporaryTestFolder();
        chmod($folder, 0500);

        try {
            (new AcceptedRisks($folder))->accept('core_version', 'site', 'example.com', 'Nope.', 'kim', 1700000000);
            $thrown = false;
        } catch (RuntimeException $error) {
            $thrown = true;
        } finally {
            chmod($folder, 0700);
        }
        assertSameValue(true, $thrown, 'RuntimeException thrown');
    },
];
