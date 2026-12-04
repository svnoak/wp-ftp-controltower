<?php

class Site
{
    private string $path;
    private string $name;
    private ?WpConfig $config;
    private ?string $problem;

    public function __construct(string $path, string $name, ?WpConfig $config, ?string $problem)
    {
        $this->path = $path;
        $this->name = $name;
        $this->config = $config;
        $this->problem = $problem;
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
}
