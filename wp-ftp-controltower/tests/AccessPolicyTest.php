<?php

function accessConfig(array $overrides = []): array
{
    return $overrides + [
        'host' => 'admin.example.org',
        'setup_code_hash' => hash('sha256', 'right-code'),
        'allowed_ips' => [],
    ];
}

function accessServer(array $overrides = []): array
{
    return $overrides + [
        'HTTPS' => 'on',
        'HTTP_HOST' => 'admin.example.org',
        'REMOTE_ADDR' => '203.0.113.9',
    ];
}

function assertRefused($message, string $label = ''): void
{
    if (!is_string($message) || $message === '') {
        throw new Exception(trim($label . ' expected a refusal message, got ' . var_export($message, true)));
    }
}

return [
    'allows a valid request' => function () {
        assertSameValue(null, AccessPolicy::refusal(accessConfig(), accessServer()));
    },

    'refuses a missing config' => function () {
        assertRefused(AccessPolicy::refusal(null, accessServer()));
    },

    'refuses a config without a host' => function () {
        $config = accessConfig();
        unset($config['host']);
        assertRefused(AccessPolicy::refusal($config, accessServer()));
    },

    'refuses a config with an invalid setup code hash' => function () {
        assertRefused(AccessPolicy::refusal(accessConfig(['setup_code_hash' => 'abc']), accessServer()), 'short');
        assertRefused(AccessPolicy::refusal(accessConfig(['setup_code_hash' => str_repeat('z', 64)]), accessServer()), 'not hex');
        $config = accessConfig();
        unset($config['setup_code_hash']);
        assertRefused(AccessPolicy::refusal($config, accessServer()), 'missing');
    },

    'refuses a request without HTTPS' => function () {
        $server = accessServer();
        unset($server['HTTPS']);
        assertRefused(AccessPolicy::refusal(accessConfig(), $server), 'absent');
        assertRefused(AccessPolicy::refusal(accessConfig(), accessServer(['HTTPS' => 'off'])), 'off');
    },

    'ignores X-Forwarded-Proto' => function () {
        $server = accessServer(['HTTP_X_FORWARDED_PROTO' => 'https']);
        unset($server['HTTPS']);
        assertRefused(AccessPolicy::refusal(accessConfig(), $server));
    },

    'allows plain http for a localhost host' => function () {
        $server = accessServer(['HTTP_HOST' => 'localhost']);
        unset($server['HTTPS']);
        assertSameValue(null, AccessPolicy::refusal(accessConfig(['host' => 'localhost']), $server), 'no port');
        $server = accessServer(['HTTP_HOST' => 'localhost:8080']);
        unset($server['HTTPS']);
        assertSameValue(null, AccessPolicy::refusal(accessConfig(['host' => 'localhost:8080']), $server), 'with port');
    },

    'refuses plain http for another host' => function () {
        $server = accessServer(['HTTP_HOST' => '127.0.0.1']);
        unset($server['HTTPS']);
        assertRefused(AccessPolicy::refusal(accessConfig(['host' => '127.0.0.1']), $server));
    },

    'refuses a host that differs from the configured host' => function () {
        foreach (['example.org', 'other.example.org', 'evil-admin.example.org', 'admin.example.org.evil.test', 'admin.example.org:8443'] as $host) {
            assertRefused(AccessPolicy::refusal(accessConfig(), accessServer(['HTTP_HOST' => $host])), $host);
        }
    },

    'refuses a request without a host' => function () {
        $server = accessServer();
        unset($server['HTTP_HOST']);
        assertRefused(AccessPolicy::refusal(accessConfig(), $server));
    },

    'allows the configured host with a port' => function () {
        $config = accessConfig(['host' => 'admin.example.org:8443']);
        assertSameValue(null, AccessPolicy::refusal($config, accessServer(['HTTP_HOST' => 'admin.example.org:8443'])));
    },

    'refuses another address and shows it' => function () {
        $config = accessConfig(['allowed_ips' => ['198.51.100.7']]);
        $message = AccessPolicy::refusal($config, accessServer(['REMOTE_ADDR' => '203.0.113.9']));
        assertRefused($message);
        assertContainsText('203.0.113.9', $message);
    },

    'allows a listed address' => function () {
        $config = accessConfig(['allowed_ips' => ['198.51.100.7', '203.0.113.9']]);
        assertSameValue(null, AccessPolicy::refusal($config, accessServer()));
    },

    'ignores X-Forwarded-For' => function () {
        $config = accessConfig(['allowed_ips' => ['198.51.100.7']]);
        $server = accessServer(['HTTP_X_FORWARDED_FOR' => '198.51.100.7']);
        assertRefused(AccessPolicy::refusal($config, $server));
    },

    'accepts only the right setup code' => function () {
        assertTrueValue(AccessPolicy::setupCodeIsValid(accessConfig(), 'right-code'));
        assertSameValue(false, AccessPolicy::setupCodeIsValid(accessConfig(), 'wrong-code'), 'wrong');
        assertSameValue(false, AccessPolicy::setupCodeIsValid(accessConfig(), ''), 'empty');
        assertSameValue(false, AccessPolicy::setupCodeIsValid(accessConfig(), hash('sha256', 'right-code')), 'the hash');
    },

    'sends Strict-Transport-Security for a host other than localhost' => function () {
        foreach (['admin.example.org', 'admin.example.org:8443'] as $host) {
            $value = AccessPolicy::strictTransportSecurity($host);
            assertSameValue(1, preg_match('/^max-age=(\d+)/', (string) $value, $match), $host . ' value ' . var_export($value, true));
            assertTrueValue((int) $match[1] >= 15552000, $host . ' lasts at least 180 days');
        }
    },

    'sends no Strict-Transport-Security for localhost' => function () {
        assertSameValue(null, AccessPolicy::strictTransportSecurity('localhost'), 'no port');
        assertSameValue(null, AccessPolicy::strictTransportSecurity('localhost:8080'), 'with port');
    },
];
