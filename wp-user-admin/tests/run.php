<?php
// Runs test files. Each file returns an array of case name => callable.

spl_autoload_register(function ($class) {
    $path = dirname(__DIR__) . '/src/' . $class . '.php';
    if (is_file($path)) {
        require $path;
    }
});

function assertSameValue($expected, $actual, string $label = ''): void
{
    if ($expected !== $actual) {
        throw new Exception(trim($label . ' expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
    }
}

function assertTrueValue($condition, string $label = ''): void
{
    if ($condition !== true) {
        throw new Exception(trim($label . ' expected true, got ' . var_export($condition, true)));
    }
}

function assertContainsText(string $needle, $haystack, string $label = ''): void
{
    if (!is_string($haystack) || stripos($haystack, $needle) === false) {
        throw new Exception(trim($label . ' expected text containing ' . var_export($needle, true) . ', got ' . var_export($haystack, true)));
    }
}

$files = isset($argv[1]) ? [$argv[1]] : glob(__DIR__ . '/*Test.php');
$passed = 0;
$failed = 0;

foreach ($files as $file) {
    try {
        $cases = require $file;
    } catch (Throwable $error) {
        echo "ERROR $file: " . $error->getMessage() . "\n";
        $failed++;
        continue;
    }
    foreach ($cases as $name => $case) {
        try {
            $case();
            $passed++;
        } catch (Throwable $error) {
            $failed++;
            echo "FAIL " . basename($file) . " / $name: " . $error->getMessage() . "\n";
        }
    }
}

echo "$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
