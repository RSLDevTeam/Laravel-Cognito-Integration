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
        $this->app->bind(UserResolver::class, EloquentUserResolver::class);
        $this->app->bind(AccessPolicy::class, LocalAccessPolicy::class);
        $this->app->bind(AccountLinker::class, AuthenticatedAccountLinker::class);
    }
}
