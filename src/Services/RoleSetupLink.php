<?php

namespace RSL\LaravelCognito\Services;

use Closure;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;

final class RoleSetupLink
{
    public const SESSION_KEY = 'cognito.role_setup_grant';

    private function path(): string
    {
        return storage_path('app/cognito/setup-link.json');
    }

    public function privateLinkPath(): string
    {
        return storage_path('app/cognito/setup-link.txt');
    }

    public function issuePrivate(): void
    {
        $this->synchronized(fn () => $this->writePrivateLink($this->mint()));
    }

    /** Preserve live sessions, renew unfinished setup, and reopen only for new releases. */
    public function ensureForVersion(string $version): ?string
    {
        return $this->synchronized(function () use ($version) {
            $marker = $this->installationPath();
            $previous = $this->installation();
            if (($previous['version'] ?? null) === $version) {
                $this->renewExpiredUnderLock();

                return null;
            }
            $code = strtoupper(bin2hex(random_bytes(10)));
            $this->writePrivateLink($this->mint());
            (new Filesystem)->replace($marker, json_encode(['version' => $version, 'code_hash' => hash('sha256', $code), 'mapping_hash' => $this->mappingHash()], JSON_THROW_ON_ERROR), 0600);

            return implode('-', str_split($code, 5));
        });
    }

    private function installationPath(): string
    {
        return storage_path('app/cognito/setup-installation.json');
    }

    private function installation(): array
    {
        $path = $this->installationPath();
        clearstatcache(true, $path);

        return is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function installerPending(): bool
    {
        $installation = $this->installation();

        return is_string($installation['code_hash'] ?? null) && ($installation['mapping_hash'] ?? null) === $this->mappingHash();
    }

    public function claimInstallerCode(mixed $code): ?string
    {
        return $this->synchronized(function () use ($code) {
            if (! is_string($code) || strlen($code) > 64 || ! $this->installerPending()) {
                return null;
            }
            $normalized = strtoupper(str_replace(['-', ' '], '', trim($code)));
            if (! hash_equals($this->installation()['code_hash'], hash('sha256', $normalized))) {
                return null;
            }

            return $this->redeem($this->mint());
        });
    }

    /** Web requests renew only existing expired setup; completed setup stays closed. */
    public function renewExpired(): void
    {
        clearstatcache(true, $this->path());
        if (! is_file($this->path())) {
            return;
        }
        $this->synchronized(fn () => $this->renewExpiredUnderLock());
    }

    private function renewExpiredUnderLock(): void
    {
        $state = $this->rawState();
        if ($state === []) {
            return;
        }
        // Saving a mapping ends renewal even if a process stopped before cleanup.
        if (($state['mapping_hash'] ?? null) !== $this->mappingHash()) {
            $this->revoke();

            return;
        }
        if (($state['expires_at'] ?? PHP_INT_MAX) <= now()->getTimestamp()) {
            $this->writePrivateLink($this->mint());
        }
    }

    /** Serialize issuance and all setup actions, including saving and revocation. */
    public function synchronized(Closure $callback): mixed
    {
        (new Filesystem)->ensureDirectoryExists(dirname($this->path()), 0700);
        $lock = fopen($this->path().'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the role setup lock.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot acquire the role setup lock.');
            }

            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function issue(): string
    {
        return $this->synchronized(fn () => $this->mint());
    }

    private function mint(): string
    {
        (new Filesystem)->delete($this->privateLinkPath());
        $token = bin2hex(random_bytes(32));
        $this->write(['token_hash' => hash('sha256', $token), 'grant_hash' => null, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'mapping_hash' => $this->mappingHash()]);

        return $token;
    }

    private function writePrivateLink(string $token): void
    {
        $url = route(config('cognito.routes.name_prefix').'role-setup', ['setup_token' => $token]);
        (new Filesystem)->replace($this->privateLinkPath(), $url.PHP_EOL, 0600);
    }

    /** Called under synchronized(): the URL is exchanged once for a browser grant. */
    public function redeem(mixed $token): ?string
    {
        $state = $this->state();
        if (! is_string($token) || strlen($token) !== 64 || ! is_string($state['token_hash'] ?? null)
            || ! hash_equals($state['token_hash'], hash('sha256', $token))) {
            return null;
        }
        $grant = bin2hex(random_bytes(32));
        $state['token_hash'] = null;
        $state['grant_hash'] = hash('sha256', $grant);
        $this->write($state);
        (new Filesystem)->delete($this->privateLinkPath());

        return $grant;
    }

    public function allows(mixed $grant): bool
    {
        $state = $this->state();

        return is_string($grant) && strlen($grant) === 64 && is_string($state['grant_hash'] ?? null)
            && hash_equals($state['grant_hash'], hash('sha256', $grant));
    }

    /** Called under synchronized() after the role mapping was successfully saved. */
    public function revoke(): void
    {
        (new Filesystem)->delete([$this->path(), $this->privateLinkPath()]);
        $installation = $this->installation();
        if (isset($installation['code_hash'])) {
            unset($installation['code_hash'], $installation['mapping_hash']);
            (new Filesystem)->replace($this->installationPath(), json_encode($installation, JSON_THROW_ON_ERROR), 0600);
        }
    }

    private function rawState(): array
    {
        clearstatcache(true, $this->path());
        if (! is_file($this->path())) {
            return [];
        }

        return json_decode(file_get_contents($this->path()), true, 512, JSON_THROW_ON_ERROR);
    }

    private function state(): array
    {
        $state = $this->rawState();

        // A committed mapping also revokes access if the process stops before cleanup.
        return ($state['expires_at'] ?? 0) > now()->getTimestamp() && ($state['mapping_hash'] ?? null) === $this->mappingHash() ? $state : [];
    }

    private function mappingHash(): ?string
    {
        $path = app(RoleSetup::class)->path();
        clearstatcache(true, $path);

        return is_file($path) ? hash_file('sha256', $path) : null;
    }

    private function write(array $state): void
    {
        (new Filesystem)->replace($this->path(), json_encode($state, JSON_THROW_ON_ERROR), 0600);
    }
}
