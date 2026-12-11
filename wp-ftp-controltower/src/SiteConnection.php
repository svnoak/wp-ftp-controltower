<?php

class SiteConnection
{
    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const READ_TIMEOUT_SECONDS = 8;

    public static function open(SiteDatabaseSettings $config, bool $allowMultisite = false): mysqli
    {
        $name = $config->databaseName();
        $user = $config->databaseUser();
        $host = $config->databaseHost();
        $refused = $allowMultisite ? !$config->allowsHealth() : $config->problem() !== null;
        if ($refused || $name === null || $user === null || $host === null) {
            throw new UserStoreException('The database settings of this site are incomplete.');
        }
        $target = WpConfig::parseHost($host);
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $db = mysqli_init();
            $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
            $db->options(MYSQLI_OPT_READ_TIMEOUT, self::READ_TIMEOUT_SECONDS);
            $connected = $db->real_connect($target['host'], $user, $config->databasePassword() ?? '', $name, $target['port'] ?? 3306, $target['socket']);
            $db->options(MYSQLI_OPT_LOCAL_INFILE, 0);
            if (!$connected || !$db->set_charset($config->databaseCharset())) {
                throw new UserStoreException('The connection to the site database failed. Check that the site itself works, then try again.');
            }
        } catch (mysqli_sql_exception $error) {
            throw new UserStoreException('The connection to the site database failed. Check that the site itself works, then try again.');
        }
        return $db;
    }
}
