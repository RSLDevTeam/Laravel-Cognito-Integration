<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class Settings
{
    public function __construct(private Repository $config, private bool $useSaved = true) {}

    public function get(string $key, mixed $default = null): mixed
    {
        if ($this->useSaved) {
            if (in_array($key, ['callback_uri', 'logout_uri'], true) && RoleSetup::allowsGuestSetup()) {
                $url = app(RoleSetup::class)->saved()['local_urls'][$key] ?? null;
                if (is_string($url)) {
                    return $url;
                }
            }
            $saved = app(WebsiteSettings::class)->saved();
            if (array_key_exists($key, $saved)) {
                return $saved[$key];
            }
        } else {
            return $this->config->get('cognito.'.$key, $default);
        }
        if (in_array($key, ['region', 'pool_id', 'sync.registration', 'sync.profile', 'sync.roles', 'sync.role_attribute', 'sync.execution', 'admin.enabled', 'admin.features.create', 'admin.features.update', 'admin.create_attributes', 'admin.update_attributes'], true)) {
            $overrides = app(SyncSetup::class)->overrides();
            if (array_key_exists($key, $overrides)) {
                return $overrides[$key];
            }
        }
        if (in_array($key, ['roles.enabled', 'roles.map', 'roles.create_mapped', 'roles.claim', 'roles.default', 'roles.sync_exclusions'], true)) {
            $saved = app(RoleSetup::class)->saved();
            if ($saved !== null) {
                return match ($key) {
                    'roles.map' => $saved['map'] ?? $this->config->get('cognito.roles.map', $default),
                    'roles.enabled' => isset($saved['default_role']) ? true : (isset($saved['map']) ? $saved['map'] !== [] : $this->config->get('cognito.roles.enabled', $default)),
                    'roles.create_mapped' => isset($saved['map']) ? false : $this->config->get('cognito.roles.create_mapped', $default),
                    'roles.claim' => $saved['role_claim'] ?? $this->config->get('cognito.roles.claim', $default),
                    'roles.default' => $saved['default_role'] ?? $default,
                    'roles.sync_exclusions' => isset($saved['map']) ? ($saved['role_sync_exclusions'] ?? []) : $this->config->get('cognito.roles.sync_exclusions', $default),
                };
            }
        }

        $configured = $this->config->get('cognito.'.$key, $default);
        if ($configured !== null && $configured !== '') {
            return $configured;
        }

        $route = match ($key) {
            'callback_uri' => 'callback',
            'logout_uri' => 'signed-out',
            default => null,
        };
        $appUrl = $this->config->get('app.url');
        if ($route !== null && is_string($appUrl) && $appUrl !== '') {
            $name = $this->config->get('cognito.routes.name_prefix', 'cognito.').$route;
            if (Route::has($name)) {
                return rtrim($appUrl, '/').route($name, [], false);
            }
        }

        return $configured;
    }

    public function integer(string $key, int $min, int $max): int
    {
        $value = $this->get($key);
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new CognitoException('invalid_configuration');
        }

        return $value;
    }

    public function clientId(): string
    {
        $value = $this->get('client_id');
        if (! is_string($value) || ! preg_match('/^[a-zA-Z0-9]{1,128}$/D', $value)) {
            throw new CognitoException('invalid_configuration');
        }

        return $value;
    }

    public function issuer(): string
    {
        $region = $this->get('region');
        $pool = $this->get('pool_id');
        // Commercial and China partitions only. GovCloud/isolated partitions are unsupported.
        if (! is_string($region) || str_starts_with($region, 'us-gov-') || str_starts_with($region, 'us-iso') || ! preg_match('/^(?:us|eu|ap|sa|ca|me|af|il|mx|cn)-(?:[a-z]+-)?[a-z]+-\d$/D', $region)
            || ! is_string($pool) || ! preg_match('/^'.preg_quote($region, '/').'_[a-zA-Z0-9]{1,64}$/D', $pool)) {
            throw new CognitoException('invalid_configuration');
        }

        return 'https://cognito-idp.'.$region.'.'.(str_starts_with($region, 'cn-') ? 'amazonaws.com.cn' : 'amazonaws.com').'/'.$pool;
    }

    public function domain(): string
    {
        $host = $this->get('domain');
        if (! is_string($host) || strlen($host) > 253 || ! str_contains($host, '.') || ! preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$/D', $host)) {
            throw new CognitoException('invalid_configuration');
        }

        return 'https://'.strtolower($host);
    }

    public function uri(string $key): string
    {
        $uri = $this->get($key);
        $parts = is_string($uri) ? parse_url($uri) : false;
        if (! $parts || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])
            || ! isset($parts['host']) || preg_match('/[\x00-\x20\\\\]/', $uri)
            || ! (($parts['scheme'] ?? '') === 'https' || ($this->get('allow_local_http') === true && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1'], true)))) {
            throw new CognitoException('invalid_configuration');
        }

        return $uri;
    }
}
