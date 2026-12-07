<?php

return [
    'a login ends after 15 minutes without activity' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('a', 1000);
        assertTrueValue($session->isLoggedIn(1000 + 899), 'before the limit');
        $session = new AdminSession($data);
        assertSameValue(false, $session->isLoggedIn(1000 + 899 + 901), 'after the limit');
        assertSameValue(false, $session->isLoggedIn(1000 + 899 + 902), 'stays ended');
    },

    'activity extends a login' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('a', 1000);
        assertTrueValue($session->isLoggedIn(1800), 'first check');
        assertTrueValue($session->isLoggedIn(2600), 'second check');
        assertSameValue(false, $session->isLoggedIn(2600 + 901), 'after idle');
    },

    'is not logged in before a login' => function () {
        $data = [];
        $session = new AdminSession($data);
        assertSameValue(false, $session->isLoggedIn(1000));
    },

    'logOut ends the login' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('a', 1000);
        $session->logOut();
        assertSameValue(false, $session->isLoggedIn(1001));
    },

    'the CSRF token changes at login' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('a', 1000);
        $first = $session->csrfToken();
        assertTrueValue(strlen($first) >= 32, 'token length');
        assertSameValue($first, $session->csrfToken(), 'stable between logins');
        $session->logOut();
        $session->logIn('a', 2000);
        assertSameValue(false, $first === $session->csrfToken(), 'new token');
    },

    'rejects an empty or wrong CSRF token' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('a', 1000);
        assertTrueValue($session->csrfTokenIsValid($session->csrfToken()), 'right token');
        assertSameValue(false, $session->csrfTokenIsValid(''), 'empty');
        assertSameValue(false, $session->csrfTokenIsValid('wrong'), 'wrong');
    },

    'the session cookie is strict and secure' => function () {
        $options = AdminSession::cookieOptions();
        assertSameValue(true, $options['secure'], 'secure');
        assertSameValue(true, $options['httponly'], 'httponly');
        assertSameValue('Strict', $options['samesite'], 'samesite');
        assertSameValue('/', $options['path'], 'path');
        assertTrueValue(empty($options['domain']), 'no domain');
    },

    'a login ends one hour after it started, also with constant activity' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('a', 1000);
        foreach ([600, 1200, 1800, 2400, 3000, 3300] as $offset) {
            assertTrueValue($session->isLoggedIn(1000 + $offset), 'active at ' . $offset);
        }
        assertSameValue(false, $session->isLoggedIn(1000 + 3700), 'ended after one hour');
        assertSameValue(false, $session->isLoggedIn(1000 + 3701), 'stays ended');
    },

    'the session holds the admin id until logout' => function () {
        $data = [];
        $session = new AdminSession($data);
        assertSameValue(null, $session->adminId(), 'before a login');
        $session->logIn('admin-1', 1000);
        assertSameValue('admin-1', $session->adminId(), 'after a login');
        $session->logOut();
        assertSameValue(null, $session->adminId(), 'after a logout');
    },

    'the admin id is null after the login expired' => function () {
        $data = [];
        $session = new AdminSession($data);
        $session->logIn('admin-1', 1000);
        assertSameValue(false, $session->isLoggedIn(1000 + 901), 'idle limit');
        assertSameValue(null, $session->adminId(), 'after expiry');
    },
];
