<?php

interface UserDirectory
{
    public function users(): array;

    public function count(): int;

    public function roles(): array;

    public function resetPassword(int $userId, string $newPassword): void;

    public function addUser(string $login, string $email, string $role, string $password, string $displayName = ''): int;
}
