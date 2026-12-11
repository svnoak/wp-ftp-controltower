<?php

class PublicFiles
{
    private const EXTENSIONS = [
        'mail' => ['eml', 'msg', 'pst', 'ost', 'mbox'],
        'archive' => ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'bak', 'old', 'orig', 'backup'],
        'database' => ['sql', 'mdb', 'accdb', 'sqlite', 'sqlite3', 'db', 'dbf'],
        'secret' => ['pem', 'key'],
        'leftover' => ['swp'],
        'document' => ['doc', 'docx', 'xls', 'xlsx', 'csv', 'pdf'],
    ];
    public const FILE_LIMIT = 500;
    private const SECRET_NAMES = ['.env', 'id_rsa', 'id_dsa', 'id_ed25519'];
    private const SECRET_FOLDERS = ['.git', '.svn'];
    private const SYSTEM_NAMES = ['thumbs.db', 'desktop.ini', '.ds_store'];
    private const SKIPPED_FOLDERS = ['vendor', 'node_modules'];
    private const WORDPRESS_CODE = ['wp-admin', 'wp-includes', 'wp-content/plugins', 'wp-content/themes'];
    private const JOOMLA_CODE = ['administrator', 'libraries', 'plugins', 'templates', 'media'];
    private const MEDIA_FOLDERS = ['wordpress' => 'wp-content/uploads', 'joomla' => 'images'];
    private const SCRIPT_SIZE_LIMIT = 524288;
    private const SUSPICIOUS_FUNCTIONS = ['eval', 'assert', 'base64_decode', 'gzinflate', 'str_rot13', 'system', 'exec', 'shell_exec', 'passthru', 'popen', 'proc_open'];
    private const REASONS = [
        'mail' => 'Mail files can hold private messages.',
        'archive' => 'Archives and backups can hold a full copy of the site and its passwords.',
        'database' => 'Database files can hold private data.',
        'secret' => 'Secret files can give an attacker access to the site or the server.',
        'leftover' => 'Editor leftovers can show the source of a page.',
        'document' => 'Documents in a public folder can be read by anyone who knows the address.',
    ];

    public static function deadlineSeconds(int $maxExecutionTime): int
    {
        return $maxExecutionTime <= 0 ? 10 : min(10, intdiv($maxExecutionTime, 2));
    }

    public static function check(string $accountRoot, array $sites, string $toolFolder, Budget $budget, ?callable $reader = null): CheckResult
    {
        $root = rtrim($accountRoot, '/');
        $reader = $reader ?? 'file_get_contents';
        $htaccessTexts = [];
        $isHidden = function (string $path) use ($root, $reader, &$htaccessTexts): bool {
            $filename = basename($path);
            $folder = dirname($path);
            while (strlen($folder) >= strlen($root)) {
                if (!array_key_exists($folder, $htaccessTexts)) {
                    $file = $folder . '/.htaccess';
                    $text = is_file($file) ? @$reader($file) : false;
                    $htaccessTexts[$folder] = is_string($text) ? $text : null;
                }
                $verdict = $htaccessTexts[$folder] === null ? null : HtaccessCheck::blocks($htaccessTexts[$folder], $filename);
                if ($verdict !== null) {
                    return $verdict;
                }
                if ($folder === $root) {
                    break;
                }
                $folder = dirname($folder);
            }
            return false;
        };
        $skipped = [];
        $mediaFolders = [];
        $sitePaths = [];
        $toolReal = realpath($toolFolder);
        if ($toolReal !== false) {
            $skipped[] = $toolReal;
        }
        foreach ($sites as $site) {
            $sitePath = realpath($site->path());
            if ($sitePath === false) {
                continue;
            }
            $sitePaths[] = $sitePath . '/';
            $codeFolders = ['wordpress' => self::WORDPRESS_CODE, 'joomla' => self::JOOMLA_CODE][$site->type()] ?? [];
            foreach ($codeFolders as $folder) {
                $skipped[] = $sitePath . '/' . $folder;
            }
            if (isset(self::MEDIA_FOLDERS[$site->type()])) {
                $mediaFolders[] = $sitePath . '/' . self::MEDIA_FOLDERS[$site->type()] . '/';
            }
        }

        $files = [];
        $relative = function (string $path) use ($root): string {
            return substr($path, strlen($root) + 1);
        };
        $walk = new SiteWalk($root, $budget);
        $walk->onFolder(function (string $path) use (&$files, $skipped, $relative, $isHidden): bool {
            $name = basename($path);
            if (is_link($path)) {
                return false;
            }
            if (in_array($name, self::SECRET_FOLDERS, true)) {
                if (!$isHidden($path . '/config') && !$isHidden($path)) {
                    $files[] = self::finding($relative($path), 'secret', 0, (int) filemtime($path));
                }
                return false;
            }
            return !in_array($name, self::SKIPPED_FOLDERS, true) && !in_array(realpath($path), $skipped, true);
        });
        $walk->onFile(function (SplFileInfo $file) use (&$files, $mediaFolders, $sitePaths, $relative, $isHidden, $reader, $budget): void {
            if (strtolower($file->getExtension()) === 'php') {
                $real = (string) realpath($file->getPathname());
                foreach ($sitePaths as $sitePath) {
                    if (str_starts_with($real, $sitePath)) {
                        return;
                    }
                }
                if ($isHidden($file->getPathname())) {
                    return;
                }
                $reason = self::scriptReason($file, $reader, $budget);
                if ($reason !== null) {
                    $files[] = self::finding($relative($file->getPathname()), 'script', $file->getSize(), $file->getMTime(), $reason);
                }
                return;
            }
            $kind = self::kind($file->getFilename());
            if ($kind === null) {
                return;
            }
            if ($kind === 'document') {
                $real = (string) realpath($file->getPathname());
                foreach ($mediaFolders as $folder) {
                    if (str_starts_with($real, $folder)) {
                        return;
                    }
                }
            }
            if ($isHidden($file->getPathname())) {
                return;
            }
            $files[] = self::finding($relative($file->getPathname()), $kind, $file->getSize(), $file->getMTime());
        });
        $walk->run();

        $unreadable = array_map($relative, $walk->unreadableFolders());
        $value = [
            'files' => array_slice($files, 0, self::FILE_LIMIT),
            'more' => count($files) > self::FILE_LIMIT,
            'unreadable' => $unreadable,
        ];
        if ($files === []) {
            return new CheckResult('public_files', 'ok', $value, 'No problem found.', $walk->isPartial());
        }
        return new CheckResult('public_files', 'warning', $value, 'These files can be read by anyone who knows the address. Delete them or move them out of the public folder.', $walk->isPartial());
    }

    private static function kind(string $name): ?string
    {
        $lower = strtolower($name);
        if (in_array($lower, self::SYSTEM_NAMES, true)) {
            return null;
        }
        if (in_array($lower, self::SECRET_NAMES, true)) {
            return 'secret';
        }
        if (str_ends_with($lower, '~')) {
            return 'leftover';
        }
        $extension = pathinfo($lower, PATHINFO_EXTENSION);
        foreach (self::EXTENSIONS as $kind => $extensions) {
            if (in_array($extension, $extensions, true)) {
                return $kind;
            }
        }
        return null;
    }

    private static function scriptReason(SplFileInfo $file, callable $reader, Budget $budget): ?string
    {
        if ($file->getSize() > self::SCRIPT_SIZE_LIMIT) {
            return 'This script is too large to check. Open it and look for code you did not write.';
        }
        if ($budget->isExhausted()) {
            return null;
        }
        $text = @$reader($file->getPathname());
        if (!is_string($text)) {
            return null;
        }
        $names = implode('|', self::SUSPICIOUS_FUNCTIONS);
        if (preg_match('/(?<!->)(?<!::)\\b(?:' . $names . ')\\s*\\(/i', $text)) {
            return 'This script can run commands on the server.';
        }
        if (preg_match('/(?<!->)(?<!::)\\bpreg_replace\\s*\\(\\s*([\'"])(.)(?:(?!\\2).)*\\2[a-df-z]*e/is', $text)) {
            return 'This script can run commands on the server.';
        }
        return null;
    }

    private static function finding(string $path, string $kind, int $size, int $modified, ?string $reason = null): array
    {
        return [
            'path' => $path,
            'kind' => $kind,
            'size' => $size,
            'modified' => $modified,
            'reason' => $reason ?? self::REASONS[$kind],
            'key' => 'public_file:' . $path . '|' . $size . '|' . $modified,
        ];
    }
}
