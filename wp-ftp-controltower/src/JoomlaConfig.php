<?php

require_once __DIR__ . '/SiteDatabaseSettings.php';
require_once __DIR__ . '/WpConfig.php';

class JoomlaConfig implements SiteDatabaseSettings
{
    private const PROPERTIES = ['host', 'user', 'password', 'db', 'dbprefix', 'dbtype', 'session_handler'];
    private const MYSQL_TYPES = ['mysqli', 'mysql', 'pdomysql'];

    private array $values = [];
    private ?string $problem = null;

    private function __construct()
    {
    }

    public static function parse(string $phpSource): JoomlaConfig
    {
        $config = new JoomlaConfig();
        $tokens = [];
        foreach (token_get_all($phpSource) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                $tokens[] = $token;
            }
        }

        $start = null;
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_CLASS && is_array($tokens[$i + 1] ?? null)
                && $tokens[$i + 1][1] === 'JConfig' && ($tokens[$i + 2] ?? null) === '{') {
                $start = $i + 3;
                break;
            }
        }
        if ($start === null) {
            $config->problem = 'The file configuration.php does not contain the Joomla settings. Check that this is the Joomla settings file.';
            return $config;
        }

        $depth = 1;
        for ($i = $start; $i < count($tokens) && $depth > 0; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            } elseif ($depth === 1 && is_array($token) && $token[0] === T_VARIABLE
                && in_array(substr($token[1], 1), self::PROPERTIES, true)
                && ($tokens[$i + 1] ?? null) === '='
                && is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING
                && ($tokens[$i + 3] ?? null) === ';') {
                $config->values[substr($token[1], 1)] = WpConfig::decode($tokens[$i + 2][1]);
            }
        }

        foreach (['host', 'user', 'password', 'db', 'dbprefix'] as $name) {
            if (!isset($config->values[$name])) {
                $config->problem ??= 'The setting ' . $name . ' was not found in configuration.php. Check the file or restore it from a backup.';
            }
        }
        if (isset($config->values['dbprefix']) && !preg_match(WpConfig::NAME_PATTERN, $config->tablePrefix())) {
            $config->problem ??= 'The setting dbprefix in configuration.php may contain only letters, digits and underscore.';
        }
        if (isset($config->values['dbtype']) && !in_array($config->values['dbtype'], self::MYSQL_TYPES, true)) {
            $config->problem ??= 'This site does not use a MySQL database, and only MySQL is supported.';
        }
        return $config;
    }

    public function databaseName(): ?string
    {
        return $this->values['db'] ?? null;
    }

    public function databaseUser(): ?string
    {
        return $this->values['user'] ?? null;
    }

    public function databasePassword(): ?string
    {
        return $this->values['password'] ?? null;
    }

    public function databaseHost(): ?string
    {
        return $this->values['host'] ?? null;
    }

    public function databaseCharset(): string
    {
        return 'utf8mb4';
    }

    public function tablePrefix(): string
    {
        return $this->values['dbprefix'] ?? '';
    }

    public function sessionsInDatabase(): bool
    {
        return ($this->values['session_handler'] ?? null) === 'database';
    }

    public function problem(): ?string
    {
        return $this->problem;
    }

    public function allowsHealth(): bool
    {
        return $this->problem === null;
    }
}
