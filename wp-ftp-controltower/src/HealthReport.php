<?php

require_once __DIR__ . '/JoomlaVersion.php';

class HealthReport
{
    private const STATUS_ORDER = ['problem' => 0, 'warning' => 1, 'unknown' => 2, 'ok' => 3];

    private $clock;
    private array $extraChecks;

    public function __construct(callable $clock, array $extraChecks = [])
    {
        $this->clock = $clock;
        $this->extraChecks = $extraChecks;
    }

    public function run(Site $site, array $allSites, string $accountRoot): array
    {
        $budget = new Budget();
        $walk = new SiteWalk($site->path(), $budget);
        $now = ($this->clock)();
        $config = $site->config();
        $riskyFiles = new RiskyFiles($walk, $site->path(), $this->clock);
        $siteFiles = new SiteFiles($site->path(), $walk, $now);
        $results = [];
        try {
            $walk->run();
        } catch (Throwable $error) {
            $results[] = new CheckResult('walk', 'unknown', null, 'The file checks could not be completed. Try again later.');
        }
        $this->guarded($results, 'risky_files', fn() => $riskyFiles->results());
        $this->guarded($results, 'site_files', fn() => $siteFiles->results());
        if ($walk->unreadableFolders() !== []) {
            $results[] = new CheckResult('unreadable_folders', 'unknown', $walk->unreadableFolders(), 'Some folders could not be read, so their files were not checked. Check the folder permissions.');
        }
        if ($site->type() === 'wordpress') {
            $this->guarded($results, 'htaccess', fn() => $this->htaccessResults($site, $accountRoot));
            if ($config !== null) {
                $this->guarded($results, 'config', fn() => (new ConfigCheck())->run($site, SiteFinder::configPath($site->path())));
            }
            $this->databaseResults($results, $site, $allSites, $now);
        }
        if ($site->type() === 'joomla') {
            $this->guarded($results, 'joomla_version', fn() => $this->joomlaVersionResults($site));
        }
        foreach ($this->extraChecks as $name => $check) {
            $this->guarded($results, $name, fn() => $check($site, $budget, $walk));
        }
        return $this->sorted($results);
    }

    public function accountResults(string $accountRoot, array $sites, string $toolFolder): array
    {
        $paths = array_map(fn(Site $site) => $site->path(), $sites);
        $results = [];
        $this->guarded($results, 'leftover_installs', fn() => [SiteFiles::leftoverInstalls($accountRoot, $paths)]);
        $this->guarded($results, 'unused_databases', fn() => [(new DatabaseBloat())->unusedDatabases($sites)]);
        $this->guarded($results, 'public_files', fn() => [PublicFiles::check($accountRoot, $sites, $toolFolder, new Budget(PublicFiles::deadlineSeconds((int) ini_get('max_execution_time')), 100000))]);
        return $results;
    }

    private function databaseResults(array &$results, Site $site, array $allSites, int $now): void
    {
        $config = $site->config();
        try {
            if ($config === null || !$config->allowsHealth()) {
                throw new UserStoreException('The database settings of this site are incomplete.');
            }
            $database = SiteDatabase::connect($config);
        } catch (Throwable $error) {
            $results[] = new CheckResult('database', 'unknown', null, 'The site database could not be used, so the database checks were skipped. Check that the site itself works, then try again.');
            return;
        }
        $this->guarded($results, 'overview', fn() => (new SiteOverview($site->path(), $config, $database))->run());
        $this->guarded($results, 'updates', fn() => (new UpdateStatus($database, $config, $now))->run());
        $this->guarded($results, 'plugins', fn() => (new PluginInventory($site->path(), $database, $config))->results());
        $this->guarded($results, 'database_bloat', fn() => (new DatabaseBloat())->run($site, $allSites));
        if ($config->isMultisite()) {
            $results[] = new CheckResult('user_checks', 'unknown', null, 'The user checks were skipped, because this is a multisite network.');
            return;
        }
        $this->guarded($results, 'settings', fn() => (new SettingsCheck())->run(UserStore::connect($config), $database, $now));
    }

    private function joomlaVersionResults(Site $site): array
    {
        $version = JoomlaVersion::read($site->path());
        if ($version === null || version_compare($version, '3.2', '>=')) {
            return [];
        }
        return [new CheckResult('joomla_version', 'problem', null, 'This site runs Joomla ' . $version . ', which no longer receives security fixes. Back up the site, then upgrade to a current Joomla version.')];
    }

    private function htaccessResults(Site $site, string $accountRoot): array
    {
        $files = ['site_root' => $site->path() . '/.htaccess', 'uploads' => $site->path() . '/wp-content/uploads/.htaccess'];
        $results = [];
        foreach ($files as $role => $path) {
            $text = is_file($path) ? @file_get_contents($path) : false;
            if ($text === false) {
                continue;
            }
            foreach (HtaccessCheck::check($text, $role, $accountRoot) as $finding) {
                $results[] = new CheckResult('htaccess_' . $role . '_' . $finding['key'], $finding['severity'], null, $finding['message']);
            }
        }
        return $results;
    }

    private function guarded(array &$results, string $name, callable $check): void
    {
        try {
            array_push($results, ...array_values($check()));
        } catch (Throwable $error) {
            $results[] = new CheckResult($name, 'unknown', null, 'This check could not be completed. Try again later.');
        }
    }

    private function sorted(array $results): array
    {
        $indexed = array_values($results);
        usort($indexed, fn(CheckResult $a, CheckResult $b) => self::STATUS_ORDER[$a->status()] <=> self::STATUS_ORDER[$b->status()]);
        return $indexed;
    }
}
