<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$root = dirname(__DIR__);
$dist = $root . '/dist';
if (file_exists($dist)) {
    fail('The dist folder exists. Delete dist first, then run the command again.');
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

function copyTool(string $source, string $target): void
{
    if (!mkdir($target, 0755, true)) {
        fail('The folder ' . $target . ' could not be created.');
    }
    foreach (scandir($source) as $name) {
        if ($name === '.' || $name === '..' || $name === '.DS_Store') {
            continue;
        }
        if (is_dir($source . '/' . $name)) {
            copyTool($source . '/' . $name, $target . '/' . $name);
        } elseif (!copy($source . '/' . $name, $target . '/' . $name)) {
            fail('The file ' . $name . ' could not be copied.');
        }
    }
}

require $root . '/src/PasswordGenerator.php';

$folder = $dist . '/wp-ftp-controltower';
mkdir($folder, 0755, true) || fail('The folder ' . $folder . ' could not be created.');
foreach (['.htaccess', 'index.php'] as $file) {
    copy($root . '/' . $file, $folder . '/' . $file) || fail('The file ' . $file . ' could not be copied.');
}
foreach (['assets', 'lib', 'src'] as $directory) {
    copyTool($root . '/' . $directory, $folder . '/' . $directory);
}
mkdir($folder . '/bin', 0755) || fail('The folder ' . $folder . '/bin could not be created.');
copy($root . '/bin/check-all.php', $folder . '/bin/check-all.php') || fail('The file check-all.php could not be copied.');

$code = PasswordGenerator::generate(2);
$config = ['host' => $host, 'setup_code_hash' => hash('sha256', $code), 'allowed_ips' => $addresses];
umask(0177);
if (file_put_contents($folder . '/config.php', "<?php\n\nreturn " . var_export($config, true) . ";\n") === false) {
    fail('The file config.php could not be written.');
}

echo "\nUpload this folder: dist/wp-ftp-controltower\nSetup code (shown once): $code\n";
