<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Database\Migrations\Migrator;

final class WebsiteMigrations
{
    public function __construct(private Migrator $migrator) {}

    public function available(): bool
    {
        return RoleSetup::allowsGuestSetup();
    }

    public function plan(): array
    {
        $directory = database_path('migrations');
        $files = $this->migrator->getMigrationFiles([...$this->migrator->paths(), $directory]);
        $setupFiles = array_filter($files, fn ($file, $name) => in_array($name, [
            '2026_12_01_000001_create_cognito_identities',
            '2026_12_02_000002_create_cognito_sync_audits',
        ], true) || (dirname($file) === $directory && str_ends_with($name, '_create_permission_tables')), ARRAY_FILTER_USE_BOTH);
        $ran = $this->migrator->repositoryExists() ? $this->migrator->getRepository()->getRan() : [];
        $pending = array_diff_key($setupFiles, array_flip($ran));
        $hashes = array_map(fn ($file) => hash_file('sha256', $file), $pending);

        return ['files' => $pending, 'hashes' => $hashes, 'fingerprint' => hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR))];
    }
}
