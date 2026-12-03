<?php

namespace Example\Providers;

use Example\Auth\AuthenticatedAccountLinker;
use Example\Auth\EloquentUserResolver;
use Example\Auth\LocalAccessPolicy;
use Illuminate\Support\ServiceProvider;
use RSL\LaravelCognito\Contracts\AccessPolicy;
use RSL\LaravelCognito\Contracts\AccountLinker;
use RSL\LaravelCognito\Contracts\UserResolver;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Demonstrate an explicitly public home page; other web pages are protected.
        config(['cognito.public_routes' => ['home']]);
        $this->app->bind(UserResolver::class, EloquentUserResolver::class);
        $this->app->bind(AccessPolicy::class, LocalAccessPolicy::class);
        $this->app->bind(AccountLinker::class, AuthenticatedAccountLinker::class);
    }
}
