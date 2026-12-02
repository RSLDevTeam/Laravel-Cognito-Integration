<?php

namespace Example\Providers;

use Example\Auth\AuthenticatedAccountLinker;
use Example\Auth\EloquentUserResolver;
use Example\Auth\LocalAccessPolicy;
use Guestlist\LaravelCognito\Contracts\AccessPolicy;
use Guestlist\LaravelCognito\Contracts\AccountLinker;
use Guestlist\LaravelCognito\Contracts\UserResolver;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UserResolver::class, EloquentUserResolver::class);
        $this->app->bind(AccessPolicy::class, LocalAccessPolicy::class);
        $this->app->bind(AccountLinker::class, AuthenticatedAccountLinker::class);
    }
}
