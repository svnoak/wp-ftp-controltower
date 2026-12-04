<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$path = dirname(__DIR__) . '/config.php';
if (file_exists($path)) {
    fail('config.php already exists. Delete it first to create a new one.');
}

echo "Host (with the port, if any): ";
$host = trim((string) fgets(STDIN));
echo "Allowed IP addresses, separated by spaces (empty allows every address): ";
$addresses = preg_split('/\s+/', trim((string) fgets(STDIN)), -1, PREG_SPLIT_NO_EMPTY);

if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:\d{1,5})?$/', $host)) {
    fail('The host is not valid. Use a name such as admin.example.org, with an optional port.');
}
foreach ($addresses as $address) {
    if (filter_var($address, FILTER_VALIDATE_IP) === false) {
        fail('The IP address "' . $address . '" is not valid.');
    }
}

$code = bin2hex(random_bytes(16));
$config = ['host' => $host, 'setup_code_hash' => hash('sha256', $code), 'allowed_ips' => $addresses];
umask(0177);
file_put_contents($path, "<?php\n\nreturn " . var_export($config, true) . ";\n");

echo "\nConfiguration saved.\nSetup code (shown once): $code\n";
