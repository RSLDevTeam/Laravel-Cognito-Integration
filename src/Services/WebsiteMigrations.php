<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Database\Migrations\Migrator;

final class WebsiteMigrations
{
    public function __construct(private Migrator $migrator) {}

    public function plan(): array
    {
        $files = $this->migrator->getMigrationFiles(array_merge($this->migrator->paths(), [database_path('migrations')]));
        $ran = $this->migrator->repositoryExists() ? $this->migrator->getRepository()->getRan() : [];
        $pending = array_diff_key($files, array_flip($ran));
        $hashes = array_map(fn ($file) => hash_file('sha256', $file), $pending);

        return ['files' => $pending, 'hashes' => $hashes, 'fingerprint' => hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR))];
    }
}
