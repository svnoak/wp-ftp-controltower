<?php

function userInputRefusalMessage(callable $action): string
{
    try {
        $action();
    } catch (UserStoreException $error) {
        return $error->getMessage();
    }
    throw new Exception('expected a UserStoreException');
}

return [
    'a login over 60 characters is refused' => function () {
        $message = userInputRefusalMessage(fn() => UserInput::validate(str_repeat('a', 61), 'editor@example.org'));
        assertSameValue('The login must have 1 to 60 letters, digits, spaces, or the characters _ . @ -. It cannot start or end with a space.', $message);
    },
    'a bad email is refused' => function () {
        $message = userInputRefusalMessage(fn() => UserInput::validate('editor', 'not-an-email'));
        assertSameValue('The email address is not valid.', $message);
    },
    'a valid login and email pass' => function () {
        assertSameValue(null, UserInput::validate('editor_one', 'editor@example.org'));
    },
];
