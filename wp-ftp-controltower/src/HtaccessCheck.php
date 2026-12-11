<?php

class HtaccessCheck
{
    private const MEDIA_NAMES = ['a.jpg', 'a.png', 'a.gif', 'a.txt', 'a.ico'];
    private const PHP_HANDLER_PATTERN = '/^\s*(?:AddHandler|AddType)\s+[^\n]*php[^\n]*$/mi';

    public static function check(string $text, string $role, string $accountRoot): array
    {
        $findings = [];
        if (preg_match('/^\s*Options\b[^\n]*\s\+?Indexes\b/mi', $text)) {
            $findings[] = self::finding('indexes', 'problem', 'This file lets visitors browse the list of files in a folder. Remove the Indexes option.');
        }
        if ($role === 'uploads' && (!self::stopsPhp($text) || preg_match(self::PHP_HANDLER_PATTERN, $text))) {
            $findings[] = self::finding('uploads_php', 'problem', 'PHP files in the uploads folder can run. Add a rule that blocks PHP there, or ask your host to do it.');
        }
        if (self::makesMediaRunAsPhp($text)) {
            $findings[] = self::finding('php_handler', 'problem', 'Image or text files run as PHP. Remove the handler rule, because attackers use it to hide code.');
        }
        if (preg_match('/RewriteCond\s+%\{HTTP_(?:REFERER|USER_AGENT)\}[^\n]*\n(?:\s*RewriteCond[^\n]*\n)*\s*RewriteRule\s+\S+\s+https?:\/\/(?!%\{)/i', $text)) {
            $findings[] = self::finding('spam_redirect', 'problem', 'Some visitors are sent to another website. Remove the redirect rule if you did not add it.');
        }
        if (preg_match('/[A-Za-z0-9+\/]{200,}={0,2}/', $text)) {
            $findings[] = self::finding('encoded_string', 'problem', 'This file holds a long block of encoded text that can hide code. Check where it came from.');
        }
        if (self::hasUnknownAutoPrepend($text, $accountRoot)) {
            $findings[] = self::finding('auto_prepend', 'problem', 'This file runs another PHP file before every page. Remove the rule if you did not add it.');
        }
        if ($role === 'site_root' && !self::denies($text, 'wp-config.php')) {
            $findings[] = self::finding('wp_config_unprotected', 'warning', 'No rule blocks visitors from reading wp-config.php. Add a rule that denies access to it.');
        }
        return $findings;
    }

    public static function denies(string $text, string $filename): bool
    {
        foreach (self::fileBlocks($text) as $block) {
            if (self::blockMatches($block, $filename) && preg_match('/^\s*(?:Require\s+all\s+denied|Deny\s+from\s+all)\b/mi', $block['body'])) {
                return true;
            }
        }
        return false;
    }

    public static function blocks(string $text, string $filename): ?bool
    {
        $scoped = '';
        foreach (self::fileBlocks($text) as $block) {
            if (self::blockMatches($block, $filename)) {
                $scoped .= $block['body'] . "\n";
            }
        }
        $topLevel = preg_replace('/<(Files|FilesMatch)\s+[^>]+>.*?<\/\1>/is', '', $text);
        return self::accessDirective($scoped) ?? self::accessDirective($topLevel);
    }

    private static function accessDirective(string $text): ?bool
    {
        $denied = preg_match('/^\s*(?:Require\s+all\s+denied|Deny\s+from\s+all)\b/mi', $text) === 1;
        $granted = preg_match('/^\s*(?:Require\s+all\s+granted|Allow\s+from\s+all)\b/mi', $text) === 1;
        if (!$denied && !$granted) {
            return null;
        }
        return $denied && !$granted;
    }

    private static function finding(string $key, string $severity, string $message): array
    {
        return ['key' => $key, 'severity' => $severity, 'message' => $message];
    }

    private static function stopsPhp(string $text): bool
    {
        return preg_match('/^\s*php_flag\s+engine\s+off\b/mi', $text) === 1 || self::denies($text, 'a.php');
    }

    private static function makesMediaRunAsPhp(string $text): bool
    {
        if (preg_match_all(self::PHP_HANDLER_PATTERN, $text, $lines)) {
            foreach ($lines[0] as $line) {
                if (preg_match('/\.(?:jpe?g|png|gif|txt|ico)\b/i', $line)) {
                    return true;
                }
            }
        }
        foreach (self::fileBlocks($text) as $block) {
            if (preg_match('/^\s*SetHandler\s+\S*php/mi', $block['body'])) {
                foreach (self::MEDIA_NAMES as $name) {
                    if (self::blockMatches($block, $name)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function hasUnknownAutoPrepend(string $text, string $accountRoot): bool
    {
        preg_match_all('/php_value\s+auto_prepend_file\s+[\'"]?([^\'"\s]+)/i', $text, $matches);
        $root = realpath($accountRoot);
        foreach ($matches[1] as $path) {
            $real = realpath($path);
            if ($real === false || $root === false || basename($real) !== 'wordfence-waf.php' || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    private static function fileBlocks(string $text): array
    {
        preg_match_all('/<(Files|FilesMatch)\s+([^>]+)>(.*?)<\/\1>/is', $text, $matches, PREG_SET_ORDER);
        return array_map(
            fn (array $match) => ['tag' => strtolower($match[1]), 'argument' => trim($match[2], " \t\"'"), 'body' => $match[3]],
            $matches
        );
    }

    private static function filesBlockMatches(string $argument, string $filename): bool
    {
        if (str_starts_with($argument, '~')) {
            return self::regexMatches(trim(substr($argument, 1), " \t\"'"), $filename);
        }
        return fnmatch($argument, $filename, FNM_CASEFOLD);
    }

    private static function regexMatches(string $pattern, string $filename): bool
    {
        return @preg_match('~' . str_replace('~', '\~', $pattern) . '~i', $filename) === 1;
    }

    private static function blockMatches(array $block, string $filename): bool
    {
        if ($block['tag'] === 'files') {
            return self::filesBlockMatches($block['argument'], $filename);
        }
        return self::regexMatches($block['argument'], $filename);
    }
}
