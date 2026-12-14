<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RSL\LaravelCognito\Exceptions\CognitoException;

/** Review connection settings and persist them in the host environment file. */
final class WebsiteSettings
{
    public const RETURN_PATH_FLASH = 'cognito.setup_return_path';

    private ?array $snapshot = null;

    private ?string $snapshotPath = null;

    public function fields(): array
    {
        return [
            'region' => ['AWS region', 'text', ['required', 'string', 'max:64']],
            'pool_id' => ['User pool ID', 'text', ['required', 'string', 'max:128']],
            'domain' => ['Sign-in domain (hostname only)', 'text', ['required', 'string', 'max:253']],
            'client_id' => ['Client ID', 'text', ['required', 'string', 'max:128']],
            'callback_uri' => ['Callback URL', 'url', ['required', 'string', 'max:2048']],
            'logout_uri' => ['Logout URL', 'url', ['required', 'string', 'max:2048']],
            'broker_compatibility' => ['Broker compatibility', 'boolean', ['required', 'boolean']],
            'allow_local_http' => ['Allow HTTP on localhost', 'boolean', ['required', 'boolean']],
            'protect_web_routes' => ['Automatically protect web pages', 'boolean', ['required', 'boolean']],
            'fallback' => ['Fallback path', 'text', ['required', 'string', 'max:2048']],
            'first_login_redirect' => ['First login path (optional)', 'text', ['nullable', 'string', 'max:2048']],
            'public_paths' => ['Public paths (one per line)', 'list', ['present', 'array', 'max:100']],
            'public_routes' => ['Public route names (one per line)', 'list', ['present', 'array', 'max:100']],
            'blocked_roles' => ['Blocked roles (one per line)', 'list', ['present', 'array', 'max:100']],
            'attempt_limit' => ['Simultaneous login attempts', 'number', ['required', 'integer', 'between:1,20']],
            'attempt_lifetime' => ['Login attempt lifetime (seconds)', 'number', ['required', 'integer', 'between:60,900']],
            'clock_skew' => ['Clock tolerance (seconds)', 'number', ['required', 'integer', 'between:0,120']],
            'connect_timeout' => ['Connection timeout (seconds)', 'number', ['required', 'integer', 'between:1,10']],
            'request_timeout' => ['Request timeout (seconds)', 'number', ['required', 'integer', 'between:1,30']],
        ];
    }

    public function path(): string
    {
        return storage_path('app/cognito/settings.enc');
    }

    public function saved(): array
    {
        $path = $this->path();
        if ($this->snapshotPath !== $path) {
            $this->snapshot = null;
            $this->snapshotPath = $path;
        }
        if ($this->snapshot === null) {
            clearstatcache(true, $path);
            if (is_file($this->confirmationPath())) {
                // .env is loaded by Laravel, including when configuration is cached.
                $this->snapshot = [];
                foreach ([...array_keys($this->fields()), 'client_secret'] as $key) {
                    $value = config('cognito.'.$key);
                    if (in_array($key, ['callback_uri', 'logout_uri'], true) && ($value === null || $value === '')) {
                        continue;
                    }
                    $this->snapshot[$key] = $value;
                }
            } else {
                // Keep old installations working until an administrator confirms migration.
                $this->snapshot = is_file($path)
                    ? json_decode(Crypt::decryptString(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR)
                    : [];
            }
        }

        return $this->snapshot;
    }

    public function confirmationPath(): string
    {
        return storage_path('app/cognito/setup.json');
    }

    public function pending(): bool
    {
        $path = $this->confirmationPath();
        $confirmation = is_file($path) ? json_decode(file_get_contents($path), true) : null;

        return ($confirmation['version'] ?? null) !== app(RoleSetup::class)->version();
    }

    public static function canManage(Request $request): bool
    {
        $user = $request->user(config('cognito.guard'));
        $setup = app(RoleSetup::class);
        $highest = $setup->highestRole();
        if ($highest !== null && ! $setup->canManage($user)) {
            return false;
        }
        if (RoleSetup::allowsGuestSetup() && ($user === null || $highest !== null)) {
            return true;
        }

        return $user && Gate::forUser($user)->allows('cognito-manage-settings');
    }

    public function values(): array
    {
        $settings = app(Settings::class);
        $values = [];
        foreach (array_keys($this->fields()) as $key) {
            $values[$key] = $settings->get($key);
        }

        return $values;
    }

    public function save(array $input, #[\SensitiveParameter] ?string $secret, bool $clearSecret = false): void
    {
        $rules = [];
        foreach ($this->fields() as $key => $field) {
            $rules[$key] = $field[2];
            if ($field[1] === 'list') {
                $rules[$key.'.*'] = ['required', 'string', 'max:255', 'not_regex:/,/'];
                if (array_key_exists($key, $input) && $input[$key] === null) {
                    $input[$key] = [];
                } elseif (is_string($input[$key] ?? null)) {
                    $input[$key] = preg_split('/\R/', trim($input[$key]), -1, PREG_SPLIT_NO_EMPTY);
                    $input[$key] = array_values(array_filter(array_map('trim', $input[$key]), fn ($value) => $value !== ''));
                }
            }
        }
        $values = Validator::make($input, $rules)->validate();
        foreach ($this->fields() as $key => $field) {
            if ($field[1] === 'number') {
                $values[$key] = (int) $values[$key];
            } elseif ($field[1] === 'boolean') {
                $values[$key] = (bool) $values[$key];
            }
        }
        // Validate the complete proposed connection without mutating live configuration.
        $candidate = new Settings(new Repository(['cognito' => $values]), false);
        try {
            $candidate->issuer();
            $candidate->domain();
            $candidate->clientId();
            $candidate->uri('callback_uri');
            $candidate->uri('logout_uri');
        } catch (CognitoException) {
            throw ValidationException::withMessages(['connection' => 'Check the region, matching pool ID, hostname, client ID and HTTPS callback/logout URLs.']);
        }
        if ($secret !== null && $secret !== '' && ($clearSecret || strlen($secret) > 4096 || preg_match('/[\x00-\x20]/', $secret))) {
            throw ValidationException::withMessages(['client_secret' => 'Enter a valid client secret, or choose removal, without combining both.']);
        }
        foreach (['fallback', 'first_login_redirect'] as $key) {
            $path = $values[$key] ?? null;
            if ($path !== null && app(SafeRedirect::class)->local($path, '') !== $path) {
                throw ValidationException::withMessages([$key => 'Enter a local path without an external host, encoded slashes or control characters.']);
            }
        }
        $values['client_secret'] = $clearSecret ? null : (($secret !== null && $secret !== '') ? $secret : app(Settings::class)->get('client_secret'));
        app(EnvironmentSettings::class)->save($values);
        $files = new Filesystem;
        $files->ensureDirectoryExists(dirname($this->confirmationPath()), 0700);
        $files->replace($this->confirmationPath(), json_encode(['version' => app(RoleSetup::class)->version()], JSON_THROW_ON_ERROR), 0600);
        $files->delete($this->path());
        foreach ($values as $key => $value) {
            config(['cognito.'.$key => $value]);
        }
        $this->snapshotPath = $this->path();
        $this->snapshot = $values;
    }
}
