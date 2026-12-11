<?php

final class JoomlaPassword
{
    private const SALT_CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    public static function saltedMd5(string $password): string
    {
        $salt = '';
        for ($index = 0; $index < 32; $index++) {
            $salt .= self::SALT_CHARACTERS[random_int(0, strlen(self::SALT_CHARACTERS) - 1)];
        }
        return md5($password . $salt) . ':' . $salt;
    }

    public static function verifiesSaltedMd5(string $password, string $stored): bool
    {
        [$hash, $salt] = array_pad(explode(':', $stored, 2), 2, '');
        return hash_equals($hash, md5($password . $salt));
    }
}
