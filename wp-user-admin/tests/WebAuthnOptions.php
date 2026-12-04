<?php

// The browser script converts only binary values of the form =?BINARY?B?base64?=.

const WEBAUTHN_BINARY_PATTERN = '/^=\?BINARY\?B\?([A-Za-z0-9+\/]+={0,2})\?=$/';

// Returns the binary values of the options by path: challenge, user.id and credential IDs.
function webAuthnBinaryValues(array $options): array
{
    $key = $options['publicKey'] ?? $options;
    $values = [];
    if (isset($key['challenge'])) {
        $values['challenge'] = $key['challenge'];
    }
    if (isset($key['user']['id'])) {
        $values['user.id'] = $key['user']['id'];
    }
    foreach (['excludeCredentials', 'allowCredentials'] as $list) {
        foreach ($key[$list] ?? [] as $index => $credential) {
            $values[$list . '.' . $index . '.id'] = $credential['id'] ?? null;
        }
    }
    return $values;
}

function webAuthnDecodeBinary($value): ?string
{
    if (!is_string($value) || preg_match(WEBAUTHN_BINARY_PATTERN, $value, $match) !== 1) {
        return null;
    }
    $binary = base64_decode($match[1], true);
    return $binary === false || $binary === '' ? null : $binary;
}

function webAuthnAssertBinaryValues(array $options, array $expectedPaths, string $label): void
{
    $values = webAuthnBinaryValues($options);
    foreach ($expectedPaths as $path) {
        assertTrueValue(array_key_exists($path, $values), $label . ' has ' . $path);
    }
    foreach ($values as $path => $value) {
        assertTrueValue(webAuthnDecodeBinary($value) !== null, $label . ' ' . $path . ' is =?BINARY?B?...?=, got ' . var_export($value, true));
    }
}
