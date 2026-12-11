<?php

class RequestHandler
{
    private const HTML = 'text/html; charset=utf-8';
    private const DEFAULT_ROLE = 'subscriber';
    private const LOGGED_ACTIONS = ['reset-password', 'add-user', 'accept-risk', 'undo-risk', 'accept-public-file', 'undo-public-file', 'remove-admin', 'cancel-invite', 'invite-options', 'invite', 'join-options', 'join', 'register-options', 'register'];
    private const JSON_ACTIONS = ['invite-options', 'invite', 'join-options', 'join', 'register-options', 'register'];
    private const CHANGE_LOG_UNAVAILABLE = 'The change log cannot be written, so no change is made. Ask the server administrator to fix the permissions of the data folder, then try again.';
    private const CHANGE_LOG_DOWNLOAD_UNAVAILABLE = 'The change log cannot be written, so the log file is not downloaded. Ask the server administrator to fix the permissions of the data folder, then try again.';
    private const CHANGE_LOG_MISSING = 'The change is made, but it is missing from the change log. Ask the server administrator to fix the permissions of the data folder.';

    private ?string $changeLogNote = null;
    private array $config;
    private AdminSession $session;
    private string $toolFolder;
    private AdminStore $store;
    private PasskeyLogin $passkeys;
    private ChangeLog $changeLog;

    public function __construct(array $config, AdminSession $session, string $toolFolder)
    {
        $this->config = $config;
        $this->session = $session;
        $this->toolFolder = $toolFolder;
        $this->store = new AdminStore($toolFolder . '/data');
        $this->passkeys = new PasskeyLogin($config['host'], $this->store);
        $this->changeLog = new ChangeLog($toolFolder . '/data/changelog.php');
    }

    public function run(string $method): array
    {
        try {
            return $method === 'POST' ? $this->post() : $this->get();
        } catch (PasskeyException $error) {
            return $this->message(500, $error->getMessage());
        }
    }

    private function get(): array
    {
        if ($this->store->admins() === []) {
            return $this->html(200, Pages::setup($this->session->csrfToken()));
        }
        $admin = $this->currentAdmin();
        $token = $this->session->csrfToken();
        if ($admin === null) {
            return $this->html(200, Pages::login($token));
        }
        if (($_GET['page'] ?? null) === 'admins') {
            return $this->adminsView($admin, $token);
        }
        if (($_GET['page'] ?? null) === 'log') {
            return $this->html(200, Pages::changeLog($this->changeLog->newest(200), $token));
        }
        if (($_GET['page'] ?? null) === 'public-files') {
            return $this->html(200, Pages::publicFiles((new ResultStore($this->toolFolder . '/data'))->account(), (new AcceptedRisks($this->toolFolder . '/data'))->forSite(''), $token));
        }
        if (isset($_GET['page'])) {
            return $this->notFound();
        }
        if (!isset($_GET['site'])) {
            return $this->homeView($token);
        }
        $site = $this->findSite($_GET['site']);
        if ($site === null) {
            return $this->notFound();
        }
        $tab = $_GET['tab'] ?? ($site->hasUsers() ? 'users' : 'health');
        if (!in_array($tab, ['users', 'health', 'logs', 'details'], true) || ($tab === 'users' && !$site->hasUsers())) {
            return $this->notFound();
        }
        if ($tab === 'details') {
            $record = (new ResultStore($this->toolFolder . '/data'))->site($site->name());
            return $this->html(200, Pages::siteDetails($site->name(), $record, $this->session->csrfToken(), $site->hasUsers()));
        }
        if ($tab === 'logs') {
            return $this->logsView($site, $admin);
        }
        if ($tab === 'health') {
            $record = (new ResultStore($this->toolFolder . '/data'))->site($site->name());
            return $this->html(200, Pages::siteHealth($site->name(), $record, ($_GET['notice'] ?? null) === 'save-failed', time(), $this->session->csrfToken(), new AcceptedRisks($this->toolFolder . '/data'), $site->hasUsers()));
        }
        if (!isset($_GET['reset'])) {
            return $this->siteView($site);
        }
        return $this->resetView($site, $_GET['reset']);
    }

    private function post(): array
    {
        $token = $_POST['csrf_token'] ?? null;
        if (!is_string($token) || !$this->session->csrfTokenIsValid($token)) {
            return $this->message(403, 'The page has expired. Reload the page and try again.');
        }
        $action = $this->field('action');
        $passkeyActions = ['register-options', 'register', 'join-options', 'join', 'login-options', 'login'];
        if (in_array($action, $passkeyActions, true)) {
            return $this->changeLogRefusal($action) ?? $this->passkeyAction($action);
        }
        $admin = $this->currentAdmin();
        if ($admin === null) {
            return $this->message(403, 'You are not logged in. Open the start page and log in with your passkey.');
        }
        $refusal = $this->changeLogRefusal($action);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($action === 'logout') {
            session_regenerate_id(true);
            $_SESSION = [];
            return ['status' => 303, 'type' => self::HTML, 'body' => '', 'location' => './'];
        }
        if ($action === 'invite-options' || $action === 'invite') {
            return $this->inviteAction($action, $admin);
        }
        if ($action === 'remove-admin' || $action === 'cancel-invite') {
            return $this->adminChange($action, $admin);
        }
        if ($action === 'check-site' || $action === 'check-account') {
            return $this->checkAction($action);
        }
        if ($action === 'accept-public-file' || $action === 'undo-public-file') {
            return $this->publicFileAction($action, $admin);
        }
        $site = $this->findSite($_POST['site'] ?? null);
        if ($site === null) {
            return $this->notFound();
        }
        if (($action === 'reset-password' || $action === 'add-user') && !$site->hasUsers()) {
            return $this->notFound();
        }
        if ($action === 'reset-password') {
            return $this->resetPassword($site, $admin);
        }
        if ($action === 'add-user') {
            return $this->addUser($site, $admin);
        }
        if ($action === 'accept-risk' || $action === 'undo-risk') {
            return $this->riskAction($action, $site, $admin);
        }
        return $this->message(400, 'This action is not known.');
    }

    private function riskAction(string $action, Site $site, array $admin): array
    {
        $key = $this->field('key');
        $scope = $this->field('scope') === 'all' ? 'all' : 'site';
        $risks = new AcceptedRisks($this->toolFolder . '/data');
        $title = Pages::checkTitle($key);
        $logSite = $scope === 'all' ? '' : $site->name();
        try {
            if ($action === 'undo-risk') {
                if ($risks->undo($key, $scope, $site->name())) {
                    $this->logChange($admin['name'], 'Undid accepted risk', $logSite, '', $title);
                }
                return $this->redirect('?site=' . urlencode($site->name()) . '&tab=health');
            }
            return $this->acceptRisk($risks, $key, $scope, $site, $admin, $title, $logSite);
        } catch (RuntimeException $error) {
            return $this->message(500, 'The change could not be saved. Check that the data folder of this tool can be written.');
        }
    }

    private function acceptRisk(AcceptedRisks $risks, string $key, string $scope, Site $site, array $admin, string $title, string $logSite): array
    {
        $reason = trim($this->field('reason'));
        $refusal = $this->reasonRefusal($reason);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!$this->hasFinding($site->name(), $key)) {
            return $this->message(400, 'Only a warning or a problem can be accepted.');
        }
        $risks->accept($key, $scope, $site->name(), $reason, $admin['name'], time());
        $this->logChange($admin['name'], 'Accepted risk', $logSite, '', $title . ': ' . $reason);
        return $this->redirect('?site=' . urlencode($site->name()) . '&tab=health');
    }

    private function reasonRefusal(string $reason): ?array
    {
        if ($reason === '') {
            return $this->message(400, 'Enter a reason for accepting this risk.');
        }
        if (mb_strlen($reason) > 500) {
            return $this->message(400, 'Shorten the reason to 500 characters or fewer.');
        }
        return null;
    }

    private function publicFileAction(string $action, array $admin): array
    {
        $key = $this->field('key');
        $risks = new AcceptedRisks($this->toolFolder . '/data');
        $redirect = '?page=public-files';
        try {
            if ($action === 'undo-public-file') {
                if (strpos($key, 'public_file:') !== 0) {
                    return $this->message(400, 'Only a public file can be undone.');
                }
                if ($risks->undo($key, 'all', '')) {
                    $this->logChange($admin['name'], 'Undid accepted risk', '', '', preg_replace('/^public_file:(.*)\|\d+\|\d+$/s', '$1', $key));
                }
                return $this->redirect($redirect);
            }
            $reason = trim($this->field('reason'));
            $refusal = $this->reasonRefusal($reason);
            if ($refusal !== null) {
                return $refusal;
            }
            $path = $this->publicFilePath($key);
            if ($path === null) {
                return $this->message(400, 'Only a listed public file can be accepted.');
            }
            $risks->accept($key, 'all', '', $reason, $admin['name'], time());
            $this->logChange($admin['name'], 'Accepted risk', '', '', $path . ': ' . $reason);
            return $this->redirect($redirect);
        } catch (RuntimeException $error) {
            return $this->message(500, 'The change could not be saved. Check that the data folder of this tool can be written.');
        }
    }

    private function publicFilePath(string $key): ?string
    {
        if (strpos($key, 'public_file:') !== 0) {
            return null;
        }
        $account = (new ResultStore($this->toolFolder . '/data'))->account();
        foreach ($account['results'] ?? [] as $result) {
            if ($result->key() !== 'public_files') {
                continue;
            }
            foreach ($result->value()['files'] ?? [] as $file) {
                if (($file['key'] ?? null) === $key) {
                    return $file['path'];
                }
            }
        }
        return null;
    }

    private function hasFinding(string $siteName, string $key): bool
    {
        $record = (new ResultStore($this->toolFolder . '/data'))->site($siteName);
        foreach ($record['results'] ?? [] as $result) {
            if ($result->key() === $key && in_array($result->status(), ['warning', 'problem'], true)) {
                return true;
            }
        }
        return false;
    }

    private function changeLogRefusal(string $action): ?array
    {
        if (!in_array($action, self::LOGGED_ACTIONS, true) || $this->changeLog->canWrite()) {
            return null;
        }
        return in_array($action, self::JSON_ACTIONS, true)
            ? $this->json(503, ['error' => self::CHANGE_LOG_UNAVAILABLE])
            : $this->message(503, self::CHANGE_LOG_UNAVAILABLE);
    }

    private function logChange(string $admin, string $action, string $site = '', string $login = '', string $detail = ''): void
    {
        try {
            $this->changeLog->append(time(), $admin, $action, $site, $login, $detail);
        } catch (RuntimeException $error) {
            $this->changeLogNote = self::CHANGE_LOG_MISSING;
        }
    }

    private function currentAdmin(): ?array
    {
        if (!$this->session->isLoggedIn(time())) {
            return null;
        }
        $admin = $this->store->find($this->session->adminId());
        if ($admin === null) {
            $this->session->logOut();
        }
        return $admin;
    }

    private function passkeyAction(string $action): array
    {
        if ($action === 'login-options') {
            $options = $this->passkeys->loginOptions();
            $_SESSION['login'] = ['challenge' => $options['challenge']];
            return $this->json(200, $options['options']);
        }
        if ($action === 'login') {
            return $this->finish('login', function ($state) {
                $admin = $this->passkeys->finishLogin($_POST, $state['challenge']);
                session_regenerate_id(true);
                $this->session->logIn($admin['id'], time());
            });
        }
        if ($action === 'join-options' || $action === 'join') {
            return $this->joinAction($action);
        }
        if ($this->store->isSetUp()) {
            return $this->json(409, ['error' => 'An administrator already exists. Log in to add more administrators.']);
        }
        if (!AccessPolicy::setupCodeIsValid($this->config, trim($this->field('setup_code')))) {
            return $this->json(403, ['error' => 'The setup code is not correct.']);
        }
        if ($action === 'register-options') {
            return $this->registrationOptions('register', $this->field('name'));
        }
        return $this->finish('register', function ($state) {
            $admin = $this->passkeys->finishRegistration($_POST, $state['challenge'], $state['admin_id']);
            $this->store->addFirstAdmin($admin + ['name' => $this->field('name')]);
            $this->logChange($this->field('name'), 'Registered');
        });
    }

    private function joinAction(string $action): array
    {
        $code = trim($this->field('invite_code'));
        if ($action === 'join-options') {
            $invite = $this->store->findInvite($code, time());
            if ($invite === null) {
                return $this->json(403, ['error' => AdminStore::INVALID_INVITE]);
            }
            return $this->registrationOptions('join', $invite['name']);
        }
        return $this->finish('join', function ($state) use ($code) {
            $admin = $this->passkeys->finishRegistration($_POST, $state['challenge'], $state['admin_id']);
            $name = $this->store->addFromInvite($code, $admin, time());
            $this->logChange($name, 'Registered');
        });
    }

    private function registrationOptions(string $stateKey, string $name): array
    {
        try {
            $options = $this->passkeys->registrationOptions($name);
        } catch (PasskeyException $error) {
            return $this->json(400, ['error' => $error->getMessage()]);
        }
        $_SESSION[$stateKey] = ['challenge' => $options['challenge'], 'admin_id' => $options['admin_id']];
        return $this->json(200, $options['options']);
    }

    private function finish(string $stateKey, callable $work): array
    {
        $state = $_SESSION[$stateKey] ?? null;
        unset($_SESSION[$stateKey]);
        if (!is_array($state)) {
            return $this->json(400, ['error' => 'The request has expired. Try again.']);
        }
        try {
            $result = $work($state);
        } catch (PasskeyException $error) {
            return $this->json(400, ['error' => $error->getMessage()]);
        }
        return $this->json(200, $result ?? ['ok' => true]);
    }

    private function inviteAction(string $action, array $admin): array
    {
        if ($action === 'invite-options') {
            try {
                $this->store->freeName($this->field('name'));
            } catch (PasskeyException $error) {
                return $this->json(400, ['error' => $error->getMessage()]);
            }
            $options = $this->passkeys->loginOptions();
            $_SESSION['invite'] = ['challenge' => $options['challenge']];
            return $this->json(200, $options['options']);
        }
        return $this->finish('invite', function ($state) use ($admin) {
            $signer = $this->passkeys->finishLogin($_POST, $state['challenge']);
            if ($signer['id'] !== $admin['id']) {
                throw new PasskeyException('This passkey does not belong to the administrator who is logged in.');
            }
            $code = $this->store->createInvite($admin['id'], $this->field('name'), time());
            $this->logChange($admin['name'], 'Invited', '', trim($this->field('name')));
            return ['code' => $code];
        });
    }

    private function checkAction(string $action): array
    {
        $root = dirname($this->toolFolder);
        $sites = SiteFinder::find($root, $this->toolFolder);
        $name = $this->field('site');
        $site = null;
        foreach ($sites as $candidate) {
            if ($candidate->name() === $name) {
                $site = $candidate;
            }
        }
        if ($action === 'check-site' && $site === null) {
            return $this->notFound();
        }
        $asJson = $this->field('respond') === 'json';
        session_write_close();
        $store = new ResultStore($this->toolFolder . '/data');
        $scan = new SiteScan('time', $store, new HealthReport('time'));
        try {
            if ($action === 'check-account') {
                $scan->scanAccount($root, $sites, $this->toolFolder);
            } else {
                $scan->scanSite($site, $sites, $root);
            }
        } catch (RuntimeException $error) {
            return $asJson
                ? $this->json(200, ['ok' => false, 'name' => $name, 'message' => 'The result could not be saved. Ask the server administrator to fix the permissions of the data folder, then check again.'])
                : $this->redirect('?site=' . urlencode($name) . '&tab=health&notice=save-failed');
        }
        if ($action === 'check-account') {
            return $asJson ? $this->json(200, ['ok' => true]) : $this->redirect('./');
        }
        if ($asJson) {
            $record = $store->site($name);
            if ($record === null) {
                return $this->json(200, ['ok' => false, 'name' => $name, 'message' => 'The result could not be read after the check. Check the site again.']);
            }
            $status = $record['problem'] !== null ? 'unreadable' : SiteTable::summary($record, new AcceptedRisks($this->toolFolder . '/data'), $name)->worst();
            return $this->json(200, ['ok' => true, 'name' => $name, 'status' => $status]);
        }
        return $this->redirect('?site=' . urlencode($name) . '&tab=health');
    }

    private function redirect(string $location): array
    {
        return ['status' => 303, 'type' => self::HTML, 'body' => '', 'location' => $location];
    }

    private function homeView(string $token): array
    {
        $sites = SiteFinder::find(dirname($this->toolFolder), $this->toolFolder);
        $store = new ResultStore($this->toolFolder . '/data');
        $search = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
        $filter = in_array($_GET['filter'] ?? null, ['attention', 'unchecked'], true) ? $_GET['filter'] : 'all';
        $risks = new AcceptedRisks($this->toolFolder . '/data');
        $rows = SiteTable::rows($sites, $store, time(), $search, $filter, $risks);
        return $this->html(200, Pages::siteList($rows, count($sites), $store->account(), $search, $filter, $token, $risks->forSite('')));
    }

    private function adminsView(array $admin, string $token): array
    {
        if (!isset($_GET['remove'])) {
            return $this->html(200, Pages::admins($this->store->admins(), $this->store->invites(time()), $admin['id'], $token));
        }
        $target = is_string($_GET['remove']) ? $this->store->find($_GET['remove']) : null;
        return $target === null ? $this->notFound() : $this->html(200, Pages::removeConfirmation($target, $token));
    }

    private function adminChange(string $action, array $admin): array
    {
        try {
            if ($action === 'remove-admin') {
                $name = $this->store->removeAdmin($admin['id'], $this->field('admin_id'));
                $this->logChange($admin['name'], 'Removed administrator', '', $name);
            } else {
                $name = $this->store->cancelInvite($admin['id'], $this->field('invite_id'));
                $this->logChange($admin['name'], 'Cancelled invite', '', $name);
            }
        } catch (PasskeyException $error) {
            return $this->message(400, $error->getMessage());
        }
        if ($this->changeLogNote !== null) {
            return $this->adminsView($admin, $this->session->csrfToken());
        }
        return ['status' => 303, 'type' => self::HTML, 'body' => '', 'location' => '?page=admins'];
    }

    private function logsView(Site $site, array $admin): array
    {
        $record = (new ResultStore($this->toolFolder . '/data'))->site($site->name());
        $known = [];
        foreach ($record['results'] ?? [] as $result) {
            if ($result->key() === 'error_logs' && is_array($result->value())) {
                foreach ($result->value() as $entry) {
                    $known[] = $entry['path'] ?? null;
                }
            }
        }
        $logs = new SiteLogs($site);
        if (isset($_GET['download'])) {
            return $this->downloadLog($site, $admin, $logs, $_GET['download'], $known);
        }
        $query = is_string($_GET['q'] ?? null) ? trim(substr($_GET['q'], 0, SiteLogs::MAX_QUERY_LENGTH)) : '';
        session_write_close();
        $found = $logs->read($known, $query);
        return $this->html(200, Pages::siteLogs($site->name(), $found['logs'], $found['notes'], $query, $this->session->csrfToken(), $site->hasUsers()));
    }

    private function downloadLog(Site $site, array $admin, SiteLogs $logs, $relative, array $known): array
    {
        $real = is_string($relative) ? $logs->locate($relative, $known) : null;
        if ($real === null || !is_readable($real)) {
            return $this->notFound();
        }
        try {
            $this->changeLog->append(time(), $admin['name'], 'Downloaded log', $site->name(), $relative);
        } catch (RuntimeException $error) {
            return $this->message(503, self::CHANGE_LOG_DOWNLOAD_UNAVAILABLE);
        }
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($site->name(), '/') . '-' . str_replace('/', '-', $relative));
        return ['status' => 200, 'type' => 'text/plain; charset=utf-8', 'body' => '', 'file' => $real, 'filename' => $name];
    }

    private function resetView(Site $site, $userId): array
    {
        $token = $this->session->csrfToken();
        try {
            $users = $this->openStore($site)->users();
        } catch (UserStoreException $error) {
            return $this->html(200, Pages::notice($site->name(), $error->getMessage(), $token));
        }
        foreach ($users as $user) {
            if (is_string($userId) && (string) $user['id'] === $userId) {
                return $this->html(200, Pages::resetConfirmation($site->name(), $user, $token));
            }
        }
        return $this->notFound();
    }

    private function siteView(Site $site, ?string $error = null, array $values = []): array
    {
        $token = $this->session->csrfToken();
        if ($site->config() !== null && $site->config()->isMultisite()) {
            return $this->html(200, Pages::siteTab($site->name(), 'users', '<p>User management is not available for multisite installs. Use the Health and Details tabs for this site.</p>', $token, [], $site->hasUsers()));
        }
        try {
            $store = $this->openStore($site);
            $users = $store->users();
            $roles = $store->roles();
        } catch (UserStoreException $problem) {
            return $this->html(200, Pages::siteTab($site->name(), 'users', '<p class="error" role="alert">' . htmlspecialchars($problem->getMessage(), ENT_QUOTES) . '</p>', $token, [], $site->hasUsers()));
        }
        $joomla = $site->type() === 'joomla';
        $defaultRole = $joomla ? self::joomlaDefaultRole($roles) : self::DEFAULT_ROLE;
        $values += ['login' => '', 'name' => '', 'email' => '', 'role' => $defaultRole];
        return $this->html(200, Pages::users($site->name(), $users, $roles, $token, $error, $values, $joomla));
    }

    public static function joomlaDefaultRole(array $roles): string
    {
        foreach (['2', '18'] as $registered) {
            if (array_key_exists($registered, $roles)) {
                return $registered;
            }
        }
        return '';
    }

    private function resetPassword(Site $site, array $admin): array
    {
        $password = PasswordGenerator::generate();
        $userId = (int) $this->field('user');
        try {
            $store = $this->openStore($site);
            $store->resetPassword($userId, $password);
            $login = '';
            foreach ($store->users() as $user) {
                if ($user['id'] === $userId) {
                    $login = $user['login'];
                }
            }
        } catch (UserStoreException $error) {
            return $this->html(200, Pages::notice($site->name(), $error->getMessage(), $this->session->csrfToken()));
        }
        $this->logChange($admin['name'], 'Reset password', $site->name(), $login);
        return $this->html(200, Pages::passwordSaved($site->name(), $password, false, $this->session->csrfToken(), $site->type() === 'joomla' && !$site->joomlaConfig()->sessionsInDatabase()));
    }

    private function addUser(Site $site, array $admin): array
    {
        $values = ['login' => $this->field('login'), 'name' => $this->field('name'), 'email' => $this->field('email'), 'role' => $this->field('role')];
        $password = PasswordGenerator::generate();
        try {
            $this->openStore($site)->addUser($values['login'], $values['email'], $values['role'], $password, $values['name']);
        } catch (UserStoreException $error) {
            return $this->siteView($site, $error->getMessage(), $values);
        }
        $this->logChange($admin['name'], 'Added user', $site->name(), $values['login']);
        return $this->html(200, Pages::passwordSaved($site->name(), $password, true, $this->session->csrfToken()));
    }

    private function openStore(Site $site): UserDirectory
    {
        return UserDirectories::forSite($site);
    }

    private function findSite($name): ?Site
    {
        foreach (SiteFinder::find(dirname($this->toolFolder), $this->toolFolder) as $site) {
            if ($site->name() === $name) {
                return $site;
            }
        }
        return null;
    }

    private function field(string $name): string
    {
        return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    }

    private function html(int $status, string $body): array
    {
        if ($this->changeLogNote !== null) {
            $body = str_replace('</header>', '</header><p class="error" role="alert">' . htmlspecialchars($this->changeLogNote, ENT_QUOTES) . '</p>', $body);
        }
        return ['status' => $status, 'type' => self::HTML, 'body' => $body];
    }

    private function message(int $status, string $text): array
    {
        return $this->html($status, Pages::refusal($text));
    }

    private function notFound(): array
    {
        return $this->message(404, 'This page was not found.');
    }

    private function json(int $status, $data): array
    {
        if ($this->changeLogNote !== null && $status === 200) {
            $data = (array) $data + ['note' => $this->changeLogNote];
        }
        return ['status' => $status, 'type' => 'application/json', 'body' => json_encode($data)];
    }
}
