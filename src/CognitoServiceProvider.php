<?php

namespace RSL\LaravelCognito;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Auth\EloquentAccessPolicy;
use RSL\LaravelCognito\Auth\EloquentUserResolver;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;
use RSL\LaravelCognito\Auth\SyncAdminAuthorization;
use RSL\LaravelCognito\Console\SetupCommand;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Contracts\UserResolver;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Http\Middleware\ProtectWebRoutes;
use RSL\LaravelCognito\Http\Middleware\RequireCognito;
use RSL\LaravelCognito\Services\CognitoAdminService;
use RSL\LaravelCognito\Services\LocalUserObserver;
use RSL\LaravelCognito\Services\LocalUsers;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;
use RSL\LaravelCognito\Services\SyncSetup;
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
                $settings = $app->make(Settings::class);
                if ($contract === AdminAuthorization::class && $class === null && ($settings->get('sync.registration') || $settings->get('sync.profile') || $settings->get('sync.roles'))) {
                    $class = SyncAdminAuthorization::class;
                }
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

            $options = ['region' => $settings->get('region'), 'version' => 'latest', 'http' => ['connect_timeout' => 3, 'timeout' => 10], 'retries' => 0];
            $credentials = $app->make(SyncSetup::class)->credentials();
            if ($credentials !== null) {
                $options['credentials'] = $credentials;
            }

            return new CognitoAdminService(new CognitoIdentityProviderClient($options), $settings, $app->make(AdminAuthorization::class));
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
        if ($this->app->runningInConsole()) {
            $this->commands([SetupCommand::class]);
            $this->app['events']->listen(CommandFinished::class, function (CommandFinished $event) {
                if ($event->command === 'package:discover' && $event->exitCode === 0
                    && config('cognito.routes.enabled') && config('cognito.roles.adapter') === SpatieRoleAdapter::class
                    && ! config('permission.teams')) {
                    $code = $this->app->make(RoleSetupLink::class)->ensureForVersion($this->app->make(RoleSetup::class)->version());
                    if ($code !== null) {
                        $event->output->writeln('<info>Cognito role setup: '.route(config('cognito.routes.name_prefix').'setup').'</info>');
                        $event->output->writeln('<info>Installer code: '.$code.'</info>');
                        $event->output->writeln('Keep this code private. It stops working when the role mapping is saved.');
                    }
                }
            });
        }
        $this->app['router']->aliasMiddleware('cognito', RequireCognito::class);
        $this->app['router']->pushMiddlewareToGroup('web', ProtectWebRoutes::class);
        // Keep registration after the host kernel applies its middleware groups,
        // including applications bootstrapped from cached routes or Artisan.
        $this->callAfterResolving(HttpKernelContract::class, function ($kernel) {
            if ($kernel instanceof HttpKernel) {
                $kernel->appendMiddlewareToGroup('web', ProtectWebRoutes::class);
                $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, ProtectWebRoutes::class);
            }
        });
        RateLimiter::for('cognito-migration', fn ($request) => Limit::perMinute((int) config('cognito.migration.requests_per_minute', 30))->by($request->ip()));
        RateLimiter::for('cognito-installer', fn ($request) => Limit::perMinute(5)->by((string) $request->ip()));
        RateLimiter::for('cognito-password', fn ($request) => Limit::perMinute((int) config('cognito.password.requests_per_minute', 5))->by((string) ($request->user(config('cognito.guard'))?->getAuthIdentifier() ?? $request->ip())));
        $settings = $this->app->make(Settings::class);
        $syncEnabled = $settings->get('sync.registration') || $settings->get('sync.profile') || $settings->get('sync.roles');
        if ($settings->get('sync.roles')) {
            config(['permission.events_enabled' => true]);
        }
        foreach ([RoleAttached::class, RoleDetached::class] as $event) {
            $this->app['events']->listen($event, [LocalUserObserver::class, 'rolesChanged']);
        }
        if ($syncEnabled || config('cognito.provisioning.load_migrations')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations/sync');
        }
        if (config('cognito.provisioning.load_migrations')) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
        $model = config('cognito.provisioning.model');
        if ($model === null && $syncEnabled) {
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
        $this->publishes([__DIR__.'/../database/seeders/RoleSeeder.php' => database_path('seeders/RoleSeeder.php')], 'cognito-seeders');
        $this->publishes([__DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php' => database_path('migrations/2026_12_01_000001_create_cognito_identities.php')], 'cognito-migrations');
    }
}
