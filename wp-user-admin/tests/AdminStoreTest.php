<?php

require_once __DIR__ . '/TemporaryFolder.php';

const ADMIN_TEST_NOW = 1700000000;

function adminTestAdmin(string $id, string $name, ?string $credentialId = null): array
{
    return ['id' => $id, 'name' => $name, 'credential_id' => $credentialId ?? 'credential-' . $id, 'public_key' => 'key-' . $id, 'counter' => 0];
}

function adminTestStore(): array
{
    $folder = temporaryTestFolder();
    return [new AdminStore($folder), $folder];
}

function adminTestStoreWithFirstAdmin(): array
{
    [$store, $folder] = adminTestStore();
    $store->addFirstAdmin(adminTestAdmin('a', 'Alice'));
    return [$store, $folder];
}

function adminTestStoreWithTwoAdmins(): array
{
    [$store, $folder] = adminTestStoreWithFirstAdmin();
    $code = $store->createInvite('a', 'Bob', ADMIN_TEST_NOW);
    $store->addFromInvite($code, adminTestAdmin('b', 'ignored'), ADMIN_TEST_NOW);
    return [$store, $folder];
}

function adminTestRaw(string $folder): array
{
    return json_decode(substr(file_get_contents($folder . '/admins.php'), strlen(AdminStore::GUARD)), true);
}

function adminTestRefuses(callable $action, string $label): void
{
    try {
        $action();
    } catch (PasskeyException $error) {
        assertTrueValue($error->getMessage() !== '', $label . ' message');
        return;
    }
    throw new Exception($label . ' expected a PasskeyException');
}

return [
    'isSetUp is false without admins.php and true after the first admin' => function () {
        [$store] = adminTestStore();
        assertSameValue(false, $store->isSetUp());
        $store->addFirstAdmin(adminTestAdmin('a', 'Alice'));
        assertSameValue(true, $store->isSetUp());
    },

    'admins is empty when the file is missing' => function () {
        [$store] = adminTestStore();
        assertSameValue([], $store->admins());
    },

    'the first admin is stored behind the guard line with mode 0600' => function () {
        [$store, $folder] = adminTestStoreWithFirstAdmin();
        $file = $folder . '/admins.php';
        assertSameValue(AdminStore::GUARD, substr(file_get_contents($file), 0, strlen(AdminStore::GUARD)), 'guard');
        assertSameValue(0600, fileperms($file) & 0777, 'mode');
        assertSameValue([adminTestAdmin('a', 'Alice')], $store->admins());
    },

    'addFirstAdmin refuses when admins.php exists' => function () {
        [$store] = adminTestStoreWithFirstAdmin();
        adminTestRefuses(function () use ($store) {
            $store->addFirstAdmin(adminTestAdmin('x', 'Xavier'));
        }, 'second first admin');
        assertSameValue(1, count($store->admins()), 'admin count');
    },

    'admins throws for a damaged file or a file with zero admins' => function () {
        $contents = [
            'empty' => '',
            'no guard' => '{"admins":[],"invites":[]}',
            'bad json' => AdminStore::GUARD . 'not json',
            'zero admins' => AdminStore::GUARD . '{"admins":[],"invites":[]}',
        ];
        foreach ($contents as $label => $text) {
            [$store, $folder] = adminTestStore();
            file_put_contents($folder . '/admins.php', $text);
            adminTestRefuses(function () use ($store) {
                $store->admins();
            }, $label);
            assertSameValue(true, $store->isSetUp(), $label . ' still set up');
        }
    },

    'find and findByCredentialId return the admin or null' => function () {
        [$store] = adminTestStoreWithFirstAdmin();
        assertSameValue(adminTestAdmin('a', 'Alice'), $store->find('a'), 'find');
        assertSameValue(adminTestAdmin('a', 'Alice'), $store->findByCredentialId('credential-a'), 'findByCredentialId');
        assertSameValue(null, $store->find('zzz'), 'unknown id');
        assertSameValue(null, $store->findByCredentialId('zzz'), 'unknown credential');
    },

    'createInvite returns 32 hex characters and stores only the hash, the name and the expiry' => function () {
        [$store, $folder] = adminTestStoreWithFirstAdmin();
        $code = $store->createInvite('a', 'Bob', ADMIN_TEST_NOW);
        assertSameValue(1, preg_match('/^[0-9a-f]{32}$/', $code), 'code format');
        assertSameValue(false, strpos(file_get_contents($folder . '/admins.php'), $code), 'code is not stored');
        $invites = adminTestRaw($folder)['invites'];
        assertSameValue(1, count($invites), 'invite count');
        assertSameValue(hash('sha256', $code), $invites[0]['hash'], 'hash');
        assertSameValue('Bob', $invites[0]['name'], 'name');
        assertSameValue(ADMIN_TEST_NOW + 48 * 3600, $invites[0]['expires_at'], 'expiry');
        assertTrueValue(is_string($invites[0]['id']) && $invites[0]['id'] !== '', 'invite id');
    },

    'invites lists unexpired invites without the hash' => function () {
        [$store] = adminTestStoreWithFirstAdmin();
        $store->createInvite('a', 'Bob', ADMIN_TEST_NOW);
        $store->createInvite('a', 'Carol', ADMIN_TEST_NOW - 100 * 3600);
        $invites = $store->invites(ADMIN_TEST_NOW);
        assertSameValue(1, count($invites), 'only the unexpired invite');
        assertSameValue(['id', 'name', 'expires_at'], array_keys($invites[0]), 'keys');
        assertSameValue('Bob', $invites[0]['name'], 'name');
        assertSameValue(ADMIN_TEST_NOW + 48 * 3600, $invites[0]['expires_at'], 'expiry');
    },

    'findInvite returns the invite and never writes' => function () {
        [$store, $folder] = adminTestStoreFirstWithInvite($code);
        $before = file_get_contents($folder . '/admins.php');
        $invite = $store->findInvite($code, ADMIN_TEST_NOW);
        assertSameValue(['id', 'name', 'expires_at'], array_keys($invite), 'keys');
        assertSameValue('Bob', $invite['name'], 'name');
        assertSameValue($before, file_get_contents($folder . '/admins.php'), 'file unchanged');
    },

    'findInvite gives null for an unknown, used or expired code' => function () {
        [$store] = adminTestStoreFirstWithInvite($code);
        assertSameValue(null, $store->findInvite(str_repeat('0', 32), ADMIN_TEST_NOW), 'unknown');
        assertSameValue(null, $store->findInvite($code, ADMIN_TEST_NOW + 48 * 3600 + 1), 'expired');
        $store->addFromInvite($code, adminTestAdmin('b', 'x'), ADMIN_TEST_NOW);
        assertSameValue(null, $store->findInvite($code, ADMIN_TEST_NOW), 'used');
    },

    'addFromInvite adds the admin under the invite name and deletes the invite' => function () {
        [$store, $folder] = adminTestStoreFirstWithInvite($code);
        $store->addFromInvite($code, adminTestAdmin('b', 'Other name'), ADMIN_TEST_NOW);
        assertSameValue(adminTestAdmin('b', 'Bob'), $store->find('b'), 'new admin');
        assertSameValue([], adminTestRaw($folder)['invites'], 'invites left');
    },

    'addFromInvite refuses an unknown, used, cancelled or expired code' => function () {
        [$store] = adminTestStoreFirstWithInvite($code);
        adminTestRefuses(function () use ($store) {
            $store->addFromInvite(str_repeat('0', 32), adminTestAdmin('x', 'x'), ADMIN_TEST_NOW);
        }, 'unknown');
        adminTestRefuses(function () use ($store, $code) {
            $store->addFromInvite($code, adminTestAdmin('x', 'x'), ADMIN_TEST_NOW + 48 * 3600 + 1);
        }, 'expired');
        $store->addFromInvite($code, adminTestAdmin('b', 'x'), ADMIN_TEST_NOW);
        adminTestRefuses(function () use ($store, $code) {
            $store->addFromInvite($code, adminTestAdmin('c', 'x'), ADMIN_TEST_NOW);
        }, 'used');
        $cancelledCode = $store->createInvite('a', 'Dave', ADMIN_TEST_NOW);
        $store->cancelInvite('a', $store->invites(ADMIN_TEST_NOW)[0]['id']);
        adminTestRefuses(function () use ($store, $cancelledCode) {
            $store->addFromInvite($cancelledCode, adminTestAdmin('d', 'x'), ADMIN_TEST_NOW);
        }, 'cancelled');
    },

    'addFromInvite refuses a credential id that another admin has' => function () {
        [$store] = adminTestStoreFirstWithInvite($code);
        adminTestRefuses(function () use ($store, $code) {
            $store->addFromInvite($code, adminTestAdmin('b', 'x', 'credential-a'), ADMIN_TEST_NOW);
        }, 'duplicate credential');
        assertSameValue(1, count($store->admins()), 'admin count');
    },

    'cancelInvite returns the invite name and removes the invite' => function () {
        [$store] = adminTestStoreFirstWithInvite($code);
        $inviteId = $store->invites(ADMIN_TEST_NOW)[0]['id'];
        assertSameValue('Bob', $store->cancelInvite('a', $inviteId), 'name');
        assertSameValue([], $store->invites(ADMIN_TEST_NOW), 'invites left');
    },

    'removeAdmin returns the removed name' => function () {
        [$store] = adminTestStoreWithTwoAdmins();
        assertSameValue('Bob', $store->removeAdmin('a', 'b'), 'name');
        assertSameValue(null, $store->find('b'), 'removed admin');
    },

    'removeAdmin cancels the open invites that the removed admin created' => function () {
        [$store] = adminTestStoreWithTwoAdmins();
        $store->createInvite('b', 'Carol', ADMIN_TEST_NOW);
        $store->createInvite('a', 'Dave', ADMIN_TEST_NOW);
        $store->removeAdmin('a', 'b');
        assertSameValue(['Dave'], array_column($store->invites(ADMIN_TEST_NOW), 'name'), 'invites left');
    },

    'removeAdmin refuses oneself and an unknown target' => function () {
        [$store] = adminTestStoreWithTwoAdmins();
        adminTestRefuses(function () use ($store) {
            $store->removeAdmin('a', 'a');
        }, 'oneself');
        adminTestRefuses(function () use ($store) {
            $store->removeAdmin('a', 'zzz');
        }, 'unknown target');
        assertSameValue(2, count($store->admins()), 'admin count');
    },

    'updateCounter stores the counter' => function () {
        [$store] = adminTestStoreWithFirstAdmin();
        $store->updateCounter('a', 7);
        assertSameValue(7, $store->find('a')['counter']);
    },

    'updateCounter throws for a removed admin and does not bring the admin back' => function () {
        [$store] = adminTestStoreWithTwoAdmins();
        $store->removeAdmin('a', 'b');
        adminTestRefuses(function () use ($store) {
            $store->updateCounter('b', 9);
        }, 'removed admin');
        assertSameValue(null, $store->find('b'), 'still removed');
    },

    'a removed admin can no longer create invites, cancel invites or remove admins' => function () {
        [$store, $folder] = adminTestStoreWithTwoAdmins();
        $store->createInvite('a', 'Carol', ADMIN_TEST_NOW);
        $inviteId = $store->invites(ADMIN_TEST_NOW)[0]['id'];
        $removedAdminStore = new AdminStore($folder);
        $store->removeAdmin('a', 'b');
        adminTestRefuses(function () use ($removedAdminStore) {
            $removedAdminStore->createInvite('b', 'Dave', ADMIN_TEST_NOW);
        }, 'createInvite');
        adminTestRefuses(function () use ($removedAdminStore, $inviteId) {
            $removedAdminStore->cancelInvite('b', $inviteId);
        }, 'cancelInvite');
        adminTestRefuses(function () use ($removedAdminStore) {
            $removedAdminStore->removeAdmin('b', 'a');
        }, 'removeAdmin');
        assertSameValue(['a'], array_column($store->admins(), 'id'), 'remaining admins');
    },

    'a name is trimmed and must have 1 to 60 characters without control characters' => function () {
        [$store, $folder] = adminTestStoreFirstWithInvite($code);
        $store->createInvite('a', '  Carol  ', ADMIN_TEST_NOW);
        assertSameValue(['Bob', 'Carol'], array_column(adminTestRaw($folder)['invites'], 'name'), 'trimmed');
        $store->createInvite('a', str_repeat('x', 60), ADMIN_TEST_NOW);
        foreach (['empty' => '', 'blank' => '   ', 'too long' => str_repeat('x', 61), 'control character' => "Er\x07ic", 'newline' => "Er\nic"] as $label => $name) {
            adminTestRefuses(function () use ($store, $name) {
                $store->createInvite('a', $name, ADMIN_TEST_NOW);
            }, $label);
        }
        [$other] = adminTestStore();
        adminTestRefuses(function () use ($other) {
            $other->addFirstAdmin(adminTestAdmin('a', str_repeat('x', 61)));
        }, 'first admin name');
        assertSameValue(false, $other->isSetUp(), 'nothing written');
    },

    'a name must be unique without regard to case among admins and open invites' => function () {
        [$store] = adminTestStoreFirstWithInvite($code);
        adminTestRefuses(function () use ($store) {
            $store->createInvite('a', 'ALICE', ADMIN_TEST_NOW);
        }, 'admin name');
        adminTestRefuses(function () use ($store) {
            $store->createInvite('a', 'bob', ADMIN_TEST_NOW);
        }, 'invite name');
    },

    'two store objects see each other writes because every write re-reads the file' => function () {
        [$first, $folder] = adminTestStoreWithFirstAdmin();
        $second = new AdminStore($folder);
        $first->createInvite('a', 'Bob', ADMIN_TEST_NOW);
        $second->createInvite('a', 'Carol', ADMIN_TEST_NOW);
        assertSameValue(['Bob', 'Carol'], array_column($first->invites(ADMIN_TEST_NOW), 'name'));
    },

    'a write waits while another process holds admins.lock' => function () {
        [$store, $folder] = adminTestStoreWithFirstAdmin();
        $lock = fopen($folder . '/admins.lock', 'c');
        assertTrueValue(flock($lock, LOCK_EX), 'parent lock');
        $code = 'spl_autoload_register(function ($class) { require ' . var_export(dirname(__DIR__) . '/src/', true) . ' . $class . ".php"; });'
            . '(new AdminStore(' . var_export($folder, true) . '))->createInvite("a", "Carol", ' . ADMIN_TEST_NOW . '); echo "done";';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        usleep(500000);
        assertTrueValue(proc_get_status($process)['running'], 'child waits for the lock');
        flock($lock, LOCK_UN);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);
        assertSameValue('done', $output, 'child output ' . $errors);
        assertSameValue(['Carol'], array_column($store->invites(ADMIN_TEST_NOW), 'name'), 'invite written after the lock was released');
    },
];

function adminTestStoreFirstWithInvite(&$code): array
{
    [$store, $folder] = adminTestStoreWithFirstAdmin();
    $code = $store->createInvite('a', 'Bob', ADMIN_TEST_NOW);
    return [$store, $folder];
}
