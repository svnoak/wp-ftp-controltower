<?php

// Each case starts a copy of the tool behind php -S and sends real HTTP requests to it.

require_once __DIR__ . '/SoftwareAuthenticator.php';
require_once __DIR__ . '/WordPressDatabase.php';
require_once __DIR__ . '/JoomlaDatabase.php';
require_once __DIR__ . '/WebAuthnOptions.php';

const PAGES_SETUP_CODE = 'setup-code-for-pages-tests';

class PagesRegistry
{
    public static array $processes = [];
    public static ?array $environment = null;
}

function pagesFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
}

function pagesRemove(string $path): void
{
    if (strpos($path, sys_get_temp_dir() . '/pages-test-') === 0) {
        exec('rm -rf ' . escapeshellarg($path));
    }
}

function pagesWriteSite(string $folder, ?string $configSource): void
{
    mkdir($folder, 0700, true);
    file_put_contents($folder . '/wp-load.php', "<?php\n");
    if ($configSource !== null) {
        file_put_contents($folder . '/wp-config.php', $configSource);
    }
}

function pagesSiteConfig(array $fixture, string $host, string $password): string
{
    return "<?php\n"
        . "define('DB_NAME', '" . $fixture['dbName'] . "');\n"
        . "define('DB_USER', '" . $fixture['dbUser'] . "');\n"
        . "define('DB_PASSWORD', '" . $password . "');\n"
        . "define('DB_HOST', '" . $host . "');\n"
        . "\$table_prefix = '" . $fixture['prefix'] . "';\n";
}

// Builds the public folder, the fixture sites and the database once per process.
function pagesEnvironment(): array
{
    if (PagesRegistry::$environment !== null) {
        return PagesRegistry::$environment;
    }
    $fixture = userStoreFixture();
    $root = sys_get_temp_dir() . '/pages-test-' . bin2hex(random_bytes(6));
    mkdir($root, 0700);
    $public = $root . '/public';
    $databaseHost = '127.0.0.1:' . $fixture['port'];
    pagesWriteSite($public . '/main', pagesSiteConfig($fixture, $databaseHost, $fixture['dbPassword']));
    pagesWriteSite($public . '/broken', null);
    pagesWriteSite($public . '/unreachable', pagesSiteConfig($fixture, '127.0.0.1:1', 'unreachable-secret-pw'));
    pagesWriteSite($root . '/other', pagesSiteConfig($fixture, $databaseHost, $fixture['dbPassword']));
    $aliceId = userStoreInsertUser($fixture, 'alice', 'alice@example.com', 'editor');
    $bobId = userStoreInsertUser($fixture, 'bob', 'bob@example.com', 'subscriber');
    $fixture['db']->query("UPDATE `" . $fixture['users'] . "` SET display_name = '<script>alert(1)</script>' WHERE ID = " . $bobId);
    register_shutdown_function(function () use ($root) {
        foreach (PagesRegistry::$processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        pagesRemove($root);
    });
    PagesRegistry::$environment = ['fixture' => $fixture, 'root' => $root, 'public' => $public, 'aliceId' => $aliceId, 'bobId' => $bobId, 'counter' => 0];
    return PagesRegistry::$environment;
}

// Options: allowedIps, noConfig, configSource, emptyPublic.
function pagesStart(array $options = []): array
{
    pagesEnvironment();
    $number = ++PagesRegistry::$environment['counter'];
    $publicFolder = PagesRegistry::$environment['public'];
    if (!empty($options['emptyPublic'])) {
        $publicFolder = PagesRegistry::$environment['root'] . '/empty-' . $number;
        mkdir($publicFolder, 0700);
    }
    $directory = $publicFolder . '/tool-' . $number;
    mkdir($directory, 0700);
    exec('cp -R ' . escapeshellarg(dirname(__DIR__)) . '/. ' . escapeshellarg($directory));
    exec('rm -rf ' . escapeshellarg($directory . '/config.php') . ' ' . escapeshellarg($directory . '/data'));
    $port = pagesFreePort();
    $host = 'localhost:' . $port;
    $config = ['host' => $host, 'setup_code_hash' => hash('sha256', PAGES_SETUP_CODE), 'allowed_ips' => $options['allowedIps'] ?? []];
    if (isset($options['configSource'])) {
        file_put_contents($directory . '/config.php', $options['configSource']);
    } elseif (empty($options['noConfig'])) {
        file_put_contents($directory . '/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
        chmod($directory . '/config.php', 0600);
    }
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'html_errors=0', '-S', '127.0.0.1:' . $port, '-t', $directory], $descriptors, $pipes);
    PagesRegistry::$processes[$number] = $process;
    $ready = false;
    for ($attempt = 0; $attempt < 50 && !$ready; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($probe) {
            fclose($probe);
            $ready = true;
        } else {
            usleep(100000);
        }
    }
    assertTrueValue($ready, 'web server started');
    return ['number' => $number, 'dir' => $directory, 'port' => $port, 'host' => $host, 'config' => $config];
}

function pagesStop(array $app): void
{
    $process = PagesRegistry::$processes[$app['number']] ?? null;
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    unset(PagesRegistry::$processes[$app['number']]);
    pagesRemove($app['dir']);
}

function pagesWithApp(array $options, callable $body): void
{
    $app = pagesStart($options);
    try {
        $body($app);
    } finally {
        pagesStop($app);
    }
}

class PagesClient
{
    public array $cookies = [];
    private array $app;

    public function __construct(array $app)
    {
        $this->app = $app;
    }

    public function get(string $path, array $headers = []): array
    {
        return $this->request('GET', $path, null, $headers);
    }

    public function post(string $path, array $fields, array $headers = []): array
    {
        return $this->request('POST', $path, http_build_query($fields), $headers);
    }

    private function request(string $method, string $path, ?string $content, array $headers): array
    {
        $lines = ['Host: ' . ($headers['Host'] ?? $this->app['host'])];
        unset($headers['Host']);
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $lines[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $http = ['method' => $method, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30];
        if ($content !== null) {
            $lines[] = 'Content-Type: application/x-www-form-urlencoded';
            $http['content'] = $content;
        }
        $http['header'] = implode("\r\n", $lines);
        $body = @file_get_contents('http://127.0.0.1:' . $this->app['port'] . $path, false, stream_context_create(['http' => $http]));
        $rawHeaders = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);
        if ($body === false || !is_array($rawHeaders)) {
            throw new Exception('no response for ' . $method . ' ' . $path);
        }
        preg_match('#^HTTP/\S+ (\d+)#', $rawHeaders[0], $status);
        $parsed = [];
        foreach (array_slice($rawHeaders, 1) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))][] = trim($value);
        }
        foreach ($parsed['set-cookie'] ?? [] as $cookie) {
            [$pair] = explode(';', $cookie, 2);
            if (strpos($pair, '=') !== false) {
                [$name, $value] = explode('=', $pair, 2);
                $this->cookies[$name] = $value;
            }
        }
        return ['status' => (int) $status[1], 'headers' => $parsed, 'body' => $body];
    }
}

function pagesToken(array $response): string
{
    assertSameValue(1, preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/', $response['body'], $match), 'the page has a csrf-token meta tag');
    return html_entity_decode($match[1], ENT_QUOTES);
}

function pagesFindChallenge($data): ?string
{
    if (!is_array($data)) {
        return null;
    }
    if (isset($data['challenge'])) {
        return webAuthnDecodeBinary($data['challenge']);
    }
    foreach ($data as $child) {
        $found = pagesFindChallenge($child);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

function pagesChallengeOf(array $response): string
{
    assertSameValue(200, $response['status'], 'options status');
    $challenge = pagesFindChallenge(json_decode($response['body'], true));
    assertTrueValue($challenge !== null, 'the options JSON holds a challenge as =?BINARY?B?...?=');
    return $challenge;
}

function pagesRegister(PagesClient $client, array $app, string $name = 'Alice', string $setupCode = PAGES_SETUP_CODE): SoftwareAuthenticator
{
    $token = pagesToken($client->get('/'));
    $options = $client->post('/', ['action' => 'register-options', 'setup_code' => $setupCode, 'name' => $name, 'csrf_token' => $token]);
    $challenge = pagesChallengeOf($options);
    $authenticator = new SoftwareAuthenticator();
    $response = $authenticator->create($challenge, $app['host'], ['origin' => 'http://' . $app['host']]);
    $result = $client->post('/', ['action' => 'register', 'setup_code' => $setupCode, 'name' => $name, 'csrf_token' => $token] + $response);
    assertSameValue(200, $result['status'], 'register status: ' . $result['body']);
    return $authenticator;
}

function pagesAdminStore(array $app): AdminStore
{
    return new AdminStore($app['dir'] . '/data');
}

function pagesJoin(PagesClient $client, array $app, string $code): SoftwareAuthenticator
{
    $token = pagesToken($client->get('/'));
    $options = $client->post('/', ['action' => 'join-options', 'invite_code' => $code, 'csrf_token' => $token]);
    $challenge = pagesChallengeOf($options);
    $authenticator = new SoftwareAuthenticator();
    $response = $authenticator->create($challenge, $app['host'], ['origin' => 'http://' . $app['host']]);
    $result = $client->post('/', ['action' => 'join', 'invite_code' => $code, 'csrf_token' => $token] + $response);
    assertSameValue(200, $result['status'], 'join status: ' . $result['body']);
    return $authenticator;
}

function pagesAssertJsonError(array $response, string $label): void
{
    assertTrueValue($response['status'] >= 400 && $response['status'] < 500, $label . ' status ' . $response['status']);
    assertContainsText('application/json', implode(', ', $response['headers']['content-type'] ?? []), $label . ' content type');
    $data = json_decode($response['body'], true);
    assertTrueValue(is_array($data) && is_string($data['error'] ?? null) && $data['error'] !== '', $label . ' has an error message');
}

// Registers the first admin Alice and one invited admin Bob. Each has a logged in client.
function pagesWithTwoAdmins(callable $body): void
{
    pagesWithApp([], function ($app) use ($body) {
        $alice = new PagesClient($app);
        $aliceAuthenticator = pagesRegister($alice, $app, 'Alice');
        $aliceSession = pagesLogIn($alice, $app, $aliceAuthenticator);
        $store = pagesAdminStore($app);
        $aliceId = $store->admins()[0]['id'];
        $bob = new PagesClient($app);
        $bobAuthenticator = pagesJoin($bob, $app, $store->createInvite($aliceId, 'Bob', time()));
        $bobSession = pagesLogIn($bob, $app, $bobAuthenticator);
        $body($app, $store, ['client' => $alice, 'token' => $aliceSession['token'], 'id' => $aliceId, 'authenticator' => $aliceAuthenticator], ['client' => $bob, 'token' => $bobSession['token'], 'authenticator' => $bobAuthenticator]);
    });
}

// Returns the login response, the posted fields and the CSRF token of the logged in session.
function pagesLogIn(PagesClient $client, array $app, SoftwareAuthenticator $authenticator): array
{
    $token = pagesToken($client->get('/'));
    $options = $client->post('/', ['action' => 'login-options', 'csrf_token' => $token]);
    $challenge = pagesChallengeOf($options);
    $assertion = $authenticator->assert($challenge, $app['host'], ['origin' => 'http://' . $app['host']]);
    $fields = ['action' => 'login', 'csrf_token' => $token] + $assertion;
    $response = $client->post('/', $fields);
    assertSameValue(200, $response['status'], 'login status: ' . $response['body']);
    return ['response' => $response, 'fields' => $fields, 'token' => pagesToken($client->get('/')), 'tokenBefore' => $token];
}

function pagesLoggedIn(callable $body, array $options = []): void
{
    pagesWithApp($options, function ($app) use ($body) {
        $client = new PagesClient($app);
        $authenticator = pagesRegister($client, $app);
        $session = pagesLogIn($client, $app, $authenticator);
        $body($client, $session['token'], $app, pagesEnvironment());
    });
}

function pagesAssertHeaders(array $response, string $label): void
{
    $header = function (string $name) use ($response) {
        return implode(', ', $response['headers'][strtolower($name)] ?? []);
    };
    assertContainsText('no-store', $header('Cache-Control'), $label . ' Cache-Control');
    assertSameValue('no-referrer', strtolower($header('Referrer-Policy')), $label . ' Referrer-Policy');
    assertSameValue('DENY', strtoupper($header('X-Frame-Options')), $label . ' X-Frame-Options');
    assertSameValue('nosniff', strtolower($header('X-Content-Type-Options')), $label . ' X-Content-Type-Options');
    assertContainsText('noindex', $header('X-Robots-Tag'), $label . ' X-Robots-Tag');
    $policy = $header('Content-Security-Policy');
    assertContainsText("default-src 'none'", $policy, $label . ' CSP default-src');
    assertContainsText("frame-ancestors 'none'", $policy, $label . ' CSP frame-ancestors');
    assertContainsText("font-src 'self'", $policy, $label . ' CSP font-src');
    assertSameValue(false, stripos($policy, 'unsafe-inline') !== false, $label . ' CSP has no unsafe-inline');
    assertSameValue([], $response['headers']['strict-transport-security'] ?? [], $label . ' has no Strict-Transport-Security on localhost');
}

// Adds a site with its own database to the public folder. The callback prepares the database.
function pagesExtraSite(string $name, callable $prepare): array
{
    $environment = pagesEnvironment();
    $fixture = userStoreFixture();
    $prepare($fixture);
    pagesWriteSite($environment['public'] . '/' . $name, pagesSiteConfig($fixture, '127.0.0.1:' . $fixture['port'], $fixture['dbPassword']));
    return $fixture;
}

function pagesAssertLoginPageOrDenied(array $response, string $label): void
{
    $allowed = $response['status'] === 403 || ($response['status'] === 200 && stripos($response['body'], 'passkey') !== false);
    assertTrueValue($allowed, $label . ' gives the login page or 403, got ' . $response['status']);
    foreach (['alice', 'bob', 'site=main', 'old-hash-of-'] as $secret) {
        assertSameValue(false, stripos($response['body'], $secret) !== false, $label . ' hides ' . $secret);
    }
}

function pagesAssertRefusedWith(array $response, ?string $message, string $label): void
{
    assertSameValue(403, $response['status'], $label . ' status');
    assertContainsText((string) $message, html_entity_decode($response['body'], ENT_QUOTES), $label . ' message');
    foreach (['csrf-token', 'alice', 'site=main', 'passkey'] as $other) {
        assertSameValue(false, stripos($response['body'], $other) !== false, $label . ' shows no ' . $other);
    }
    pagesAssertHeaders($response, $label);
}

function pagesNewPassword(array $response): ?string
{
    if (!preg_match('/id="new-password"[^>]*>([^<]*)</', $response['body'], $match)) {
        return null;
    }
    return trim(html_entity_decode($match[1], ENT_QUOTES));
}

function pagesStoredHash(array $environment, string $where): string
{
    $row = $environment['fixture']['db']->query('SELECT user_pass FROM `' . $environment['fixture']['users'] . '` WHERE ' . $where)->fetch_row();
    return $row[0];
}

function pagesInput(string $html, string $name): string
{
    preg_match('/<input[^>]*name="' . preg_quote($name, '/') . '"[^>]*>/', $html, $match);
    return $match[0] ?? '';
}

function pagesChangeLog(array $app): ChangeLog
{
    return new ChangeLog($app['dir'] . '/data/changelog.php');
}

// Returns [admin, action, site, user] for each entry, oldest first.
function pagesLogRows(array $app, array $actions = []): array
{
    $rows = [];
    foreach (array_reverse(pagesChangeLog($app)->newest(1000)) as $entry) {
        if ($actions === [] || in_array($entry['action'], $actions, true)) {
            $rows[] = [$entry['admin'], $entry['action'], $entry['site'], $entry['login']];
        }
    }
    return $rows;
}

function pagesLogFile(array $app): string
{
    return (string) @file_get_contents($app['dir'] . '/data/changelog.php');
}

function pagesBlockLog(array $app): void
{
    $path = $app['dir'] . '/data/changelog.php';
    if (is_file($path)) {
        unlink($path);
    }
    mkdir($path, 0700, true);
    assertSameValue(false, pagesChangeLog($app)->canWrite(), 'the change log is blocked');
}

function pagesDecoded(array $response): string
{
    return str_replace('&amp;', '&', $response['body']);
}

// Asks for invite options, signs the challenge and posts the invite. Returns the last response.
function pagesInviteAs(PagesClient $client, array $app, string $token, SoftwareAuthenticator $authenticator, string $name): array
{
    $options = $client->post('/', ['action' => 'invite-options', 'name' => $name, 'csrf_token' => $token]);
    if ($options['status'] !== 200) {
        return $options;
    }
    $assertion = $authenticator->assert(pagesChallengeOf($options), $app['host'], ['origin' => 'http://' . $app['host']]);
    return $client->post('/', ['action' => 'invite', 'name' => $name, 'csrf_token' => $token] + $assertion);
}

function pagesAssertRefusedForChangeLog(array $response, string $label): void
{
    assertContainsText('change log', html_entity_decode($response['body'], ENT_QUOTES), $label . ' message');
}

function pagesSaveSite(array $app, string $name, int $checkedAt, ?int $users, array $results, ?string $problem = null): void
{
    (new ResultStore($app['dir'] . '/data'))->saveSite($name, $checkedAt, $users, $problem, [], $results);
}

function pagesRow(string $html, string $name): string
{
    preg_match('/<tr[^>]*data-site="' . preg_quote($name, '/') . '".*?<\/tr>/s', $html, $match);
    return $match[0] ?? '';
}

// Returns the site tab bar: the nav element with the label "Site tabs".
function pagesTabBar(string $html): string
{
    preg_match('/<nav[^>]*aria-label="Site tabs"[^>]*>.*?<\/nav>/s', $html, $match);
    return $match[0] ?? '';
}

function pagesSavedResults(bool $partial = false): array
{
    return [
        new CheckResult('wordpress_version', 'ok', '6.5.2', 'Fine.'),
        new CheckResult('site_url', 'ok', ['home' => 'https://main.example.com'], 'Fine.'),
        new CheckResult('core_update', 'warning', ['updates' => ['6.6']], 'Update.', $partial),
        new CheckResult('salts', 'problem', null, 'Bad salts.'),
    ];
}

function pagesAcceptFields(string $token, array $changes = []): array
{
    return $changes + ['action' => 'accept-risk', 'site' => 'main', 'key' => 'salts', 'scope' => 'site', 'reason' => 'Blocked by Cloudflare', 'csrf_token' => $token];
}

function pagesAcceptedFor(array $app, string $site = 'main'): array
{
    return (new AcceptedRisks($app['dir'] . '/data'))->forSite($site);
}

function pagesPublicFileKey(): string
{
    return 'public_file:backup.sql|2048|1700000000';
}

function pagesSavePublicFiles(array $app, array $changes = [], bool $partial = false): void
{
    $files = [['path' => 'backup.sql', 'kind' => 'database', 'size' => 2048, 'modified' => 1700000000, 'reason' => 'Dump file.', 'key' => pagesPublicFileKey()]];
    $value = $changes + ['files' => $files, 'more' => false, 'unreadable' => []];
    (new ResultStore($app['dir'] . '/data'))->saveAccount(time(), [new CheckResult('public_files', 'warning', $value, 'Public files found.', $partial)]);
}

// Returns the account panel section of the home page.
function pagesAccountPanel(string $html): string
{
    preg_match('/<section class="card account-panel".*?<\/section>/s', $html, $match);
    return $match[0] ?? '';
}

function pagesPublicFileFields(string $token, array $changes = []): array
{
    return $changes + ['action' => 'accept-public-file', 'key' => pagesPublicFileKey(), 'reason' => 'Needed by the shop', 'csrf_token' => $token];
}

function pagesAcceptedPublicFiles(array $app): array
{
    return (new AcceptedRisks($app['dir'] . '/data'))->forSite('');
}

function pagesSavedForAccepting(array $app): void
{
    pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
}

function pagesStaticSite(string $name): void
{
    $folder = pagesEnvironment()['public'] . '/' . $name;
    mkdir($folder, 0700, true);
    file_put_contents($folder . '/index.html', '<html></html>');
}

function pagesJoomlaSite(string $name, array $fixture, string $sessionHandler = 'database'): void
{
    $config = $fixture['config'];
    $folder = pagesEnvironment()['public'] . '/' . $name;
    mkdir($folder, 0700, true);
    file_put_contents($folder . '/configuration.php', "<?php\nclass JConfig {\n"
        . "    public \$host = '" . $config->databaseHost() . "';\n"
        . "    public \$user = '" . $config->databaseUser() . "';\n"
        . "    public \$password = '" . $config->databasePassword() . "';\n"
        . "    public \$db = '" . $config->databaseName() . "';\n"
        . "    public \$dbprefix = '" . $config->tablePrefix() . "';\n"
        . "    public \$dbtype = 'mysqli';\n"
        . "    public \$session_handler = '" . $sessionHandler . "';\n}\n");
    mkdir($folder . '/libraries/src', 0700, true);
    file_put_contents($folder . '/libraries/src/Version.php', "<?php\nnamespace Joomla\\CMS;\n\nfinal class Version\n{\n"
        . "    const MAJOR_VERSION = 4;\n    const MINOR_VERSION = 4;\n    const PATCH_VERSION = 0;\n}\n");
}

function pagesNewJoomlaSite(string $name, string $sessionHandler = 'database'): array
{
    pagesEnvironment();
    $fixture = joomlaFixture('4', 'jx_');
    pagesJoomlaSite($name, $fixture, $sessionHandler);
    return $fixture;
}

return [
    'without a passkey the home page is the setup page' => function () {
        pagesWithApp([], function ($app) {
            $response = (new PagesClient($app))->get('/');
            assertSameValue(200, $response['status'], 'status');
            assertContainsText('setup code', $response['body']);
            assertTrueValue(pagesToken($response) !== '', 'token');
            assertSameValue(false, stripos($response['body'], 'alice') !== false, 'no site data');
            pagesAssertHeaders($response, 'setup page');
        });
    },

    'a wrong setup code is refused' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $options = $client->post('/', ['action' => 'register-options', 'setup_code' => 'wrong-code', 'name' => 'Alice', 'csrf_token' => $token]);
            assertTrueValue($options['status'] >= 400 && $options['status'] < 500, 'register-options status ' . $options['status']);
            $authenticator = new SoftwareAuthenticator();
            $response = $authenticator->create(random_bytes(32), $app['host'], ['origin' => 'http://' . $app['host']]);
            $register = $client->post('/', ['action' => 'register', 'setup_code' => 'wrong-code', 'name' => 'Alice', 'csrf_token' => $token] + $response);
            assertTrueValue($register['status'] >= 400 && $register['status'] < 500, 'register status ' . $register['status']);
            assertContainsText('setup code', $client->get('/')['body'], 'still the setup page');
        });
    },

    'the right setup code registers a passkey and then stops working' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            pagesRegister($client, $app);
            $home = $client->get('/');
            assertContainsText('passkey', $home['body'], 'login page');
            assertSameValue(false, stripos($home['body'], 'setup code') !== false, 'no setup page');
            $options = $client->post('/', ['action' => 'register-options', 'setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => pagesToken($home)]);
            assertTrueValue($options['status'] >= 400 && $options['status'] < 500, 'code reused, status ' . $options['status']);
        });
    },

    'a login with the passkey works and changes the session ID' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $authenticator = pagesRegister($client, $app);
            $before = $client->cookies;
            assertTrueValue($before !== [], 'a session cookie exists before the login');
            $session = pagesLogIn($client, $app, $authenticator);
            foreach ($before as $name => $value) {
                assertTrueValue(isset($client->cookies[$name]) && $client->cookies[$name] !== $value, 'cookie ' . $name . ' changed');
            }
            assertSameValue(false, $session['token'] === $session['tokenBefore'], 'the CSRF token changed');
            $home = $client->get('/');
            assertContainsText('site=main', $home['body'], 'site list after login');
        });
    },

    'the login challenge works one time only' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $authenticator = pagesRegister($client, $app);
            $session = pagesLogIn($client, $app, $authenticator);
            $logout = $client->post('/', ['action' => 'logout', 'csrf_token' => $session['token']]);
            assertTrueValue($logout['status'] < 400, 'logout status ' . $logout['status']);
            $token = pagesToken($client->get('/'));
            $replay = $client->post('/', ['csrf_token' => $token] + $session['fields']);
            assertTrueValue($replay['status'] >= 400 && $replay['status'] < 500, 'replay status ' . $replay['status']);
            $home = $client->get('/');
            assertSameValue(false, stripos($home['body'], 'site=main') !== false, 'still logged out');
        });
    },

    'without a login every route gives the login page or a 403 and changes nothing' => function () {
        pagesWithApp([], function ($app) {
            $registered = new PagesClient($app);
            pagesRegister($registered, $app);
            $environment = pagesEnvironment();
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $id = $environment['aliceId'];
            $before = userStoreSnapshot($environment['fixture']);
            $responses = [
                'home' => $client->get('/'),
                'site' => $client->get('/?site=main'),
                'reset page' => $client->get('/?site=main&reset=' . $id),
                'unknown site' => $client->get('/?site=nope'),
                'reset' => $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => $id, 'csrf_token' => $token]),
                'add user' => $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'mallory', 'email' => 'mallory@example.com', 'role' => 'subscriber', 'csrf_token' => $token]),
                'logout' => $client->post('/', ['action' => 'logout', 'csrf_token' => $token]),
            ];
            foreach ($responses as $label => $response) {
                pagesAssertLoginPageOrDenied($response, $label);
            }
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
        });
    },

    'a POST without a valid CSRF token gives a 403 and changes nothing' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $id = $environment['aliceId'];
            $before = userStoreSnapshot($environment['fixture']);
            $reset = ['action' => 'reset-password', 'site' => 'main', 'user' => $id];
            $add = ['action' => 'add-user', 'site' => 'main', 'login' => 'mallory', 'email' => 'mallory@example.com', 'role' => 'subscriber'];
            $responses = [
                'reset without token' => $client->post('/', $reset),
                'reset with empty token' => $client->post('/', $reset + ['csrf_token' => '']),
                'reset with wrong token' => $client->post('/', $reset + ['csrf_token' => 'wrong']),
                'add without token' => $client->post('/', $add),
                'add with wrong token' => $client->post('/', $add + ['csrf_token' => 'wrong']),
                'logout with wrong token' => $client->post('/', ['action' => 'logout', 'csrf_token' => 'wrong']),
            ];
            foreach ($responses as $label => $response) {
                assertSameValue(403, $response['status'], $label);
            }
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
            assertContainsText('site=main', $client->get('/')['body'], 'still logged in');
        });
    },

    'the site list shows each site and the problem of a site' => function () {
        pagesLoggedIn(function ($client) {
            $home = $client->get('/');
            assertSameValue(200, $home['status']);
            foreach (['site=main', 'site=broken', 'site=unreachable'] as $link) {
                assertContainsText($link, $home['body'], 'link');
            }
            assertContainsText('The settings file wp-config.php was not found.', $home['body'], 'problem message');
        });
    },

    'a site whose database cannot be reached shows a plain message on its own page' => function () {
        pagesLoggedIn(function ($client) {
            $page = $client->get('/?site=unreachable');
            assertSameValue(200, $page['status'], 'status');
            assertContainsText('The connection to the site database failed.', $page['body']);
            foreach (['mysqli', 'unreachable-secret-pw', 'Warning', 'Fatal', 'Stack trace', 'refused'] as $internal) {
                assertSameValue(false, stripos($page['body'], $internal) !== false, 'hides ' . $internal);
            }
            $broken = $client->get('/?site=broken');
            assertSameValue(200, $broken['status'], 'broken status');
            assertContainsText('The settings file wp-config.php was not found.', $broken['body'], 'broken message');
            assertContainsText('site=main', $client->get('/')['body'], 'the other sites remain');
        });
    },

    'an unknown site name and a path name give a 404' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $id = $environment['aliceId'];
            foreach (['nope', '../other', '..%2Fother', '%2e%2e%2fother', 'main/../../other', '..'] as $name) {
                $page = $client->get('/?site=' . $name);
                assertSameValue(404, $page['status'], $name);
                assertSameValue(false, stripos($page['body'], 'alice') !== false, $name . ' shows no users');
                assertSameValue(404, $client->get('/?site=' . $name . '&reset=' . $id)['status'], $name . ' reset');
                pagesAssertHeaders($page, $name);
            }
        });
    },

    'the user list shows the users without secrets and escapes names' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $page = $client->get('/?site=main');
            assertSameValue(200, $page['status']);
            foreach (['alice', 'alice@example.com', 'bob@example.com', 'editor', 'subscriber', 'reset=' . $environment['aliceId']] as $shown) {
                assertContainsText($shown, $page['body'], 'shows');
            }
            foreach (['old-hash-of-', '$P$', $environment['fixture']['dbPassword']] as $secret) {
                assertSameValue(false, strpos($page['body'], $secret) !== false, 'hides ' . $secret);
            }
            assertSameValue(false, strpos($page['body'], '<script>alert(1)</script>') !== false, 'raw script tag');
            assertContainsText('&lt;script&gt;', $page['body'], 'escaped script tag');
            foreach (['login', 'email', 'role'] as $field) {
                assertContainsText('name="' . $field . '"', $page['body'], 'new user field');
            }
            assertContainsText('value="add-user"', $page['body'], 'add-user action');
            assertContainsText($token, pagesInput($page['body'], 'csrf_token'), 'hidden token');
            assertSameValue(1, preg_match('/<option(?=[^>]*value="subscriber")(?=[^>]*\bselected\b)[^>]*>/', $page['body']), 'subscriber is the default role');
        });
    },

    'a GET never changes a password' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $id = $environment['aliceId'];
            $before = userStoreSnapshot($environment['fixture']);
            $client->get('/?site=main');
            $client->get('/?site=main&reset=' . $id);
            $client->get('/?site=main&reset=' . $id . '&action=reset-password&user=' . $id . '&csrf_token=' . $token);
            $client->get('/?action=reset-password&site=main&user=' . $id . '&csrf_token=' . $token);
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
        });
    },

    'the reset page asks for confirmation' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $id = $environment['aliceId'];
            $page = $client->get('/?site=main&reset=' . $id);
            assertSameValue(200, $page['status']);
            assertContainsText('alice', $page['body'], 'names the user');
            assertContainsText('main', $page['body'], 'names the site');
            assertContainsText('value="reset-password"', $page['body'], 'action');
            assertContainsText('value="main"', pagesInput($page['body'], 'site'), 'site field');
            assertContainsText('value="' . $id . '"', pagesInput($page['body'], 'user'), 'user field');
            assertContainsText($token, pagesInput($page['body'], 'csrf_token'), 'hidden token');
            assertSameValue(false, strpos($page['body'], 'id="new-password"') !== false, 'no password yet');
            assertSameValue(404, $client->get('/?site=main&reset=999999')['status'], 'unknown user');
        });
    },

    'a reset shows the new password once and stores its hash' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $id = $environment['aliceId'];
            $response = $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => $id, 'csrf_token' => $token]);
            assertSameValue(200, $response['status'], 'status');
            $password = pagesNewPassword($response);
            assertTrueValue($password !== null && strlen($password) >= 16, 'the page shows a password');
            $hash = pagesStoredHash($environment, 'ID = ' . $id);
            assertSameValue($hash, PortableHash::withSetting($password, $hash), 'the stored hash matches');
            assertSameValue('old-hash-of-bob', pagesStoredHash($environment, 'ID = ' . $environment['bobId']), 'other users unchanged');
            assertContainsText('saved', $response['body'], 'says saved');
            assertContainsText('cache', $response['body'], 'mentions the cache');
            assertSameValue(0, preg_match('/(log ?in|sign ?in)[^.]{0,30}(work|succe|ready)/i', $response['body']), 'no claim that the login works');
            pagesAssertHeaders($response, 'reset response');
            foreach (['/?site=main', '/?site=main&reset=' . $id, '/'] as $path) {
                assertSameValue(false, strpos($client->get($path)['body'], $password) !== false, 'a later GET of ' . $path . ' hides the password');
            }
        });
    },

    'a reset for an unknown user shows no password' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $before = userStoreSnapshot($environment['fixture']);
            $response = $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => 999999, 'csrf_token' => $token]);
            assertSameValue(false, strpos($response['body'], 'id="new-password"') !== false, 'no password shown');
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
        });
    },

    'adding a user shows the new password once and says that no email is sent' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $response = $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'carol', 'email' => 'carol@example.com', 'role' => 'subscriber', 'csrf_token' => $token]);
            assertSameValue(200, $response['status'], 'status');
            $password = pagesNewPassword($response);
            assertTrueValue($password !== null && strlen($password) >= 16, 'the page shows a password');
            $hash = pagesStoredHash($environment, "user_login = 'carol'");
            assertSameValue($hash, PortableHash::withSetting($password, $hash), 'the stored hash matches');
            assertSameValue(1, preg_match('/no email/i', $response['body']), 'says that no email is sent');
            pagesAssertHeaders($response, 'add response');
            $list = $client->get('/?site=main');
            assertContainsText('carol@example.com', $list['body'], 'the new user is listed');
            assertSameValue(false, strpos($list['body'], $password) !== false, 'a later GET hides the password');
        });
    },

    'add-user form sends the name' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $page = $client->get('/?site=main');
            assertContainsText('name="name"', $page['body'], 'name input');
            $response = $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'carolng', 'name' => 'Carol Ng', 'email' => 'carolng@example.com', 'role' => 'subscriber', 'csrf_token' => $token]);
            assertSameValue(200, $response['status'], 'status');
            $row = $environment['fixture']['db']->query('SELECT display_name FROM `' . $environment['fixture']['users'] . "` WHERE user_login = 'carolng'")->fetch_row();
            assertSameValue('Carol Ng', $row[0], 'stored display_name');
        });
    },

    'a rejected value shows the message and keeps the entered values escaped' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $before = userStoreSnapshot($environment['fixture']);
            $response = $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'bad"<b>', 'email' => 'keep@example.com', 'role' => 'editor', 'csrf_token' => $token]);
            assertTrueValue($response['status'] < 500, 'status ' . $response['status']);
            assertContainsText('The login must have 1 to 60 letters', html_entity_decode($response['body'], ENT_QUOTES), 'message');
            assertContainsText('keep@example.com', $response['body'], 'email kept');
            assertContainsText('bad&quot;&lt;b&gt;', $response['body'], 'escaped login kept');
            assertSameValue(false, strpos($response['body'], 'bad"<b>') !== false, 'raw login');
            assertSameValue(1, preg_match('/<option(?=[^>]*value="editor")(?=[^>]*\bselected\b)[^>]*>/', $response['body']), 'role kept');
            assertSameValue(false, strpos($response['body'], 'id="new-password"') !== false, 'no password shown');
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
        });
    },

    'logout ends the login' => function () {
        pagesLoggedIn(function ($client, $token) {
            $logout = $client->post('/', ['action' => 'logout', 'csrf_token' => $token]);
            assertTrueValue($logout['status'] < 400, 'logout status ' . $logout['status']);
            foreach (['/', '/?site=main'] as $path) {
                $page = $client->get($path);
                assertSameValue(false, stripos($page['body'], 'alice') !== false || strpos($page['body'], 'site=main') !== false, $path . ' shows no site data');
                assertTrueValue($page['status'] === 403 || stripos($page['body'], 'passkey') !== false, $path . ' is the login page');
            }
        });
    },

    'every response carries the security headers' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $responses = [
                'site list' => $client->get('/'),
                'user list' => $client->get('/?site=main'),
                'unknown site' => $client->get('/?site=nope'),
                'unreachable site' => $client->get('/?site=unreachable'),
                'json' => $client->post('/', ['action' => 'login-options', 'csrf_token' => $token]),
                'refused post' => $client->post('/', ['action' => 'logout', 'csrf_token' => 'wrong']),
            ];
            $anonymous = new PagesClient($app);
            $responses['login page'] = $anonymous->get('/');
            $responses['anonymous post'] = $anonymous->post('/', ['action' => 'login-options', 'csrf_token' => 'wrong']);
            foreach ($responses as $label => $response) {
                pagesAssertHeaders($response, $label);
            }
        });
    },

    'a missing config.php gives a 403 with the message only' => function () {
        pagesWithApp(['noConfig' => true], function ($app) {
            $client = new PagesClient($app);
            $message = AccessPolicy::refusal(null, ['HTTP_HOST' => $app['host'], 'REMOTE_ADDR' => '127.0.0.1']);
            pagesAssertRefusedWith($client->get('/'), $message, 'GET');
            pagesAssertRefusedWith($client->post('/', ['action' => 'login-options', 'csrf_token' => 'x']), $message, 'POST');
        });
    },

    'a wrong Host header gives a 403 with the message only' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            foreach (['evil.example', 'localhost'] as $host) {
                $server = ['HTTP_HOST' => $host, 'REMOTE_ADDR' => '127.0.0.1'];
                $message = AccessPolicy::refusal($app['config'], $server);
                pagesAssertRefusedWith($client->get('/', ['Host' => $host]), $message, $host);
            }
        });
    },

    'an address outside allowed_ips gives a 403 with the message only' => function () {
        pagesWithApp(['allowedIps' => ['203.0.113.5']], function ($app) {
            $client = new PagesClient($app);
            $message = AccessPolicy::refusal($app['config'], ['HTTP_HOST' => $app['host'], 'REMOTE_ADDR' => '127.0.0.1']);
            assertContainsText('127.0.0.1', $message, 'the expected message shows the address');
            pagesAssertRefusedWith($client->get('/'), $message, 'plain');
            pagesAssertRefusedWith($client->get('/', ['X-Forwarded-For' => '203.0.113.5']), $message, 'forwarded');
        });
        pagesWithApp(['allowedIps' => ['127.0.0.1']], function ($app) {
            assertSameValue(200, (new PagesClient($app))->get('/')['status'], 'a listed address is allowed');
        });
    },

    'a PHP error shows no path and no stack trace' => function () {
        $sources = [
            'exception' => "<?php\nthrow new RuntimeException('boom-secret');\n",
            'parse error' => "<?php\n[\n",
        ];
        foreach ($sources as $label => $source) {
            pagesWithApp(['configSource' => $source], function ($app) use ($label) {
                $response = (new PagesClient($app))->get('/');
                assertTrueValue(in_array($response['status'], [403, 500, 503], true), $label . ' status ' . $response['status']);
                foreach ([$app['dir'], 'Stack trace', 'boom-secret', 'on line', '#0', 'Parse error', 'Fatal error', 'Warning:', 'Notice:'] as $internal) {
                    assertSameValue(false, strpos($response['body'], $internal) !== false, $label . ' hides ' . $internal);
                }
            });
        }
    },

    'the setup page and the login page carry their forms' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $setup = $client->get('/')['body'];
            foreach (['id="register-form"', 'id="admin-name"', 'id="setup-code"'] as $element) {
                assertContainsText($element, $setup, 'setup page');
            }
            pagesRegister($client, $app);
            $login = $client->get('/')['body'];
            foreach (['id="login-form"', 'id="join-form"', 'id="join-code"'] as $element) {
                assertContainsText($element, $login, 'login page');
            }
            assertSameValue(1, preg_match('/<input(?=[^>]*id="join-code")(?=[^>]*type="password")[^>]*>/', $login), 'the invite code field is a password field');
        });
    },

    'a setup code with spaces around it registers the first admin' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            pagesRegister($client, $app, 'Alice', ' ' . PAGES_SETUP_CODE . ' ');
            assertSameValue(['Alice'], array_column(pagesAdminStore($app)->admins(), 'name'), 'admins');
        });
    },

    'an invite code with spaces around it joins the admin' => function () {
        pagesWithApp([], function ($app) {
            pagesRegister(new PagesClient($app), $app, 'Alice');
            $store = pagesAdminStore($app);
            $code = $store->createInvite($store->admins()[0]['id'], 'Bob', time());
            pagesJoin(new PagesClient($app), $app, ' ' . $code . ' ');
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'admins');
        });
    },

    'the setup stores the first admin under the given name with the user id of the options' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $options = $client->post('/', ['action' => 'register-options', 'setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => $token]);
            $data = json_decode($options['body'], true);
            $key = $data['publicKey'] ?? $data;
            assertSameValue('Alice', $key['user']['name'], 'user name');
            $authenticator = new SoftwareAuthenticator();
            $response = $authenticator->create(pagesChallengeOf($options), $app['host'], ['origin' => 'http://' . $app['host']]);
            $result = $client->post('/', ['action' => 'register', 'setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => $token] + $response);
            assertSameValue(200, $result['status'], 'register status: ' . $result['body']);
            $admins = pagesAdminStore($app)->admins();
            assertSameValue(1, count($admins), 'admin count');
            assertSameValue('Alice', $admins[0]['name'], 'stored name');
            assertSameValue(hex2bin($admins[0]['id']), webAuthnDecodeBinary($key['user']['id']), 'stored id is the user id');
        });
    },

    'a failed registration uses up the challenge' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $fields = ['setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => $token];
            $challenge = pagesChallengeOf($client->post('/', ['action' => 'register-options'] + $fields));
            $authenticator = new SoftwareAuthenticator();
            $bad = $authenticator->create($challenge, $app['host'], ['origin' => 'https://evil.example']);
            $refused = $client->post('/', ['action' => 'register'] + $fields + $bad);
            assertTrueValue($refused['status'] >= 400 && $refused['status'] < 500, 'bad registration status ' . $refused['status']);
            $good = $authenticator->create($challenge, $app['host'], ['origin' => 'http://' . $app['host']]);
            $replay = $client->post('/', ['action' => 'register'] + $fields + $good);
            assertTrueValue($replay['status'] >= 400 && $replay['status'] < 500, 'replay status ' . $replay['status']);
            assertSameValue(false, pagesAdminStore($app)->isSetUp(), 'nothing stored');
        });
    },

    'an invite lets a second client join with its own passkey and log in' => function () {
        pagesWithApp([], function ($app) {
            $alice = new PagesClient($app);
            pagesRegister($alice, $app, 'Alice');
            $store = pagesAdminStore($app);
            $code = $store->createInvite($store->admins()[0]['id'], 'Bob', time());
            $bob = new PagesClient($app);
            $token = pagesToken($bob->get('/'));
            $options = $bob->post('/', ['action' => 'join-options', 'invite_code' => $code, 'csrf_token' => $token]);
            $data = json_decode($options['body'], true);
            assertSameValue('Bob', ($data['publicKey'] ?? $data)['user']['name'], 'the name comes from the invite');
            $authenticator = pagesJoin($bob, $app, $code);
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'admins');
            assertSameValue([], $store->invites(time()), 'the invite is used up');
            $session = pagesLogIn($bob, $app, $authenticator);
            assertContainsText('site=main', $bob->get('/')['body'], 'Bob sees the site list');
            assertTrueValue($session['token'] !== '', 'token');
        });
    },

    'an invite code works one time' => function () {
        pagesWithApp([], function ($app) {
            $alice = new PagesClient($app);
            pagesRegister($alice, $app, 'Alice');
            $store = pagesAdminStore($app);
            $code = $store->createInvite($store->admins()[0]['id'], 'Bob', time());
            pagesJoin(new PagesClient($app), $app, $code);
            $third = new PagesClient($app);
            $token = pagesToken($third->get('/'));
            pagesAssertJsonError($third->post('/', ['action' => 'join-options', 'invite_code' => $code, 'csrf_token' => $token]), 'join-options with a used code');
            $response = (new SoftwareAuthenticator())->create(random_bytes(32), $app['host'], ['origin' => 'http://' . $app['host']]);
            pagesAssertJsonError($third->post('/', ['action' => 'join', 'invite_code' => $code, 'csrf_token' => $token] + $response), 'join with a used code');
            assertSameValue(2, count($store->admins()), 'admin count');
        });
    },

    'a wrong or expired invite code is refused with a JSON error' => function () {
        pagesWithApp([], function ($app) {
            $alice = new PagesClient($app);
            pagesRegister($alice, $app, 'Alice');
            $store = pagesAdminStore($app);
            $expired = $store->createInvite($store->admins()[0]['id'], 'Bob', time() - 49 * 3600);
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $response = (new SoftwareAuthenticator())->create(random_bytes(32), $app['host'], ['origin' => 'http://' . $app['host']]);
            foreach (['wrong' => str_repeat('0', 32), 'expired' => $expired, 'empty' => ''] as $label => $code) {
                pagesAssertJsonError($client->post('/', ['action' => 'join-options', 'invite_code' => $code, 'csrf_token' => $token]), $label . ' join-options');
                pagesAssertJsonError($client->post('/', ['action' => 'join', 'invite_code' => $code, 'csrf_token' => $token] + $response), $label . ' join');
            }
            assertSameValue(1, count($store->admins()), 'admin count');
        });
    },

    'a removed admin loses access at once and the other admin keeps access' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            assertContainsText('site=main', $bob['client']->get('/')['body'], 'Bob has access first');
            $store->removeAdmin($alice['id'], $store->admins()[1]['id']);
            $before = userStoreSnapshot(pagesEnvironment()['fixture']);
            foreach (['/', '/?site=main'] as $path) {
                pagesAssertLoginPageOrDenied($bob['client']->get($path), 'removed admin GET ' . $path);
            }
            $reset = $bob['client']->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => pagesEnvironment()['aliceId'], 'csrf_token' => $bob['token']]);
            pagesAssertLoginPageOrDenied($reset, 'removed admin POST');
            assertSameValue($before, userStoreSnapshot(pagesEnvironment()['fixture']), 'database unchanged');
            $token = pagesToken($bob['client']->get('/'));
            $options = $bob['client']->post('/', ['action' => 'login-options', 'csrf_token' => $token]);
            $assertion = $bob['authenticator']->assert(pagesChallengeOf($options), $app['host'], ['origin' => 'http://' . $app['host']]);
            $login = $bob['client']->post('/', ['action' => 'login', 'csrf_token' => $token] + $assertion);
            assertTrueValue($login['status'] >= 400 && $login['status'] < 500, 'login of a removed admin status ' . $login['status']);
            assertContainsText('site=main', $alice['client']->get('/')['body'], 'Alice keeps access');
        });
    },

    'a direct request for an internal file returns no secret and no source' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            pagesRegister($client, $app);
            $environment = pagesEnvironment();
            $paths = ['config.php', 'data/', 'src/', 'lib/', 'bin/'];
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app['dir'], FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $relative = substr($file->getPathname(), strlen($app['dir']) + 1);
                $inside = preg_match('#^(src|lib|data|bin)/#', $relative) === 1;
                if ($inside || $relative === 'config.php' || strpos((string) file_get_contents($file->getPathname()), 'credential_id') !== false) {
                    $paths[] = $relative;
                }
            }
            $secrets = [hash('sha256', PAGES_SETUP_CODE), 'credential_id', 'public_key', $environment['fixture']['dbPassword'], PAGES_SETUP_CODE];
            foreach (array_unique($paths) as $path) {
                $response = $client->get('/' . implode('/', array_map('rawurlencode', explode('/', $path))));
                assertSameValue(0, preg_match('/<\?php|\bclass\s+\w+|\bfunction\s+\w+/', $response['body']), $path . ' shows no source');
                foreach ($secrets as $secret) {
                    assertSameValue(false, strpos($response['body'], $secret) !== false, $path . ' hides a secret');
                }
                if (strpos($path, 'lib/') !== 0) {
                    assertSameValue(false, strpos($response['body'], $app['dir']) !== false, $path . ' hides the folder path');
                }
            }
        });
    },

    'the options send every binary value as =?BINARY?B?...?=' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $registration = $client->post('/', ['action' => 'register-options', 'setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => $token]);
            assertSameValue(200, $registration['status'], 'register-options status');
            webAuthnAssertBinaryValues(json_decode($registration['body'], true), ['challenge', 'user.id'], 'registration options');
            pagesRegister($client, $app);
            $login = $client->post('/', ['action' => 'login-options', 'csrf_token' => pagesToken($client->get('/'))]);
            assertSameValue(200, $login['status'], 'login-options status');
            webAuthnAssertBinaryValues(json_decode($login['body'], true), ['challenge'], 'login options');
        });
    },

    'an empty or damaged admins file shows a message and no setup page' => function () {
        foreach (['empty' => '', 'damaged' => "<?php exit; ?>\nnot json"] as $label => $contents) {
            pagesWithApp([], function ($app) use ($label, $contents) {
                $client = new PagesClient($app);
                $token = pagesToken($client->get('/'));
                mkdir($app['dir'] . '/data', 0700);
                $file = $app['dir'] . '/data/admins.php';
                file_put_contents($file, $contents);
                chmod($file, 0600);
                $home = $client->get('/');
                assertContainsText('data/admins.php', $home['body'], $label . ' message names the file');
                assertSameValue(false, stripos($home['body'], 'setup code') !== false, $label . ' no setup page');
                $options = $client->post('/', ['action' => 'register-options', 'setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => $token]);
                assertTrueValue($options['status'] >= 400 && $options['status'] < 600, $label . ' register-options status ' . $options['status']);
                assertSameValue($contents, file_get_contents($file), $label . ' file unchanged');
            });
        }
    },

    'after a logout the old session cookie opens nothing and the session ID is new' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $stale = new PagesClient($app);
            $stale->cookies = $client->cookies;
            $logout = $client->post('/', ['action' => 'logout', 'csrf_token' => $token]);
            assertTrueValue($logout['status'] < 400, 'logout status ' . $logout['status']);
            foreach ($stale->cookies as $name => $value) {
                assertTrueValue(isset($client->cookies[$name]) && $client->cookies[$name] !== $value, 'cookie ' . $name . ' was replaced');
            }
            $before = userStoreSnapshot($environment['fixture']);
            pagesAssertLoginPageOrDenied($stale->get('/'), 'old cookie home');
            pagesAssertLoginPageOrDenied($stale->get('/?site=main'), 'old cookie site');
            $reset = $stale->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => $environment['aliceId'], 'csrf_token' => $token]);
            pagesAssertLoginPageOrDenied($reset, 'old cookie reset');
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
        });
    },

    'a site without a subscriber role selects no role in the form' => function () {
        pagesLoggedIn(function ($client) {
            pagesExtraSite('norole', function ($fixture) {
                userStoreSetRoles($fixture, ['editor' => 'Editor', 'author' => 'Author']);
                userStoreInsertUser($fixture, 'dora', 'dora@example.com', 'editor');
            });
            $page = $client->get('/?site=norole');
            assertSameValue(200, $page['status'], 'status');
            assertContainsText('dora@example.com', $page['body'], 'user list');
            assertContainsText('value="editor"', $page['body'], 'role options');
            assertSameValue(0, preg_match('/<option[^>]*\bselected\b/', $page['body']), 'no option is selected');
            assertSameValue(1, preg_match('/<select[^>]*name="role"[^>]*\brequired\b[^>]*>/', $page['body']), 'the role field is required');
            assertSameValue(1, preg_match('/<select[^>]*name="role"[^>]*>\s*<option[^>]*value=""/', $page['body']), 'the first option is empty');
        });
    },

    'a user whose display name is NULL does not break the user list' => function () {
        pagesLoggedIn(function ($client) {
            $erinId = null;
            pagesExtraSite('nulls', function ($fixture) use (&$erinId) {
                $fixture['db']->query('ALTER TABLE `' . $fixture['users'] . '` MODIFY display_name varchar(250) NULL');
                $erinId = userStoreInsertUser($fixture, 'erin', 'erin@example.com', 'editor');
                $fixture['db']->query('UPDATE `' . $fixture['users'] . '` SET display_name = NULL WHERE ID = ' . $erinId);
            });
            $page = $client->get('/?site=nulls');
            assertSameValue(200, $page['status'], 'user list status');
            assertContainsText('erin@example.com', $page['body'], 'user list');
            $reset = $client->get('/?site=nulls&reset=' . $erinId);
            assertSameValue(200, $reset['status'], 'reset page status');
            assertContainsText('erin', $reset['body'], 'reset page');
        });
    },

    'the site list links to the admins page and the change log' => function () {
        pagesLoggedIn(function ($client) {
            $home = pagesDecoded($client->get('/'));
            assertContainsText('href="?page=admins"', $home, 'admins link');
            assertContainsText('href="?page=log"', $home, 'log link');
        });
    },

    'the admins page and the change log need a login' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            assertContainsText('Bob', $alice['client']->get('/?page=admins')['body'], 'a logged in admin sees the admins page');
            assertSameValue(200, $alice['client']->get('/?page=log')['status'], 'a logged in admin sees the log page');
            $inviteId = $store->invites(time()) === [] ? '' : $store->invites(time())[0]['id'];
            $anonymous = new PagesClient($app);
            $token = pagesToken($anonymous->get('/'));
            $signed = ['id' => 'x', 'clientDataJSON' => 'x', 'authenticatorData' => 'x', 'signature' => 'x'];
            $responses = [
                'admins page' => $anonymous->get('/?page=admins'),
                'log page' => $anonymous->get('/?page=log'),
                'remove page' => $anonymous->get('/?page=admins&remove=' . $alice['id']),
                'invite-options' => $anonymous->post('/', ['action' => 'invite-options', 'name' => 'Carol', 'csrf_token' => $token]),
                'invite' => $anonymous->post('/', ['action' => 'invite', 'name' => 'Carol', 'csrf_token' => $token] + $signed),
                'remove-admin' => $anonymous->post('/', ['action' => 'remove-admin', 'admin_id' => $alice['id'], 'csrf_token' => $token]),
                'cancel-invite' => $anonymous->post('/', ['action' => 'cancel-invite', 'invite_id' => $inviteId, 'csrf_token' => $token]),
            ];
            foreach ($responses as $label => $response) {
                pagesAssertLoginPageOrDenied($response, $label);
            }
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'admins unchanged');
            assertSameValue([], $store->invites(time()), 'no invite created');
        });
    },

    'the admins page lists every admin with a Remove link for each other admin and has the invite form' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            $bobId = $store->admins()[1]['id'];
            $page = $alice['client']->get('/?page=admins');
            assertSameValue(200, $page['status'], 'status');
            $body = pagesDecoded($page);
            assertContainsText('Alice', $body, 'own name');
            assertContainsText('Bob', $body, 'other name');
            assertContainsText('href="?page=admins&remove=' . $bobId . '"', $body, 'Remove link for Bob');
            assertContainsText('>Remove</a>', $body, 'link text');
            assertSameValue(false, strpos($body, 'remove=' . $alice['id']) !== false, 'no Remove link for yourself');
            assertContainsText('id="invite-form"', $body, 'invite form');
            assertContainsText('id="invite-name"', $body, 'invite name field');
            assertContainsText('assets/passkey.js', $body, 'passkey script');
            pagesAssertHeaders($page, 'admins page');
        });
    },

    'the admins page shows an open invite with its expiry and a cancel form' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $store->createInvite($alice['id'], 'Zed <b>', time());
            $invite = $store->invites(time())[0];
            $page = $alice['client']->get('/?page=admins');
            assertContainsText('Zed &lt;b&gt;', $page['body'], 'escaped invite name');
            assertSameValue(false, strpos($page['body'], 'Zed <b>') !== false, 'raw invite name');
            assertContainsText(gmdate('Y-m-d', $invite['expires_at']), $page['body'], 'expiry date');
            assertContainsText('value="cancel-invite"', $page['body'], 'cancel action');
            assertContainsText('<div id="open-invitations">', $page['body'], 'section that the page script hides');
            assertContainsText('value="' . $invite['id'] . '"', pagesInput($page['body'], 'invite_id'), 'invite id field');
            assertContainsText($alice['token'], pagesInput($page['body'], 'csrf_token'), 'hidden token');
        });
    },

    'the remove page asks for confirmation and a GET removes nobody' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $bobId = $store->admins()[1]['id'];
            $page = $alice['client']->get('/?page=admins&remove=' . $bobId);
            assertSameValue(200, $page['status'], 'status');
            assertContainsText('Bob', $page['body'], 'names the admin');
            assertContainsText('open invitations', $page['body'], 'invitations are cancelled');
            assertContainsText('value="remove-admin"', $page['body'], 'action');
            assertContainsText('value="' . $bobId . '"', pagesInput($page['body'], 'admin_id'), 'admin_id field');
            assertContainsText($alice['token'], pagesInput($page['body'], 'csrf_token'), 'hidden token');
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'nobody removed');
            assertSameValue(404, $alice['client']->get('/?page=admins&remove=' . str_repeat('0', 16))['status'], 'unknown admin');
        });
    },

    'removing an admin takes the access and writes a Removed administrator entry' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            $bobId = $store->admins()[1]['id'];
            $response = $alice['client']->post('/', ['action' => 'remove-admin', 'admin_id' => $bobId, 'csrf_token' => $alice['token']]);
            assertTrueValue($response['status'] < 400, 'status ' . $response['status']);
            assertSameValue(['Alice'], array_column($store->admins(), 'name'), 'admins');
            pagesAssertLoginPageOrDenied($bob['client']->get('/'), 'removed admin');
            assertSameValue([['Alice', 'Removed administrator', '', 'Bob']], pagesLogRows($app, ['Removed administrator']), 'log entry');
        });
    },

    'an admin cannot remove oneself' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $bobId = $store->admins()[1]['id'];
            $alice['client']->post('/', ['action' => 'remove-admin', 'admin_id' => $alice['id'], 'csrf_token' => $alice['token']]);
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'admins unchanged');
            assertSameValue([], pagesLogRows($app, ['Removed administrator']), 'no log entry');
            assertContainsText('Alice', $alice['client']->get('/?page=admins')['body'], 'Alice keeps access');
            $alice['client']->post('/', ['action' => 'remove-admin', 'admin_id' => $bobId, 'csrf_token' => $alice['token']]);
            assertSameValue(['Alice'], array_column($store->admins(), 'name'), 'the other admin can be removed');
        });
    },

    'cancelling an invite removes it and writes a Cancelled invite entry' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $store->createInvite($alice['id'], 'Zed', time());
            $inviteId = $store->invites(time())[0]['id'];
            $response = $alice['client']->post('/', ['action' => 'cancel-invite', 'invite_id' => $inviteId, 'csrf_token' => $alice['token']]);
            assertTrueValue($response['status'] < 400, 'status ' . $response['status']);
            assertSameValue([], $store->invites(time()), 'invite removed');
            assertSameValue([['Alice', 'Cancelled invite', '', 'Zed']], pagesLogRows($app, ['Cancelled invite']), 'log entry');
        });
    },

    'remove-admin and cancel-invite need a valid CSRF token' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $bobId = $store->admins()[1]['id'];
            $store->createInvite($alice['id'], 'Zed', time());
            $inviteId = $store->invites(time())[0]['id'];
            foreach ([[], ['csrf_token' => ''], ['csrf_token' => 'wrong']] as $token) {
                $remove = $alice['client']->post('/', ['action' => 'remove-admin', 'admin_id' => $bobId] + $token);
                assertSameValue(403, $remove['status'], 'remove-admin');
                $cancel = $alice['client']->post('/', ['action' => 'cancel-invite', 'invite_id' => $inviteId] + $token);
                assertSameValue(403, $cancel['status'], 'cancel-invite');
            }
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'admins unchanged');
            assertSameValue(1, count($store->invites(time())), 'invite unchanged');
            $alice['client']->post('/', ['action' => 'cancel-invite', 'invite_id' => $inviteId, 'csrf_token' => $alice['token']]);
            assertSameValue([], $store->invites(time()), 'a valid token works');
        });
    },

    'invite-options returns login options after checking the login and the name' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $options = $alice['client']->post('/', ['action' => 'invite-options', 'name' => 'Carol', 'csrf_token' => $alice['token']]);
            assertSameValue(200, $options['status'], 'status');
            assertContainsText('application/json', implode(', ', $options['headers']['content-type'] ?? []), 'content type');
            webAuthnAssertBinaryValues(json_decode($options['body'], true), ['challenge'], 'invite options');
            foreach (['empty' => '', 'long' => str_repeat('x', 61), 'control' => "a\x01b", 'taken' => 'Bob'] as $label => $name) {
                pagesAssertJsonError($alice['client']->post('/', ['action' => 'invite-options', 'name' => $name, 'csrf_token' => $alice['token']]), $label . ' name');
            }
        });
    },

    'an invite with the passkey of the inviter returns a code that is shown once' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $response = pagesInviteAs($alice['client'], $app, $alice['token'], $alice['authenticator'], 'Carol');
            assertSameValue(200, $response['status'], 'status: ' . $response['body']);
            $data = json_decode($response['body'], true);
            assertSameValue(1, preg_match('/^[0-9a-f]{32}$/', $data['code'] ?? ''), 'the code has 32 hex characters');
            $code = $data['code'];
            assertSameValue(['Carol'], array_column($store->invites(time()), 'name'), 'invite stored');
            assertSameValue([['Alice', 'Invited', '', 'Carol']], pagesLogRows($app, ['Invited']), 'log entry');
            foreach (['/?page=admins', '/?page=log', '/'] as $path) {
                assertSameValue(false, strpos($alice['client']->get($path)['body'], $code) !== false, $path . ' hides the code');
            }
            assertSameValue(false, strpos(pagesLogFile($app), $code) !== false, 'the log holds no code');
            pagesJoin(new PagesClient($app), $app, $code);
            assertSameValue(['Alice', 'Bob', 'Carol'], array_column($store->admins(), 'name'), 'the code joins Carol');
        });
    },

    'an invite signed with the passkey of another admin is refused and creates nothing' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            $response = pagesInviteAs($alice['client'], $app, $alice['token'], $bob['authenticator'], 'Carol');
            pagesAssertJsonError($response, 'invite with another passkey');
            assertSameValue([], $store->invites(time()), 'no invite');
            assertSameValue([], pagesLogRows($app, ['Invited']), 'no log entry');
        });
    },

    'an invite challenge works one time only' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $client = $alice['client'];
            $options = $client->post('/', ['action' => 'invite-options', 'name' => 'Carol', 'csrf_token' => $alice['token']]);
            $challenge = pagesChallengeOf($options);
            $origin = ['origin' => 'http://' . $app['host']];
            $first = $client->post('/', ['action' => 'invite', 'name' => 'Carol', 'csrf_token' => $alice['token']] + $alice['authenticator']->assert($challenge, $app['host'], $origin));
            assertSameValue(200, $first['status'], 'first invite');
            $store->cancelInvite($alice['id'], $store->invites(time())[0]['id']);
            $replay = $client->post('/', ['action' => 'invite', 'name' => 'Carol', 'csrf_token' => $alice['token']] + $alice['authenticator']->assert($challenge, $app['host'], $origin));
            pagesAssertJsonError($replay, 'replayed invite');
            assertSameValue([], $store->invites(time()), 'no second invite');
        });
    },

    'a login challenge cannot be used for an invite' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $client = $alice['client'];
            pagesChallengeOf($client->post('/', ['action' => 'invite-options', 'name' => 'Carol', 'csrf_token' => $alice['token']]));
            $login = $client->post('/', ['action' => 'login-options', 'csrf_token' => $alice['token']]);
            $assertion = $alice['authenticator']->assert(pagesChallengeOf($login), $app['host'], ['origin' => 'http://' . $app['host']]);
            $response = $client->post('/', ['action' => 'invite', 'name' => 'Carol', 'csrf_token' => $alice['token']] + $assertion);
            pagesAssertJsonError($response, 'invite with a login challenge');
            assertSameValue([], $store->invites(time()), 'no invite');
            assertSameValue([], pagesLogRows($app, ['Invited']), 'no log entry');
        });
    },

    'the change log page shows time in UTC, admin, action, site and user escaped' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $time = 1700000000;
            pagesChangeLog($app)->append($time, '<b>Eve</b>', 'Reset password', 'a&b', '"quoted"<i>');
            $page = $client->get('/?page=log');
            assertSameValue(200, $page['status'], 'status');
            assertContainsText(gmdate('Y-m-d H:i', $time), $page['body'], 'time');
            assertSameValue(1, substr_count($page['body'], 'UTC'), 'time zone in the heading only');
            assertContainsText('Administrator</th>', $page['body'], 'column');
            foreach (['<b>Eve</b>', 'a&b', '"quoted"<i>'] as $value) {
                assertContainsText(htmlspecialchars($value, ENT_QUOTES), $page['body'], 'escaped value');
                assertSameValue(false, strpos($page['body'], $value) !== false, 'raw value ' . $value);
            }
            assertContainsText('Reset password', $page['body'], 'action');
            pagesAssertHeaders($page, 'log page');
        });
    },

    'the change log page shows the newest 200 entries first' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            for ($number = 1; $number <= 205; $number++) {
                pagesChangeLog($app)->append(1700000000 + $number, sprintf('row-%03d', $number), 'Reset password', 'main', 'alice');
            }
            $body = $client->get('/?page=log')['body'];
            assertContainsText('row-205', $body, 'newest');
            assertContainsText('row-006', $body, 'oldest shown');
            assertSameValue(false, strpos($body, 'row-005') !== false, 'older entries are cut');
            assertTrueValue(strpos($body, 'row-205') < strpos($body, 'row-204'), 'newest first');
        });
    },

    'reset and add write their entries, a failed change writes none and no password is logged' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $reset = $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => $environment['aliceId'], 'csrf_token' => $token]);
            $add = $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'frank', 'email' => 'frank@example.com', 'role' => 'subscriber', 'csrf_token' => $token]);
            $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'alice', 'email' => 'again@example.com', 'role' => 'subscriber', 'csrf_token' => $token]);
            $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => 999999, 'csrf_token' => $token]);
            assertSameValue(
                [['Alice', 'Reset password', 'main', 'alice'], ['Alice', 'Added user', 'main', 'frank']],
                pagesLogRows($app, ['Reset password', 'Added user']),
                'entries'
            );
            foreach ([$reset, $add] as $response) {
                assertSameValue(false, strpos(pagesLogFile($app), pagesNewPassword($response)) !== false, 'the log holds no password');
            }
        });
    },

    'joining with an invite writes a Registered entry with the new admin' => function () {
        pagesWithApp([], function ($app) {
            pagesRegister(new PagesClient($app), $app, 'Alice');
            $store = pagesAdminStore($app);
            $code = $store->createInvite($store->admins()[0]['id'], 'Bob', time());
            pagesJoin(new PagesClient($app), $app, $code);
            $rows = array_values(array_filter(pagesLogRows($app, ['Registered']), fn (array $row) => $row[0] === 'Bob'));
            assertSameValue(1, count($rows), 'one Registered entry for Bob');
            assertSameValue(false, strpos(pagesLogFile($app), $code) !== false, 'the log holds no code');
        });
    },

    'downloading a log sends the whole file and writes a Downloaded log entry' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $log = $environment['public'] . '/main/wp-content/debug.log';
            @mkdir(dirname($log), 0700, true);
            file_put_contents($log, str_repeat("old line\n", 300) . "PHP Fatal error: newest\n");
            try {
                $response = $client->get('/?site=main&tab=logs&download=wp-content%2Fdebug.log');
                assertSameValue(200, $response['status'], 'status');
                assertSameValue(file_get_contents($log), $response['body'], 'whole file');
                assertContainsText('attachment', implode(', ', $response['headers']['content-disposition'] ?? []), 'attachment');
                assertSameValue([['Alice', 'Downloaded log', 'main', 'wp-content/debug.log']], pagesLogRows($app, ['Downloaded log']), 'log entry');
                assertSameValue(404, $client->get('/?site=main&tab=logs&download=wp-config.php')['status'], 'other file refused');
                assertSameValue(1, count(pagesLogRows($app, ['Downloaded log'])), 'a refused download writes no entry');
                $client->get('/?site=main&tab=logs&q=fatal');
                assertSameValue(1, count(pagesLogRows($app, ['Downloaded log'])), 'a search writes no entry');
            } finally {
                unlink($log);
            }
        });
    },

    'when the change log cannot be written a log download is refused' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $log = $environment['public'] . '/main/wp-content/debug.log';
            @mkdir(dirname($log), 0700, true);
            file_put_contents($log, "secret line\n");
            try {
                pagesBlockLog($app);
                $response = $client->get('/?site=main&tab=logs&download=wp-content%2Fdebug.log');
                assertSameValue(503, $response['status'], 'status');
                pagesAssertRefusedForChangeLog($response, 'download');
                assertSameValue(false, strpos($response['body'], 'secret line') !== false, 'no log content');
            } finally {
                unlink($log);
            }
        });
    },

    'when the change log cannot be written a password reset and a new user are refused' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            pagesBlockLog($app);
            $before = userStoreSnapshot($environment['fixture']);
            $reset = $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => $environment['aliceId'], 'csrf_token' => $token]);
            $add = $client->post('/', ['action' => 'add-user', 'site' => 'main', 'login' => 'hank', 'email' => 'hank@example.com', 'role' => 'subscriber', 'csrf_token' => $token]);
            pagesAssertRefusedForChangeLog($reset, 'reset');
            pagesAssertRefusedForChangeLog($add, 'add');
            assertSameValue(false, strpos($reset['body'], 'id="new-password"') !== false || strpos($add['body'], 'id="new-password"') !== false, 'no password shown');
            assertSameValue($before, userStoreSnapshot($environment['fixture']), 'database unchanged');
        });
    },

    'the first registration writes a Registered entry' => function () {
        pagesWithApp([], function ($app) {
            pagesRegister(new PagesClient($app), $app, 'Alice');
            assertSameValue([['Alice', 'Registered', '', '']], pagesLogRows($app, ['Registered']), 'log entry');
        });
    },

    'when the change log cannot be written the first registration is refused' => function () {
        pagesWithApp([], function ($app) {
            pagesBlockLog($app);
            $client = new PagesClient($app);
            $token = pagesToken($client->get('/'));
            $options = $client->post('/', ['action' => 'register-options', 'setup_code' => PAGES_SETUP_CODE, 'name' => 'Alice', 'csrf_token' => $token]);
            pagesAssertRefusedForChangeLog($options, 'register-options');
            assertSameValue([], pagesAdminStore($app)->admins(), 'no admin');
        });
    },

    'without a login a change is refused as not logged in even when the change log cannot be written' => function () {
        pagesWithApp([], function ($app) {
            pagesRegister(new PagesClient($app), $app);
            pagesBlockLog($app);
            $visitor = new PagesClient($app);
            $token = pagesToken($visitor->get('/'));
            $response = $visitor->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => 1, 'csrf_token' => $token]);
            assertSameValue(403, $response['status'], 'status');
        });
    },

    'when the change log cannot be written remove, cancel, invite and join are refused' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice) {
            $bobId = $store->admins()[1]['id'];
            $store->createInvite($alice['id'], 'Zed', time());
            $inviteId = $store->invites(time())[0]['id'];
            $joinCode = $store->createInvite($alice['id'], 'Yan', time());
            pagesBlockLog($app);
            $remove = $alice['client']->post('/', ['action' => 'remove-admin', 'admin_id' => $bobId, 'csrf_token' => $alice['token']]);
            $cancel = $alice['client']->post('/', ['action' => 'cancel-invite', 'invite_id' => $inviteId, 'csrf_token' => $alice['token']]);
            $invite = pagesInviteAs($alice['client'], $app, $alice['token'], $alice['authenticator'], 'Carol');
            $joiner = new PagesClient($app);
            $joinToken = pagesToken($joiner->get('/'));
            $joinOptions = $joiner->post('/', ['action' => 'join-options', 'invite_code' => $joinCode, 'csrf_token' => $joinToken]);
            $join = $joinOptions;
            if ($joinOptions['status'] === 200) {
                $created = (new SoftwareAuthenticator())->create(pagesChallengeOf($joinOptions), $app['host'], ['origin' => 'http://' . $app['host']]);
                $join = $joiner->post('/', ['action' => 'join', 'invite_code' => $joinCode, 'csrf_token' => $joinToken] + $created);
            }
            foreach (['remove' => $remove, 'cancel' => $cancel, 'invite' => $invite, 'join' => $join] as $label => $response) {
                pagesAssertRefusedForChangeLog($response, $label);
            }
            assertSameValue(['Alice', 'Bob'], array_column($store->admins(), 'name'), 'admins unchanged');
            assertSameValue(['Zed', 'Yan'], array_column($store->invites(time()), 'name'), 'invites unchanged');
        });
    },

    'the layout has one header with navigation and the current page marked' => function () {
        pagesLoggedIn(function ($client) {
            $pages = [
                '/' => 'Sites',
                '/?site=main' => 'Sites',
                '/?page=admins' => 'Administrators',
                '/?page=log' => 'Change log',
            ];
            foreach ($pages as $path => $current) {
                $body = $client->get($path)['body'];
                assertSameValue(1, substr_count($body, '</header>'), $path . ' header count');
                $header = substr($body, 0, (int) strpos($body, '</header>'));
                assertSameValue(1, preg_match('#<nav\b.*</nav>#s', $header, $nav), $path . ' the header holds a nav');
                $links = [];
                preg_match_all('#<a\b([^>]*)>(?:<svg\b.*?</svg>)?<span>([^<]*)</span></a>#s', $nav[0], $found, PREG_SET_ORDER);
                foreach ($found as $link) {
                    $links[trim($link[2])] = $link[1];
                }
                foreach (['Sites' => './', 'Administrators' => '?page=admins', 'Change log' => '?page=log'] as $text => $href) {
                    assertTrueValue(isset($links[$text]), $path . ' has the link ' . $text);
                    assertContainsText('href="' . $href . '"', $links[$text], $path . ' ' . $text . ' address');
                }
                assertSameValue(1, substr_count($header, 'aria-current="page"'), $path . ' one current link');
                foreach ($links as $text => $attributes) {
                    assertSameValue($text === $current, strpos($attributes, 'aria-current="page"') !== false, $path . ' current mark on ' . $text);
                }
                assertContainsText('value="logout"', $header, $path . ' logout in the header');
                assertTrueValue(strpos($body, '<h1') > strpos($body, '</header>'), $path . ' the title follows the header');
            }
        });
    },

    'the login, setup and refusal pages have no navigation' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $responses = ['setup page' => $client->get('/')];
            pagesRegister($client, $app);
            $responses['login page'] = (new PagesClient($app))->get('/');
            $responses['refusal'] = $client->get('/', ['Host' => 'evil.example']);
            foreach ($responses as $label => $response) {
                assertSameValue(false, strpos($response['body'], '<nav') !== false, $label . ' has no nav');
                assertSameValue(false, strpos($response['body'], 'value="logout"') !== false, $label . ' has no logout');
            }
        });
    },

    'asset addresses carry a version' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $body = $client->get('/?page=admins')['body'];
            foreach (['style.css' => 'href', 'passkey.js' => 'src'] as $file => $attribute) {
                assertSameValue(1, preg_match('#' . $attribute . '="assets/' . preg_quote($file, '#') . '\?v=(\d+)"#', $body, $match), $file . ' has a version');
                assertSameValue((string) filemtime($app['dir'] . '/assets/' . $file), $match[1], $file . ' version');
            }
        });
    },

    'the font files are served' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            foreach (['inter-latin-wght-normal.woff2', 'inter-latin-ext-wght-normal.woff2'] as $file) {
                $response = $client->get('/assets/fonts/' . $file);
                assertSameValue(200, $response['status'], $file . ' status');
                assertSameValue('wOF2', substr($response['body'], 0, 4), $file . ' starts with wOF2');
            }
            foreach (['LICENSE-inter.txt'] as $file) {
                $response = $client->get('/assets/fonts/' . $file);
                assertSameValue(200, $response['status'], $file . ' status');
                assertContainsText('SIL OPEN FONT LICENSE', $response['body'], $file . ' licence');
            }
        });
    },

    'the site list tells what to do when no site exists' => function () {
        pagesLoggedIn(function ($client) {
            $body = $client->get('/')['body'];
            assertContainsText('No WordPress site was found.', $body, 'empty state');
            assertSameValue(false, strpos($body, 'data-filter') !== false, 'no data-filter list');
        }, ['emptyPublic' => true]);
    },

    'a reset link names its user' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $body = pagesDecoded($client->get('/?site=main'));
            $id = $environment['aliceId'];
            assertSameValue(1, preg_match('#<a[^>]*href="\?site=main&reset=' . $id . '"[^>]*>Reset password<span class="visually-hidden"> for alice</span></a>#', $body), 'the reset link of alice');
        });
    },

    'the user list is ready for the filter and for a phone' => function () {
        pagesLoggedIn(function ($client) {
            $body = $client->get('/?site=main')['body'];
            assertSameValue(1, preg_match('/<tbody[^>]*\bdata-filter\b[^>]*>(.*?)<\/tbody>/s', $body, $tbody), 'the tbody has data-filter');
            $rows = preg_match_all('/<tr[ >]/', $tbody[1]);
            assertSameValue(1, preg_match('/<[^>]*\bdata-filter-count\b[^>]*>\s*(\d+) users?\s*</', $body, $count), 'the user count');
            assertSameValue($rows, (int) $count[1], 'the count equals the number of rows');
            foreach (['Name', 'Login', 'Email', 'Role'] as $label) {
                assertContainsText('<td data-label="' . $label . '"', $tbody[1], 'cell ' . $label);
            }
            assertContainsText('assets/filter.js', $body, 'filter script');
        });
    },

    'the users page links back to the site list' => function () {
        pagesLoggedIn(function ($client) {
            $body = $client->get('/?site=main')['body'];
            assertSameValue(1, preg_match('/<main[^>]*>(.*?)<\/main>/s', $body, $main), 'main element');
            assertSameValue(1, preg_match('/<a[^>]*href="\.\/"[^>]*>(?:<svg\b.*?<\/svg>)?All sites<\/a>/s', $main[1]), 'link to the site list');
        });
    },

    'a site without users tells what to do' => function () {
        pagesLoggedIn(function ($client) {
            pagesExtraSite('nousers', function ($fixture) {
            });
            $body = $client->get('/?site=nousers')['body'];
            assertContainsText('This site has no users. Use the form below to add one.', $body, 'empty state');
            assertSameValue(false, strpos($body, 'data-filter') !== false, 'no data-filter');
        });
    },

    'the password page offers a copy target' => function () {
        pagesLoggedIn(function ($client, $token, $app, $environment) {
            $response = $client->post('/', ['action' => 'reset-password', 'site' => 'main', 'user' => $environment['aliceId'], 'csrf_token' => $token]);
            $body = $response['body'];
            assertSameValue(1, preg_match('/<p class="password" data-copy>\s*<code id="new-password">[^<]+<\/code>\s*<\/p>/', $body), 'the copy target wraps the password');
            assertContainsText('assets/copy.js', $body, 'copy script');
            assertSameValue(0, preg_match('/<button[^>]*>\s*Copy/i', $body), 'no Copy button in the HTML');
        });
    },

    'the administrators page marks Remove as dangerous' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            $bobId = $store->admins()[1]['id'];
            $body = pagesDecoded($alice['client']->get('/?page=admins'));
            assertSameValue(1, preg_match('/<a(?=[^>]*class="danger")(?=[^>]*href="\?page=admins&remove=' . $bobId . '")[^>]*>Remove<\/a>/', $body), 'the Remove link is dangerous');
            assertSameValue(1, preg_match('/<p[^>]*\bdata-copy\b[^>]*>\s*<code id="invite-code">/', $body), 'the invite code paragraph has data-copy');
            foreach (['assets/copy.js', 'assets/passkey.js'] as $script) {
                assertContainsText($script, $body, $script);
            }
        });
    },

    'the removal confirmation has a danger button' => function () {
        pagesWithTwoAdmins(function ($app, $store, $alice, $bob) {
            $bobId = $store->admins()[1]['id'];
            $body = $alice['client']->get('/?page=admins&remove=' . $bobId)['body'];
            assertSameValue(1, preg_match('/<button(?=[^>]*class="danger")(?=[^>]*type="submit")[^>]*>Remove<\/button>/', $body), 'the submit button is dangerous');
        });
    },

    'every page shows the product name' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            $authenticator = pagesRegister($client, $app);
            $loginPage = $client->get('/');
            $session = pagesLogIn($client, $app, $authenticator);
            $sitesPage = $client->get('/');
            foreach (['login page' => $loginPage, 'sites page' => $sitesPage] as $label => $response) {
                assertContainsText('<span class="brand-name">WP FTP ControlTower</span>', $response['body'], $label . ' brand');
                assertSameValue(1, preg_match('/<title>[^<]* - WP FTP ControlTower<\/title>/', $response['body']), $label . ' title');
            }
        });
    },

    'navigation holds sites, administrators and change log' => function () {
        pagesLoggedIn(function ($client) {
            $body = $client->get('/')['body'];
            $header = substr($body, 0, (int) strpos($body, '</header>'));
            assertSameValue(1, preg_match('#<nav\b.*</nav>#s', $header, $nav), 'the header holds a nav');
            preg_match_all('#<a\b[^>]*>(?:<svg\b.*?</svg>)?<span>([^<]*)</span></a>#s', $nav[0], $found);
            assertSameValue(['Sites', 'Administrators', 'Change log'], array_map('trim', $found[1]), 'link texts');
        });
    },

    'the old health page is 404' => function () {
        pagesLoggedIn(function ($client) {
            assertSameValue(404, $client->get('/?page=health')['status'], 'health list');
            assertSameValue(404, $client->get('/?page=health&site=main')['status'], 'health report');
        });
    },



    'print stylesheet hides the whole sidebar' => function () {
        $css = file_get_contents(dirname(__DIR__) . '/assets/style.css');
        assertSameValue(1, preg_match('/@media print\s*\{(?:(?!@media).)*?\.sidebar\s*[,{][^}]*display:\s*none/s', $css), 'print block hides the sidebar');
    },

    'check without token is 403' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            foreach ([['action' => 'check-site', 'site' => 'main'], ['action' => 'check-account']] as $fields) {
                assertSameValue(403, $client->post('/', $fields)['status'], $fields['action'] . ' without token');
                assertSameValue(403, $client->post('/', $fields + ['csrf_token' => 'wrong'])['status'], $fields['action'] . ' wrong token');
            }
            assertSameValue(null, (new ResultStore($app['dir'] . '/data'))->site('main'), 'no record saved');
        });
    },

    'check while logged out is 403' => function () {
        pagesWithApp([], function ($app) {
            $client = new PagesClient($app);
            foreach ([['action' => 'check-site', 'site' => 'main'], ['action' => 'check-account']] as $fields) {
                assertSameValue(403, $client->post('/', $fields + ['csrf_token' => 'any'])['status'], $fields['action']);
            }
            assertSameValue(null, (new ResultStore($app['dir'] . '/data'))->site('main'), 'no record saved');
        });
    },

    'check site json saves a result' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $response = $client->post('/', ['action' => 'check-site', 'site' => 'main', 'respond' => 'json', 'csrf_token' => $token]);
            assertSameValue(200, $response['status'], 'status');
            $data = json_decode($response['body'], true);
            assertSameValue(true, $data['ok'] ?? null, 'ok');
            assertSameValue('main', $data['name'] ?? null, 'name');
            $record = (new ResultStore($app['dir'] . '/data'))->site('main');
            assertTrueValue($record !== null, 'the record is saved');
            assertTrueValue(in_array($data['status'] ?? null, ['ok', 'warning', 'problem', 'unreadable'], true), 'status is a summary status');
        });
    },

    'check site form redirects to the health tab' => function () {
        pagesLoggedIn(function ($client, $token) {
            $response = $client->post('/', ['action' => 'check-site', 'site' => 'main', 'csrf_token' => $token]);
            assertSameValue(303, $response['status'], 'status');
            assertSameValue('?site=main&tab=health', $response['headers']['location'][0] ?? null, 'location');
        });
    },

    'a write failure carries a notice in the redirect' => function () {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return;
        }
        pagesLoggedIn(function ($client, $token, $app) {
            $folder = $app['dir'] . '/data/results';
            if (!is_dir($folder)) {
                mkdir($folder, 0700, true);
            }
            chmod($folder, 0500);
            $form = $client->post('/', ['action' => 'check-site', 'site' => 'main', 'csrf_token' => $token]);
            $json = $client->post('/', ['action' => 'check-site', 'site' => 'main', 'respond' => 'json', 'csrf_token' => $token]);
            chmod($folder, 0700);
            assertSameValue(303, $form['status'], 'form status');
            assertSameValue('?site=main&tab=health&notice=save-failed', $form['headers']['location'][0] ?? null, 'location');
            $data = json_decode($json['body'], true);
            assertSameValue(false, $data['ok'] ?? null, 'json ok');
            assertSameValue('main', $data['name'] ?? null, 'json name');
            assertTrueValue(is_string($data['message'] ?? null) && $data['message'] !== '', 'json message');
        });
    },

    'unknown site is 404' => function () {
        pagesLoggedIn(function ($client, $token) {
            assertSameValue(404, $client->post('/', ['action' => 'check-site', 'site' => 'nope', 'csrf_token' => $token])['status'], 'form');
            assertSameValue(404, $client->post('/', ['action' => 'check-site', 'site' => 'nope', 'respond' => 'json', 'csrf_token' => $token])['status'], 'json');
        });
    },

    'check account saves the account record' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $response = $client->post('/', ['action' => 'check-account', 'csrf_token' => $token]);
            assertSameValue(303, $response['status'], 'status');
            assertSameValue('./', $response['headers']['location'][0] ?? null, 'location');
            assertTrueValue((new ResultStore($app['dir'] . '/data'))->account() !== null, 'the account record is saved');
            $json = $client->post('/', ['action' => 'check-account', 'respond' => 'json', 'csrf_token' => $token]);
            assertSameValue(true, json_decode($json['body'], true)['ok'] ?? null, 'json ok');
        });
    },

    'check actions do not write the change log' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $client->post('/', ['action' => 'check-site', 'site' => 'main', 'csrf_token' => $token]);
            $client->post('/', ['action' => 'check-account', 'csrf_token' => $token]);
            assertSameValue([], pagesLogRows($app, ['check-site', 'check-account']), 'no check entries');
            assertTrueValue(is_file($app['dir'] . '/data/results/main.php') || (new ResultStore($app['dir'] . '/data'))->site('main') !== null, 'the check ran');
        });
    },
    'home shows saved columns' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 3, pagesSavedResults());
            $home = $client->get('/')['body'];
            $row = pagesRow($home, 'main');
            assertContainsText('?site=main', $row, 'name link');
            assertContainsText('https://main.example.com', $row, 'url');
            assertContainsText('Problem', $row, 'badge');
            assertContainsText('6.5.2', $row, 'version');
            assertContainsText('>3<', $row, 'users');
            assertContainsText('>1<', $row, 'pending updates');
        });
    },

    'home never runs checks' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $client->get('/');
            $client->get('/?filter=attention&q=main');
            assertSameValue(null, (new ResultStore($app['dir'] . '/data'))->site('main'), 'no site record');
            assertSameValue(null, (new ResultStore($app['dir'] . '/data'))->account(), 'no account record');
        });
    },

    'filter and search by query string' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('salts', 'ok', null, 'Fine.')]);
            $attention = $client->get('/?filter=attention')['body'];
            assertSameValue('', pagesRow($attention, 'main'), 'ok site hidden by attention filter');
            assertTrueValue(pagesRow($attention, 'broken') !== '', 'unreadable site shown by attention filter');
            $unchecked = $client->get('/?filter=unchecked')['body'];
            assertSameValue('', pagesRow($unchecked, 'main'), 'checked site hidden by unchecked filter');
            $search = $client->get('/?q=main')['body'];
            assertTrueValue(pagesRow($search, 'main') !== '', 'search finds main');
            assertSameValue('', pagesRow($search, 'broken'), 'search hides broken');
            assertContainsText('method="get"', $search, 'GET form');
            assertContainsText('name="q"', $search, 'search field');
            assertContainsText('name="filter"', $search, 'filter field');
        });
    },

    'never checked row says not checked yet' => function () {
        pagesLoggedIn(function ($client) {
            assertContainsText('Not checked yet', pagesRow($client->get('/')['body'], 'main'), 'badge');
        });
    },

    'out of date marker' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 8 * 86400, 1, pagesSavedResults());
            assertContainsText('Out of date', pagesRow($client->get('/')['body'], 'main'), 'old record');
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            assertSameValue(false, strpos(pagesRow($client->get('/')['body'], 'main'), 'Out of date') !== false, 'fresh record');
        });
    },

    'unreadable row shows the reason' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $row = pagesRow($client->get('/')['body'], 'broken');
            assertContainsText("Can't read site", html_entity_decode($row, ENT_QUOTES), 'badge');
            assertContainsText('The settings file wp-config.php was not found.', $row, 'reason');
        });
    },

    'partial result shows incomplete' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults(true));
            assertContainsText('Incomplete', pagesRow($client->get('/')['body'], 'main'), 'partial');
        });
    },

    'multisite users shows n/a' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, null, pagesSavedResults());
            assertContainsText('n/a', pagesRow($client->get('/')['body'], 'main'), 'users');
        });
    },

    'account panel shows saved results' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $empty = $client->get('/')['body'];
            assertContainsText('account has not been checked yet', $empty, 'no account record');
            (new ResultStore($app['dir'] . '/data'))->saveAccount(time() - 60, [
                new CheckResult('leftover_installs', 'warning', ['old-site'], 'An old install remains.'),
                new CheckResult('unused_databases', 'warning', ['spare_db'], 'A database is unused.'),
            ]);
            $home = $client->get('/')['body'];
            assertContainsText('An old install remains.', $home, 'leftover installs');
            assertContainsText('A database is unused.', $home, 'unused databases');
        });
    },

    'home has no inline script or style' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            $home = $client->get('/')['body'];
            assertTrueValue(preg_match('/<script(?![^>]*\ssrc=)/i', $home) === 0, 'no inline script');
            assertSameValue(0, preg_match('/<style|\sstyle=|\sonclick=/i', $home), 'no inline style');
        });
    },

    'home has a check all button and loads its script' => function () {
        pagesLoggedIn(function ($client) {
            $home = $client->get('/')['body'];
            assertTrueValue(preg_match('/<button[^>]*data-check-all[^>]*>\s*Check all sites\s*<\/button>/i', $home) === 1, 'check all button');
            assertTrueValue(preg_match('/<script[^>]*\ssrc="[^"]*assets\/check-all\.js[^"]*"/i', $home) === 1, 'check-all script tag');
        });
    },

    'the check all button has no inline handler' => function () {
        pagesLoggedIn(function ($client) {
            $home = $client->get('/')['body'];
            preg_match('/<button[^>]*data-check-all[^>]*>/i', $home, $button);
            assertTrueValue(isset($button[0]), 'button exists');
            assertSameValue(0, preg_match('/\son[a-z]+=/i', $button[0] ?? ''), 'no inline handler');
        });
    },

    'home has a live region for check progress' => function () {
        pagesLoggedIn(function ($client) {
            $home = $client->get('/')['body'];
            assertTrueValue(preg_match('/aria-live="polite"/i', $home) === 1, 'live region');
        });
    },

    'check-all script exists and posts check-site with respond json' => function () {
        $path = __DIR__ . '/../assets/check-all.js';
        assertTrueValue(is_file($path), 'script file exists');
        $source = is_file($path) ? file_get_contents($path) : '';
        assertContainsText('check-site', $source, 'check-site action');
        assertContainsText('respond=json', $source, 'json response');
        assertContainsText('csrf-token', $source, 'reads the token');
    },

    'check-all script stops when logged out and keeps failures on screen' => function () {
        $source = file_get_contents(__DIR__ . '/../assets/check-all.js');
        assertContainsText('You are logged out. Reload the page and log in again.', $source, 'logged out message');
        assertContainsText('Reload page', $source, 'reload button');
        assertContainsText('data-skip-account', $source, 'reads the skip attribute');
        assertSameValue(false, stripos($source, 'setTimeout') !== false, 'no delayed reload');
    },

    'home button covers only the shown sites when a search is active' => function () {
        pagesLoggedIn(function ($client) {
            $home = $client->get('/?q=zzz')['body'];
            assertTrueValue(preg_match('/<button[^>]*data-check-all[^>]*data-skip-account[^>]*>\s*Check these sites\s*<\/button>/i', $home) === 1, 'scoped button');
        });
    },

    'site page has four tab links' => function () {
        pagesLoggedIn(function ($client) {
            $page = $client->get('/?site=main');
            assertSameValue(200, $page['status'], 'status');
            foreach (['users' => 'Users', 'health' => 'Health', 'logs' => 'Logs', 'details' => 'Details'] as $tab => $label) {
                assertSameValue(1, preg_match('/<a[^>]*href="[^"]*site=main(?:&amp;|&)tab=' . $tab . '"[^>]*>\s*' . $label . '\s*<\/a>/', $page['body']), 'link to ' . $tab);
            }
            foreach (['health', 'logs', 'details'] as $tab) {
                $other = $client->get('/?site=main&tab=' . $tab);
                assertSameValue(200, $other['status'], $tab . ' status');
                $bar = pagesTabBar($other['body']);
                assertSameValue(1, preg_match_all('/aria-current="page"/', $bar), $tab . ' has one current tab');
                assertSameValue(1, preg_match('/<a(?=[^>]*aria-current="page")(?=[^>]*tab=' . $tab . ')[^>]*>/', $bar), $tab . ' is the current tab');
            }
        });
    },

    'default tab is users' => function () {
        pagesLoggedIn(function ($client) {
            $page = $client->get('/?site=main');
            $bar = pagesTabBar($page['body']);
            assertSameValue(1, preg_match('/<a(?=[^>]*aria-current="page")(?=[^>]*tab=users)[^>]*>/', $bar), 'users is the current tab');
            assertSameValue(1, preg_match_all('/aria-current="page"/', $bar), 'one current tab');
            assertContainsText('alice@example.com', $page['body'], 'shows the users');
            $explicit = $client->get('/?site=main&tab=users');
            assertSameValue(200, $explicit['status'], 'explicit users status');
            assertContainsText('alice@example.com', $explicit['body'], 'explicit users list');
        });
    },

    'unknown tab is 404' => function () {
        pagesLoggedIn(function ($client) {
            foreach (['nope', '', 'USERS', '../users'] as $tab) {
                assertSameValue(404, $client->get('/?site=main&tab=' . $tab)['status'], 'tab ' . $tab);
            }
        });
    },

    'multisite users tab explains that user management is unavailable' => function () {
        pagesLoggedIn(function ($client) {
            $environment = pagesEnvironment();
            pagesWriteSite($environment['public'] . '/network', pagesSiteConfig($environment['fixture'], '127.0.0.1:' . $environment['fixture']['port'], $environment['fixture']['dbPassword']) . "define('MULTISITE', true);\n");
            $page = $client->get('/?site=network');
            assertSameValue(200, $page['status'], 'status');
            assertContainsText('User management is not available for multisite installs.', $page['body'], 'explanation');
            assertSameValue(1, preg_match('/<a[^>]*tab=health[^>]*>/', $page['body']), 'health link');
            assertSameValue(1, preg_match('/<a[^>]*tab=details[^>]*>/', $page['body']), 'details link');
            assertSameValue(false, strpos($page['body'], 'value="add-user"') !== false, 'no add-user form');
            assertSameValue(false, strpos($page['body'], 'alice@example.com') !== false, 'no users');
        });
    },

    'check now posts check-site for this site' => function () {
        pagesLoggedIn(function ($client, $token) {
            foreach (['users', 'health', 'logs', 'details'] as $tab) {
                $body = $client->get('/?site=main&tab=' . $tab)['body'];
                assertSameValue(1, preg_match('/<form(?=[^>]*method="post")[^>]*>(?:(?!<\/form>).)*value="check-site"(?:(?!<\/form>).)*<\/form>/si', $body, $form), $tab . ' has a check-site form');
                assertContainsText('Check now', $form[0] ?? '', $tab . ' button text');
                assertContainsText('value="main"', pagesInput($form[0] ?? '', 'site'), $tab . ' site field');
                assertContainsText($token, pagesInput($form[0] ?? '', 'csrf_token'), $tab . ' token');
                assertSameValue(0, preg_match('/<script/i', $form[0] ?? ''), $tab . ' form needs no script');
            }
        });
    },

    'tab links keep the site name encoded' => function () {
        pagesLoggedIn(function ($client) {
            $environment = pagesEnvironment();
            pagesWriteSite($environment['public'] . '/my site', pagesSiteConfig($environment['fixture'], '127.0.0.1:' . $environment['fixture']['port'], $environment['fixture']['dbPassword']));
            $page = $client->get('/?site=my%20site');
            assertSameValue(200, $page['status'], 'status');
            foreach (['users', 'health', 'logs', 'details'] as $tab) {
                assertSameValue(1, preg_match('/<a[^>]*href="[^"]*site=my(?:%20|\+)site(?:&amp;)tab=' . $tab . '"/', $page['body']), $tab . ' link encodes the name');
            }
            assertSameValue(false, strpos($page['body'], 'site=my site') !== false, 'no raw space in a link');
            assertSameValue(200, $client->get('/?site=my%20site&tab=health')['status'], 'health tab of the site');
        });
    },

    'tab links keep a nested site name encoded and open the site' => function () {
        pagesLoggedIn(function ($client) {
            $environment = pagesEnvironment();
            pagesWriteSite($environment['public'] . '/clients/shop', pagesSiteConfig($environment['fixture'], '127.0.0.1:' . $environment['fixture']['port'], $environment['fixture']['dbPassword']));
            $page = $client->get('/?site=clients%2Fshop');
            assertSameValue(200, $page['status'], 'status');
            $bar = pagesTabBar($page['body']);
            foreach (['users', 'health', 'logs', 'details'] as $tab) {
                assertSameValue(1, preg_match('/<a[^>]*href="([^"]*site=clients%2Fshop(?:&amp;)tab=' . $tab . ')"/', $bar, $link), $tab . ' link encodes the slash');
                $followed = $client->get('/' . html_entity_decode($link[1] ?? '', ENT_QUOTES));
                assertSameValue(200, $followed['status'], $tab . ' link opens the site');
                assertContainsText('clients/shop', html_entity_decode($followed['body'], ENT_QUOTES), $tab . ' names the site');
            }
        });
    },

    'health tab shows the summary line' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $results = pagesSavedResults();
            pagesSaveSite($app, 'main', time() - 60, 1, $results);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertContainsText((new ResultSummary($results))->line(), $body, 'summary line');
        });
    },

    'health tab titles checks in plain words' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('htaccess_site_root_indexes', 'problem', null, 'Listing is on.'),
                new CheckResult('htaccess_uploads_indexes', 'problem', null, 'Listing is on.'),
                new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertContainsText(htmlspecialchars("Rules in the site's .htaccess", ENT_QUOTES), $body, 'site root title');
            assertContainsText(htmlspecialchars("Rules in the uploads folder's .htaccess", ENT_QUOTES), $body, 'uploads title');
            assertContainsText('Settings loaded on every page', $body, 'autoload title');
        });
    },

    'health tab shows sizes and dates in readable form' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('error_logs', 'warning', [['path' => 'error_log', 'size' => 2048, 'modified' => 1700000000]], 'Logs.'),
                new CheckResult('autoload_size', 'warning', 1500000, 'Remove unused plugins.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertContainsText('2.0 KB', $body, 'kilobytes');
            assertContainsText('1.4 MB', $body, 'megabytes');
            assertContainsText('2023-11-14 22:13', $body, 'date and time');
            assertSameValue(false, strpos($body, '1700000000') !== false, 'raw timestamp');
            assertSameValue(false, strpos($body, '1500000') !== false, 'raw bytes');
        });
    },

    'health tab escapes values and shows severity badges' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('salts', 'problem', ['path' => '<script>alert(1)</script>'], 'Bad <b>thing</b>.'),
                new CheckResult('revisions', 'warning', ['<i>one</i>', 'two'], 'Careful.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            foreach (['Problem', 'Warning'] as $label) {
                assertContainsText('>' . $label . '<', $body, 'badge ' . $label);
            }
            assertSameValue(false, strpos($body, '<script>alert(1)</script>') !== false, 'raw script tag');
            assertSameValue(false, strpos($body, '<i>one</i>') !== false, 'raw list item');
            assertSameValue(false, strpos($body, 'Bad <b>') !== false, 'raw message');
            assertContainsText('&lt;script&gt;alert(1)&lt;/script&gt;', $body, 'escaped value');
            assertContainsText('Bad &lt;b&gt;thing&lt;/b&gt;.', $body, 'escaped message');
        });
    },

    'not checked appears in the summary only when above zero' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            assertSameValue(false, strpos($client->get('/?site=main&tab=health')['body'], 'not checked') !== false, 'zero not checked');
            $results = array_merge(pagesSavedResults(), [new CheckResult('revisions', 'unknown', null, 'Not checked.')]);
            pagesSaveSite($app, 'main', time() - 60, 1, $results);
            assertContainsText('1 not checked', $client->get('/?site=main&tab=health')['body'], 'one not checked');
        });
    },

    'groups appear in order security, updates, configuration, performance' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('revisions', 'warning', null, 'Many revisions.'),
                new CheckResult('config', 'warning', null, 'Config note.'),
                new CheckResult('core_update', 'warning', null, 'Update.'),
                new CheckResult('salts', 'problem', null, 'Bad salts.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            $last = -1;
            foreach (['Security', 'Updates', 'Configuration', 'Performance'] as $group) {
                $at = strpos($body, '>' . $group . '<');
                assertTrueValue($at !== false && $at > $last, $group . ' heading in order');
                $last = (int) $at;
            }
        });
    },

    'a finding row holds the message and the value' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.')]);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(1, preg_match('/<details[^>]*>\s*<summary[^>]*>(?=.*?badge)(?=.*?Settings loaded on every page).*?<\/summary>.*?Remove unused plugins\..*?2\.0 MB.*?<\/details>/s', $body), 'details row with badge, title, message and value');
        });
    },

    'passed checks fold into one line' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('salts', 'ok', null, 'Salts fine.'),
                new CheckResult('revisions', 'ok', null, 'Revisions fine.'),
                new CheckResult('config', 'problem', null, 'Config bad.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(1, preg_match_all('/<summary[^>]*>[^<]*2 checks passed[^<]*<\/summary>/', $body), 'one folded summary');
            assertSameValue(1, preg_match('/<details[^>]*>\s*<summary[^>]*>[^<]*2 checks passed.*?Salts fine\..*?<\/details>/s', $body), 'passed results inside the fold');
        });
    },

    'detail keys are not on the health tab' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('wordpress_version', 'ok', '6.5.2', 'Version note.'),
                new CheckResult('site_url', 'ok', ['home' => 'https://detail.example.com'], 'Address note.'),
                new CheckResult('disk_use', 'ok', 1048576, 'Disk note.'),
                new CheckResult('salts', 'problem', null, 'Bad salts.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            foreach (['Version note.', 'Address note.', 'Disk note.', 'https://detail.example.com'] as $text) {
                assertSameValue(false, strpos($body, $text) !== false, 'hides ' . $text);
            }
        });
    },

    'never checked shows a check now prompt' => function () {
        pagesLoggedIn(function ($client) {
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(false, strpos($body, 'This tab is not ready yet.') !== false, 'placeholder is gone');
            assertContainsText('has not been checked yet', $body, 'prompt');
            assertContainsText('Check now', $body, 'button');
        });
    },

    'partial result shows the incomplete notice' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults(true));
            assertContainsText('The results are incomplete.', $client->get('/?site=main&tab=health')['body'], 'incomplete notice');
        });
    },

    'out of date notice' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $checkedAt = time() - 8 * 86400;
            pagesSaveSite($app, 'main', $checkedAt, 1, pagesSavedResults());
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(1, preg_match('/out of date[^<]*' . gmdate('Y-m-d', $checkedAt) . '/i', $body), 'out of date notice with the check date');
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            assertSameValue(false, stripos($client->get('/?site=main&tab=health')['body'], 'out of date') !== false, 'fresh record has no notice');
        });
    },

    'save failed notice from the url' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            assertContainsText('could not be saved', $client->get('/?site=main&tab=health&notice=save-failed')['body'], 'notice');
            assertSameValue(false, strpos($client->get('/?site=main&tab=health')['body'], 'could not be saved') !== false, 'no notice without the parameter');
        });
    },

    'print button and print script present' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(1, preg_match('/<button(?=[^>]*data-print)[^>]*>\s*Print report\s*<\/button>/', $body), 'print button');
            assertSameValue(1, preg_match('/<script[^>]*src="[^"]*print\.js[^"]*"/', $body), 'print script');
        });
    },

    'a site with a config problem shows tabs and its saved health' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'broken', time() - 60, null, [new CheckResult('salts', 'problem', null, 'Saved bad salts.')], 'The settings file wp-config.php was not found.');
            $users = $client->get('/?site=broken');
            assertSameValue(1, preg_match('/<a[^>]*tab=health[^>]*>/', pagesTabBar($users['body'])), 'tabs on the users tab');
            assertContainsText('The settings file wp-config.php was not found.', $users['body'], 'problem in plain words');
            $health = $client->get('/?site=broken&tab=health');
            assertSameValue(200, $health['status'], 'health status');
            assertContainsText('Saved bad salts.', $health['body'], 'saved results');
        });
    },

    'a warning has an accept risk form' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.')]);
            $body = $client->get('/?site=main&tab=health')['body'];
            preg_match('/<form[^>]*method="post"[^>]*>(?:(?!<\/form>).)*name="action" value="accept-risk"(?:(?!<\/form>).)*<\/form>/s', $body, $form);
            assertSameValue(1, count($form), 'accept form');
            $html = $form[0];
            assertSameValue(1, preg_match('/<input[^>]*type="hidden"[^>]*name="site"[^>]*value="main"/', $html), 'hidden site');
            assertSameValue(1, preg_match('/<input[^>]*type="hidden"[^>]*name="key"[^>]*value="autoload_size"/', $html), 'hidden key');
            assertSameValue(1, preg_match('/<input[^>]*type="hidden"[^>]*name="csrf_token"/', $html), 'hidden csrf token');
            assertSameValue(1, preg_match('/<input[^>]*type="text"[^>]*name="reason"[^>]*required|<input[^>]*name="reason"[^>]*type="text"[^>]*required/', $html), 'required reason input');
            assertSameValue(1, preg_match('/<label[^>]*>[^<]*reason[^<]*<\/label>/i', $html), 'reason label');
            assertSameValue(1, preg_match('/<input[^>]*type="radio"[^>]*name="scope"[^>]*value="site"[^>]*checked|<input[^>]*name="scope"[^>]*value="site"[^>]*checked/', $html), 'site scope checked');
            assertSameValue(1, preg_match('/<input[^>]*type="radio"[^>]*name="scope"[^>]*value="all"(?![^>]*checked)/', $html), 'all scope');
            assertContainsText('Also applies to sites added later.', $html, 'all scope note');
            assertSameValue(1, preg_match('/<button[^>]*>\s*Accept risk\s*<\/button>/', $html), 'accept button');
        });
    },

    'ok and unknown results have no accept form' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('salts', 'ok', null, 'Salts fine.'),
                new CheckResult('revisions', 'unknown', null, 'Not checked.'),
            ]);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(false, strpos($body, 'accept-risk') !== false, 'no accept action');
            assertSameValue(false, strpos($body, 'Accept risk') !== false, 'no accept button');
        });
    },

    'an accepted finding moves to accepted risks' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.'),
                new CheckResult('salts', 'problem', null, 'Bad salts.'),
            ]);
            (new AcceptedRisks($app['dir'] . '/data'))->accept('autoload_size', 'site', 'main', 'Needed by the theme.', 'Alice', 1700000000);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(1, preg_match('/<details[^>]*>\s*<summary[^>]*>\s*Accepted risks[^<]*1[^<]*<\/summary>(?<inner>.*?)<\/details>\s*(?!.*<\/details>.*Remove unused)/s', $body, $section), 'accepted risks section');
            preg_match('/<summary[^>]*>\s*Accepted risks.*$/s', $body, $tail);
            $accepted = $tail[0] ?? '';
            foreach (['Settings loaded on every page', 'Needed by the theme.', 'Alice', '2023-11-14'] as $text) {
                assertContainsText($text, $accepted, 'accepted shows ' . $text);
            }
            assertSameValue(false, strpos($accepted, 'All sites') !== false, 'site scope is not all sites');
            assertSameValue(1, preg_match('/<form[^>]*method="post"[^>]*>(?:(?!<\/form>).)*name="action" value="undo-risk"(?:(?!<\/form>).)*name="key" value="autoload_size"(?:(?!<\/form>).)*name="scope" value="site"(?:(?!<\/form>).)*<button[^>]*>\s*Undo\s*<\/button>/s', $accepted), 'undo form');
            $before = substr($body, 0, (int) strpos($body, 'Accepted risks'));
            assertSameValue(false, strpos($before, 'Settings loaded on every page') !== false, 'finding left the groups');
            assertContainsText('Bad salts.', $before, 'other finding stays');
        });
    },

    'the summary line leaves out accepted findings' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $results = pagesSavedResults();
            pagesSaveSite($app, 'main', time() - 60, 1, $results);
            $keys = [];
            $risks = new AcceptedRisks($app['dir'] . '/data');
            foreach ($results as $result) {
                if (in_array($result->status(), ['warning', 'problem'], true)) {
                    $risks->accept($result->key(), 'site', 'main', 'Known.', 'Alice', time());
                    $keys[] = $result->key();
                }
            }
            $body = $client->get('/?site=main&tab=health')['body'];
            assertContainsText((new ResultSummary($results, $keys))->line(), $body, 'summary line without accepted');
            assertSameValue(false, strpos($body, (new ResultSummary($results))->line()) !== false, 'full summary line is gone');
        });
    },

    'an all sites acceptance shows all sites' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.')]);
            (new AcceptedRisks($app['dir'] . '/data'))->accept('autoload_size', 'all', '', 'Fine everywhere.', 'Alice', time());
            $body = $client->get('/?site=main&tab=health')['body'];
            preg_match('/<summary[^>]*>\s*Accepted risks.*$/s', $body, $tail);
            assertContainsText('All sites', $tail[0] ?? '', 'all sites label');
            assertSameValue(1, preg_match('/name="action" value="undo-risk"(?:(?!<\/form>).)*name="scope" value="all"/s', $tail[0] ?? ''), 'undo form with all scope');
        });
    },

    'the undo button for an all sites acceptance says so' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.')]);
            (new AcceptedRisks($app['dir'] . '/data'))->accept('autoload_size', 'all', '', 'Fine everywhere.', 'Alice', time());
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(1, preg_match('/<button[^>]*>\s*Undo for all sites\s*<\/button>/', $body), 'undo button');
        });
    },

    'no accepted risks section without acceptances' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.')]);
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(false, strpos($body, 'Accepted risks') !== false, 'no section');
            assertSameValue(false, strpos($body, 'undo-risk') !== false, 'no undo form');
        });
    },

    'accepted reasons are escaped' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [new CheckResult('autoload_size', 'warning', 2097152, 'Remove unused plugins.')]);
            (new AcceptedRisks($app['dir'] . '/data'))->accept('autoload_size', 'site', 'main', '<script>alert(1)</script>', 'Alice', time());
            $body = $client->get('/?site=main&tab=health')['body'];
            assertSameValue(false, strpos($body, '<script>alert(1)</script>') !== false, 'raw reason');
            assertContainsText('&lt;script&gt;alert(1)&lt;/script&gt;', $body, 'escaped reason');
        });
    },

    'details tab shows the address, version, sizes and admin email' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('site_url', 'ok', ['home' => 'https://example.com', 'siteurl' => 'https://example.com/wp'], 'Fine.'),
                new CheckResult('wordpress_version', 'ok', '6.5.2', 'Fine.'),
                new CheckResult('database_size', 'ok', 2 * 1024 * 1024, 'Fine.'),
                new CheckResult('disk_use', 'ok', 5 * 1024 * 1024, 'Fine.'),
                new CheckResult('admin_email', 'ok', 'boss@example.com', 'Fine.'),
            ]);
            $body = $client->get('/?site=main&tab=details')['body'];
            assertSameValue(false, strpos($body, 'This tab is not ready yet.') !== false, 'placeholder removed');
            foreach (['https://example.com', 'https://example.com/wp', '6.5.2', '2.0 MB', '5.0 MB', 'boss@example.com', 'Checked'] as $text) {
                assertContainsText($text, $body, $text);
            }
        });
    },

    'details tab lists plugins and themes with their state' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('plugins', 'ok', [
                    ['file' => 'seo/seo.php', 'name' => 'Seo Helper', 'version' => '1.2.3', 'active' => true],
                    ['file' => 'old/old.php', 'name' => 'Old Gallery', 'version' => '0.9', 'active' => false],
                ], 'Fine.'),
                new CheckResult('themes', 'ok', [
                    ['folder' => 'twentytwo', 'name' => 'Twenty Twenty-Two', 'version' => '1.4', 'active' => true],
                ], 'Fine.'),
            ]);
            $body = $client->get('/?site=main&tab=details')['body'];
            assertSameValue(1, preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*Seo Helper(?:(?!<\/tr>).)*1\.2\.3(?:(?!<\/tr>).)*Active(?:(?!<\/tr>).)*<\/tr>/s', $body), 'active plugin row');
            assertSameValue(1, preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*Old Gallery(?:(?!<\/tr>).)*0\.9(?:(?!<\/tr>).)*Inactive(?:(?!<\/tr>).)*<\/tr>/s', $body), 'inactive plugin row');
            assertSameValue(1, preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*Twenty Twenty-Two(?:(?!<\/tr>).)*1\.4(?:(?!<\/tr>).)*Active(?:(?!<\/tr>).)*<\/tr>/s', $body), 'active theme row');
        });
    },

    'details tab never checked shows a prompt' => function () {
        pagesLoggedIn(function ($client) {
            $body = $client->get('/?site=main&tab=details')['body'];
            assertContainsText('This site has not been checked yet.', $body, 'prompt');
            assertContainsText('Check now', $body, 'check now');
            assertSameValue(false, strpos($body, 'This tab is not ready yet.') !== false, 'placeholder removed');
        });
    },

    'details tab lists sub-sites on multisite' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, null, [
                new CheckResult('site_url', 'ok', [
                    'home' => 'https://network.example.com',
                    'siteurl' => 'https://network.example.com',
                    'subsites' => [
                        ['blogId' => 2, 'domain' => 'shop.example.com', 'path' => '/', 'url' => 'https://shop.example.com/', 'archived' => false, 'spam' => false],
                        ['blogId' => 3, 'domain' => 'blog.example.com', 'path' => '/', 'url' => 'https://blog.example.com/', 'archived' => false, 'spam' => false],
                    ],
                ], 'Fine.'),
            ]);
            $body = $client->get('/?site=main&tab=details')['body'];
            assertContainsText('https://shop.example.com/', $body, 'first sub-site');
            assertContainsText('https://blog.example.com/', $body, 'second sub-site');
        });
    },

    'details tab escapes plugin names' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, [
                new CheckResult('plugins', 'ok', [
                    ['file' => 'x/x.php', 'name' => '<script>alert(1)</script>', 'version' => '1', 'active' => true],
                ], 'Fine.'),
            ]);
            $body = $client->get('/?site=main&tab=details')['body'];
            assertSameValue(false, strpos($body, '<script>alert(1)</script>') !== false, 'raw script tag');
            assertContainsText('&lt;script&gt;alert(1)&lt;/script&gt;', $body, 'escaped name');
        });
    },

    'home shows ok after a risk is accepted' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSaveSite($app, 'main', time() - 60, 1, pagesSavedResults());
            $risks = new AcceptedRisks($app['dir'] . '/data');
            $risks->accept('core_update', 'site', 'main', 'Known.', 'Alice', time());
            $risks->accept('salts', 'site', 'main', 'Known.', 'Alice', time());

            $row = pagesRow($client->get('/')['body'], 'main');

            assertContainsText('OK', $row, 'status label');
            assertSameValue(false, stripos($row, 'Warning') !== false || stripos($row, 'Problem') !== false, 'no finding label');
        });
    },

    'check site json status honours accepted risks' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $fields = ['action' => 'check-site', 'site' => 'main', 'respond' => 'json', 'csrf_token' => $token];
            $before = json_decode($client->post('/', $fields)['body'], true);
            assertTrueValue(in_array($before['status'] ?? null, ['problem', 'warning'], true), 'status before accepting');
            $risks = new AcceptedRisks($app['dir'] . '/data');
            foreach ((new ResultStore($app['dir'] . '/data'))->site('main')['results'] as $result) {
                if (in_array($result->status(), ['warning', 'problem'], true)) {
                    $risks->accept($result->key(), 'all', '', 'Known.', 'Alice', time());
                }
            }

            $data = json_decode($client->post('/', $fields)['body'], true);

            assertSameValue('ok', $data['status'] ?? null, 'status');
        });
    },

    'accept risk without a token is refused' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            $fields = pagesAcceptFields('');
            assertSameValue(403, $client->post('/', $fields)['status'], 'no token');
            assertSameValue(403, $client->post('/', pagesAcceptFields('wrong'))['status'], 'wrong token');
            assertSameValue([], pagesAcceptedFor($app), 'nothing saved');
        });
    },

    'accept risk while logged out is refused' => function () {
        pagesWithApp([], function ($app) {
            pagesSavedForAccepting($app);
            assertSameValue(403, (new PagesClient($app))->post('/', pagesAcceptFields('any'))['status'], 'status');
            assertSameValue([], pagesAcceptedFor($app), 'nothing saved');
        });
    },

    'accept risk with an empty reason is refused' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            foreach (['', '   '] as $reason) {
                $response = $client->post('/', pagesAcceptFields($token, ['reason' => $reason]));
                assertTrueValue($response['status'] === 400 || $response['status'] === 200, 'status is 400 or the form again');
                assertContainsText('reason', strtolower($response['body']), 'plain message');
            }
            assertSameValue([], pagesAcceptedFor($app), 'nothing saved');
            assertSameValue([], pagesLogRows($app, ['Accepted risk']), 'no log entry');
        });
    },

    'accept risk with a reason over 500 characters is refused' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            $response = $client->post('/', pagesAcceptFields($token, ['reason' => str_repeat('a', 501)]));
            assertSameValue(400, $response['status'], 'status');
            assertContainsText('500 characters', $response['body'], 'plain message');
            assertSameValue([], pagesAcceptedFor($app), 'nothing saved');
            assertSameValue([], pagesLogRows($app, ['Accepted risk']), 'no log entry');
        });
    },

    'accept risk with an unknown scope is treated as this site' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            $client->post('/', pagesAcceptFields($token, ['scope' => 'everywhere']));
            assertSameValue('site', pagesAcceptedFor($app)['salts']['scope'] ?? null, 'scope');
            assertSameValue([], pagesAcceptedFor($app, 'other'), 'other site');
        });
    },

    'undo of a risk that is not accepted writes no change log entry' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            $response = $client->post('/', ['action' => 'undo-risk', 'site' => 'main', 'key' => 'salts', 'scope' => 'site', 'csrf_token' => $token]);
            assertSameValue(303, $response['status'], 'status');
            assertSameValue('?site=main&tab=health', $response['headers']['location'][0] ?? null, 'location');
            assertSameValue([], pagesLogRows($app, ['Undid accepted risk']), 'no log entry');
        });
    },

    'accept risk saves, logs and redirects to the health tab' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            $response = $client->post('/', pagesAcceptFields($token));
            assertSameValue(303, $response['status'], 'status');
            assertSameValue('?site=main&tab=health', $response['headers']['location'][0] ?? null, 'location');
            $accepted = pagesAcceptedFor($app)['salts'] ?? null;
            assertSameValue('Blocked by Cloudflare', $accepted['reason'] ?? null, 'reason');
            assertSameValue('Alice', $accepted['admin'] ?? null, 'admin');
            assertSameValue('site', $accepted['scope'] ?? null, 'scope');
            $entry = pagesChangeLog($app)->newest(1)[0];
            assertSameValue(['Alice', 'Accepted risk', 'main'], [$entry['admin'], $entry['action'], $entry['site']], 'log entry');
            assertSameValue('Security keys: Blocked by Cloudflare', $entry['detail'] ?? null, 'detail');
        });
    },

    'accept risk for all sites logs an empty site' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            $response = $client->post('/', pagesAcceptFields($token, ['scope' => 'all']));
            assertSameValue(303, $response['status'], 'status');
            assertSameValue('all', pagesAcceptedFor($app, 'other')['salts']['scope'] ?? null, 'applies to another site');
            $entry = pagesChangeLog($app)->newest(1)[0];
            assertSameValue('', $entry['site'], 'site');
            assertSameValue('Security keys: Blocked by Cloudflare', $entry['detail'] ?? null, 'detail');
        });
    },

    'undo risk removes it and logs' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            (new AcceptedRisks($app['dir'] . '/data'))->accept('salts', 'site', 'main', 'Known.', 'Alice', time());
            $response = $client->post('/', ['action' => 'undo-risk', 'site' => 'main', 'key' => 'salts', 'scope' => 'site', 'csrf_token' => $token]);
            assertSameValue(303, $response['status'], 'status');
            assertSameValue('?site=main&tab=health', $response['headers']['location'][0] ?? null, 'location');
            assertSameValue([], pagesAcceptedFor($app), 'removed');
            $entry = pagesChangeLog($app)->newest(1)[0];
            assertSameValue(['Alice', 'main'], [$entry['admin'], $entry['site']], 'log entry');
            assertSameValue('Security keys', $entry['detail'] ?? null, 'detail is the title');
            assertTrueValue(stripos($entry['action'], 'accepted risk') !== false || stripos($entry['action'], 'risk') !== false, 'action names the risk');
        });
    },

    'only a warning or problem can be accepted' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            foreach (['wordpress_version', 'not_a_check'] as $key) {
                $response = $client->post('/', pagesAcceptFields($token, ['key' => $key]));
                assertTrueValue($response['status'] !== 303, 'refused ' . $key);
            }
            assertSameValue([], pagesAcceptedFor($app), 'nothing saved');
            assertSameValue([], pagesLogRows($app, ['Accepted risk']), 'no log entry');
        });
    },

    'accept risk for an unknown site is 404' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            assertSameValue(404, $client->post('/', pagesAcceptFields($token, ['site' => 'nope']))['status'], 'status');
            assertSameValue([], pagesAcceptedFor($app, 'nope'), 'nothing saved');
        });
    },

    'the change log page shows the detail' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesChangeLog($app)->append(1700000000, 'Alice', 'Accepted risk', 'main', '', 'File editor: <i>Blocked</i>');
            $page = $client->get('/?page=log');
            assertContainsText(htmlspecialchars('File editor: <i>Blocked</i>', ENT_QUOTES), $page['body'], 'escaped detail');
        });
    },

    'accept risk is not saved when the change log cannot be written' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavedForAccepting($app);
            pagesBlockLog($app);
            $response = $client->post('/', pagesAcceptFields($token));
            pagesAssertRefusedForChangeLog($response, 'accept');
            assertSameValue([], pagesAcceptedFor($app), 'nothing saved');
        });
    },

    'accepting a public file stores it' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            $response = $client->post('/', pagesPublicFileFields($token));
            assertSameValue(303, $response['status'], 'status');
            $accepted = pagesAcceptedPublicFiles($app)[pagesPublicFileKey()] ?? null;
            assertSameValue(['all', 'Needed by the shop'], [$accepted['scope'] ?? null, $accepted['reason'] ?? null], 'stored');
            $entry = pagesChangeLog($app)->newest(1)[0];
            assertSameValue('Accepted risk', $entry['action'], 'action');
            assertContainsText('backup.sql', $entry['detail'] ?? '', 'path');
            assertContainsText('Needed by the shop', $entry['detail'] ?? '', 'reason');
        });
    },

    'accepting a public file needs a reason' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            assertSameValue(400, $client->post('/', pagesPublicFileFields($token, ['reason' => '  ']))['status'], 'status');
            assertSameValue([], pagesAcceptedPublicFiles($app), 'nothing saved');
        });
    },

    'a public file reason over 500 characters is refused' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            assertSameValue(400, $client->post('/', pagesPublicFileFields($token, ['reason' => str_repeat('a', 501)]))['status'], 'status');
            assertSameValue([], pagesAcceptedPublicFiles($app), 'nothing saved');
        });
    },

    'only a listed public file can be accepted' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            foreach (['public_file:/other.sql|1|1', 'salts'] as $key) {
                assertSameValue(400, $client->post('/', pagesPublicFileFields($token, ['key' => $key]))['status'], 'status ' . $key);
            }
            assertSameValue([], pagesAcceptedPublicFiles($app), 'nothing saved');
        });
    },

    'undoing a public file removes it' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            (new AcceptedRisks($app['dir'] . '/data'))->accept(pagesPublicFileKey(), 'all', '', 'Known.', 'Alice', time());
            $response = $client->post('/', ['action' => 'undo-public-file', 'key' => pagesPublicFileKey(), 'csrf_token' => $token]);
            assertSameValue(303, $response['status'], 'status');
            assertSameValue([], pagesAcceptedPublicFiles($app), 'removed');
            assertSameValue(1, count(pagesLogRows($app, ['Undid accepted risk'])), 'logged');
        });
    },

    'public file actions need a valid form token' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            (new AcceptedRisks($app['dir'] . '/data'))->accept(pagesPublicFileKey(), 'all', '', 'Known.', 'Alice', time());
            assertSameValue(403, $client->post('/', pagesPublicFileFields('wrong'))['status'], 'accept');
            assertSameValue(403, $client->post('/', ['action' => 'undo-public-file', 'key' => pagesPublicFileKey(), 'csrf_token' => 'wrong'])['status'], 'undo');
            assertSameValue(1, count(pagesAcceptedPublicFiles($app)), 'unchanged');
        });
    },

    'public file actions need a writable change log' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            (new AcceptedRisks($app['dir'] . '/data'))->accept(pagesPublicFileKey(), 'all', '', 'Known.', 'Alice', time());
            pagesBlockLog($app);
            assertSameValue(503, $client->post('/', pagesPublicFileFields($token))['status'], 'accept');
            assertSameValue(503, $client->post('/', ['action' => 'undo-public-file', 'key' => pagesPublicFileKey(), 'csrf_token' => $token])['status'], 'undo');
            assertSameValue(1, count(pagesAcceptedPublicFiles($app)), 'unchanged');
        });
    },

    'a site without users has no Users tab' => function () {
        $pages = [
            Pages::siteHealth('shop', null, false, 0, 'token', null, false),
            Pages::siteDetails('shop', null, 'token', false),
            Pages::siteLogs('shop', [], [], '', 'token', false),
        ];
        foreach ($pages as $html) {
            assertTrueValue(strpos($html, 'tab=users') === false, 'no users tab link');
            assertContainsText('tab=health', $html, 'other tabs stay');
        }
    },

    'a site with users keeps the Users tab' => function () {
        assertContainsText('tab=users', Pages::siteHealth('shop', null, false, 0, 'token'), 'health');
        assertContainsText('tab=users', Pages::siteDetails('shop', null, 'token'), 'details');
        assertContainsText('tab=users', Pages::siteLogs('shop', [], [], '', 'token'), 'logs');
    },

    'Joomla user pages say Group' => function () {
        $user = ['id' => 1, 'displayName' => 'Ann', 'login' => 'ann', 'email' => 'ann@example.com', 'role' => 'Manager'];
        $values = ['login' => '', 'email' => '', 'role' => ''];
        $html = Pages::users('shop', [$user], ['6' => 'Manager'], 'token', null, $values, true);
        assertContainsText('<th>Group</th>', $html, 'column header');
        assertContainsText('<label for="role">Group</label>', $html, 'field label');
        assertTrueValue(strpos($html, '>Role<') === false && strpos($html, 'data-label="Role"') === false, 'no Role wording');
    },

    'the password page warns when sessions stay active' => function () {
        $html = Pages::passwordSaved('shop', 'new-password-value', false, 'token', true);
        assertContainsText('Open sessions of this user stay active until they expire.', $html, 'session warning');
    },

    'the password page has no session warning by default' => function () {
        $html = Pages::passwordSaved('shop', 'new-password-value', false, 'token');
        assertTrueValue(strpos($html, 'Open sessions of this user stay active') === false, 'no session warning');
    },
    'a static site opens on the health tab' => function () {
        pagesLoggedIn(function ($client) {
            pagesStaticSite('plainstatic1');
            $page = $client->get('/?site=plainstatic1');
            assertSameValue(200, $page['status'], 'status');
            assertContainsText('tab=health', pagesTabBar($page['body']), 'health tab');
            assertSameValue(false, strpos($page['body'], 'tab=users') !== false, 'no users link');
        });
    },

    'a static site has no users page' => function () {
        pagesLoggedIn(function ($client) {
            pagesStaticSite('plainstatic2');
            assertSameValue(404, $client->get('/?site=plainstatic2&tab=users')['status'], 'status');
        });
    },

    'a static site refuses user changes' => function () {
        pagesLoggedIn(function ($client, $token) {
            pagesStaticSite('plainstatic3');
            $reset = $client->post('/', ['action' => 'reset-password', 'site' => 'plainstatic3', 'user' => 1, 'csrf_token' => $token]);
            assertSameValue(404, $reset['status'], 'reset status');
            $add = $client->post('/', ['action' => 'add-user', 'site' => 'plainstatic3', 'login' => 'carol', 'email' => 'carol@example.com', 'role' => 'subscriber', 'csrf_token' => $token]);
            assertSameValue(404, $add['status'], 'add status');
        });
    },

    'a Joomla site lists its users with groups' => function () {
        pagesLoggedIn(function ($client) {
            $fixture = pagesNewJoomlaSite('joomlalist');
            joomlaInsertUser($fixture, 'dana', 'dana@example.com', [2]);
            $page = $client->get('/?site=joomlalist&tab=users');
            assertSameValue(200, $page['status'], 'status');
            assertContainsText('dana@example.com', $page['body'], 'user');
            assertContainsText('Group', $page['body'], 'group wording');
        });
    },

    'a Joomla add-user form preselects Registered' => function () {
        pagesLoggedIn(function ($client) {
            pagesNewJoomlaSite('joomlaform');
            $page = $client->get('/?site=joomlaform&tab=users');
            assertSameValue(1, preg_match('/<option(?=[^>]*value="2")(?=[^>]*\bselected\b)[^>]*>/', $page['body']), 'group 2 is selected');
        });
    },

    'the add-user form preselects Registered by id in Joomla 2.5 and later and in 1.5' => function () {
        require_once __DIR__ . '/../src/RequestHandler.php';
        assertSameValue('2', RequestHandler::joomlaDefaultRole([2 => 'Registered', 8 => 'Super Users']));
        assertSameValue('18', RequestHandler::joomlaDefaultRole([18 => 'Registered', 19 => 'Author']));
        assertSameValue('', RequestHandler::joomlaDefaultRole([19 => 'Author']));
    },

    'a Joomla add user creates the user' => function () {
        pagesLoggedIn(function ($client, $token) {
            $fixture = pagesNewJoomlaSite('joomlaadd');
            $response = $client->post('/', ['action' => 'add-user', 'site' => 'joomlaadd', 'login' => 'erin', 'email' => 'erin@example.com', 'role' => '2', 'csrf_token' => $token]);
            assertSameValue(200, $response['status'], 'status');
            $password = pagesNewPassword($response);
            assertTrueValue($password !== null && strlen($password) >= 16, 'the page shows a password');
            $count = $fixture['db']->query("SELECT COUNT(*) FROM `jx_users` WHERE username = 'erin'")->fetch_row()[0];
            assertSameValue(1, (int) $count, 'the user exists');
        });
    },

    'a Joomla password reset with sessions outside the database shows the notice' => function () {
        pagesLoggedIn(function ($client, $token) {
            $fixture = pagesNewJoomlaSite('joomlafiles', 'filesystem');
            $id = joomlaInsertUser($fixture, 'finn', 'finn@example.com', [2]);
            $response = $client->post('/', ['action' => 'reset-password', 'site' => 'joomlafiles', 'user' => $id, 'csrf_token' => $token]);
            assertSameValue(200, $response['status'], 'status');
            assertContainsText('Open sessions of this user stay active until they expire.', $response['body'], 'notice');
        });
    },

    'a Joomla site without a version file shows the version message when adding a user' => function () {
        pagesLoggedIn(function ($client, $token) {
            pagesNewJoomlaSite('joomlanoversion');
            unlink(pagesEnvironment()['public'] . '/joomlanoversion/libraries/src/Version.php');
            $response = $client->post('/', ['action' => 'add-user', 'site' => 'joomlanoversion', 'login' => 'gina', 'email' => 'gina@example.com', 'role' => '2', 'csrf_token' => $token]);
            assertContainsText('The Joomla version of this site could not be read', $response['body'], 'version message');
        });
    },

    'a WordPress site keeps the Users tab' => function () {
        pagesLoggedIn(function ($client) {
            $page = $client->get('/?site=main');
            assertContainsText('tab=users', pagesTabBar($page['body']), 'users tab');
            assertSameValue(200, $client->get('/?site=main&tab=users')['status'], 'users status');
        });
    },

    'the public files page lists each open file' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            $response = $client->get('/?page=public-files');
            assertSameValue(200, $response['status'], 'status');
            $html = $response['body'];
            foreach (['backup.sql', 'Database file', '2048', gmdate('Y-m-d', 1700000000), 'Dump file.', 'name="reason"', 'value="accept-public-file"', 'name="csrf_token" value="' . $token . '"'] as $text) {
                assertContainsText($text, $html, $text);
            }
        });
    },

    'an accepted public file moves to the accepted list' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            $client->post('/', pagesPublicFileFields($token));
            $html = $client->get('/?page=public-files')['body'];
            assertContainsText('Needed by the shop', $html, 'reason');
            assertContainsText('value="undo-public-file"', $html, 'undo form');
            assertSameValue(false, str_contains($html, 'value="accept-public-file"'), 'no accept form');
            assertSameValue(false, str_contains($html, '<h2>Open files</h2>'), 'no open section');
            assertSameValue(1, substr_count($html, '<strong>backup.sql</strong>'), 'path listed once');
            assertContainsText('Accepted until the file changes.', $html, 'accepted note');
        });
    },

    'the public files page says when the scan stopped early' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app, [], true);
            assertContainsText('stopped early', $client->get('/?page=public-files')['body'], 'partial');
        });
    },

    'the public files page says when more files exist' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app, ['more' => true]);
            assertContainsText('The list shows the first 500 files.', $client->get('/?page=public-files')['body'], 'more');
        });
    },

    'the public files page lists folders it could not check' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app, ['unreadable' => ['private/area']]);
            assertContainsText('private/area', $client->get('/?page=public-files')['body'], 'folder');
        });
    },

    'the public files page explains what public means' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            assertContainsText('no .htaccess file blocks', $client->get('/?page=public-files')['body'], 'explanation');
        });
    },

    'the public files page before the first check' => function () {
        pagesLoggedIn(function ($client) {
            $response = $client->get('/?page=public-files');
            assertSameValue(200, $response['status'], 'status');
            assertContainsText('not been checked', $response['body'], 'empty state');
        });
    },

    'the public files page needs a login' => function () {
        pagesWithApp([], function ($app) {
            pagesSavePublicFiles($app);
            $response = (new PagesClient($app))->get('/?page=public-files');
            assertSameValue(false, str_contains($response['body'], 'backup.sql'), 'no list');
        });
    },

    'the account panel links to the public files page' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            $panel = pagesAccountPanel($client->get('/')['body']);
            assertContainsText('1 public file needs a decision.', $panel, 'count');
            assertContainsText('badge warning', $panel, 'badge');
            assertContainsText('page=public-files', $panel, 'link');
            assertSameValue(false, str_contains($panel, 'backup.sql'), 'no path');
        });
    },

    'the account panel is ok when every listed file is accepted' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            $client->post('/', pagesPublicFileFields($token));
            $panel = pagesAccountPanel($client->get('/')['body']);
            assertContainsText('badge ok', $panel, 'ok');
            pagesSavePublicFiles($app, ['more' => true]);
            assertContainsText('badge warning', pagesAccountPanel($client->get('/')['body']), 'more stays warning');
        });
    },

    'the account panel says when the public files scan stopped early' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app, [], true);
            $panel = pagesAccountPanel($client->get('/')['body']);
            assertContainsText('stopped early', $panel, 'partial');
            assertContainsText('badge warning', $panel, 'partial badge');
        });
    },

    'the account panel counts several public files' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app, ['files' => []]);
            assertContainsText('0 public files need a decision.', pagesAccountPanel($client->get('/')['body']), 'plural');
        });
    },

    'the home page and the public files page survive a result that has no file list' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            (new ResultStore($app['dir'] . '/data'))->saveAccount(time(), [new CheckResult('public_files', 'unknown', null, 'The public files could not be checked.')]);
            $home = $client->get('/');
            assertSameValue(200, $home['status'], 'home status');
            assertContainsText('The public files could not be checked.', pagesAccountPanel($home['body']), 'home message');
            assertContainsText('badge unknown', pagesAccountPanel($home['body']), 'home badge');
            $page = $client->get('/?page=public-files');
            assertSameValue(200, $page['status'], 'page status');
            assertContainsText('The public files could not be checked.', $page['body'], 'page message');
            assertSameValue(false, str_contains($page['body'], '<h2>Open files</h2>'), 'no list');
        });
    },

    'the public files page names each kind in words and the list limit' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            $kinds = ['mail' => 'Mail file', 'archive' => 'Archive or backup', 'database' => 'Database file', 'secret' => 'Secret file', 'leftover' => 'Editor leftover', 'document' => 'Document', 'script' => 'Script'];
            $files = [];
            foreach (array_keys($kinds) as $kind) {
                $files[] = ['path' => $kind . '.x', 'kind' => $kind, 'size' => 1, 'modified' => 1700000000, 'reason' => 'r', 'key' => 'public_file:' . $kind . '.x|1|1700000000'];
            }
            pagesSavePublicFiles($app, ['files' => $files, 'more' => true]);
            $html = $client->get('/?page=public-files')['body'];
            foreach ($kinds as $label) {
                assertContainsText($label . ',', $html, $label);
            }
            assertContainsText('The list shows the first 500 files.', $html, 'limit');
        });
    },

    'undoing a public file needs the public file prefix' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            $response = $client->post('/', ['action' => 'undo-public-file', 'key' => 'salts', 'csrf_token' => $token]);
            assertSameValue(400, $response['status'], 'status');
        });
    },

    'undoing a public file logs its path' => function () {
        pagesLoggedIn(function ($client, $token, $app) {
            pagesSavePublicFiles($app);
            (new AcceptedRisks($app['dir'] . '/data'))->accept(pagesPublicFileKey(), 'all', '', 'Known.', 'Alice', time());
            $client->post('/', ['action' => 'undo-public-file', 'key' => pagesPublicFileKey(), 'csrf_token' => $token]);
            assertContainsText('backup.sql', pagesChangeLog($app)->newest(1)[0]['detail'] ?? '', 'path');
        });
    },

    'the public files check has a product title' => function () {
        assertSameValue('Public files', Pages::checkTitle('public_files'), 'title');
    },
];
