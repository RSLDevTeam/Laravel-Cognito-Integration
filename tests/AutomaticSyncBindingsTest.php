<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Queue;
use RSL\LaravelCognito\Jobs\SyncUser;

final class AutomaticSyncBindingsTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set(['auth.providers.users.model' => FeatureUser::class, 'cognito.sync.registration' => true]);
    }

    public function test_enabled_sync_observes_the_inferred_host_model(): void
    {
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        Queue::fake();
        $user = FeatureUser::create(['name' => 'Registered', 'email' => 'registered@example.test', 'password' => 'local-password']);
        $this->assertNull(config('cognito.provisioning.model'));
        Queue::assertPushed(SyncUser::class, fn ($job) => $job->userId === (string) $user->id && $job->kind === 'registration');
    }
}
