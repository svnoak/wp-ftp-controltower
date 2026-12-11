<?php

require_once __DIR__ . '/JoomlaDatabase.php';

$cases = [];

function joomlaScalar(array $fixture, string $sql): string
{
    return (string) $fixture['db']->query($sql)->fetch_row()[0];
}

function joomlaStore(array $fixture): JoomlaUserStore
{
    return JoomlaUserStore::connect($fixture['config'], $fixture['version']);
}

foreach (['3', '4', '25'] as $variant) {
    $cases["users lists groups (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [6, 2], 'Jane Doe');
        $users = joomlaStore($fixture)->users();
        assertSameValue([
            ['id' => $id, 'login' => 'jane', 'email' => 'jane@example.com', 'displayName' => 'Jane Doe', 'role' => 'Registered, Manager', 'registered' => '2024-03-05 10:20:30'],
        ], $users);
    };

    $cases["roles lists groups (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $expected = [1 => 'Public', 2 => 'Registered', 6 => 'Manager', 8 => 'Super Users'];
        if ($variant === '25') {
            $expected = [1 => 'Public', 2 => 'Registered', 3 => 'Author', 4 => 'Editor', 5 => 'Publisher', 6 => 'Manager', 7 => 'Administrator', 8 => 'Super Users'];
        }
        assertSameValue($expected, joomlaStore($fixture)->roles());
    };

    $cases["count returns the user count (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        joomlaInsertUser($fixture, 'one', 'one@example.com', [2]);
        joomlaInsertUser($fixture, 'two', 'two@example.com', [8]);
        assertSameValue(2, joomlaStore($fixture)->count());
    };

    if ($variant !== '25') {
        $cases["reset sets a password that verifies (Joomla $variant)"] = function () use ($variant) {
            $fixture = joomlaFixture($variant);
            $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
            joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
            $stored = joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id);
            assertTrueValue(password_verify('N3wPassword', $stored), 'the new password verifies');
            assertSameValue('$2y$', substr($stored, 0, 4));
        };
    }

    $cases["reset ends the user's sessions (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
        $otherId = joomlaInsertUser($fixture, 'other', 'other@example.com', [2]);
        joomlaInsertSession($fixture, 'session-jane', $id, 'jane');
        joomlaInsertSession($fixture, 'session-other', $otherId, 'other');
        joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
        assertSameValue('0', joomlaScalar($fixture, 'SELECT COUNT(*) FROM `jx_session` WHERE userid = ' . $id));
        assertSameValue('1', joomlaScalar($fixture, 'SELECT COUNT(*) FROM `jx_session` WHERE userid = ' . $otherId));
    };

    if ($variant !== '25') {
        $cases["reset removes the user's remember-me keys (Joomla $variant)"] = function () use ($variant) {
            $fixture = joomlaFixture($variant);
            $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
            joomlaInsertUser($fixture, 'other', 'other@example.com', [2]);
            joomlaInsertUserKey($fixture, 'jane', 'series-jane');
            joomlaInsertUserKey($fixture, 'other', 'series-other');
            joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
            assertSameValue('0', joomlaScalar($fixture, "SELECT COUNT(*) FROM `jx_user_keys` WHERE user_id = 'jane'"));
            assertSameValue('1', joomlaScalar($fixture, "SELECT COUNT(*) FROM `jx_user_keys` WHERE user_id = 'other'"));
        };
    }

    if ($variant !== '25') {
        $cases["reset leaves requireReset and resetCount (Joomla $variant)"] = function () use ($variant) {
            $fixture = joomlaFixture($variant);
            $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
            $fixture['db']->query('UPDATE `jx_users` SET requireReset = 1, resetCount = 3 WHERE id = ' . $id);
            joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
            assertSameValue('1,3', joomlaScalar($fixture, 'SELECT CONCAT(requireReset, \',\', resetCount) FROM `jx_users` WHERE id = ' . $id));
        };
    }

    $cases["reset of an unknown user is refused (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
        $store = joomlaStore($fixture);
        $refused = false;
        try {
            $store->resetPassword(9999, 'N3wPassword');
        } catch (UserStoreException $error) {
            $refused = true;
        }
        assertTrueValue($refused, 'an unknown user is refused');
    };

    if ($variant !== '25') {
        $cases["a failed reset keeps the old password (Joomla $variant)"] = function () use ($variant) {
            $fixture = joomlaFixture($variant);
            $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
            $before = joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id);
            $fixture['db']->query('RENAME TABLE `jx_user_keys` TO `jx_keys_moved`');
            $message = '';
            try {
                joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
            } catch (UserStoreException $error) {
                $message = $error->getMessage();
            }
            assertSameValue('The site database could not complete the request. Try again later.', $message);
            assertSameValue($before, joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id));
        };
    }

    $cases["add user creates the row (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $id = joomlaStore($fixture)->addUser('jane', 'jane@example.com', '2', 'Secret123');
        $row = $fixture['db']->query('SELECT username, email, name, block, sendEmail, params, activation, password, registerDate, lastvisitDate, lastResetTime FROM `jx_users` WHERE id = ' . $id)->fetch_assoc();
        assertSameValue('jane', $row['username']);
        assertSameValue('jane@example.com', $row['email']);
        assertSameValue('jane', $row['name']);
        assertSameValue('0', (string) $row['block']);
        assertSameValue('0', (string) $row['sendEmail']);
        assertSameValue('', $row['params']);
        assertSameValue('', $row['activation']);
        assertTrueValue(abs(time() - strtotime($row['registerDate'] . ' UTC')) < 60, 'registerDate is now');
        if ($variant !== '25') {
            assertTrueValue(password_verify('Secret123', $row['password']), 'the stored hash verifies the password');
        }
        if ($variant === '4') {
            assertSameValue(null, $row['lastvisitDate']);
            assertSameValue(null, $row['lastResetTime']);
        }
    };

    $cases["add user puts the user in one group (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $id = joomlaStore($fixture)->addUser('jane', 'jane@example.com', '2', 'Secret123');
        $groups = $fixture['db']->query('SELECT group_id FROM `jx_user_usergroup_map` WHERE user_id = ' . $id)->fetch_all(MYSQLI_NUM);
        assertSameValue([['2']], array_map(fn($row) => [(string) $row[0]], $groups));
    };

    $cases["add user stores the given name; empty uses the login (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $store = joomlaStore($fixture);
        $id = $store->addUser('jane', 'jane@example.com', '2', 'Secret123', 'Jane Doe');
        assertSameValue('Jane Doe', joomlaScalar($fixture, 'SELECT name FROM `jx_users` WHERE id = ' . $id), 'name');
        $secondId = $store->addUser('john', 'john@example.com', '2', 'Secret123', '');
        assertSameValue('john', joomlaScalar($fixture, 'SELECT name FROM `jx_users` WHERE id = ' . $secondId), 'empty name uses the login');
    };

    $refusals = [
        'refuses a duplicate username' => ['jane', 'other@example.com', '2'],
        'refuses a duplicate email' => ['other', 'jane@example.com', '2'],
        'refuses an unknown group' => ['other', 'other@example.com', '99'],
        'refuses a group that is not a number' => ['other', 'other@example.com', '2abc'],
        'refuses a bad login' => [str_repeat('a', 61), 'other@example.com', '2'],
    ];
    foreach ($refusals as $name => [$login, $email, $group]) {
        $cases["add user $name (Joomla $variant)"] = function () use ($variant, $login, $email, $group) {
            $fixture = joomlaFixture($variant);
            joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
            $store = joomlaStore($fixture);
            $refused = false;
            try {
                $store->addUser($login, $email, $group, 'Secret123');
            } catch (UserStoreException $error) {
                $refused = true;
            }
            assertTrueValue($refused, 'the user is refused');
            assertSameValue('1', joomlaScalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'));
        };
    }

    $cases["add user removes a stale group row for the new id (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $nextId = (int) joomlaScalar($fixture, 'SELECT COALESCE(MAX(id), 0) + 1 FROM `jx_users`');
        $fixture['db']->query('INSERT INTO `jx_user_usergroup_map` (user_id, group_id) VALUES (' . $nextId . ', 8)');
        $id = joomlaStore($fixture)->addUser('jane', 'jane@example.com', '2', 'Secret123');
        assertSameValue($nextId, $id);
        $groups = $fixture['db']->query('SELECT group_id FROM `jx_user_usergroup_map` WHERE user_id = ' . $id)->fetch_all(MYSQLI_NUM);
        assertSameValue([['2']], array_map(fn($row) => [(string) $row[0]], $groups));
    };

    $cases["a failed read-back of the new password says it could not be confirmed (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
        $fixture['db']->query('CREATE TRIGGER jx_keep_password BEFORE UPDATE ON `jx_users` FOR EACH ROW SET NEW.password = OLD.password');
        $message = '';
        try {
            joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
        } catch (UserStoreException $error) {
            $message = $error->getMessage();
        }
        assertSameValue('The new password could not be confirmed. Log in with it to check, or reset the password again.', $message);
    };

    $cases["a failed group insert whose cleanup also fails reports the add failure (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $store = joomlaStore($fixture);
        $fixture['db']->query('RENAME TABLE `jx_user_usergroup_map` TO `jx_map_moved`');
        $fixture['db']->query('CREATE TRIGGER jx_block_delete BEFORE DELETE ON `jx_users` FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'blocked\'');
        $message = '';
        try {
            $store->addUser('jane', 'jane@example.com', '2', 'Secret123');
        } catch (UserStoreException $error) {
            $message = $error->getMessage();
        }
        assertSameValue('The site database could not complete the request. Try again later.', $message);
    };

    $cases["a failed group insert leaves no user (Joomla $variant)"] = function () use ($variant) {
        $fixture = joomlaFixture($variant);
        $store = joomlaStore($fixture);
        $fixture['db']->query('RENAME TABLE `jx_user_usergroup_map` TO `jx_map_moved`');
        $message = '';
        try {
            $store->addUser('jane', 'jane@example.com', '2', 'Secret123');
        } catch (UserStoreException $error) {
            $message = $error->getMessage();
        }
        assertSameValue('The site database could not complete the request. Try again later.', $message);
        assertSameValue('0', joomlaScalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'));
    };
}

function joomlaMd5Verifies(string $password, string $stored): bool
{
    if (!preg_match('/^([0-9a-f]{32}):([A-Za-z0-9]{32})$/', $stored, $match)) {
        return false;
    }
    return md5($password . $match[2]) === $match[1];
}

$cases['reset on 2.5 writes a salted md5 that verifies and leaves other users intact'] = function () {
    $fixture = joomlaFixture('25');
    $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
    $otherId = joomlaInsertUser($fixture, 'other', 'other@example.com', [2]);
    joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
    $stored = joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id);
    assertTrueValue(joomlaMd5Verifies('N3wPassword', $stored), 'the stored value is md5(password . salt):salt and verifies');
    assertSameValue('old-hash-of-other', joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $otherId));
};

$cases['add user on 2.5 writes a salted md5 and inserts on the 2.5 schema'] = function () {
    $fixture = joomlaFixture('25');
    $id = joomlaStore($fixture)->addUser('jane', 'jane@example.com', '2', 'Secret123');
    $stored = joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id);
    assertTrueValue(joomlaMd5Verifies('Secret123', $stored), 'the stored value is md5(password . salt):salt and verifies');
    assertSameValue('jane|jane@example.com', joomlaScalar($fixture, 'SELECT CONCAT(username, \'|\', email) FROM `jx_users` WHERE id = ' . $id));
    assertSameValue('2', joomlaScalar($fixture, 'SELECT group_id FROM `jx_user_usergroup_map` WHERE user_id = ' . $id));
};

$cases['reset works on 2.5 without a user keys table'] = function () {
    $fixture = joomlaFixture('25');
    $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
    joomlaInsertSession($fixture, 'session-jane', $id, 'jane');
    joomlaStore($fixture)->resetPassword($id, 'N3wPassword');
    assertSameValue('0', joomlaScalar($fixture, 'SELECT COUNT(*) FROM `jx_session` WHERE userid = ' . $id));
    assertTrueValue(joomlaMd5Verifies('N3wPassword', joomlaScalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id)), 'the password is updated');
};

$cases['an unknown version refuses add and reset but lists users'] = function () {
    $fixture = joomlaFixture('4');
    $id = joomlaInsertUser($fixture, 'jane', 'jane@example.com', [2]);
    $store = JoomlaUserStore::connect($fixture['config'], null);
    $expected = 'The Joomla version of this site could not be read, so users cannot be changed. Check that the Joomla files are complete.';
    $messages = [];
    foreach ([fn() => $store->addUser('john', 'john@example.com', '2', 'Secret123'), fn() => $store->resetPassword($id, 'N3wPassword')] as $change) {
        try {
            $change();
            $messages[] = 'no exception';
        } catch (UserStoreException $error) {
            $messages[] = $error->getMessage();
        }
    }
    assertSameValue([$expected, $expected], $messages);
    assertSameValue(1, $store->count());
    assertSameValue(1, count($store->users()));
    assertSameValue(true, isset($store->roles()[2]));
};

$cases['Joomla 2.5 refuses an emoji in the name or login'] = function () {
    $fixture = joomlaFixture('25');
    $store = joomlaStore($fixture);
    foreach ([['jane😀', 'Jane'], ['jane', 'Jane 😀']] as [$login, $name]) {
        $message = '';
        try {
            $store->addUser($login, 'jane@example.com', '2', 'Secret123', $name);
        } catch (UserStoreException $error) {
            $message = $error->getMessage();
        }
        assertTrueValue($message !== '' && $message !== 'The site database could not complete the request. Try again later.', "refused before any write: $login / $name");
    }
    assertSameValue('0', joomlaScalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'));
};

return $cases;
