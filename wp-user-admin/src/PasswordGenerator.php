<?php

class PasswordGenerator
{
    private const WORD_COUNT = 3;

    public static function generate(int $wordCount = self::WORD_COUNT): string
    {
        $words = require dirname(__DIR__) . '/lib/wordlist/words.php';
        $parts = [];
        for ($i = 0; $i < $wordCount; $i++) {
            $parts[] = ucfirst($words[random_int(0, count($words) - 1)]);
        }
        $parts[] = random_int(1000, 9999);
        return implode('-', $parts);
    }
}
