<?php

// Responses carry standard base64 fields. The software authenticator makes "none" attestations.

class SoftwareAuthenticator
{
    public $key;
    public string $credentialId;

    public function __construct()
    {
        $this->key = self::newKey();
        $this->credentialId = random_bytes(32);
    }

    public static function newKey()
    {
        return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    }

    public static function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private static function cborBytes(string $bytes): string
    {
        return "\x59" . pack('n', strlen($bytes)) . $bytes;
    }

    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->key)['ec'];
        $x = str_pad($details['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['y'], 32, "\0", STR_PAD_LEFT);
        return "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y;
    }

    public function create(string $challenge, string $host, array $o = []): array
    {
        $rpId = $o['rpId'] ?? preg_replace('/:\d+$/', '', $host);
        $credentialId = $o['credentialId'] ?? $this->credentialId;
        $authData = hash('sha256', $rpId, true)
            . chr($o['flags'] ?? 0x45)
            . pack('N', $o['counter'] ?? 0)
            . str_repeat("\0", 16)
            . pack('n', strlen($credentialId)) . $credentialId
            . $this->coseKey();
        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => self::base64Url($o['clientChallenge'] ?? $challenge),
            'origin' => $o['origin'] ?? 'https://' . $host,
        ]);
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData" . self::cborBytes($authData);
        return [
            'clientDataJSON' => base64_encode($clientData),
            'attestationObject' => base64_encode($attestation),
        ];
    }

    public function assert(string $challenge, string $host, array $o = []): array
    {
        $rpId = $o['rpId'] ?? preg_replace('/:\d+$/', '', $host);
        $authData = hash('sha256', $rpId, true) . chr($o['flags'] ?? 0x05) . pack('N', $o['counter'] ?? 0);
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => self::base64Url($o['clientChallenge'] ?? $challenge),
            'origin' => $o['origin'] ?? 'https://' . $host,
        ]);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $o['signKey'] ?? $this->key, OPENSSL_ALGO_SHA256);
        return [
            'id' => base64_encode($o['credentialId'] ?? $this->credentialId),
            'clientDataJSON' => base64_encode($clientData),
            'authenticatorData' => base64_encode($authData),
            'signature' => base64_encode($signature),
        ];
    }
}
