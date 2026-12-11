<?php
if (php_sapi_name() !== 'cli') { exit; }

require dirname(__DIR__) . '/src/bootstrap.php';
set_time_limit(0);

$toolFolder = dirname(__DIR__);
$accountRoot = dirname($toolFolder);
$clock = fn () => time();
$store = new ResultStore($toolFolder . '/data');
$scan = new SiteScan($clock, $store, new HealthReport($clock));

$failed = false;
$sites = SiteFinder::find($accountRoot, $toolFolder);
foreach ($sites as $site) {
    try {
        $scan->scanSite($site, $sites, $accountRoot);
        $saved = $store->site($site->name());
        echo $site->name() . ': ' . ($saved['summary']['worst'] ?? 'unknown') . "\n";
    } catch (Throwable $error) {
        $failed = true;
        echo $site->name() . ": the check failed and the result was not saved.\n";
    }
}
try {
    $scan->scanAccount($accountRoot, $sites, $toolFolder);
    echo "Account: checked\n";
} catch (Throwable $error) {
    $failed = true;
    echo "Account: the check failed and the result was not saved.\n";
}
exit($failed ? 1 : 0);
