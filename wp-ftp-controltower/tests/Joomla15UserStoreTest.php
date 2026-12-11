<?php

require_once __DIR__ . '/JoomlaDatabase.php';
require_once __DIR__ . '/../src/Joomla15UserStore.php';

$cases = [];

function joomla15Scalar(array $fixture, string $sql): string
{
    return (string) $fixture['db']->query($sql)->fetch_row()[0];
}

function joomla15Refused(callable $action): bool
{
    try {
        $action();
    } catch (UserStoreException $error) {
        return true;
    }
    return false;
}

$cases['users lists the group name as the role (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    joomla15InsertUser($fixture, 62, 'jane', 'jane@example.com', 19, 'Jane Doe');
    $users = Joomla15UserStore::connect($fixture['config'])->users();
    assertSameValue([
        ['id' => 62, 'login' => 'jane', 'email' => 'jane@example.com', 'displayName' => 'Jane Doe', 'role' => 'Author', 'registered' => '2024-03-05 10:20:30'],
    ], $users);
};

$cases['roles lists the assignable groups (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    assertSameValue(
        [18 => 'Registered', 19 => 'Author', 20 => 'Editor', 21 => 'Publisher', 23 => 'Manager', 24 => 'Administrator', 25 => 'Super Administrator'],
        Joomla15UserStore::connect($fixture['config'])->roles()
    );
};

$cases['add user writes the user, aro and map rows (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $id = Joomla15UserStore::connect($fixture['config'])->addUser('jane', 'jane@example.com', '20', 'Secret123', 'Jane Doe');
    $row = $fixture['db']->query('SELECT username, email, name, gid, usertype, block, activation, sendEmail, registerDate, lastvisitDate FROM `jx_users` WHERE id = ' . $id)->fetch_assoc();
    assertSameValue('jane', $row['username']);
    assertSameValue('jane@example.com', $row['email']);
    assertSameValue('20', (string) $row['gid']);
    assertSameValue('Editor', $row['usertype']);
    assertSameValue('0', (string) $row['block']);
    assertSameValue('', $row['activation']);
    assertSameValue('0', (string) $row['sendEmail']);
    assertTrueValue(abs(time() - strtotime($row['registerDate'] . ' UTC')) < 60, 'registerDate is now');
    assertSameValue('0000-00-00 00:00:00', $row['lastvisitDate']);
    $aro = $fixture['db']->query("SELECT id, name FROM `jx_core_acl_aro` WHERE section_value = 'users' AND value = '" . $id . "'")->fetch_assoc();
    assertSameValue('Jane Doe', $aro['name']);
    $map = $fixture['db']->query('SELECT group_id, section_value FROM `jx_core_acl_groups_aro_map` WHERE aro_id = ' . $aro['id'])->fetch_all(MYSQLI_NUM);
    assertSameValue([['20', '']], array_map(fn($mapRow) => [(string) $mapRow[0], $mapRow[1]], $map));
};

$cases['add user stores a salted md5 password (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $id = Joomla15UserStore::connect($fixture['config'])->addUser('jane', 'jane@example.com', '18', 'Secret123');
    $stored = joomla15Scalar($fixture, 'SELECT password FROM `jx_users` WHERE id = ' . $id);
    assertSameValue(1, preg_match('/^([0-9a-f]{32}):([0-9A-Za-z]{32})$/', $stored, $parts), 'password format');
    assertSameValue(md5('Secret123' . $parts[2]), $parts[1]);
};

$cases['reset stores a salted md5 password (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    joomla15InsertUser($fixture, 62, 'jane', 'jane@example.com', 18);
    Joomla15UserStore::connect($fixture['config'])->resetPassword(62, 'N3wPassword');
    $stored = joomla15Scalar($fixture, 'SELECT password FROM `jx_users` WHERE id = 62');
    assertSameValue(1, preg_match('/^([0-9a-f]{32}):([0-9A-Za-z]{32})$/', $stored, $parts), 'password format');
    assertSameValue(md5('N3wPassword' . $parts[2]), $parts[1]);
};

$cases['add user stores the given name; empty uses the login (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $store = Joomla15UserStore::connect($fixture['config']);
    $id = $store->addUser('jane', 'jane@example.com', '18', 'Secret123', 'Jane Doe');
    assertSameValue('Jane Doe', joomla15Scalar($fixture, 'SELECT name FROM `jx_users` WHERE id = ' . $id), 'user name');
    assertSameValue('Jane Doe', joomla15Scalar($fixture, "SELECT name FROM `jx_core_acl_aro` WHERE value = '" . $id . "'"), 'aro name');
    $secondId = $store->addUser('john', 'john@example.com', '18', 'Secret123', '');
    assertSameValue('john', joomla15Scalar($fixture, 'SELECT name FROM `jx_users` WHERE id = ' . $secondId), 'user name from login');
    assertSameValue('john', joomla15Scalar($fixture, "SELECT name FROM `jx_core_acl_aro` WHERE value = '" . $secondId . "'"), 'aro name from login');
};

$refusals = [
    'a duplicate login' => ['jane', 'other@example.com', '18'],
    'a duplicate email' => ['other', 'jane@example.com', '18'],
    'an unknown group' => ['other', 'other@example.com', '99'],
    'the ROOT group' => ['other', 'other@example.com', '17'],
    'the Public Frontend group' => ['other', 'other@example.com', '29'],
    'the Public Backend group' => ['other', 'other@example.com', '30'],
    'the USERS group' => ['other', 'other@example.com', '28'],
    'a group that is not a number' => ['other', 'other@example.com', '18abc'],
];
foreach ($refusals as $name => [$login, $email, $group]) {
    $cases["add user refuses $name (Joomla 1.5)"] = function () use ($login, $email, $group) {
        $fixture = joomlaFixture('15');
        joomla15InsertUser($fixture, 62, 'jane', 'jane@example.com', 18);
        $store = Joomla15UserStore::connect($fixture['config']);
        assertTrueValue(joomla15Refused(fn() => $store->addUser($login, $email, $group, 'Secret123')), 'the user is refused');
        assertSameValue('1', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'), 'users');
        assertSameValue('1', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_core_acl_aro`'), 'aro rows');
        assertSameValue('1', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_core_acl_groups_aro_map`'), 'map rows');
    };
}

$cases['add user refuses an emoji in the name (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $store = Joomla15UserStore::connect($fixture['config']);
    assertTrueValue(joomla15Refused(fn() => $store->addUser('jane', 'jane@example.com', '18', 'Secret123', 'Jane 😀')), 'the user is refused');
    assertSameValue('0', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'), 'users');
};

$cases['a failed map insert leaves no user and no aro row (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $store = Joomla15UserStore::connect($fixture['config']);
    $fixture['db']->query('RENAME TABLE `jx_core_acl_groups_aro_map` TO `jx_map_moved`');
    $thrown = false;
    try {
        $store->addUser('jane', 'jane@example.com', '18', 'Secret123');
    } catch (UserStoreException $error) {
        $thrown = true;
    }
    assertTrueValue($thrown, 'addUser throws');
    assertSameValue('0', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'), 'users');
    assertSameValue('0', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_core_acl_aro`'), 'aro rows');
};

$cases['add user removes a stale aro row for the new id (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $nextId = (int) joomla15Scalar($fixture, 'SELECT COALESCE(MAX(id), 0) + 1 FROM `jx_users`');
    $fixture['db']->query("INSERT INTO `jx_core_acl_aro` (section_value, value, order_value, name, hidden) VALUES ('users', '" . $nextId . "', 0, 'ghost', 0)");
    $staleAro = (int) $fixture['db']->insert_id;
    $fixture['db']->query("INSERT INTO `jx_core_acl_groups_aro_map` (group_id, section_value, aro_id) VALUES (25, '', " . $staleAro . ')');
    $id = Joomla15UserStore::connect($fixture['config'])->addUser('jane', 'jane@example.com', '18', 'Secret123');
    assertSameValue($nextId, $id);
    assertSameValue('1', joomla15Scalar($fixture, "SELECT COUNT(*) FROM `jx_core_acl_aro` WHERE section_value = 'users' AND value = '" . $id . "'"));
    assertSameValue('18', joomla15Scalar($fixture, "SELECT GROUP_CONCAT(m.group_id) FROM `jx_core_acl_groups_aro_map` m JOIN `jx_core_acl_aro` a ON a.id = m.aro_id WHERE a.section_value = 'users' AND a.value = '" . $id . "'"));
    assertSameValue('0', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_core_acl_groups_aro_map` WHERE group_id = 25'));
};

$cases['a failed map insert whose cleanup also fails reports the add failure (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $store = Joomla15UserStore::connect($fixture['config']);
    $fixture['db']->query('RENAME TABLE `jx_core_acl_groups_aro_map` TO `jx_map_moved`');
    $fixture['db']->query("CREATE TRIGGER jx_block_delete BEFORE DELETE ON `jx_core_acl_aro` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked'");
    $message = '';
    try {
        $store->addUser('jane', 'jane@example.com', '18', 'Secret123');
    } catch (UserStoreException $error) {
        $message = $error->getMessage();
    }
    assertSameValue('The site database could not complete the request. Try again later.', $message);
};

$cases['a failed read-back of the new password says it could not be confirmed (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $id = Joomla15UserStore::connect($fixture['config'])->addUser('jane', 'jane@example.com', '18', 'Secret123');
    $fixture['db']->query('CREATE TRIGGER jx_keep_password BEFORE UPDATE ON `jx_users` FOR EACH ROW SET NEW.password = OLD.password');
    $message = '';
    try {
        Joomla15UserStore::connect($fixture['config'])->resetPassword($id, 'N3wPassword');
    } catch (UserStoreException $error) {
        $message = $error->getMessage();
    }
    assertSameValue('The new password could not be confirmed. Log in with it to check, or reset the password again.', $message);
};

$cases['a failed aro insert leaves no user (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    $store = Joomla15UserStore::connect($fixture['config']);
    $fixture['db']->query('RENAME TABLE `jx_core_acl_aro` TO `jx_aro_moved`');
    $thrown = false;
    try {
        $store->addUser('jane', 'jane@example.com', '18', 'Secret123');
    } catch (UserStoreException $error) {
        $thrown = true;
    }
    assertTrueValue($thrown, 'addUser throws');
    assertSameValue('0', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_users`'), 'users');
};

$cases["reset ends the user's sessions (Joomla 1.5)"] = function () {
    $fixture = joomlaFixture('15');
    joomla15InsertUser($fixture, 62, 'jane', 'jane@example.com', 18);
    joomla15InsertUser($fixture, 63, 'other', 'other@example.com', 18);
    joomla15InsertSession($fixture, 'session-jane', 62, 'jane');
    joomla15InsertSession($fixture, 'session-other', 63, 'other');
    Joomla15UserStore::connect($fixture['config'])->resetPassword(62, 'N3wPassword');
    assertSameValue('0', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_session` WHERE userid = 62'));
    assertSameValue('1', joomla15Scalar($fixture, 'SELECT COUNT(*) FROM `jx_session` WHERE userid = 63'));
};

$cases['reset of an unknown user is refused (Joomla 1.5)'] = function () {
    $fixture = joomlaFixture('15');
    joomla15InsertUser($fixture, 62, 'jane', 'jane@example.com', 18);
    $store = Joomla15UserStore::connect($fixture['config']);
    assertTrueValue(joomla15Refused(fn() => $store->resetPassword(9999, 'N3wPassword')), 'an unknown user is refused');
};

return $cases;
