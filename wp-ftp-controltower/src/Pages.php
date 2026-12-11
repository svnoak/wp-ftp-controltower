<?php

class Pages
{
    private const CHECK_TITLES = [
        'admin_email' => 'Site email address',
        'admin_username' => 'Administrator named "admin"',
        'administrator_count' => 'Number of administrators',
        'autoload_size' => 'Settings loaded on every page',
        'backup_plugin' => 'Backup plugin',
        'config' => 'Settings in wp-config.php',
        'config_mode' => 'Permissions of wp-config.php',
        'core_changed' => 'Recently changed WordPress files',
        'core_update' => 'WordPress update',
        'database' => 'Site database',
        'database_bloat' => 'Database clutter',
        'database_size' => 'Database size',
        'debug_log' => 'Debug log file',
        'disallow_file_edit' => 'File editor in the dashboard',
        'disk_use' => 'Disk space used',
        'error_logs' => 'Error log files',
        'expired_transients' => 'Expired temporary entries',
        'htaccess' => 'Rules in .htaccess',
        'joomla_version' => 'Joomla version',
        'leftover_files' => 'Leftover files',
        'leftover_installs' => 'Old WordPress installs',
        'maintenance' => 'Maintenance mode',
        'new_administrators' => 'New administrators',
        'newest_backup' => 'Newest backup',
        'open_registration' => 'Open registration',
        'overdue_cron' => 'Overdue scheduled tasks',
        'overview' => 'Site overview',
        'plugin_updates' => 'Plugin updates',
        'plugins' => 'Plugins',
        'public_files' => 'Public files',
        'revisions' => 'Saved page revisions',
        'risky_files' => 'Risky files',
        'salts' => 'Security keys',
        'search_engines' => 'Search engine visibility',
        'settings' => 'Site settings',
        'site_files' => 'Site files',
        'site_url' => 'Site address',
        'smtp_plugin' => 'Email plugin',
        'spam_comments' => 'Spam comments',
        'theme_updates' => 'Theme updates',
        'themes' => 'Themes',
        'unknown_plugin_folders' => 'Unlisted plugin folders',
        'updates' => 'Update status',
        'unreadable_folders' => 'Folders that could not be read',
        'unused_databases' => 'Unused databases',
        'uploads_php' => 'PHP files in the uploads folder',
        'user_checks' => 'User checks',
        'walk' => 'File scan',
        'wordpress_version' => 'WordPress version',
        'wp_debug' => 'Debug mode',
    ];
    private const HTACCESS_TITLES = [
        'htaccess_site_root_' => "Rules in the site's .htaccess",
        'htaccess_uploads_' => "Rules in the uploads folder's .htaccess",
    ];
    private const BYTE_KEYS = ['size', 'bytes', 'database_size', 'autoload_size', 'disk_use'];
    private const TIME_KEYS = ['modified', 'last_checked', 'newest_backup', 'upgrading', 'registered'];
    private const STATUS_LABELS = ['problem' => 'Problem', 'warning' => 'Warning', 'ok' => 'OK', 'unknown' => 'Not checked'];

    private const OVERVIEW_LABELS = [
        'problem' => 'Problem', 'warning' => 'Warning', 'ok' => 'OK', 'unknown' => 'Not checked',
        'unchecked' => 'Not checked yet', 'unreadable' => "Can't read site",
    ];

    private const OVERVIEW_TONES = ['problem' => 'problem', 'unreadable' => 'problem', 'warning' => 'warning', 'ok' => 'ok'];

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

    public static function siteList(array $rows, int $siteCount, ?array $account, string $search, string $filter, string $token, array $acceptedFiles = []): string
    {
        if ($siteCount === 0) {
            return self::document('Sites', self::emptyState('globe', 'No WordPress site was found. Put a site in the folder that holds this tool, or in a folder up to two levels below it, and reload this page.'), $token, 'Sites');
        }
        $count = '<span class="count">' . count($rows) . (count($rows) === 1 ? ' site' : ' sites') . '</span>';
        $body = self::overviewForm($search, $filter);
        if (array_filter($rows, fn ($row) => $row['checked_at'] !== null) === [] && $search === '' && $filter === 'all') {
            $body .= self::emptyState('globe', 'No site has been checked yet.');
        }
        $body .= $rows === [] ? self::emptyState('globe', 'No site matches your search.') : self::overviewTable($rows);
        $scoped = $search !== '' || $filter !== 'all';
        $button = '<button type="button" class="primary" data-check-all' . ($scoped ? ' data-skip-account' : '') . '>' . ($scoped ? 'Check these sites' : 'Check all sites') . '</button>';
        return self::document('Sites', $body . self::accountPanel($account, $acceptedFiles), $token, 'Sites', ['check-all.js'], null, $count . $button . '<p class="check-progress" aria-live="polite"></p>');
    }

    private static function overviewForm(string $search, string $filter): string
    {
        $options = '';
        foreach (['all' => 'All sites', 'attention' => 'Needs attention', 'unchecked' => 'Not checked yet'] as $value => $label) {
            $options .= '<option value="' . $value . '"' . ($value === $filter ? ' selected' : '') . '>' . $label . '</option>';
        }
        return '<form class="overview-filter" method="get" action="./">'
            . '<div class="field"><label for="overview-search">Search sites</label>'
            . '<input id="overview-search" name="q" type="search" value="' . self::e($search) . '"></div>'
            . '<div class="field"><label for="overview-filter">Show</label>'
            . '<div class="select"><select id="overview-filter" name="filter">' . $options . '</select>' . self::icon('chevron-right') . '</div></div>'
            . '<button type="submit">Apply</button></form>';
    }

    private static function overviewTable(array $rows): string
    {
        $body = '';
        foreach ($rows as $row) {
            $status = $row['status'];
            $notes = ($row['out_of_date'] ? '<span class="badge warning">Out of date</span>' : '')
                . ($row['partial'] ? '<span class="badge">Incomplete</span>' : '');
            $body .= '<tr data-site="' . self::e($row['name']) . '">'
                . '<td data-label="Site"><a href="?site=' . self::e(rawurlencode($row['name'])) . '">' . self::e($row['name']) . '</a>'
                . ($row['url'] === null ? '' : '<span class="site-url">' . self::e($row['url']) . '</span>')
                . ($row['reason'] === null ? '' : '<span class="site-problem">' . self::e($row['reason']) . '</span>') . '</td>'
                . '<td data-label="Status"><span class="badge ' . (self::OVERVIEW_TONES[$status] ?? '') . '">' . self::OVERVIEW_LABELS[$status] . '</span>' . $notes . '</td>'
                . '<td data-label="WordPress">' . ($row['version'] === null ? '' : self::e((string) $row['version'])) . '</td>'
                . '<td data-label="Updates">' . $row['pending_updates'] . '</td>'
                . '<td data-label="Findings">' . $row['findings'] . '</td>'
                . '<td data-label="Users">' . ($row['users'] === null ? 'n/a' : $row['users']) . '</td>'
                . '<td data-label="Last checked">' . ($row['checked_at'] === null ? '' : self::utc($row['checked_at'])) . '</td></tr>';
        }
        return '<div class="card table-card"><table class="overview"><thead><tr><th>Site</th><th>Status</th><th>WordPress</th><th>Updates</th><th>Findings</th><th>Users</th><th>Last checked</th></tr></thead><tbody>'
            . $body . '</tbody></table></div>';
    }

    private static function accountPanel(?array $account, array $acceptedFiles): string
    {
        $items = '';
        foreach ($account['results'] ?? [] as $result) {
            if ($result->key() === 'public_files') {
                $items .= self::publicFilesSummary($result, $acceptedFiles);
                continue;
            }
            $items .= '<li><span class="badge ' . $result->status() . '">' . self::STATUS_LABELS[$result->status()] . '</span>'
                . '<span>' . self::e($result->message()) . '</span></li>';
        }
        $content = $account === null
            ? '<p>The account has not been checked yet.</p>'
            : '<ul class="rows">' . $items . '</ul><p class="muted">Checked ' . self::utc($account['checked_at']) . '</p>';
        return '<section class="card account-panel"><h2>Account</h2>' . $content . '</section>';
    }

    private const PUBLIC_FILE_KINDS = [
        'mail' => 'Mail file', 'archive' => 'Archive or backup', 'database' => 'Database file', 'secret' => 'Secret file',
        'leftover' => 'Editor leftover', 'document' => 'Document', 'script' => 'Script',
    ];

    private static function hasPublicFileList(CheckResult $result): bool
    {
        return is_array($result->value()['files'] ?? null);
    }

    private static function openPublicFiles(CheckResult $result, array $acceptedFiles): array
    {
        return array_values(array_filter($result->value()['files'] ?? [], fn ($file) => !isset($acceptedFiles[$file['key']])));
    }

    private static function publicFilesSummary(CheckResult $result, array $acceptedFiles): string
    {
        $link = '<a href="?page=public-files">View public files</a>';
        if (!self::hasPublicFileList($result)) {
            return '<li><span class="badge ' . $result->status() . '">' . self::STATUS_LABELS[$result->status()] . '</span><span>' . self::e($result->message()) . ' ' . $link . '</span></li>';
        }
        $open = count(self::openPublicFiles($result, $acceptedFiles));
        $status = $open === 0 && !$result->value()['more'] && !$result->isPartial() ? 'ok' : 'warning';
        return '<li><span class="badge ' . $status . '">' . self::STATUS_LABELS[$status] . '</span><span>' . $open . ($open === 1 ? ' public file needs' : ' public files need') . ' a decision. '
            . ($result->isPartial() ? 'The check stopped early. ' : '') . $link . '</span></li>';
    }

    public static function publicFiles(?array $account, array $acceptedFiles, string $token): string
    {
        $result = null;
        foreach ($account['results'] ?? [] as $candidate) {
            if ($candidate->key() === 'public_files') {
                $result = $candidate;
            }
        }
        if ($result === null) {
            return self::document('Public files', self::emptyState('globe', 'The account has not been checked for public files yet. Check all sites to run the check.'), $token, 'Sites', [], ['./', 'Sites']);
        }
        $value = $result->value();
        $body = '<p>A public file is a file that anyone can open with its web address, because no .htaccess file blocks it.</p>';
        if (!self::hasPublicFileList($result)) {
            $body .= '<p class="callout">' . self::e($result->message()) . '</p>';
            return self::document('Public files', $body, $token, 'Sites', [], ['./', 'Sites']);
        }
        if ($result->isPartial()) {
            $body .= '<p class="callout">The check stopped early, so more public files can exist.</p>';
        }
        if ($value['more']) {
            $body .= '<p class="callout">The list shows the first ' . PublicFiles::FILE_LIMIT . ' files.</p>';
        }
        $rows = '';
        foreach (self::openPublicFiles($result, $acceptedFiles) as $file) {
            $rows .= '<li><strong>' . self::e($file['path']) . '</strong>'
                . '<p>' . self::PUBLIC_FILE_KINDS[$file['kind']] . ', ' . (int) $file['size'] . ' bytes, changed ' . gmdate('Y-m-d', $file['modified']) . '</p>'
                . '<p>' . self::e($file['reason']) . '</p>'
                . '<form class="accept-risk" method="post">' . self::hidden('action', 'accept-public-file') . self::hidden('key', $file['key']) . self::hidden('csrf_token', $token)
                . '<div class="field"><label>Reason for accepting this file<input type="text" name="reason" maxlength="500" required></label></div>'
                . '<button type="submit">Accept risk</button></form></li>';
        }
        $body .= $rows === '' ? '' : '<section class="card"><h2>Open files</h2><ul class="check-list">' . $rows . '</ul></section>';
        $accepted = '';
        foreach ($value['files'] as $file) {
            if (!isset($acceptedFiles[$file['key']])) {
                continue;
            }
            $risk = $acceptedFiles[$file['key']];
            $accepted .= '<li><strong>' . self::e($file['path']) . '</strong><p>' . self::e($risk['reason']) . '</p>'
                . '<p class="muted">Accepted by ' . self::e($risk['admin']) . ' on ' . gmdate('Y-m-d', $risk['time']) . '</p>'
                . '<form class="undo-risk" method="post">' . self::hidden('action', 'undo-public-file') . self::hidden('key', $file['key']) . self::hidden('csrf_token', $token)
                . '<button type="submit">Undo</button></form></li>';
        }
        $body .= $accepted === '' ? '' : '<section class="card"><h2>Accepted files</h2><p>Accepted until the file changes.</p><ul class="check-list">' . $accepted . '</ul></section>';
        if ($value['unreadable'] !== []) {
            $folders = '';
            foreach ($value['unreadable'] as $folder) {
                $folders .= '<li>' . self::e($folder) . '</li>';
            }
            $body .= '<section class="card"><h2>Folders that could not be read</h2><ul class="check-list">' . $folders . '</ul></section>';
        }
        return self::document('Public files', $body, $token, 'Sites', [], ['./', 'Sites']);
    }

    private static function htaccessTitle(string $key): ?string
    {
        foreach (self::HTACCESS_TITLES as $prefix => $title) {
            if (str_starts_with($key, $prefix)) {
                return $title;
            }
        }
        return null;
    }

    private static function formatBytes(int $bytes): string
    {
        foreach (['GB' => 1 << 30, 'MB' => 1 << 20] as $unit => $size) {
            if ($bytes >= $size) {
                return number_format($bytes / $size, 1) . ' ' . $unit;
            }
        }
        return number_format($bytes / 1024, 1) . ' KB';
    }

    private static function healthValue($value, ?string $key = null): string
    {
        if (is_array($value)) {
            if ($value === []) {
                return '';
            }
            if (array_is_list($value)) {
                $items = '';
                foreach ($value as $item) {
                    $items .= '<li>' . self::healthValue($item) . '</li>';
                }
                return '<ul class="check-list">' . $items . '</ul>';
            }
            $rows = '';
            foreach ($value as $name => $item) {
                $rows .= '<tr><th scope="row">' . self::e((string) $name) . '</th><td>' . self::healthValue($item, (string) $name) . '</td></tr>';
            }
            return '<table class="check-table"><tbody>' . $rows . '</tbody></table>';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_int($value) && in_array($key, self::BYTE_KEYS, true)) {
            return self::formatBytes($value);
        }
        if (is_int($value) && in_array($key, self::TIME_KEYS, true)) {
            return gmdate('Y-m-d H:i', $value) . ' UTC';
        }
        return $value === null ? '' : self::e((string) $value);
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
                . '</td><td data-label="User or file">' . self::e($entry['login']) . '</td><td data-label="Detail">' . self::e($entry['detail'] ?? '') . '</td></tr>';
        }
        $body = $rows === ''
            ? self::emptyState('clock', 'The change log is empty.')
            : '<div class="card table-card"><table class="log"><thead><tr><th>Time (UTC)</th><th>Administrator</th><th>Action</th><th>Site</th><th>User or file</th><th>Detail</th></tr></thead><tbody>'
                . $rows . '</tbody></table></div>';
        return self::document('Change log', $body, $token, 'Change log');
    }

    private static function utc(int $time): string
    {
        return gmdate('Y-m-d H:i', $time) . ' UTC';
    }

    public static function users(string $siteName, array $users, array $roles, string $token, ?string $error, array $values, bool $joomla = false): string
    {
        $roleLabel = $joomla ? 'Group' : 'Role';
        $rows = '';
        foreach ($users as $user) {
            $rows .= '<tr><td data-label="Name"><span class="person">' . self::avatar((string) $user['displayName'], 'avatar round') . '<strong>' . self::e((string) $user['displayName']) . '</strong></span></td>'
                . '<td data-label="Login">' . self::e($user['login']) . '</td>'
                . '<td data-label="Email">' . self::e($user['email']) . '</td><td data-label="' . $roleLabel . '"><span class="badge">' . self::e($user['role'])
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
                . '<div class="card table-card"><table class="users"><thead><tr><th>Name</th><th>Login</th><th>Email</th><th>' . $roleLabel . '</th><th><span class="visually-hidden">Actions</span></th></tr></thead>'
                . '<tbody data-filter data-filter-label="Search users" data-filter-empty="No user matches your search.">' . $rows . '</tbody></table></div>';
        $body = self::siteTabs($siteName, 'users', $token) . $list
            . '<section class="card" id="add-user"><h2>Add a user</h2><p class="muted">The tool shows the password once. It sends no email.</p>'
            . '<form method="post">' . self::hidden('action', 'add-user') . self::hidden('site', $siteName) . self::hidden('csrf_token', $token)
            . ($error === null ? '' : '<p class="error" role="alert">' . self::e($error) . '</p>')
            . '<div class="fields">'
            . '<div class="field"><label for="login">Login</label><input id="login" name="login" value="' . self::e($values['login']) . '" required></div>'
            . '<div class="field"><label for="name">Name (optional)</label><input id="name" name="name" value="' . self::e($values['name'] ?? '') . '"></div>'
            . '<div class="field"><label for="email">Email</label><input id="email" name="email" type="email" value="' . self::e($values['email']) . '" required></div>'
            . '<div class="field"><label for="role">' . $roleLabel . '</label><div class="select"><select id="role" name="role" required>' . $options . '</select>' . self::icon('chevron-right') . '</div></div>'
            . '</div><div class="actions"><button class="primary" type="submit">Add user</button></div></form></section>';
        $head = '<a class="primary" href="#add-user">' . self::icon('plus') . 'Add user</a>';
        return self::document($siteName, $body, $token, 'Sites', $rows === '' ? [] : ['filter.js'], ['./', 'All sites'], self::avatar($siteName, 'avatar large') . $head);
    }

    public static function siteTab(string $siteName, string $tab, string $content, string $token, array $scripts = [], bool $hasUsers = true): string
    {
        return self::document($siteName, self::siteTabs($siteName, $tab, $token, $hasUsers) . $content, $token, 'Sites', $scripts, ['./', 'All sites'], self::avatar($siteName, 'avatar large'));
    }

    public static function siteHealth(string $siteName, ?array $record, bool $saveFailed, int $now, string $token, ?AcceptedRisks $risks = null, bool $hasUsers = true): string
    {
        $notices = $saveFailed ? self::callout('The results could not be saved. Select Check now to try again. If this keeps happening, make the data folder of this tool writable.') : '';
        if ($record === null) {
            return self::siteTab($siteName, 'health', $notices . self::neverChecked(), $token, [], $hasUsers);
        }
        $summary = SiteTable::summary($record, $risks, $siteName);
        $accepted = $risks?->forSite($siteName) ?? [];
        if ($summary->isPartial()) {
            $notices .= self::callout('The results are incomplete. The check stopped early because the site has too many files or took too long. Remove old backups and cache files from the site folder, then select Check now.');
        }
        if ($now - $record['checked_at'] > 7 * 86400) {
            $notices .= self::callout('These results are out of date. Last checked ' . gmdate('Y-m-d', $record['checked_at']) . '. Select Check now to refresh them.');
        }
        $passed = '';
        $groups = '';
        foreach ($summary->groups() as $group => $results) {
            $findings = '';
            foreach ($results as $result) {
                if ($result->status() === 'ok') {
                    $passed .= '<li><strong>' . self::e(self::checkTitle($result->key())) . '</strong> ' . self::e($result->message()) . '</li>';
                } else {
                    $findings .= self::finding($result, $siteName, $token);
                }
            }
            $groups .= '<section class="card health-group"><h2>' . $group . '</h2>'
                . ($findings === '' ? '<p class="muted">Nothing needs attention.</p>' : $findings) . '</section>';
        }
        $count = $summary->passed();
        $fold = $count === 0 ? '' : '<details class="card finding"><summary>' . $count . ($count === 1 ? ' check passed' : ' checks passed')
            . '</summary><ul class="check-list">' . $passed . '</ul></details>';
        $fold .= self::acceptedRisks($summary->accepted(), $accepted, $siteName, $token);
        $head = '<div class="health-head"><p><strong>' . self::e($summary->line()) . '</strong></p><button type="button" data-print>Print report</button></div>';
        return self::siteTab($siteName, 'health', $notices . $head . $groups . $fold, $token, ['print.js'], $hasUsers);
    }

    private static function neverChecked(): string
    {
        return self::callout('This site has not been checked yet. Select Check now to run the first check.');
    }

    public static function siteDetails(string $siteName, ?array $record, string $token, bool $hasUsers = true): string
    {
        if ($record === null) {
            return self::siteTab($siteName, 'details', self::neverChecked(), $token, [], $hasUsers);
        }
        $values = [];
        foreach ($record['results'] as $result) {
            $values[$result->key()] = $result->value();
        }
        $unknown = '<span class="muted">Not known</span>';
        $text = fn(string $key) => isset($values[$key]) ? self::e((string) $values[$key]) : $unknown;
        $size = fn(string $key) => isset($values[$key]) ? self::formatBytes((int) $values[$key]) : $unknown;
        $address = $values['site_url'] ?? null;
        $home = is_array($address) && isset($address['home']) ? self::e((string) $address['home']) : $unknown;
        $rows = '<tr><th scope="row">Site address</th><td>' . $home . '</td></tr>';
        if (is_array($address) && isset($address['siteurl'], $address['home']) && $address['siteurl'] !== $address['home']) {
            $rows .= '<tr><th scope="row">WordPress address</th><td>' . self::e((string) $address['siteurl']) . '</td></tr>';
        }
        $rows .= '<tr><th scope="row">WordPress version</th><td>' . $text('wordpress_version') . '</td></tr>'
            . '<tr><th scope="row">Database size</th><td>' . $size('database_size') . '</td></tr>'
            . '<tr><th scope="row">Disk use</th><td>' . $size('disk_use') . '</td></tr>'
            . '<tr><th scope="row">Admin email</th><td>' . $text('admin_email') . '</td></tr>'
            . '<tr><th scope="row">Checked</th><td>' . gmdate('Y-m-d H:i', $record['checked_at']) . ' UTC</td></tr>';
        $html = '<section class="card"><h2>Site</h2><table class="check-table"><tbody>' . $rows . '</tbody></table></section>'
            . self::detailsItems('Plugins', $values['plugins'] ?? null) . self::detailsItems('Themes', $values['themes'] ?? null);
        if (is_array($address) && isset($address['subsites'])) {
            $html .= self::detailsSubsites($address['subsites']);
        }
        return self::siteTab($siteName, 'details', $html, $token, [], $hasUsers);
    }

    public static function siteLogs(string $siteName, array $logs, array $notes, string $query, string $token, bool $hasUsers = true): string
    {
        $html = '';
        foreach ($notes as $note) {
            $html .= self::callout($note);
        }
        if ($logs === []) {
            $html .= self::emptyState('check', 'No log files were found. WordPress writes wp-content/debug.log only when WP_DEBUG and WP_DEBUG_LOG are on in wp-config.php. PHP writes error_log files next to the script that failed.');
            return self::siteTab($siteName, 'logs', $html, $token, [], $hasUsers);
        }
        $html .= self::logSearchForm($siteName, $query);
        $html .= $query === ''
            ? '<p class="muted">The newest lines of each log file, read just now. The newest line is at the bottom. Logs can hold personal data, such as email addresses and IP addresses.</p>'
            : '<p class="muted">Lines that contain <strong>' . self::logText($query) . '</strong>, read just now. The newest line is at the bottom. <a href="?site=' . self::e(rawurlencode($siteName)) . '&amp;tab=logs">Show all lines</a></p>';
        foreach ($logs as $log) {
            $html .= self::logCard($siteName, $log, $query);
        }
        return self::siteTab($siteName, 'logs', $html, $token, ['log.js'], $hasUsers);
    }

    private static function logSearchForm(string $siteName, string $query): string
    {
        return '<form class="log-search" method="get" action="./" role="search">' . self::hidden('site', $siteName) . self::hidden('tab', 'logs')
            . '<div class="field"><label for="log-search">Search the logs</label>'
            . '<input id="log-search" name="q" type="search" maxlength="' . SiteLogs::MAX_QUERY_LENGTH . '" value="' . self::logText($query) . '" placeholder="For example: Fatal error, or a plugin name"></div>'
            . '<button type="submit">Search</button></form>';
    }

    private static function logCard(string $siteName, array $log, string $query): string
    {
        $title = $log['kind'] === 'debug' ? 'WordPress debug log' : 'PHP error log';
        $facts = self::formatBytes((int) $log['size']) . ', changed ' . gmdate('Y-m-d H:i', (int) $log['modified']) . ' UTC';
        $download = '?site=' . rawurlencode($siteName) . '&tab=logs&download=' . rawurlencode($log['path']);
        $html = '<section class="card log-file"><div class="log-head"><h2>' . $title . '</h2>'
            . ($log['readable'] ? '<a class="secondary" href="' . self::e($download) . '" download>Download full log</a>' : '') . '</div>'
            . '<p><code>' . self::e($log['path']) . '</code> <span class="muted">' . self::e($facts) . '</span></p>';
        if (!$log['readable']) {
            return $html . '<p class="error">The file could not be read. Check its permissions.</p></section>';
        }
        if ($query !== '') {
            $count = (int) $log['matches'];
            $html .= '<p class="muted">' . ($count === 1 ? '1 matching line' : number_format($count) . ' matching lines')
                . ($log['shortened'] ? ', the newest ' . count($log['lines']) . ' are shown' : '')
                . ($log['searched_all'] ? '.' : ' in the newest ' . self::formatBytes(SiteLogs::SEARCH_BYTES) . ' of the file. Download the full log to search older lines.') . '</p>';
            if ($count === 0) {
                return $html . '</section>';
            }
        } elseif ($log['lines'] === []) {
            return $html . '<p class="muted">The file is empty.</p></section>';
        } elseif ($log['shortened']) {
            $html .= '<p class="muted">Only the newest ' . count($log['lines']) . ' lines are shown. Download the full log to read all of it.</p>';
        }
        $lines = '';
        foreach ($log['lines'] as $line) {
            $tone = self::logLineTone($line);
            $lines .= '<span' . ($tone === null ? '' : ' class="log-' . $tone . '"') . '>' . self::logHighlighted($line, $query) . "</span>\n";
        }
        return $html . '<pre class="log" tabindex="0">' . $lines . '</pre></section>';
    }

    private static function logHighlighted(string $line, string $query): string
    {
        if ($query === '') {
            return self::logText($line);
        }
        $parts = preg_split('/(' . preg_quote($query, '/') . ')/i', $line, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return self::logText($line);
        }
        $html = '';
        foreach ($parts as $index => $part) {
            $html .= $index % 2 === 1 ? '<mark>' . self::logText($part) . '</mark>' : self::logText($part);
        }
        return $html;
    }

    private static function logLineTone(string $line): ?string
    {
        if (preg_match('/\b(?:PHP )?(?:Fatal error|Parse error|Uncaught|CRITICAL)\b/i', $line)) {
            return 'problem';
        }
        if (preg_match('/\b(?:PHP )?(?:Warning|Deprecated|Notice)\b/i', $line)) {
            return 'warning';
        }
        return null;
    }

    private static function logText(string $line): string
    {
        return htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function detailsItems(string $title, mixed $items): string
    {
        if (!is_array($items)) {
            return '<section class="card"><h2>' . $title . '</h2><p class="muted">Not known</p></section>';
        }
        $rows = '';
        foreach ($items as $item) {
            $rows .= '<tr><td>' . self::e((string) ($item['name'] ?? '')) . '</td><td>' . self::e((string) ($item['version'] ?? '')) . '</td><td>'
                . (($item['active'] ?? false) ? '<span class="badge ok">Active</span>' : '<span class="badge">Inactive</span>') . '</td></tr>';
        }
        return '<section class="card table-card"><h2>' . $title . '</h2>'
            . ($rows === '' ? '<p class="muted">None installed.</p>' : '<table class="overview"><thead><tr><th>Name</th><th>Version</th><th>State</th></tr></thead><tbody>' . $rows . '</tbody></table>')
            . '</section>';
    }

    private static function detailsSubsites(array $subsites): string
    {
        $rows = '';
        foreach ($subsites as $subsite) {
            $marks = '';
            foreach (['archived' => 'Archived', 'spam' => 'Spam'] as $flag => $label) {
                $marks .= ($subsite[$flag] ?? false) ? ' <span class="badge warning">' . $label . '</span>' : '';
            }
            $rows .= '<tr><td>' . self::e((string) ($subsite['url'] ?? '')) . $marks . '</td></tr>';
        }
        return '<section class="card table-card"><h2>Sub-sites</h2><table class="overview"><thead><tr><th>Address</th></tr></thead><tbody>' . $rows . '</tbody></table></section>';
    }

    private static function acceptedRisks(array $results, array $accepted, string $siteName, string $token): string
    {
        if ($results === []) {
            return '';
        }
        $items = '';
        foreach ($results as $result) {
            $risk = $accepted[$result->key()];
            $items .= '<li><strong>' . self::e(self::checkTitle($result->key())) . '</strong>'
                . ($risk['scope'] === 'all' ? ' <span class="badge">All sites</span>' : '')
                . '<p>' . self::e($risk['reason']) . '</p>'
                . '<p class="muted">Accepted by ' . self::e($risk['admin']) . ' on ' . gmdate('Y-m-d', $risk['time']) . '</p>'
                . '<form class="undo-risk" method="post">' . self::hidden('action', 'undo-risk') . self::hidden('site', $siteName)
                . self::hidden('key', $result->key()) . self::hidden('scope', $risk['scope']) . self::hidden('csrf_token', $token)
                . '<button type="submit">' . ($risk['scope'] === 'all' ? 'Undo for all sites' : 'Undo') . '</button></form></li>';
        }
        return '<details class="card finding"><summary>Accepted risks (' . count($results) . ')</summary><ul class="check-list">' . $items . '</ul></details>';
    }

    private static function acceptForm(CheckResult $result, string $siteName, string $token): string
    {
        $id = 'reason-' . $result->key();
        return '<form class="accept-risk" method="post">' . self::hidden('action', 'accept-risk') . self::hidden('site', $siteName)
            . self::hidden('key', $result->key()) . self::hidden('csrf_token', $token)
            . '<div class="field"><label for="' . self::e($id) . '">Reason for accepting this risk</label>'
            . '<input id="' . self::e($id) . '" type="text" name="reason" maxlength="500" required></div>'
            . '<fieldset><legend>Applies to</legend>'
            . '<label class="choice"><input type="radio" name="scope" value="site" checked>This site</label>'
            . '<label class="choice"><input type="radio" name="scope" value="all"><span>All sites<span class="choice-note">Also applies to sites added later.</span></span></label></fieldset>'
            . '<button type="submit">Accept risk</button></form>';
    }

    private static function finding(CheckResult $result, string $siteName, string $token): string
    {
        return '<details class="finding"><summary><span class="badge ' . $result->status() . '">' . self::STATUS_LABELS[$result->status()] . '</span>'
            . '<strong>' . self::e(self::checkTitle($result->key())) . '</strong></summary>'
            . '<div class="finding-value"><p>' . self::e($result->message()) . '</p>' . self::healthValue($result->value(), $result->key())
            . ($result->status() === 'unknown' ? '' : self::acceptForm($result, $siteName, $token)) . '</div></details>';
    }

    public static function checkTitle(string $key): string
    {
        return self::CHECK_TITLES[$key] ?? self::htaccessTitle($key) ?? 'Check';
    }

    private static function callout(string $message): string
    {
        return '<p class="notice" role="alert">' . self::e($message) . '</p>';
    }

    private static function siteTabs(string $siteName, string $current, string $token, bool $hasUsers = true): string
    {
        $links = '';
        foreach (['users' => 'Users', 'health' => 'Health', 'logs' => 'Logs', 'details' => 'Details'] as $tab => $label) {
            if ($tab === 'users' && !$hasUsers) {
                continue;
            }
            $links .= '<a' . ($tab === $current ? ' aria-current="page"' : '') . ' href="?site=' . self::e(rawurlencode($siteName)) . '&amp;tab=' . $tab . '">' . $label . '</a>';
        }
        return '<div class="site-tabs"><nav aria-label="Site tabs">' . $links . '</nav>'
            . '<form method="post">' . self::hidden('action', 'check-site') . self::hidden('site', $siteName) . self::hidden('csrf_token', $token)
            . '<button type="submit">Check now</button></form></div>';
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

    public static function passwordSaved(string $siteName, string $password, bool $newUser, string $token, bool $sessionsStayActive = false): string
    {
        $body = '<p>' . ($newUser ? 'The user is added and the password is saved.' : 'The password is saved.') . '</p>'
            . ($sessionsStayActive ? '<p>Open sessions of this user stay active until they expire.</p>' : '')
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
        $brand = '<span class="brand-mark">' . self::icon('key') . '</span><span class="brand-name">WP FTP ControlTower</span>';
        if ($section === null) {
            $header = '<header class="brand">' . $brand . '</header>';
        } else {
            $links = '';
            $icons = ['Sites' => 'globe', 'Administrators' => 'users', 'Change log' => 'clock'];
            foreach (['Sites' => './', 'Administrators' => '?page=admins', 'Change log' => '?page=log'] as $name => $href) {
                $links .= '<a' . ($name === $section ? ' aria-current="page"' : '') . ' href="' . $href . '">' . self::icon($icons[$name]) . '<span>' . $name . '</span></a>';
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
            . '<title>' . self::e($title) . ' - WP FTP ControlTower</title>'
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
