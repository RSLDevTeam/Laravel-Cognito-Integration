<?php

namespace RSL\LaravelCognito\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\LocalUserSync;

/** Only a local identifier is queued. No passwords, tokens or attribute snapshots. */
final class SyncUser implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public string $userId, public string $kind) {}

    public function backoff(): array
    {
        return [10, 60, 180, 600];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('cognito-user:'.$this->userId))->shared()->releaseAfter(10)->expireAfter(120)];
    }

    public function handle(LocalUserSync $sync): void
    {
        try {
            $sync->sync($this->userId, $this->kind);
        } catch (CognitoException $e) {
            if (in_array($e->reason, ['throttled', 'temporary_failure'], true)) {
                throw $e;
            }
            // Do not repeat permanent denials, collisions or already-successful audited writes.
            $this->fail($e);
        }
    }
}
