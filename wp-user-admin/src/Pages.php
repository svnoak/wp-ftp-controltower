<?php

class Pages
{
    public static function refusal(string $message): string
    {
        return self::document('Not available', '<p>' . self::e($message) . '</p>', null, null);
    }

    public static function setup(string $token): string
    {
        $body = '<p class="muted">No administrator exists yet. Enter your name and the setup code from the server administrator to register your passkey.</p>'
            . '<form id="register-form">'
            . '<div class="field"><label for="admin-name">Your name</label>'
            . '<input id="admin-name" name="name" autocomplete="name" required></div>'
            . '<div class="field"><label for="setup-code">Setup code</label>'
            . '<input id="setup-code" name="setup_code" type="password" autocomplete="off" required></div>'
            . '<button class="primary" type="submit">Register a passkey</button>'
            . '</form><p id="passkey-message" role="alert"></p>';
        return self::document('Set up', $body, $token, null, ['passkey.js']);
    }

    public static function login(string $token): string
    {
        $body = '<form id="login-form"><button class="primary" type="submit">Log in with your passkey</button></form>'
            . '<p id="passkey-message" role="alert"></p>'
            . '<details class="join"><summary>' . self::icon('chevron-right') . 'I have an invitation code</summary>'
            . '<form id="join-form">'
            . '<div class="field"><label for="join-code">Invitation code</label>'
            . '<input id="join-code" name="invite_code" type="password" autocomplete="off" required></div>'
            . '<button type="submit">Register your passkey</button>'
            . '</form></details>';
        return self::document('Log in', $body, $token, null, ['passkey.js']);
    }

    public static function siteList(array $sites, string $token): string
    {
        if ($sites === []) {
            return self::document('Sites', self::emptyState('globe', 'No WordPress site was found. Put a site in the folder that holds this tool, or in a folder up to two levels below it, and reload this page.'), $token, 'Sites');
        }
        $items = '';
        foreach ($sites as $site) {
            $problem = $site->problem();
            $items .= '<li class="strip" data-state="' . ($problem === null ? 'ok' : 'problem') . '">'
                . '<a href="?site=' . self::e(rawurlencode($site->name())) . '">' . self::avatar($site->name(), 'avatar')
                . '<span class="site-text"><span class="site-name">' . self::e($site->name()) . '</span>'
                . ($problem === null ? '' : '<span class="site-problem">' . self::e($problem) . '</span>'
                    . '<span class="badge warning">' . self::icon('alert') . 'Needs attention</span>') . '</span>'
                . ($problem === null ? '<span class="manage">Manage users' . self::icon('chevron-right') . '</span>' : '')
                . '</a></li>';
        }
        $count = '<span class="count" data-filter-count>' . count($sites) . (count($sites) === 1 ? ' site' : ' sites') . '</span>';
        $body = '<ul class="card site-list" data-filter data-filter-label="Search sites" data-filter-empty="No site matches your search.">' . $items . '</ul>';
        return self::document('Sites', $body, $token, 'Sites', ['filter.js'], null, $count . '<div data-filter-slot></div>');
    }

    public static function admins(array $admins, array $invites, string $ownId, string $token): string
    {
        $adminRows = '';
        foreach ($admins as $admin) {
            $adminRows .= '<li><span class="person">' . self::avatar($admin['name'], 'avatar round') . '<strong>' . self::e($admin['name']) . '</strong>'
                . ($admin['id'] === $ownId ? '<span class="badge accent">You</span>' : '') . '</span>'
                . ($admin['id'] === $ownId ? '' : '<a class="danger" href="?page=admins&amp;remove=' . self::e($admin['id']) . '">Remove</a>') . '</li>';
        }
        $inviteRows = '';
        foreach ($invites as $invite) {
            $inviteRows .= '<li><span class="person-text"><strong>' . self::e($invite['name']) . '</strong><span class="muted">Expires ' . self::utc($invite['expires_at']) . '</span></span>'
                . '<form method="post">' . self::hidden('action', 'cancel-invite') . self::hidden('invite_id', $invite['id'])
                . self::hidden('csrf_token', $token) . '<button type="submit">Cancel invitation</button></form></li>';
        }
        $body = '<section class="card table-card"><h2 class="visually-hidden">Administrators</h2><ul class="rows">' . $adminRows . '</ul></section>'
            . '<div id="open-invitations"><section class="card"><h2>Open invitations</h2>'
            . ($inviteRows === '' ? '<p class="muted">No invitation is open.</p>' : '<ul class="rows">' . $inviteRows . '</ul>')
            . '</section></div>'
            . '<section class="card"><h2>Invite an administrator</h2>'
            . '<form id="invite-form" class="inline-form"><div class="field"><label for="invite-name">Name</label>'
            . '<input id="invite-name" name="name" autocomplete="off" required></div>'
            . '<button class="primary" type="submit">Create invitation</button></form>'
            . '<p id="passkey-message" role="alert"></p>'
            . '<div id="invite-result" hidden><p>Invitation code:</p><p class="password" data-copy><code id="invite-code"></code></p>'
            . '<p class="muted">The code works once within 48 hours. The person enters it on the login page. This page shows the code once.</p></div></section>';
        return self::document('Administrators', $body, $token, 'Administrators', ['copy.js', 'passkey.js']);
    }

    public static function removeConfirmation(array $admin, string $token): string
    {
        $body = '<p>Remove the administrator <strong>' . self::e($admin['name']) . '</strong>? The person loses access at once. The open invitations of the person are cancelled too.</p>'
            . '<form method="post">' . self::hidden('action', 'remove-admin') . self::hidden('admin_id', $admin['id'])
            . self::hidden('csrf_token', $token)
            . '<div class="actions"><a class="secondary" href="?page=admins">Cancel</a><button class="danger" type="submit">Remove</button></div></form>';
        return self::document('Remove administrator', $body, $token, 'Administrators', [], null, '', 'alert');
    }

    public static function changeLog(array $entries, string $token): string
    {
        $rows = '';
        foreach ($entries as $entry) {
            $rows .= '<tr><td data-label="Time">' . gmdate('Y-m-d H:i', $entry['time']) . '</td><td data-label="Administrator">' . self::e($entry['admin'])
                . '</td><td data-label="Action"><span class="badge">' . self::e($entry['action']) . '</span></td><td data-label="Site">' . self::e($entry['site'])
                . '</td><td data-label="User">' . self::e($entry['login']) . '</td></tr>';
        }
        $body = $rows === ''
            ? self::emptyState('clock', 'The change log is empty.')
            : '<div class="card table-card"><table class="log"><thead><tr><th>Time (UTC)</th><th>Administrator</th><th>Action</th><th>Site</th><th>User</th></tr></thead><tbody>'
                . $rows . '</tbody></table></div>';
        return self::document('Change log', $body, $token, 'Change log');
    }

    private static function utc(int $time): string
    {
        return gmdate('Y-m-d H:i', $time) . ' UTC';
    }

    public static function users(string $siteName, array $users, array $roles, string $token, ?string $error, array $values): string
    {
        $rows = '';
        foreach ($users as $user) {
            $rows .= '<tr><td data-label="Name"><span class="person">' . self::avatar((string) $user['displayName'], 'avatar round') . '<strong>' . self::e((string) $user['displayName']) . '</strong></span></td>'
                . '<td data-label="Login">' . self::e($user['login']) . '</td>'
                . '<td data-label="Email">' . self::e($user['email']) . '</td><td data-label="Role"><span class="badge">' . self::e($user['role'])
                . '</span></td><td class="action"><a class="secondary small" href="?site=' . self::e(rawurlencode($siteName)) . '&amp;reset=' . $user['id'] . '">Reset password<span class="visually-hidden"> for '
                . self::e($user['login']) . '</span></a></td></tr>';
        }
        $options = array_key_exists($values['role'], $roles) ? '' : '<option value=""></option>';
        foreach ($roles as $slug => $name) {
            $options .= '<option value="' . self::e($slug) . '"' . ((string) $slug === $values['role'] ? ' selected' : '') . '>' . self::e($name) . '</option>';
        }
        $list = $rows === ''
            ? self::emptyState('users', 'This site has no users. Use the form below to add one.')
            : '<div class="toolbar"><span class="count" data-filter-count>' . count($users) . (count($users) === 1 ? ' user' : ' users') . '</span><div data-filter-slot></div></div>'
                . '<div class="card table-card"><table class="users"><thead><tr><th>Name</th><th>Login</th><th>Email</th><th>Role</th><th><span class="visually-hidden">Actions</span></th></tr></thead>'
                . '<tbody data-filter data-filter-label="Search users" data-filter-empty="No user matches your search.">' . $rows . '</tbody></table></div>';
        $body = $list
            . '<section class="card" id="add-user"><h2>Add a user</h2><p class="muted">The tool shows the password once. It sends no email.</p>'
            . '<form method="post">' . self::hidden('action', 'add-user') . self::hidden('site', $siteName) . self::hidden('csrf_token', $token)
            . ($error === null ? '' : '<p class="error" role="alert">' . self::e($error) . '</p>')
            . '<div class="fields">'
            . '<div class="field"><label for="login">Login</label><input id="login" name="login" value="' . self::e($values['login']) . '" required></div>'
            . '<div class="field"><label for="email">Email</label><input id="email" name="email" type="email" value="' . self::e($values['email']) . '" required></div>'
            . '<div class="field"><label for="role">Role</label><div class="select"><select id="role" name="role" required>' . $options . '</select>' . self::icon('chevron-right') . '</div></div>'
            . '</div><div class="actions"><button class="primary" type="submit">Add user</button></div></form></section>';
        $head = '<a class="primary" href="#add-user">' . self::icon('plus') . 'Add user</a>';
        return self::document($siteName, $body, $token, 'Sites', $rows === '' ? [] : ['filter.js'], ['./', 'All sites'], self::avatar($siteName, 'avatar large') . $head);
    }

    public static function resetConfirmation(string $siteName, array $user, string $token): string
    {
        $body = '<p>Reset the password of <strong>' . self::e($user['login']) . '</strong> on <strong>' . self::e($siteName)
            . '</strong>? The old password stops working and the user is logged out of the site.</p>'
            . '<form method="post">' . self::hidden('action', 'reset-password') . self::hidden('site', $siteName)
            . self::hidden('user', (string) $user['id']) . self::hidden('csrf_token', $token)
            . '<div class="actions"><a class="secondary" href="?site=' . self::e(rawurlencode($siteName)) . '">Cancel</a>'
            . '<button class="primary" type="submit">Reset password</button></div></form>';
        return self::document('Reset password', $body, $token, 'Sites', [], null, '', 'key');
    }

    public static function passwordSaved(string $siteName, string $password, bool $newUser, string $token): string
    {
        $body = '<p>' . ($newUser ? 'The user is added and the password is saved.' : 'The password is saved.') . '</p>'
            . '<p class="password" data-copy><code id="new-password">' . self::e($password) . '</code></p>'
            . '<p class="muted">This page shows the password once. Copy it now and pass it on to the user.'
            . ($newUser ? ' No email is sent.' : '') . '</p>'
            . '<p class="muted">If the site uses a cache, it may take a short while before the new password is accepted.</p>'
            . '<div class="actions"><a class="secondary" href="?site=' . self::e(rawurlencode($siteName)) . '">Back to ' . self::e($siteName) . '</a></div>';
        return self::document('Password for ' . $siteName, $body, $token, 'Sites', ['copy.js'], null, '', 'check');
    }

    public static function notice(string $siteName, string $message, string $token): string
    {
        $body = '<p class="error" role="alert">' . self::e($message) . '</p>'
            . '<div class="actions"><a class="secondary" href="?site=' . self::e(rawurlencode($siteName)) . '">Back to ' . self::e($siteName) . '</a></div>';
        return self::document($siteName, $body, $token, 'Sites', [], null, '', 'alert');
    }

    // $back is [address, label]. $head is markup for the heading row. $cardIcon puts the page in a card with a round icon.
    private static function document(string $title, string $content, ?string $token, ?string $section, array $scripts = [], ?array $back = null, string $head = '', ?string $cardIcon = null): string
    {
        $brand = '<span class="brand-mark">' . self::icon('key') . '</span><span class="brand-name">WP FTP Userdesk</span>';
        if ($section === null) {
            $header = '<header class="brand">' . $brand . '</header>';
        } else {
            $links = '';
            $icons = ['Sites' => 'globe', 'Administrators' => 'users', 'Change log' => 'clock'];
            foreach (['Sites' => './', 'Administrators' => '?page=admins', 'Change log' => '?page=log'] as $name => $href) {
                $links .= '<a href="' . $href . '"' . ($name === $section ? ' aria-current="page"' : '') . '>' . self::icon($icons[$name]) . '<span>' . $name . '</span></a>';
            }
            $header = '<header class="sidebar"><div class="brand">' . $brand . '</div><nav aria-label="Main">' . $links . '</nav>'
                . '<form method="post" class="logout">' . self::hidden('action', 'logout') . self::hidden('csrf_token', (string) $token)
                . '<button type="submit">' . self::icon('log-out') . '<span>Log out</span></button></form></header>';
        }
        $heading = '<h1>' . self::e($title) . '</h1>';
        if ($section === null || $cardIcon !== null) {
            $icon = $cardIcon === null ? '' : '<span class="round-icon" data-icon="' . $cardIcon . '">' . self::icon($cardIcon) . '</span>';
            $page = '<section class="card narrow">' . $icon . $heading . $content . '</section>';
        } else {
            $page = ($back === null ? '' : '<a class="back" href="' . $back[0] . '">' . self::icon('chevron-left') . self::e($back[1]) . '</a>')
                . '<div class="page-head">' . $heading . $head . '</div>' . $content;
        }
        $scriptTags = '';
        foreach ($scripts as $script) {
            $scriptTags .= '<script src="' . self::assetAddress($script) . '" defer></script>';
        }
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . ($token === null ? '' : '<meta name="csrf-token" content="' . self::e($token) . '">')
            . '<title>' . self::e($title) . ' - WP FTP Userdesk</title>'
            . '<link rel="stylesheet" href="' . self::assetAddress('style.css') . '">'
            . $scriptTags
            . '</head><body class="' . ($section === null ? 'guest' : 'app') . '">' . $header
            . '<main>' . $page . '</main></body></html>';
    }

    private static function emptyState(string $icon, string $text): string
    {
        return '<div class="card empty-state">' . self::icon($icon) . '<p>' . self::e($text) . '</p></div>';
    }

    private static function avatar(string $name, string $class): string
    {
        preg_match('/^\X/u', $name, $letter);
        return '<span class="' . $class . '" data-tone="' . (crc32($name) % 6) . '" aria-hidden="true">' . self::e(strtoupper($letter[0] ?? '')) . '</span>';
    }

    private static function icon(string $name): string
    {
        $shapes = [
            'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z"/>',
            'users' => '<circle cx="9.5" cy="8" r="3.5"/><path d="M3 20v-1.5A3.5 3.5 0 0 1 6.5 15h6a3.5 3.5 0 0 1 3.5 3.5V20"/><path d="M16 4.7a3.5 3.5 0 0 1 0 6.6"/><path d="M21 20v-1.5a3.5 3.5 0 0 0-2.5-3.4"/>',
            'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'log-out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>',
            'chevron-right' => '<path d="M9 6l6 6-6 6"/>',
            'chevron-left' => '<path d="M15 6l-6 6 6 6"/>',
            'check' => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
            'alert' => '<path d="M10.3 3.9L2.4 18a2 2 0 0 0 1.7 3h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
            'plus' => '<path d="M12 5v14"/><path d="M5 12h14"/>',
            'key' => '<circle cx="7.5" cy="15.5" r="5.5"/><path d="M21 2l-9.6 9.6"/><path d="M15.5 7.5l3 3L22 7l-3-3"/>',
        ];
        return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . $shapes[$name] . '</svg>';
    }

    private static function assetAddress(string $file): string
    {
        return 'assets/' . $file . '?v=' . filemtime(dirname(__DIR__) . '/assets/' . $file);
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES);
    }
}
