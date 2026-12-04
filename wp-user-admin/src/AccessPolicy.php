<?php

class AccessPolicy
{
    public static function refusal(?array $config, array $server): ?string
    {
        $host = $config['host'] ?? null;
        $hash = $config['setup_code_hash'] ?? null;
        if (!is_string($host) || $host === '' || !is_string($hash) || !preg_match('/^[0-9a-f]{64}$/i', $hash)) {
            return 'The tool is not set up. Ask the server administrator to create the configuration.';
        }

        $https = isset($server['HTTPS']) && $server['HTTPS'] !== '' && strtolower((string) $server['HTTPS']) !== 'off';
        if (!$https && !self::isLocalhost($host)) {
            return 'Open this tool over a secure HTTPS connection.';
        }

        if (($server['HTTP_HOST'] ?? null) !== $host) {
            return 'This address is not allowed to open the tool.';
        }

        $allowedAddresses = $config['allowed_ips'] ?? [];
        $address = (string) ($server['REMOTE_ADDR'] ?? '');
        if ($allowedAddresses !== [] && !in_array($address, $allowedAddresses, true)) {
            return 'Your IP address (' . $address . ') is not allowed to open this tool.';
        }

        return null;
    }

    public static function strictTransportSecurity(string $host): ?string
    {
        return self::isLocalhost($host) ? null : 'max-age=31536000';
    }

    public static function setupCodeIsValid(array $config, string $code): bool
    {
        return hash_equals(strtolower($config['setup_code_hash']), hash('sha256', $code));
    }

    private static function isLocalhost(string $host): bool
    {
        return $host === 'localhost' || preg_match('/^localhost:\d+$/', $host) === 1;
    }
}
