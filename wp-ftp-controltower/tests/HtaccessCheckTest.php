<?php

require_once __DIR__ . '/TemporaryFolder.php';

function htaccessKeys(string $text, string $role = 'site_root', string $accountRoot = '/nonexistent'): array
{
    return array_column(HtaccessCheck::check($text, $role, $accountRoot), 'key');
}

function htaccessFinding(string $text, string $key, string $role = 'site_root', string $accountRoot = '/nonexistent'): ?array
{
    foreach (HtaccessCheck::check($text, $role, $accountRoot) as $finding) {
        if ($finding['key'] === $key) {
            return $finding;
        }
    }
    return null;
}

function assertFinding(?array $finding, string $severity, string $label = ''): void
{
    if ($finding === null) {
        throw new Exception(trim($label . ' expected a finding, got none'));
    }
    assertSameValue($severity, $finding['severity'], $label . ' severity');
    assertTrueValue(is_string($finding['message']) && $finding['message'] !== '', $label . ' message');
}

function assertNoProblem(array $findings, string $label = ''): void
{
    foreach ($findings as $finding) {
        if ($finding['severity'] === 'problem') {
            throw new Exception(trim($label . ' unexpected problem ' . $finding['key']));
        }
    }
}

const HTACCESS_WP_DEFAULT = "# BEGIN WordPress\n"
    . "<IfModule mod_rewrite.c>\n"
    . "RewriteEngine On\n"
    . "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
    . "RewriteBase /\n"
    . "RewriteRule ^index\\.php$ - [L]\n"
    . "RewriteCond %{REQUEST_FILENAME} !-f\n"
    . "RewriteCond %{REQUEST_FILENAME} !-d\n"
    . "RewriteRule . /index.php [L]\n"
    . "</IfModule>\n"
    . "# END WordPress\n";

const HTACCESS_WP_CONFIG_RULE = "<Files wp-config.php>\nRequire all denied\n</Files>\n";

const HTACCESS_W3TC = "# BEGIN W3TC Browser Cache\n"
    . "<IfModule mod_deflate.c>\n"
    . "    <IfModule mod_headers.c>\n"
    . "        Header append Vary User-Agent env=!dont-vary\n"
    . "    </IfModule>\n"
    . "    AddOutputFilterByType DEFLATE text/css text/javascript application/javascript\n"
    . "</IfModule>\n"
    . "<IfModule mod_expires.c>\n"
    . "    ExpiresActive On\n"
    . "    ExpiresByType image/jpeg A31536000\n"
    . "</IfModule>\n"
    . "# END W3TC Browser Cache\n";

const HTACCESS_WP_ROCKET = "# BEGIN WP Rocket\n"
    . "# Use UTF-8 encoding for anything served text/plain or text/html\n"
    . "AddDefaultCharset UTF-8\n"
    . "<IfModule mod_mime.c>\n"
    . "    AddCharset UTF-8 .atom .css .js .json .rss .vtt .xml\n"
    . "</IfModule>\n"
    . "<IfModule mod_rewrite.c>\n"
    . "RewriteEngine On\n"
    . "RewriteCond %{HTTP:Accept-Encoding} gzip\n"
    . "RewriteRule .* - [E=WPR_ENC:-gzip]\n"
    . "RewriteCond %{HTTP_USER_AGENT} !^(facebookexternalhit).* [NC]\n"
    . "RewriteRule .* - [E=WPR_SKIP:1]\n"
    . "</IfModule>\n"
    . "# END WP Rocket\n";

const HTACCESS_REALLY_SIMPLE_SSL = "#BEGIN rlrssslReallySimpleSSL rsssl_version[7.2.0]\n"
    . "<IfModule mod_rewrite.c>\n"
    . "RewriteEngine on\n"
    . "RewriteCond %{HTTPS} !=on [NC]\n"
    . "RewriteCond %{HTTP:X-Forwarded-Proto} !=https [NC]\n"
    . "RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n"
    . "</IfModule>\n"
    . "#END rlrssslReallySimpleSSL\n";

function wordfenceBlock(string $wafPath): string
{
    return "# Wordfence WAF\n"
        . "<IfModule LiteSpeed>\n"
        . "php_value auto_prepend_file '$wafPath'\n"
        . "</IfModule>\n"
        . "<IfModule lsapi_module>\n"
        . "php_value auto_prepend_file '$wafPath'\n"
        . "</IfModule>\n"
        . "<Files \".user.ini\">\n"
        . "<IfModule mod_authz_core.c>\n"
        . "\tRequire all denied\n"
        . "</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n"
        . "\tOrder deny,allow\n"
        . "\tDeny from all\n"
        . "</IfModule>\n"
        . "</Files>\n"
        . "# END Wordfence WAF\n";
}

return [
    'Indexes' => function () {
        assertFinding(htaccessFinding("Options +Indexes\n", 'indexes'), 'problem');
        assertFinding(htaccessFinding("Options Indexes FollowSymLinks\n", 'indexes'), 'problem', 'plain');
    },

    'php runnable in uploads' => function () {
        assertFinding(htaccessFinding(HTACCESS_WP_DEFAULT, 'uploads_php', 'uploads'), 'problem', 'no stop rule');
        assertSameValue(null, htaccessFinding("php_flag engine off\n", 'uploads_php', 'uploads'), 'engine off');
        assertFinding(
            htaccessFinding("AddHandler application/x-httpd-php .php\n", 'uploads_php', 'uploads'),
            'problem',
            'handler'
        );
        assertSameValue(null, htaccessFinding(HTACCESS_WP_DEFAULT, 'uploads_php', 'site_root'), 'site root');
    },

    'AddHandler' => function () {
        assertFinding(htaccessFinding("AddHandler application/x-httpd-php .jpg .png\n", 'php_handler'), 'problem');
        assertFinding(htaccessFinding("AddType application/x-httpd-php .txt\n", 'php_handler'), 'problem', 'AddType');
        assertFinding(
            htaccessFinding("<FilesMatch \"\\.(gif|ico)$\">\nSetHandler application/x-httpd-php\n</FilesMatch>\n", 'php_handler'),
            'problem',
            'SetHandler'
        );
        assertSameValue(null, htaccessFinding("AddHandler application/x-httpd-php .php\n", 'php_handler'), 'php only');
    },

    'referer redirect' => function () {
        $text = "RewriteEngine On\n"
            . "RewriteCond %{HTTP_REFERER} ^https?://([^.]+\\.)*(google|bing|yahoo)\\. [NC]\n"
            . "RewriteRule ^(.*)$ http://spam-shop.example.net/landing.php [R=302,L]\n";
        assertFinding(htaccessFinding($text, 'spam_redirect'), 'problem');
    },

    'user-agent redirect' => function () {
        $text = "RewriteEngine On\n"
            . "RewriteCond %{HTTP_USER_AGENT} (android|iphone|mobile) [NC]\n"
            . "RewriteRule ^(.*)$ https://spam-shop.example.net/ [R=301,L]\n";
        assertFinding(htaccessFinding($text, 'spam_redirect'), 'problem');
    },

    'encoded string' => function () {
        $text = "# cache\nSetEnv PAYLOAD " . str_repeat('QWxhZGRpbjpvcGVuIHNlc2FtZQ', 12) . "==\n";
        assertFinding(htaccessFinding($text, 'encoded_string'), 'problem');
    },

    'unprotected wp-config' => function () {
        assertFinding(htaccessFinding(HTACCESS_WP_DEFAULT, 'wp_config_unprotected'), 'warning', 'missing');
        assertSameValue(
            null,
            htaccessFinding(HTACCESS_WP_DEFAULT . HTACCESS_WP_CONFIG_RULE, 'wp_config_unprotected'),
            'protected'
        );
    },

    'Wordfence auto_prepend_file to an existing wordfence-waf.php is ok' => function () {
        $root = temporaryTestFolder();
        mkdir($root . '/public_html');
        file_put_contents($root . '/public_html/wordfence-waf.php', "<?php\n");
        $keys = htaccessKeys(wordfenceBlock($root . '/public_html/wordfence-waf.php'), 'site_root', $root);
        assertTrueValue(!in_array('auto_prepend', $keys, true), 'auto_prepend');
    },

    'auto_prepend_file to an unknown file is a problem' => function () {
        $root = temporaryTestFolder();
        file_put_contents($root . '/cache.php', "<?php\n");
        assertFinding(
            htaccessFinding("php_value auto_prepend_file " . $root . "/cache.php\n", 'auto_prepend', 'site_root', $root),
            'problem',
            'unknown file'
        );
        assertFinding(
            htaccessFinding(wordfenceBlock($root . '/wordfence-waf.php'), 'auto_prepend', 'site_root', $root),
            'problem',
            'missing wordfence file'
        );
    },

    'W3TC, WP Rocket and Really Simple SSL marked blocks are ok' => function () {
        $text = HTACCESS_W3TC . HTACCESS_WP_ROCKET . HTACCESS_REALLY_SIMPLE_SSL . HTACCESS_WP_DEFAULT;
        assertNoProblem(HtaccessCheck::check($text, 'site_root', '/nonexistent'));
    },

    'default WordPress block gives no problem' => function () {
        assertNoProblem(HtaccessCheck::check(HTACCESS_WP_DEFAULT, 'site_root', '/nonexistent'));
    },

    'debug.log denied by FilesMatch' => function () {
        $apache24 = "<FilesMatch \"^(debug\\.log|error_log)$\">\nRequire all denied\n</FilesMatch>\n";
        $apache22 = "<Files debug.log>\nOrder allow,deny\nDeny from all\n</Files>\n";
        assertTrueValue(HtaccessCheck::denies($apache24, 'debug.log'), 'apache 2.4');
        assertTrueValue(HtaccessCheck::denies($apache22, 'debug.log'), 'apache 2.2');
        assertSameValue(false, HtaccessCheck::denies(HTACCESS_WP_DEFAULT, 'debug.log'), 'default block');
        assertSameValue(false, HtaccessCheck::denies($apache24, 'wp-config.php'), 'other file');
    },

    'blocks reads the rules scoped to the file name' => function () {
        $text = "<Files \".env\">\nRequire all denied\n</Files>\n";
        assertSameValue(true, HtaccessCheck::blocks($text, '.env'), 'named file');
        assertSameValue(null, HtaccessCheck::blocks($text, 'a.txt'), 'other file');
        $match = "<FilesMatch \"\\.sql$\">\nRequire all denied\n</FilesMatch>\n";
        assertSameValue(true, HtaccessCheck::blocks($match, 'a.sql'), 'files match');
        assertSameValue(true, HtaccessCheck::blocks("<Files *.sql>\nRequire all denied\n</Files>\n", 'a.sql'), 'files wildcard');
        assertSameValue(true, HtaccessCheck::blocks("<Files ~ \"\\.sql$\">\nRequire all denied\n</Files>\n", 'a.sql'), 'files regex');
        assertSameValue(true, HtaccessCheck::blocks("<Files \"backup.*\">\nRequire all denied\n</Files>\n", 'backup.zip'), 'quoted wildcard');
    },

    'blocks reads the top-level directives' => function () {
        assertSameValue(true, HtaccessCheck::blocks("Deny from all\n", 'a.txt'), 'deny from all');
        assertSameValue(false, HtaccessCheck::blocks("Require all granted\n", 'a.txt'), 'require granted');
        assertSameValue(false, HtaccessCheck::blocks("Allow from all\n", 'a.txt'), 'allow from all');
        assertSameValue(null, HtaccessCheck::blocks('', 'a.txt'), 'empty text');
        assertSameValue(
            false,
            HtaccessCheck::blocks("Require all denied\nRequire all granted\n", 'a.txt'),
            'grant and deny'
        );
        assertSameValue(
            true,
            HtaccessCheck::blocks("<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n", 'a.txt'),
            'IfModule wrapper'
        );
    },

    'wp-config.php protection is checked only in the site root file' => function () {
        assertSameValue(false, in_array('wp_config_unprotected', htaccessKeys(HTACCESS_WP_DEFAULT, 'uploads'), true));
        assertSameValue(true, in_array('wp_config_unprotected', htaccessKeys(HTACCESS_WP_DEFAULT, 'site_root'), true));
    },
];
