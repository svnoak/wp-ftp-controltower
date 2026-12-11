<?php

require_once __DIR__ . '/JoomlaConfig.php';
require_once __DIR__ . '/WpConfig.php';

class Site
{
    private string $path;
    private string $name;
    private ?WpConfig $config;
    private ?string $problem;
    private string $type;
    private ?JoomlaConfig $joomlaConfig;

    public function __construct(
        string $path,
        string $name,
        ?WpConfig $config,
        ?string $problem,
        string $type = 'wordpress',
        ?JoomlaConfig $joomlaConfig = null
    ) {
        $this->path = $path;
        $this->name = $name;
        $this->config = $config;
        $this->problem = $problem;
        $this->type = $type;
        $this->joomlaConfig = $joomlaConfig;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function config(): ?WpConfig
    {
        return $this->config;
    }

    public function problem(): ?string
    {
        return $this->problem;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function joomlaConfig(): ?JoomlaConfig
    {
        return $this->joomlaConfig;
    }

    public function databaseSettings(): ?SiteDatabaseSettings
    {
        return $this->config ?? $this->joomlaConfig;
    }

    public function hasUsers(): bool
    {
        return $this->type !== 'static';
    }
}
