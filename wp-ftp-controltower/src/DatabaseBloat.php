<?php

class DatabaseBloat
{
    public const AUTOLOAD_BYTES_LIMIT = 1000000;
    public const EXPIRED_TRANSIENTS_LIMIT = 100;
    public const REVISIONS_LIMIT = 1000;
    public const SPAM_COMMENTS_LIMIT = 1000;

    private const UNAVAILABLE = 'The site database could not be read. Check that the site itself works, then try again.';

    public function run(Site $site, array $allSites): array
    {
        $config = $site->config();
        try {
            $db = SiteConnection::open($config, true);
            $prefix = $config->tablePrefix();
            $now = time();
            $results = [
                $this->databaseSize($db, $site, $allSites),
                $this->limited('autoload_size', $this->scalar($db, 'SELECT COALESCE(SUM(LENGTH(option_value)), 0) FROM `' . $prefix . "options` WHERE autoload IN ('yes', 'on', 'auto', 'auto-on')"), self::AUTOLOAD_BYTES_LIMIT, 'bytes of settings load on every page. Remove unused plugin settings.', 'The settings that load on every page are within the limit.'),
                $this->limited('expired_transients', $this->scalar($db, 'SELECT COUNT(*) FROM `' . $prefix . "options` WHERE option_name LIKE '\\_transient\\_timeout\\_%' AND CAST(option_value AS UNSIGNED) < " . $now), self::EXPIRED_TRANSIENTS_LIMIT, 'expired temporary entries are stored. Delete them.', 'The number of expired temporary entries is within the limit.'),
                $this->limited('revisions', $this->scalar($db, 'SELECT COUNT(*) FROM `' . $prefix . "posts` WHERE post_type = 'revision'"), self::REVISIONS_LIMIT, 'saved page revisions are stored. Delete the old ones.', 'The number of saved page revisions is within the limit.'),
                $this->limited('spam_comments', $this->scalar($db, 'SELECT COUNT(*) FROM `' . $prefix . "comments` WHERE comment_approved = 'spam'"), self::SPAM_COMMENTS_LIMIT, 'spam comments are stored. Empty the spam folder.', 'The number of spam comments is within the limit.'),
            ];
        } catch (UserStoreException | mysqli_sql_exception $error) {
            return array_map(
                fn(string $key) => new CheckResult($key, 'unknown', null, self::UNAVAILABLE),
                ['database_size', 'autoload_size', 'expired_transients', 'revisions', 'spam_comments']
            );
        }
        return $results;
    }

    public function unusedDatabases(array $sites): CheckResult
    {
        $key = 'unused_databases';
        $usable = array_values(array_filter($sites, fn(Site $site) => $site->databaseSettings() !== null && $site->databaseSettings()->problem() === null));
        if ($usable === []) {
            return new CheckResult($key, 'unknown', null, 'No site has database settings that can be read, so the databases cannot be listed. Fix the database settings in the site settings file.');
        }
        $used = [];
        foreach ($sites as $site) {
            $used[] = strtolower((string) $site->databaseSettings()?->databaseName());
        }
        try {
            $db = SiteConnection::open($usable[0]->databaseSettings());
            $visible = [];
            foreach ($db->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME <> 'information_schema'") as $row) {
                $visible[] = $row['SCHEMA_NAME'];
            }
            if (count($visible) < 2) {
                return new CheckResult($key, 'unknown', null, 'This database user can see only one database, so unused databases cannot be found. Look in your host\'s control panel.');
            }
            $unused = [];
            foreach ($visible as $name) {
                $found = $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $db->real_escape_string($name) . "' AND TABLE_NAME LIKE '%\\_options' LIMIT 1")->fetch_row();
                if ($found !== null && !in_array(strtolower($name), $used, true)) {
                    $unused[] = $name;
                }
            }
        } catch (UserStoreException | mysqli_sql_exception $error) {
            return new CheckResult($key, 'unknown', null, self::UNAVAILABLE);
        }
        if ($unused === []) {
            return new CheckResult($key, 'ok', [], 'Every WordPress database that this database user can see belongs to a site.');
        }
        return new CheckResult($key, 'warning', $unused, 'Some databases look like WordPress databases that no site uses. Check them, then delete the ones you do not need.');
    }

    private function databaseSize(mysqli $db, Site $site, array $allSites): CheckResult
    {
        $config = $site->config();
        $statement = $db->prepare('SHOW TABLE STATUS WHERE Name LIKE ?');
        $pattern = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $config->tablePrefix()) . '%';
        $statement->bind_param('s', $pattern);
        $statement->execute();
        $bytes = 0;
        foreach ($statement->get_result() as $row) {
            $bytes += (int) $row['Data_length'] + (int) $row['Index_length'];
        }
        $message = 'The space that the tables of this site use is shown below.';
        foreach ($allSites as $other) {
            $otherConfig = $other->config();
            if ($other->path() !== $site->path() && $otherConfig !== null
                && $otherConfig->databaseHost() === $config->databaseHost() && $otherConfig->databaseName() === $config->databaseName()) {
                $message .= ' The database also holds the tables of another site.';
                break;
            }
        }
        return new CheckResult('database_size', 'ok', $bytes, $message);
    }

    private function scalar(mysqli $db, string $sql): int
    {
        return (int) $db->query($sql)->fetch_row()[0];
    }

    private function limited(string $key, int $value, int $limit, string $text, string $okMessage): CheckResult
    {
        if ($value > $limit) {
            return new CheckResult($key, 'warning', $value, $value . ' ' . $text);
        }
        return new CheckResult($key, 'ok', $value, $okMessage);
    }
}
