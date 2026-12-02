<?php

namespace Guestlist\LaravelCognito;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Guestlist\LaravelCognito\Contracts\AccessPolicy;
use Guestlist\LaravelCognito\Contracts\AdminAuthorization;
use Guestlist\LaravelCognito\Contracts\UserResolver;
use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Guestlist\LaravelCognito\Services\CognitoAdminService;
use Guestlist\LaravelCognito\Services\Settings;
use Guestlist\LaravelCognito\Services\SystemClock;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

final class CognitoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cognito.php', 'cognito');
        $this->app->bindIf(ClockInterface::class, SystemClock::class);
        foreach ([UserResolver::class => 'user_resolver', AccessPolicy::class => 'access_policy', AdminAuthorization::class => 'admin.authorization'] as $contract => $key) {
            $this->app->bindIf($contract, function ($app) use ($key, $contract) {
                $class = $app['config']->get('cognito.'.$key);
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

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cognito');
        if (config('cognito.routes.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }
        $this->publishes([__DIR__.'/../config/cognito.php' => config_path('cognito.php')], 'cognito-config');
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/cognito')], 'cognito-views');
        $this->publishes([__DIR__.'/../database/migrations/2026_12_01_000001_create_cognito_identities.php' => database_path('migrations/2026_12_01_000001_create_cognito_identities.php')], 'cognito-migrations');
    }
}
