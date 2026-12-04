<?php

ini_set('display_errors', '0');

spl_autoload_register(function ($class) {
    $path = __DIR__ . '/src/' . $class . '.php';
    if (is_file($path)) {
        require $path;
    }
});

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

try {
    $configPath = __DIR__ . '/config.php';
    $config = is_file($configPath) ? require $configPath : null;
    $hsts = is_array($config) && is_string($config['host'] ?? null) ? AccessPolicy::strictTransportSecurity($config['host']) : null;
    if ($hsts !== null) {
        header('Strict-Transport-Security: ' . $hsts);
    }
    $refusal = AccessPolicy::refusal($config, $_SERVER);
    if ($refusal !== null) {
        $response = ['status' => 403, 'type' => 'text/html; charset=utf-8', 'body' => Pages::refusal($refusal)];
    } else {
        session_name('__Host-wp-user-admin');
        session_set_cookie_params(AdminSession::cookieOptions());
        ini_set('session.use_strict_mode', '1');
        session_cache_limiter('');
        session_start();
        $handler = new RequestHandler($config, new AdminSession($_SESSION), __DIR__);
        $response = $handler->run($_SERVER['REQUEST_METHOD']);
    }
} catch (Throwable $error) {
    $response = ['status' => 500, 'type' => 'text/plain; charset=utf-8', 'body' => 'Something went wrong. Try again later.'];
}

http_response_code($response['status']);
header('Content-Type: ' . $response['type']);
if (isset($response['location'])) {
    header('Location: ' . $response['location']);
}
echo $response['body'];
