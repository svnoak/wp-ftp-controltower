<?php
// Responses carry standard base64 fields.

require_once __DIR__ . '/SoftwareAuthenticator.php';
require_once __DIR__ . '/WebAuthnOptions.php';

require_once __DIR__ . '/TemporaryFolder.php';

const PASSKEY_TEST_NOW = 1700000000;

function passkeyTestSetup(string $host = 'admin.example.org'): array
{
    $folder = temporaryTestFolder();
    $store = new AdminStore($folder);
    return [new PasskeyLogin($host, $store), $store, new SoftwareAuthenticator(), $folder, $host];
}

// Registers the first admin named Alice. The last element is the verified registration data.
function passkeyTestRegistered(array $o = [], string $host = 'admin.example.org'): array
{
    [$login, $store, $authenticator, $folder] = passkeyTestSetup($host);
    $registration = $login->registrationOptions('Alice');
    $data = $login->finishRegistration($authenticator->create($registration['challenge'], $host, $o), $registration['challenge'], $registration['admin_id']);
    $store->addFirstAdmin($data + ['name' => 'Alice']);
    return [$login, $store, $authenticator, $folder, $host, $data];
}

function passkeyTestRefuses(callable $action, string $label): void
{
    try {
        $action();
    } catch (PasskeyException $error) {
        assertTrueValue($error->getMessage() !== '', $label . ' message');
        return;
    }
    throw new Exception($label . ' expected a PasskeyException');
}

function passkeyTestLoginRefused(array $assertionOptions, string $label, string $host = 'admin.example.org'): void
{
    [$login, , $authenticator, , $host] = passkeyTestRegistered([], $host);
    $options = $login->loginOptions();
    $response = $authenticator->assert($options['challenge'], $host, $assertionOptions);
    passkeyTestRefuses(function () use ($login, $response, $options) {
        $login->finishLogin($response, $options['challenge']);
    }, $label);
}

function passkeyTestLogin(PasskeyLogin $login, SoftwareAuthenticator $authenticator, string $host, int $counter): void
{
    $options = $login->loginOptions();
    $login->finishLogin($authenticator->assert($options['challenge'], $host, ['counter' => $counter]), $options['challenge']);
}

return [
    'a registration and then a login succeed' => function () {
        [$login, , $authenticator, , $host] = passkeyTestRegistered();
        passkeyTestLogin($login, $authenticator, $host, 0);
        assertTrueValue(true);
    },

    'the registration options carry a 16-byte admin id, the user id and the name' => function () {
        [$login] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        assertSameValue(1, preg_match('/^[0-9a-f]{32}$/', $registration['admin_id']), 'admin id is 32 hex characters');
        $options = json_decode(json_encode($registration['options']), true);
        $key = $options['publicKey'] ?? $options;
        assertSameValue(hex2bin($registration['admin_id']), webAuthnDecodeBinary($key['user']['id']), 'user id');
        assertSameValue('Alice', $key['user']['name'], 'user name');
        assertSameValue(false, $registration['admin_id'] === $login->registrationOptions('Alice')['admin_id'], 'a new id each time');
    },

    'finishRegistration returns the passkey data and stores nothing' => function () {
        [$login, $store, $authenticator, $folder] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        $data = $login->finishRegistration($authenticator->create($registration['challenge'], 'admin.example.org'), $registration['challenge'], $registration['admin_id']);
        assertSameValue(['id', 'credential_id', 'public_key', 'counter'], array_keys($data), 'keys');
        assertSameValue($registration['admin_id'], $data['id'], 'id');
        assertSameValue(0, $data['counter'], 'counter');
        assertSameValue(false, $store->isSetUp(), 'nothing stored');
        assertSameValue(false, file_exists($folder . '/admins.php'), 'no file');
    },

    'the options require user verification and a discoverable credential' => function () {
        [$login] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        assertTrueValue(is_string($registration['challenge']), 'registration challenge is a string');
        assertTrueValue(strlen($registration['challenge']) >= 16, 'registration challenge length');
        $json = json_encode($registration['options']);
        assertContainsText('"userVerification":"required"', $json, 'registration');
        assertContainsText('"residentKey":"required"', $json, 'registration');
        $loginOptions = $login->loginOptions();
        assertTrueValue(is_string($loginOptions['challenge']), 'login challenge is a string');
        $decoded = json_decode(json_encode($loginOptions['options']), true);
        assertContainsText('required', json_encode($decoded), 'login');
        assertSameValue('required', $decoded['publicKey']['userVerification'] ?? $decoded['userVerification'] ?? null, 'login user verification');
        $allowed = $decoded['publicKey']['allowCredentials'] ?? $decoded['allowCredentials'] ?? [];
        assertSameValue([], $allowed, 'no credential ID listed');
    },

    'fails a registration with a wrong challenge' => function () {
        [$login, , $authenticator] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        $response = $authenticator->create($registration['challenge'], 'admin.example.org', ['clientChallenge' => random_bytes(32)]);
        passkeyTestRefuses(function () use ($login, $response, $registration) {
            $login->finishRegistration($response, $registration['challenge'], $registration['admin_id']);
        }, 'client challenge');
        passkeyTestRefuses(function () use ($login, $authenticator, $registration) {
            $response = $authenticator->create($registration['challenge'], 'admin.example.org');
            $login->finishRegistration($response, random_bytes(32), $registration['admin_id']);
        }, 'server challenge');
    },

    'fails a registration without user verification' => function () {
        [$login, $store, $authenticator] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        $response = $authenticator->create($registration['challenge'], 'admin.example.org', ['flags' => 0x41]);
        passkeyTestRefuses(function () use ($login, $response, $registration) {
            $login->finishRegistration($response, $registration['challenge'], $registration['admin_id']);
        }, 'no user verification');
        assertSameValue(false, $store->isSetUp(), 'nothing stored');
    },

    'fails a registration for a wrong relying party ID' => function () {
        [$login, , $authenticator] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        $response = $authenticator->create($registration['challenge'], 'admin.example.org', ['rpId' => 'example.org']);
        passkeyTestRefuses(function () use ($login, $response, $registration) {
            $login->finishRegistration($response, $registration['challenge'], $registration['admin_id']);
        }, 'relying party');
    },

    'fails a registration from the wrong origin' => function () {
        [$login, , $authenticator] = passkeyTestSetup();
        $registration = $login->registrationOptions('Alice');
        $response = $authenticator->create($registration['challenge'], 'admin.example.org', ['origin' => 'https://evil-admin.example.org']);
        passkeyTestRefuses(function () use ($login, $response, $registration) {
            $login->finishRegistration($response, $registration['challenge'], $registration['admin_id']);
        }, 'origin');
    },

    'fails a login with a wrong challenge' => function () {
        passkeyTestLoginRefused(['clientChallenge' => random_bytes(32)], 'client challenge');
        [$login, , $authenticator, , $host] = passkeyTestRegistered();
        $options = $login->loginOptions();
        $response = $authenticator->assert($options['challenge'], $host);
        passkeyTestRefuses(function () use ($login, $response) {
            $login->finishLogin($response, random_bytes(32));
        }, 'server challenge');
    },

    'fails a login without user verification' => function () {
        passkeyTestLoginRefused(['flags' => 0x01], 'no user verification');
    },

    'fails a login for a wrong relying party ID' => function () {
        passkeyTestLoginRefused(['rpId' => 'example.org'], 'relying party');
    },

    'fails a login from an origin of another host with the same ending' => function () {
        passkeyTestLoginRefused(['origin' => 'https://evil-admin.example.org'], 'origin');
    },

    'fails a login from an http origin' => function () {
        passkeyTestLoginRefused(['origin' => 'http://admin.example.org'], 'http origin');
    },

    'fails a login with a wrong signature' => function () {
        passkeyTestLoginRefused(['signKey' => SoftwareAuthenticator::newKey()], 'signature');
    },

    'fails a login with an unknown credential ID' => function () {
        passkeyTestLoginRefused(['credentialId' => random_bytes(32)], 'credential ID');
    },

    'a login returns the admin that owns the credential' => function () {
        [$login, $store, $first, , $host, $data] = passkeyTestRegistered();
        $code = $store->createInvite($data['id'], 'Bob', PASSKEY_TEST_NOW);
        $registration = $login->registrationOptions('Bob');
        $second = new SoftwareAuthenticator();
        $bob = $login->finishRegistration($second->create($registration['challenge'], $host), $registration['challenge'], $registration['admin_id']);
        $store->addFromInvite($code, $bob + ['name' => 'ignored'], PASSKEY_TEST_NOW);
        foreach ([[$first, $data['id'], 'Alice'], [$second, $bob['id'], 'Bob']] as [$authenticator, $id, $name]) {
            $options = $login->loginOptions();
            $admin = $login->finishLogin($authenticator->assert($options['challenge'], $host), $options['challenge']);
            assertSameValue($id, $admin['id'], $name . ' id');
            assertSameValue($name, $admin['name'], $name . ' name');
        }
    },

    'fails on malformed input' => function () {
        [$login, , $authenticator, , $host] = passkeyTestRegistered();
        $challenge = $login->loginOptions()['challenge'];
        passkeyTestRefuses(function () use ($login, $challenge) {
            $login->finishLogin([], $challenge);
        }, 'empty login response');
        passkeyTestRefuses(function () use ($login, $challenge) {
            $login->finishLogin(['id' => '###', 'clientDataJSON' => '###', 'authenticatorData' => '###', 'signature' => '###'], $challenge);
        }, 'bad base64 login');
        passkeyTestRefuses(function () use ($login, $challenge, $authenticator, $host) {
            $response = $authenticator->assert($challenge, $host);
            $response['authenticatorData'] = base64_encode('short');
            $login->finishLogin($response, $challenge);
        }, 'short authenticator data');
        [$fresh] = passkeyTestSetup();
        $registration = $fresh->registrationOptions('Alice');
        passkeyTestRefuses(function () use ($fresh, $registration) {
            $fresh->finishRegistration([], $registration['challenge'], $registration['admin_id']);
        }, 'empty registration response');
        passkeyTestRefuses(function () use ($fresh, $registration) {
            $fresh->finishRegistration(['clientDataJSON' => '###', 'attestationObject' => '###'], $registration['challenge'], $registration['admin_id']);
        }, 'bad base64 registration');
        passkeyTestRefuses(function () use ($fresh, $registration) {
            $fresh->finishRegistration(['clientDataJSON' => base64_encode('{}'), 'attestationObject' => base64_encode("\xa3\x63fmt")], $registration['challenge'], $registration['admin_id']);
        }, 'truncated attestation');
    },

    'accepts a counter that stays 0' => function () {
        [$login, , $authenticator, , $host] = passkeyTestRegistered();
        passkeyTestLogin($login, $authenticator, $host, 0);
        passkeyTestLogin($login, $authenticator, $host, 0);
        assertTrueValue(true);
    },

    'refuses a counter that does not increase from a non-zero value' => function () {
        [$login, , $authenticator, , $host] = passkeyTestRegistered();
        passkeyTestLogin($login, $authenticator, $host, 5);
        foreach ([5, 4, 0] as $counter) {
            passkeyTestRefuses(function () use ($login, $authenticator, $host, $counter) {
                passkeyTestLogin($login, $authenticator, $host, $counter);
            }, 'counter ' . $counter);
        }
        passkeyTestLogin($login, $authenticator, $host, 6);
        assertTrueValue(true);
    },

    'stores the counter after a login' => function () {
        [$login, $store, $authenticator, , $host, $data] = passkeyTestRegistered();
        passkeyTestLogin($login, $authenticator, $host, 9);
        assertSameValue(9, $store->find($data['id'])['counter'], 'stored counter');
    },

    'the options send every binary value as =?BINARY?B?...?=' => function () {
        [$login] = passkeyTestSetup();
        $registration = json_decode(json_encode($login->registrationOptions('Alice')['options']), true);
        webAuthnAssertBinaryValues($registration, ['challenge', 'user.id'], 'registration options');
        $loginOptions = json_decode(json_encode($login->loginOptions()['options']), true);
        webAuthnAssertBinaryValues($loginOptions, ['challenge'], 'login options');
    },
];
