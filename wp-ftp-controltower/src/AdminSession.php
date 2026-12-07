<?php

class AdminSession
{
    private const IDLE_LIMIT_SECONDS = 900;
    private const LOGIN_LIMIT_SECONDS = 3600;

    private array $data;

    public function __construct(array &$data)
    {
        $this->data = &$data;
    }

    public static function cookieOptions(): array
    {
        return ['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'];
    }

    public function logIn(string $adminId, int $now): void
    {
        $this->data['admin_id'] = $adminId;
        $this->data['last_activity'] = $now;
        $this->data['logged_in_at'] = $now;
        $this->data['csrf_token'] = bin2hex(random_bytes(32));
    }

    public function isLoggedIn(int $now): bool
    {
        if (!isset($this->data['last_activity'])) {
            return false;
        }
        if ($now - $this->data['last_activity'] > self::IDLE_LIMIT_SECONDS || $now - $this->data['logged_in_at'] > self::LOGIN_LIMIT_SECONDS) {
            $this->logOut();
            return false;
        }
        $this->data['last_activity'] = $now;
        return true;
    }

    public function adminId(): ?string
    {
        return $this->data['admin_id'] ?? null;
    }

    public function logOut(): void
    {
        unset($this->data['admin_id'], $this->data['last_activity'], $this->data['logged_in_at'], $this->data['csrf_token']);
    }

    public function csrfToken(): string
    {
        $this->data['csrf_token'] ??= bin2hex(random_bytes(32));
        return $this->data['csrf_token'];
    }

    public function csrfTokenIsValid(string $token): bool
    {
        return hash_equals($this->csrfToken(), $token);
    }
}
