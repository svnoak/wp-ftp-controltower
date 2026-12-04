<?php
// The script reads the host on the first input line and the allowed IP addresses on the second.

function makeConfigCopy(): string
{
    $directory = sys_get_temp_dir() . '/make-config-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    exec('cp -R ' . escapeshellarg(dirname(__DIR__)) . '/. ' . escapeshellarg($directory));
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
        assertTrue_nonzero($status, $label);
        assertSameValue(false, is_file($directory . '/config.php'), $label . ' wrote no config');
    } finally {
        makeConfigRemove($directory);
    }
}

function assertTrue_nonzero(int $status, string $label): void
{
    if ($status === 0) {
        throw new Exception($label . ' expected a non-zero exit status');
    }
}

function makeConfigEntropyBits(string $code): float
{
    $plain = str_replace('-', '', $code);
    if (preg_match('/^[0-9a-fA-F]+$/', $plain)) {
        return strlen($plain) * 4;
    }
    if (preg_match('/^[A-Za-z2-7]+$/', $plain)) {
        return strlen($plain) * 5;
    }
    return strlen($plain) * 6;
}

return [
    'writes a config that the access policy accepts, and prints a strong setup code' => function () {
        $directory = makeConfigCopy();
        try {
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n192.0.2.10\n");
            assertSameValue(0, $status, 'exit status: ' . $output);
            $path = $directory . '/config.php';
            assertTrueValue(is_file($path), 'config.php exists');
            assertSameValue(0600, fileperms($path) & 0777, 'mode');
            $config = require $path;
            assertSameValue('admin.example.org', $config['host'], 'host');
            assertSameValue(['192.0.2.10'], $config['allowed_ips'], 'allowed_ips');
            $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'admin.example.org', 'REMOTE_ADDR' => '192.0.2.10'];
            assertSameValue(null, AccessPolicy::refusal($config, $server), 'policy accepts');

            $code = null;
            foreach (preg_split('/\s+/', $output) as $token) {
                if (strlen($token) >= 16 && AccessPolicy::setupCodeIsValid($config, $token)) {
                    $code = $token;
                }
            }
            assertTrueValue($code !== null, 'the output contains a valid setup code');
            assertTrueValue(makeConfigEntropyBits($code) >= 128, 'at least 128 bits');
            $contents = file_get_contents($path);
            assertSameValue(false, strpos($contents, $code) !== false, 'code is not in the file');
            assertSameValue(false, strpos($contents, str_replace('-', '', $code)) !== false, 'plain code is not in the file');
        } finally {
            makeConfigRemove($directory);
        }
    },

    'accepts an empty list of IP addresses' => function () {
        $directory = makeConfigCopy();
        try {
            [$output, $status] = makeConfigRun($directory, "admin.example.org\n\n");
            assertSameValue(0, $status, 'exit status: ' . $output);
            $config = require $directory . '/config.php';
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

    'does not overwrite an existing config' => function () {
        $directory = makeConfigCopy();
        try {
            $original = "<?php return ['host' => 'kept.example.org'];\n";
            file_put_contents($directory . '/config.php', $original);
            [, $status] = makeConfigRun($directory, "admin.example.org\n192.0.2.10\n");
            assertTrue_nonzero($status, 'existing config');
            assertSameValue($original, file_get_contents($directory . '/config.php'), 'config.php unchanged');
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
            assertSameValue(false, is_file($directory . '/config.php'), 'wrote no config');
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            makeConfigRemove($directory);
        }
    },
];
