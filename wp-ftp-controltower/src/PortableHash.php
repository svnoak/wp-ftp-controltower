<?php

class PortableHash
{
    private const ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public static function make(string $password): string
    {
        $setting = '$P$B' . self::encode(random_bytes(6), 6);
        return self::withSetting($password, $setting);
    }

    public static function withSetting(string $password, string $setting): string
    {
        $setting = substr($setting, 0, 12);
        $count = 1 << strpos(self::ITOA64, $setting[3]);
        $salt = substr($setting, 4, 8);
        $hash = md5($salt . $password, true);
        do {
            $hash = md5($hash . $password, true);
        } while (--$count);
        return $setting . self::encode($hash, 16);
    }

    private static function encode(string $input, int $count): string
    {
        $output = '';
        $i = 0;
        do {
            $value = ord($input[$i++]);
            $output .= self::ITOA64[$value & 0x3f];
            if ($i < $count) {
                $value |= ord($input[$i]) << 8;
            }
            $output .= self::ITOA64[($value >> 6) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            if ($i < $count) {
                $value |= ord($input[$i]) << 16;
            }
            $output .= self::ITOA64[($value >> 12) & 0x3f];
            if ($i++ >= $count) {
                break;
            }
            $output .= self::ITOA64[($value >> 18) & 0x3f];
        } while ($i < $count);
        return $output;
    }
}
