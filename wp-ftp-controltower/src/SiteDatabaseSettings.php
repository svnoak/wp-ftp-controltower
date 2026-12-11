<?php

interface SiteDatabaseSettings
{
    public function databaseName(): ?string;

    public function databaseUser(): ?string;

    public function databasePassword(): ?string;

    public function databaseHost(): ?string;

    public function databaseCharset(): string;

    public function problem(): ?string;

    public function allowsHealth(): bool;
}
