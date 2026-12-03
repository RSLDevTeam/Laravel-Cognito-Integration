<?php

namespace RSL\LaravelCognito\Auth;

use Illuminate\Support\Facades\DB;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\SyncContext;

/** Only local-to-Cognito sync has this execution scope. General admin/password actions stay denied. */
final class SyncAdminAuthorization implements AdminAuthorization
{
    public function __construct(private Settings $settings, private SyncContext $context) {}

    public function authorize(string $action, string $username): void
    {
        $registration = $this->settings->get('sync.registration') === true;
        $writes = $registration || $this->settings->get('sync.profile') === true || $this->settings->get('sync.roles') === true;
        $allowed = match ($action) {
            'read', 'list', 'update' => $writes,
            'create' => $registration,
            default => false,
        };
        if ($this->context->outboundUserId() === null || ! $allowed) {
            throw new CognitoException('permission_denied');
        }
    }

    public function audit(string $action, string $username, array $context): void
    {
        $this->authorize($action, $username);
        DB::table('cognito_sync_audits')->insert([
            'local_user_id' => $this->context->outboundUserId(),
            'action' => $action, 'username' => $username,
            // Store attribute names only, never values, credentials or passwords.
            'attributes' => json_encode(array_values($context['attributes'] ?? []), JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
