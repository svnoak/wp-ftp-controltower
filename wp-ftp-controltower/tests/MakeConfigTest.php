<?php
// The script reads the host on the first input line and the allowed IP addresses on the second.

function makeConfigCopy(): string
{
    $directory = sys_get_temp_dir() . '/make-config-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    exec('cp -R ' . escapeshellarg(dirname(__DIR__)) . '/. ' . escapeshellarg($directory));
    exec('rm -rf ' . escapeshellarg($directory . '/dist') . ' ' . escapeshellarg($directory . '/config.php'));
    return $directory;
}

function makeConfigRemove(string $directory): void
{
    if (strpos($directory, sys_get_temp_dir() . '/make-config-') === 0) {
        exec('rm -rf ' . escapeshellarg($directory));
    }
}

function makeConfigRun(string $directory, string $input): array
{
    $inputFile = $directory . '/input.txt';
    assertTrueValue(is_file($directory . '/bin/make-config.php'), 'bin/make-config.php exists');
    file_put_contents($inputFile, $input);
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($directory . '/bin/make-config.php')
        . ' < ' . escapeshellarg($inputFile) . ' 2>&1', $output, $status);
    return [implode("\n", $output), $status];
}

function makeConfigRejects(string $input, string $label): void
{
    $directory = makeConfigCopy();
    try {
        [, $status] = makeConfigRun($directory, $input);
        assertTrueValue($status !== 0, $label . ' exits with an error');
        assertSameValue(false, file_exists($directory . '/dist'), $label . ' left no dist folder');
    } finally {
        makeConfigRemove($directory);
    }
}

return [
    'creates the upload folder with a config and prints a setup code of two words and a number' => function () {
        $directory = makeConfigCopy();
        try {
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n192.0.2.10\n");
            assertSameValue(0, $status, 'exit status: ' . $output);
            $folder = $directory . '/dist/wp-ftp-controltower';
            $path = $folder . '/config.php';
            assertTrueValue(is_file($path), 'config.php exists');
            assertSameValue(0600, fileperms($path) & 0777, 'mode');
            $entries = array_values(array_diff(scandir($folder), ['.', '..']));
            sort($entries);
            assertSameValue(['.htaccess', 'assets', 'bin', 'config.php', 'index.php', 'lib', 'src'], $entries, 'entries');
            assertTrueValue(is_file($folder . '/lib/wordlist/words.php'), 'nested file arrives');
            assertSameValue(false, file_exists($directory . '/config.php'), 'project root has no config.php');
            assertTrueValue(strpos($output, 'dist/wp-ftp-controltower') !== false, 'output names the folder');
            $config = require $path;
            assertSameValue('admin.example.org', $config['host'], 'host');
            assertSameValue(['192.0.2.10'], $config['allowed_ips'], 'allowed_ips');
            $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'admin.example.org', 'REMOTE_ADDR' => '192.0.2.10'];
            assertSameValue(null, AccessPolicy::refusal($config, $server), 'policy accepts');

            assertSameValue(1, preg_match('/Setup code \(shown once\): (.+)$/m', $output, $match), 'output has a setup code');
            $code = $match[1];
            assertSameValue(1, preg_match('/^[A-Z][a-z]+-[A-Z][a-z]+-\d{4}$/', $code), 'setup code has two words and a number: ' . $code);
            assertTrueValue(AccessPolicy::setupCodeIsValid($config, $code), 'the setup code is valid');
            assertSameValue(false, strpos(file_get_contents($path), $code) !== false, 'code is not in the file');
        } finally {
            makeConfigRemove($directory);
        }
    },

    'dist bin holds only check-all' => function () {
        $directory = makeConfigCopy();
        try {
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n192.0.2.10\n");
            assertSameValue(0, $status, 'exit status: ' . $output);
            $entries = array_values(array_diff(scandir($directory . '/dist/wp-ftp-controltower/bin'), ['.', '..']));
            assertSameValue(['check-all.php'], $entries, 'bin entries');
        } finally {
            makeConfigRemove($directory);
        }
    },

    'dist htaccess still blocks bin' => function () {
        $directory = makeConfigCopy();
        try {
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n192.0.2.10\n");
            assertSameValue(0, $status, 'exit status: ' . $output);
            $rules = file_get_contents($directory . '/dist/wp-ftp-controltower/.htaccess');
            assertSameValue(1, preg_match('/\(([^)]*\|)?bin(\|[^)]*)?\)/', $rules), 'bin is blocked: ' . $rules);
        } finally {
            makeConfigRemove($directory);
        }
    },

    'accepts an empty list of IP addresses' => function () {
        $directory = makeConfigCopy();
        try {
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n\n");
            assertSameValue(0, $status, 'exit status: ' . $output);
            $config = require $directory . '/dist/wp-ftp-controltower/config.php';
            assertSameValue([], $config['allowed_ips']);
        } finally {
            makeConfigRemove($directory);
        }
    },

    'rejects an invalid host' => function () {
        makeConfigRejects("not a host\n192.0.2.10\n", 'spaces');
        makeConfigRejects("\n192.0.2.10\n", 'empty');
    },

    'rejects a host with a scheme or a path' => function () {
        makeConfigRejects("https://admin.example.org\n192.0.2.10\n", 'scheme');
        makeConfigRejects("admin.example.org/path\n192.0.2.10\n", 'path');
    },

    'rejects an invalid IP address' => function () {
        makeConfigRejects("admin.example.org\n999.1.1.1\n", 'out of range');
        makeConfigRejects("admin.example.org\nnot-an-ip\n", 'text');
    },

    'stops when the dist folder exists' => function () {
        $directory = makeConfigCopy();
        try {
            mkdir($directory . '/dist/wp-ftp-controltower', 0755, true);
            $marker = $directory . '/dist/wp-ftp-controltower/marker.txt';
            file_put_contents($marker, 'kept');
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n192.0.2.10\n");
            assertTrueValue($status !== 0, 'existing dist' . ' exits with an error');
            assertSameValue('kept', file_get_contents($marker), 'marker unchanged');
            assertTrueValue(stripos($output, 'delete dist') !== false, 'error says to delete dist: ' . $output);
        } finally {
            makeConfigRemove($directory);
        }
    },

    'exits without output through a web server' => function () {
        $directory = makeConfigCopy();
        $process = null;
        try {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
            fclose($socket);
            $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
            $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $directory], $descriptors, $pipes);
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
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
            $body = file_get_contents('http://127.0.0.1:' . $port . '/bin/make-config.php', false, $context);
            assertSameValue('', $body, 'response body');
            assertSameValue(false, file_exists($directory . '/dist'), 'left no dist folder');
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            makeConfigRemove($directory);
        }
    },
];
