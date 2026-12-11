<?php

require_once __DIR__ . '/SiteDatabaseSettings.php';

class WpConfig implements SiteDatabaseSettings
{
    private const DEFINES = [
        'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET',
        'MULTISITE', 'CUSTOM_USER_TABLE', 'CUSTOM_USER_META_TABLE',
    ];
    private const HEALTH_DEFINES = [
        'WP_DEBUG', 'WP_DEBUG_LOG', 'DISALLOW_FILE_EDIT', 'WP_HOME', 'WP_SITEURL',
        'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
        'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT',
    ];
    public const MULTISITE_PROBLEM = 'This site uses multisite, and multisite is not supported.';
    public const NAME_PATTERN = '/^[A-Za-z0-9_]+\z/';

    private array $values = [];
    private string $prefix = 'wp_';
    private ?string $problem = null;
    private array $health = [];
    private array $unreadableHealth = [];

    private function __construct()
    {
    }

    public static function parse(string $phpSource): WpConfig
    {
        $config = new WpConfig();
        $tokens = [];
        foreach (token_get_all($phpSource) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                $tokens[] = $token;
            }
        }

        $braceDepth = 0;
        foreach ($tokens as $i => $token) {
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $braceDepth++;
            } elseif ($token === '}') {
                $braceDepth--;
            }
            $next = $tokens[$i + 1] ?? null;
            if (is_array($token) && (($token[0] === T_STRING && strtolower($token[1]) === 'define') || ($token[0] === T_NAME_FULLY_QUALIFIED && strtolower($token[1]) === '\\define'))
                && $next === '(' && self::isString($tokens[$i + 2] ?? null) && ($tokens[$i + 3] ?? null) === ',') {
                $name = self::decode($tokens[$i + 2][1]);
                if (in_array($name, self::DEFINES, true)) {
                    $config->setDefine($name, self::valueTokens($tokens, $i + 4));
                } elseif (in_array($name, self::HEALTH_DEFINES, true)) {
                    $config->setHealthDefine($name, self::valueTokens($tokens, $i + 4), $braceDepth);
                }
            } elseif (is_array($token) && $token[0] === T_CONST && self::isName($tokens[$i + 1] ?? null) && ($tokens[$i + 2] ?? null) === '=') {
                $name = $tokens[$i + 1][1];
                if (in_array($name, self::DEFINES, true)) {
                    $config->setDefine($name, self::valueTokens($tokens, $i + 3));
                } elseif (in_array($name, self::HEALTH_DEFINES, true)) {
                    $config->setHealthDefine($name, self::valueTokens($tokens, $i + 3), $braceDepth);
                }
            } elseif (is_array($token) && $token[0] === T_VARIABLE && $token[1] === '$table_prefix' && $next === '=') {
                $value = self::literal(self::valueTokens($tokens, $i + 2));
                if (is_string($value) && preg_match(self::NAME_PATTERN, $value)) {
                    $config->prefix = $value;
                } else {
                    $config->addProblem('The setting table_prefix must be plain text with only letters, digits and underscore.');
                }
            }
        }

        foreach (['CUSTOM_USER_TABLE', 'CUSTOM_USER_META_TABLE'] as $name) {
            if (isset($config->values[$name]) && !preg_match(self::NAME_PATTERN, $config->values[$name])) {
                $config->addProblem('The setting ' . $name . ' may contain only letters, digits and underscore.');
            }
        }
        foreach (['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST'] as $name) {
            if (!isset($config->values[$name]) && !str_contains((string) $config->problem, $name)) {
                $config->addProblem('The setting ' . $name . ' was not found in wp-config.php.');
            }
        }
        if (($config->values['MULTISITE'] ?? false) === true) {
            $config->addProblem(self::MULTISITE_PROBLEM);
        }
        return $config;
    }

    public static function parseHost(string $host): array
    {
        if (preg_match('/^\[(.+)\](?::(\d+))?$/', $host, $match)) {
            return ['host' => $match[1], 'port' => isset($match[2]) ? (int) $match[2] : null, 'socket' => null];
        }
        if (substr_count($host, ':') === 1) {
            [$name, $rest] = explode(':', $host);
            if ($rest !== '' && $rest[0] === '/') {
                return ['host' => $name, 'port' => null, 'socket' => $rest];
            }
            if (ctype_digit($rest)) {
                return ['host' => $name, 'port' => (int) $rest, 'socket' => null];
            }
        }
        return ['host' => $host, 'port' => null, 'socket' => null];
    }

    public function databaseName(): ?string
    {
        return $this->values['DB_NAME'] ?? null;
    }

    public function databaseUser(): ?string
    {
        return $this->values['DB_USER'] ?? null;
    }

    public function databasePassword(): ?string
    {
        return $this->values['DB_PASSWORD'] ?? null;
    }

    public function databaseHost(): ?string
    {
        return $this->values['DB_HOST'] ?? null;
    }

    public function databaseCharset(): string
    {
        return $this->values['DB_CHARSET'] ?? 'utf8mb4';
    }

    public function tablePrefix(): string
    {
        return $this->prefix;
    }

    public function usersTable(): string
    {
        return $this->values['CUSTOM_USER_TABLE'] ?? $this->prefix . 'users';
    }

    public function userMetaTable(): string
    {
        return $this->values['CUSTOM_USER_META_TABLE'] ?? $this->prefix . 'usermeta';
    }

    public function problem(): ?string
    {
        return $this->problem;
    }

    public function allowsHealth(): bool
    {
        return $this->problem === null || $this->problem === self::MULTISITE_PROBLEM;
    }

    public function healthDefine(string $name): bool|string|null
    {
        return $this->isHealthDefineUnreadable($name) ? null : ($this->health[$name] ?? null);
    }

    public function isHealthDefineUnreadable(string $name): bool
    {
        return isset($this->unreadableHealth[$name]);
    }

    public function isMultisite(): bool
    {
        return ($this->values['MULTISITE'] ?? false) === true;
    }

    private function setHealthDefine(string $name, array $valueTokens, int $braceDepth): void
    {
        $value = $braceDepth === 0 ? self::literal($valueTokens) : null;
        if ($value === null || (array_key_exists($name, $this->health) && $this->health[$name] !== $value)) {
            $this->unreadableHealth[$name] = true;
            return;
        }
        $this->health[$name] = $value;
    }

    private function setDefine(string $name, array $valueTokens): void
    {
        $value = self::literal($valueTokens);
        if ($value === null || (!is_string($value) && $name !== 'MULTISITE')) {
            $this->addProblem('The setting ' . $name . ' is not plain text, so it cannot be read.');
            return;
        }
        if (isset($this->values[$name]) && $this->values[$name] !== $value) {
            $this->addProblem('The setting ' . $name . ' is defined more than once with different values, so it cannot be read.');
        }
        $this->values[$name] = $value;
    }

    private function addProblem(string $message): void
    {
        $this->problem ??= $message;
    }

    private static function valueTokens(array $tokens, int $start): array
    {
        $depth = 0;
        $value = [];
        for ($i = $start; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if ($depth === 0 && ($token === ')' || $token === ';' || $token === ',')) {
                break;
            }
            $depth += $token === '(' ? 1 : ($token === ')' ? -1 : 0);
            $value[] = $token;
        }
        return $value;
    }

    private static function literal(array $valueTokens)
    {
        if (count($valueTokens) !== 1) {
            return null;
        }
        $token = $valueTokens[0];
        if (self::isString($token)) {
            return self::decode($token[1]);
        }
        if (is_array($token) && $token[0] === T_STRING && in_array(strtolower($token[1]), ['true', 'false'], true)) {
            return strtolower($token[1]) === 'true';
        }
        return null;
    }

    private static function isName($token): bool
    {
        return is_array($token) && $token[0] === T_STRING;
    }

    private static function isString($token): bool
    {
        return is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING;
    }

    public static function decode(string $quoted): string
    {
        $body = substr($quoted, 1, -1);
        if ($quoted[0] === "'") {
            return strtr($body, ['\\\\' => '\\', "\\'" => "'"]);
        }
        return strtr($body, ['\\\\' => '\\', '\\"' => '"', '\\$' => '$', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t"]);
    }
}
