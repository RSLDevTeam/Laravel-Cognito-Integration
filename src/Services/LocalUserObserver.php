<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use RSL\LaravelCognito\Jobs\SyncUser;
use Throwable;

final class LocalUserObserver
{
    public function created(Model $user): void
    {
        if ($user instanceof Authenticatable && ! app(SyncContext::class)->active()) {
            app(RoleRules::class)->applyLocalDefault($user);
        }
        $this->queue($user, 'registration');
    }

    public function updated(Model $user): void
    {
        $this->queue($user, 'profile');
    }

    public function rolesChanged(object $event): void
    {
        if (app(Settings::class)->get('sync.roles') !== true) {
            return;
        }
        if (get_class($event->model) === app(LocalUsers::class)->modelClass()) {
            $this->queue($event->model, 'roles');
        }
    }

    private function queue(Model $user, string $kind): void
    {
        if (app(SyncContext::class)->active()) {
            return;
        }
        $settings = app(Settings::class);
        if ($settings->get('sync.'.$kind) !== true && ! ($kind === 'profile' && $settings->get('sync.roles') === true)) {
            return;
        }
        if ($settings->get('sync.execution') === 'request') {
            $id = (string) $user->getKey();
            $user->getConnection()->afterCommit(function () use ($id, $kind) {
                try {
                    app(LocalUserSync::class)->sync($id, $kind);
                } catch (Throwable) {
                    // Exception details can contain credentials or remote profile values.
                    Log::warning('Cognito sync during request failed. The local change was retained; no background retry was scheduled.', ['local_user_id' => $id, 'kind' => $kind]);
                }
            });

            return;
        }
        SyncUser::dispatch((string) $user->getKey(), $kind)->onConnection($settings->get('sync.connection'))->onQueue($settings->get('sync.queue'))->afterCommit();
    }
}
