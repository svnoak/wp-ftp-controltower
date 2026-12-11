<?php

class UserInput
{
    public static function validate(string $login, string $email): void
    {
        if (preg_match('/^[A-Za-z0-9_.@-]([A-Za-z0-9 _.@-]{0,58}[A-Za-z0-9_.@-])?\z/', $login) !== 1) {
            throw new UserStoreException('The login must have 1 to 60 letters, digits, spaces, or the characters _ . @ -. It cannot start or end with a space.');
        }
        if (strlen($email) > 100 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserStoreException('The email address is not valid.');
        }
    }

    public static function requireBasicCharacters(string $login): void
    {
        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $login) === 1) {
            throw new UserStoreException('The login contains characters this site cannot store, such as emoji. Remove them and try again.');
        }
    }
}
