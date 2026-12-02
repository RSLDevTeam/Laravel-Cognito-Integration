<?php

namespace RSL\LaravelCognito\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;
use RSL\LaravelCognito\Services\Settings;

final class MigrationSignature
{
    public function __construct(private Settings $settings, private ClockInterface $clock) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $secret = $this->settings->get('migration.secret');
        $timestamp = $request->header('X-Cognito-Migrate-Timestamp');
        $signature = $request->header('X-Cognito-Migrate-Signature');
        if ($this->settings->get('migration.enabled') !== true) {
            abort(404);
        }
        if (! is_string($secret) || strlen($secret) < 32) {
            return response()->json(['error' => 'migration_unavailable'], 503);
        }
        if (strlen($request->getContent()) > 16384 || ! is_string($timestamp) || ! preg_match('/^[0-9]{10}$/D', $timestamp) || abs($this->clock->now()->getTimestamp() - (int) $timestamp) > 300 || ! is_string($signature) || ! preg_match('/^[a-f0-9]{64}$/D', $signature) || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $signature)) {
            return response()->json(['error' => 'invalid_migration_authentication'], 401);
        }

        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
