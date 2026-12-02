<?php

namespace RSL\LaravelCognito;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Auth\EloquentAccessPolicy;
use RSL\LaravelCognito\Auth\EloquentUserResolver;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Http\Middleware\RequireCognito;
use RSL\LaravelCognito\Services\CognitoAdminService;
use RSL\LaravelCognito\Services\LocalUserObserver;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;
use RSL\LaravelCognito\Services\SystemClock;
use Spatie\Permission\Events\RoleAttached;
use Spatie\Permission\Events\RoleDetached;

final class CognitoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(SyncContext::class);
        $this->mergeConfigFrom(__DIR__.'/../config/cognito.php', 'cognito');
        if (! ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached())) {
            $this->app['config']->set('cognito', $this->withDefaults(
                require __DIR__.'/../config/defaults.php',
                $this->app['config']->get('cognito', [])
            ));
        }
        $this->app->bindIf(ClockInterface::class, SystemClock::class);
        foreach ([UserResolver::class => ['user_resolver', EloquentUserResolver::class], AccessPolicy::class => ['access_policy', EloquentAccessPolicy::class], AdminAuthorization::class => ['admin.authorization', null]] as $contract => [$key, $default]) {
            $this->app->bindIf($contract, function ($app) use ($key, $contract, $default) {
                $class = $app['config']->get('cognito.'.$key) ?? $default;
                if (! is_string($class) || ! is_a($class, $contract, true)) {
                    throw new CognitoException('missing_binding_'.$key);
                }

                return $app->make($class);
            });
        }
        // SDK is constructed only when administration is explicitly resolved, never during login.
        $this->app->bind(CognitoAdminService::class, function ($app) {
            $settings = $app->make(Settings::class);
            if ($settings->get('admin.enabled') !== true) {
                throw new CognitoException('admin_disabled');
            }
            $settings->issuer();

            return new CognitoAdminService(new CognitoIdentityProviderClient(['region' => $settings->get('region'), 'version' => 'latest', 'http' => ['connect_timeout' => 3, 'timeout' => 10], 'retries' => 0]), $settings, $app->make(AdminAuthorization::class));
        });
    }

    /** Merge partial option groups without merging role/public-route lists by index. */
    private function withDefaults(array $defaults, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && $value !== [] && isset($defaults[$key]) && is_array($defaults[$key]) && ! array_is_list($value) && ! array_is_list($defaults[$key])) {
                $value = $this->withDefaults($defaults[$key], $value);
            }
            $defaults[$key] = $value;
        }

        return $defaults;
    }

    public function boot(): void
    {
        $this->app['router']->aliasMiddleware('cognito', RequireCognito::class);
        RateLimiter::for('cognito-migration', fn ($request) => Limit::perMinute((int) config('cognito.migration.requests_per_minute', 30))->by($request->ip()));
        RateLimiter::for('cognito-password', fn ($request) => Limit::perMinute((int) config('cognito.password.requests_per_minute', 5))->by((string) ($request->user(config('cognito.guard'))?->getAuthIdentifier() ?? $request->ip())));
        if (config('cognito.sync.roles')) {
            config(['permission.events_enabled' => true]);
        }
        foreach ([RoleAttached::class, RoleDetached::class] as $event) {
            $this->app['events']->listen($event, [LocalUserObserver::class, 'rolesChanged']);
        }
        if (config('cognito.provisioning.load_migrations')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
        $model = config('cognito.provisioning.model');
        if ($model === null && (config('cognito.sync.registration') || config('cognito.sync.profile') || config('cognito.sync.roles'))) {
            $model = $this->app->make(LocalUsers::class)->modelClass();
        }
        if (is_string($model) && is_subclass_of($model, Model::class)) {
            $model::observe(LocalUserObserver::class);
        }
        if (config('cognito.migration.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/migration.php');
        }
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cognito');
        if (config('cognito.routes.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }
        $this->publishes([__DIR__.'/../config/cognito.php' => config_path('cognito.php')], 'cognito-config');
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/cognito')], 'cognito-views');
        $this->publishes([__DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php' => database_path('migrations/2026_12_01_000001_create_cognito_identities.php')], 'cognito-migrations');
    }
}
