<?php

class SiteOverview
{
    private string $siteRoot;
    private WpConfig $config;
    private SiteDatabase $database;

    public function __construct(string $siteRoot, WpConfig $config, SiteDatabase $database)
    {
        $this->siteRoot = $siteRoot;
        $this->config = $config;
        $this->database = $database;
    }

    public function run(): array
    {
        return [$this->siteUrl(), $this->wordpressVersion()];
    }

    private function siteUrl(): CheckResult
    {
        $value = [
            'home' => $this->database->option('home'),
            'siteurl' => $this->database->option('siteurl'),
        ];
        $overridden = false;
        $subsites = [];
        foreach (['home' => 'WP_HOME', 'siteurl' => 'WP_SITEURL'] as $key => $constant) {
            $override = $this->config->healthDefine($constant);
            if (is_string($override) && !$this->config->isHealthDefineUnreadable($constant)) {
                $value[$key] = $override;
                $overridden = true;
            }
        }
        if ($this->config->isMultisite()) {
            $subsites = MultisiteBlogs::list($this->config);
            $value['subsites'] = $subsites['blogs'];
        }
        $message = $overridden ? 'The wp-config file sets the site address.' : 'The site address comes from the site settings.';
        if ($subsites['cut'] ?? false) {
            $message .= ' The list shows only the first ' . MultisiteBlogs::LIMIT . ' sub-sites.';
        }
        return new CheckResult('site_url', 'ok', $value, $message);
    }

    private function wordpressVersion(): CheckResult
    {
        $source = @file_get_contents($this->siteRoot . '/wp-includes/version.php');
        if ($source !== false && preg_match('/\$wp_version\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $source, $match)) {
            return new CheckResult('wordpress_version', 'ok', $match[1], 'WordPress version ' . $match[1] . '.');
        }
        return new CheckResult('wordpress_version', 'unknown', null, 'The WordPress version could not be read. Check that the wp-includes folder is present.');
    }
}
