<?php

require_once __DIR__ . '/../lib/webauthn/WebAuthn.php';

use lbuchs\WebAuthn\WebAuthn;

class PasskeyLogin
{
    private string $host;
    private AdminStore $store;

    public function __construct(string $host, AdminStore $store)
    {
        $this->host = $host;
        $this->store = $store;
    }

    public function registrationOptions(string $name): array
    {
        $name = $this->store->validName($name);
        $adminId = random_bytes(16);
        $webAuthn = $this->webAuthn();
        $options = $webAuthn->getCreateArgs($adminId, $name, $name, 60, 'required', 'required');
        return ['options' => $options, 'challenge' => $webAuthn->getChallenge()->getBinaryString(), 'admin_id' => bin2hex($adminId)];
    }

    public function loginOptions(): array
    {
        $webAuthn = $this->webAuthn();
        $options = $webAuthn->getGetArgs([], 60, true, true, true, true, true, 'required');
        return ['options' => $options, 'challenge' => $webAuthn->getChallenge()->getBinaryString()];
    }

    public function finishRegistration(array $response, string $challenge, string $adminId): array
    {
        try {
            $clientDataJson = $this->decode($response, 'clientDataJSON');
            $this->checkOrigin($clientDataJson);
            $data = $this->webAuthn()->processCreate(
                $clientDataJson,
                $this->decode($response, 'attestationObject'),
                $challenge,
                true
            );
            return [
                'id' => $adminId,
                'credential_id' => base64_encode($data->credentialId),
                'public_key' => $data->credentialPublicKey,
                'counter' => (int) $data->signatureCounter,
            ];
        } catch (PasskeyException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new PasskeyException('The passkey could not be registered. Try again.');
        }
    }

    public function finishLogin(array $response, string $challenge): array
    {
        try {
            $admin = $this->store->findByCredentialId(base64_encode($this->decode($response, 'id')));
            if ($admin === null) {
                throw new PasskeyException('This passkey is not registered.');
            }
            $clientDataJson = $this->decode($response, 'clientDataJSON');
            $this->checkOrigin($clientDataJson);
            $webAuthn = $this->webAuthn();
            $webAuthn->processGet(
                $clientDataJson,
                $this->decode($response, 'authenticatorData'),
                $this->decode($response, 'signature'),
                $admin['public_key'],
                $challenge,
                $admin['counter'],
                true
            );
            $admin['counter'] = (int) $webAuthn->getSignatureCounter();
            $this->store->updateCounter($admin['id'], $admin['counter']);
            return $admin;
        } catch (PasskeyException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new PasskeyException('The login failed. Try again.');
        }
    }

    private function webAuthn(): WebAuthn
    {
        return new WebAuthn('WP FTP ControlTower',preg_replace('/:\d+$/', '', $this->host), ['none']);
    }

    private function decode(array $response, string $key): string
    {
        $value = $response[$key] ?? null;
        $binary = is_string($value) ? base64_decode($value, true) : false;
        if ($binary === false) {
            throw new PasskeyException('The passkey response is not valid.');
        }
        return $binary;
    }

    private function checkOrigin(string $clientDataJson): void
    {
        $origin = json_decode($clientDataJson)->origin ?? null;
        $allowed = ['https://' . $this->host];
        if (preg_replace('/:\d+$/', '', $this->host) === 'localhost') {
            $allowed[] = 'http://' . $this->host;
        }
        if (!in_array($origin, $allowed, true)) {
            throw new PasskeyException('The passkey response came from an unexpected address.');
        }
    }
}
