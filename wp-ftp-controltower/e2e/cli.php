<?php
// Usage: php cli.php find|reset|add <public folder> ...

foreach (['WpConfig', 'Site', 'SiteFinder', 'PortableHash', 'PasswordGenerator', 'UserStoreException', 'UserStore'] as $class) {
    require_once __DIR__ . '/../src/' . $class . '.php';
}

function stop(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

[, $command, $publicFolder] = $argv + [null, null, null];
$sites = SiteFinder::find((string) $publicFolder);
if (count($sites) !== 1) {
    stop('Expected one site, found ' . count($sites) . '.');
}
if ($sites[0]->problem() !== null) {
    stop('Site problem: ' . $sites[0]->problem());
}

try {
    $store = UserStore::connect($sites[0]->config());
    if ($command === 'reset') {
        $password = PasswordGenerator::generate();
        foreach ($store->users() as $user) {
            if ($user['login'] === $argv[3]) {
                $store->resetPassword($user['id'], $password);
                echo $password, "\n";
                exit(0);
            }
        }
        stop('User not found.');
    } elseif ($command === 'add') {
        $password = PasswordGenerator::generate();
        $store->addUser($argv[3], $argv[4], $argv[5], $password);
        echo $password, "\n";
    } elseif ($command === 'users') {
        foreach ($store->users() as $user) {
            echo $user['login'], ' ', $user['role'], "\n";
        }
    } else {
        stop('Unknown command.');
    }
} catch (UserStoreException $error) {
    stop($error->getMessage());
}
