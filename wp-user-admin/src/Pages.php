<?php

class Pages
{
    public static function refusal(string $message): string
    {
        return self::document('Not available', '<p>' . self::e($message) . '</p>', null, false);
    }

    public static function setup(string $token): string
    {
        $body = '<p>No administrator exists yet. Enter your name and the setup code from the server administrator to register your passkey.</p>'
            . '<form id="register-form">'
            . '<label for="admin-name">Your name</label>'
            . '<input id="admin-name" name="name" autocomplete="name" required>'
            . '<label for="setup-code">Setup code</label>'
            . '<input id="setup-code" name="setup_code" type="password" autocomplete="off" required>'
            . '<button class="primary" type="submit">Register a passkey</button>'
            . '</form><p id="passkey-message" role="alert"></p>';
        return self::document('Set up', $body, $token, false, true);
    }

    public static function login(string $token): string
    {
        $body = '<form id="login-form"><button class="primary" type="submit">Log in with your passkey</button></form>'
            . '<h2>Join with an invitation</h2>'
            . '<form id="join-form">'
            . '<label for="join-code">Invitation code</label>'
            . '<input id="join-code" name="invite_code" type="password" autocomplete="off" required>'
            . '<button type="submit">Register your passkey</button>'
            . '</form>'
            . '<p id="passkey-message" role="alert"></p>';
        return self::document('Log in', $body, $token, false, true);
    }

    public static function siteList(array $sites, string $token): string
    {
        $items = '';
        foreach ($sites as $site) {
            $items .= '<li><a href="?site=' . self::e(rawurlencode($site->name())) . '">' . self::e($site->name()) . '</a>'
                . ($site->problem() === null ? '' : '<br><small>' . self::e($site->problem()) . '</small>') . '</li>';
        }
        $links = '<p><a href="?page=admins">Administrators</a> <a href="?page=log">Change log</a></p>';
        return self::document('Sites', $links . '<ul>' . $items . '</ul>', $token, true);
    }

    public static function admins(array $admins, array $invites, string $ownId, string $token): string
    {
        $adminRows = '';
        foreach ($admins as $admin) {
            $adminRows .= '<tr><td>' . self::e($admin['name']) . '</td><td>'
                . ($admin['id'] === $ownId ? '' : '<a href="?page=admins&amp;remove=' . self::e($admin['id']) . '">Remove</a>') . '</td></tr>';
        }
        $inviteRows = '';
        foreach ($invites as $invite) {
            $inviteRows .= '<tr><td>' . self::e($invite['name']) . '</td><td>' . self::utc($invite['expires_at']) . '</td><td>'
                . '<form method="post">' . self::hidden('action', 'cancel-invite') . self::hidden('invite_id', $invite['id'])
                . self::hidden('csrf_token', $token) . '<button type="submit">Cancel invitation</button></form></td></tr>';
        }
        $body = '<p><a href="./">All sites</a></p>'
            . '<div class="table"><table><thead><tr><th>Name</th><th></th></tr></thead><tbody>' . $adminRows . '</tbody></table></div>'
            . '<div id="open-invitations"><h2>Open invitations</h2>'
            . ($inviteRows === ''
                ? '<p>No invitation is open.</p>'
                : '<div class="table"><table><thead><tr><th>Name</th><th>Expires</th><th></th></tr></thead><tbody>' . $inviteRows . '</tbody></table></div>')
            . '</div>'
            . '<h2>Invite an administrator</h2>'
            . '<form id="invite-form"><label for="invite-name">Name</label>'
            . '<input id="invite-name" name="name" autocomplete="off" required>'
            . '<button class="primary" type="submit">Create invitation</button></form>'
            . '<p id="passkey-message" role="alert"></p>'
            . '<div id="invite-result" hidden><p>Invitation code:</p><p class="password"><code id="invite-code"></code></p>'
            . '<p>The code works once within 48 hours. The person enters it on the login page. This page shows the code once.</p></div>';
        return self::document('Administrators', $body, $token, true, true);
    }

    public static function removeConfirmation(array $admin, string $token): string
    {
        $body = '<p>Remove the administrator <strong>' . self::e($admin['name']) . '</strong>? The person loses access at once. The open invitations of the person are cancelled too.</p>'
            . '<form method="post">' . self::hidden('action', 'remove-admin') . self::hidden('admin_id', $admin['id'])
            . self::hidden('csrf_token', $token)
            . '<button class="primary" type="submit">Remove</button> <a href="?page=admins">Cancel</a></form>';
        return self::document('Remove administrator', $body, $token, true);
    }

    public static function changeLog(array $entries, string $token): string
    {
        $rows = '';
        foreach ($entries as $entry) {
            $rows .= '<tr><td>' . gmdate('Y-m-d H:i', $entry['time']) . '</td><td>' . self::e($entry['admin']) . '</td><td>' . self::e($entry['action'])
                . '</td><td>' . self::e($entry['site']) . '</td><td>' . self::e($entry['login']) . '</td></tr>';
        }
        $body = '<p><a href="./">All sites</a></p>'
            . ($rows === ''
                ? '<p>The change log is empty.</p>'
                : '<div class="table"><table><thead><tr><th>Time (UTC)</th><th>Administrator</th><th>Action</th><th>Site</th><th>User</th></tr></thead><tbody>'
                    . $rows . '</tbody></table></div>');
        return self::document('Change log', $body, $token, true);
    }

    private static function utc(int $time): string
    {
        return gmdate('Y-m-d H:i', $time) . ' UTC';
    }

    public static function users(string $siteName, array $users, array $roles, string $token, ?string $error, array $values): string
    {
        $rows = '';
        foreach ($users as $user) {
            $rows .= '<tr><td>' . self::e((string) $user['displayName']) . '</td><td>' . self::e($user['login']) . '</td><td>'
                . self::e($user['email']) . '</td><td>' . self::e($user['role']) . '</td><td><a href="?site='
                . self::e(rawurlencode($siteName)) . '&amp;reset=' . $user['id'] . '">Reset password</a></td></tr>';
        }
        $options = array_key_exists($values['role'], $roles) ? '' : '<option value=""></option>';
        foreach ($roles as $slug => $name) {
            $options .= '<option value="' . self::e($slug) . '"' . ((string) $slug === $values['role'] ? ' selected' : '') . '>' . self::e($name) . '</option>';
        }
        $body = '<p><a href="./">All sites</a></p>'
            . '<div class="table"><table><thead><tr><th>Name</th><th>Login</th><th>Email</th><th>Role</th><th></th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>'
            . '<h2>Add a user</h2>'
            . ($error === null ? '' : '<p class="error" role="alert">' . self::e($error) . '</p>')
            . '<form method="post">' . self::hidden('action', 'add-user') . self::hidden('site', $siteName) . self::hidden('csrf_token', $token)
            . '<label for="login">Login</label><input id="login" name="login" value="' . self::e($values['login']) . '" required>'
            . '<label for="email">Email</label><input id="email" name="email" type="email" value="' . self::e($values['email']) . '" required>'
            . '<label for="role">Role</label><select id="role" name="role" required>' . $options . '</select>'
            . '<button class="primary" type="submit">Add user</button></form>';
        return self::document($siteName, $body, $token, true);
    }

    public static function resetConfirmation(string $siteName, array $user, string $token): string
    {
        $body = '<p>Reset the password of <strong>' . self::e($user['login']) . '</strong> on <strong>' . self::e($siteName)
            . '</strong>? The old password stops working and the user is logged out of the site.</p>'
            . '<form method="post">' . self::hidden('action', 'reset-password') . self::hidden('site', $siteName)
            . self::hidden('user', (string) $user['id']) . self::hidden('csrf_token', $token)
            . '<button class="primary" type="submit">Reset password</button> '
            . '<a href="?site=' . self::e(rawurlencode($siteName)) . '">Cancel</a></form>';
        return self::document('Reset password', $body, $token, true);
    }

    public static function passwordSaved(string $siteName, string $password, bool $newUser, string $token): string
    {
        $body = '<p>' . ($newUser ? 'The user is added and the password is saved.' : 'The password is saved.') . '</p>'
            . '<p class="password"><code id="new-password">' . self::e($password) . '</code></p>'
            . '<p>This page shows the password once. Copy it now and pass it on to the user.'
            . ($newUser ? ' No email is sent.' : '') . '</p>'
            . '<p>If the site uses a cache, it may take a short while before the new password is accepted.</p>'
            . '<p><a href="?site=' . self::e(rawurlencode($siteName)) . '">Back to ' . self::e($siteName) . '</a></p>';
        return self::document('Password for ' . $siteName, $body, $token, true);
    }

    public static function notice(string $siteName, string $message, string $token): string
    {
        $body = '<p class="error" role="alert">' . self::e($message) . '</p>'
            . '<p><a href="?site=' . self::e(rawurlencode($siteName)) . '">Back to ' . self::e($siteName) . '</a></p>';
        return self::document($siteName, $body, $token, true);
    }

    private static function document(string $title, string $content, ?string $token, bool $loggedIn, bool $passkeyScript = false): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . ($token === null ? '' : '<meta name="csrf-token" content="' . self::e($token) . '">')
            . '<title>' . self::e($title) . ' - User Admin</title>'
            . '<link rel="stylesheet" href="assets/style.css">'
            . ($passkeyScript ? '<script src="assets/passkey.js" defer></script>' : '')
            . '</head><body><main><header><h1>' . self::e($title) . '</h1>'
            . ($loggedIn ? '<form method="post" class="logout">' . self::hidden('action', 'logout') . self::hidden('csrf_token', (string) $token) . '<button type="submit">Log out</button></form>' : '')
            . '</header>' . $content . '</main></body></html>';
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
