<?php

class SiteDatabase
{
    private const VALUE_LENGTH_CAP = 1000000;

    private mysqli $db;
    private WpConfig $config;

    private function __construct(mysqli $db, WpConfig $config)
    {
        $this->db = $db;
        $this->config = $config;
    }

    public static function connect(WpConfig $config): SiteDatabase
    {
        return new SiteDatabase(SiteConnection::open($config, true), $config);
    }

    public function option(string $name): ?string
    {
        return $this->read($this->config->tablePrefix() . 'options', 'option_name', 'option_value', $name);
    }

    public function siteMeta(string $name): ?string
    {
        return $this->read($this->config->tablePrefix() . 'sitemeta', 'meta_key', 'meta_value', $name);
    }

    public static function decode(string $raw): array
    {
        if (strlen($raw) > self::VALUE_LENGTH_CAP) {
            return ['status' => 'tooLarge', 'value' => null];
        }
        if (!preg_match('/^[abdisONC]:|^N;/', $raw)) {
            return ['status' => 'ok', 'value' => $raw];
        }
        $value = @unserialize($raw, ['allowed_classes' => false]);
        if ($value === false && $raw !== 'b:0;') {
            return ['status' => 'malformed', 'value' => null];
        }
        return ['status' => 'ok', 'value' => self::toArrays($value)];
    }

    private static function toArrays(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = (array) $value;
            unset($value['__PHP_Incomplete_Class_Name']);
        }
        return is_array($value) ? array_map([self::class, 'toArrays'], $value) : $value;
    }

    private function read(string $table, string $keyColumn, string $valueColumn, string $name): ?string
    {
        $statement = $this->db->prepare('SELECT LEFT(CAST(`' . $valueColumn . '` AS BINARY), ' . (self::VALUE_LENGTH_CAP + 1) . ') FROM `' . $table . '` WHERE `' . $keyColumn . '` = ?');
        $statement->bind_param('s', $name);
        $statement->execute();
        $row = $statement->get_result()->fetch_row();
        return $row === null ? null : $row[0];
    }
}
