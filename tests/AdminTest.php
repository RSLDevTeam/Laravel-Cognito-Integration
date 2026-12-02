<?php

namespace Guestlist\LaravelCognito\Tests;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Guestlist\LaravelCognito\Contracts\AdminAuthorization;
use Guestlist\LaravelCognito\Exceptions\CognitoException;
use Guestlist\LaravelCognito\Services\CognitoAdminService;
use Guestlist\LaravelCognito\Services\Settings;
use PHPUnit\Framework\Attributes\DataProvider;

final class AdminTest extends TestCase
{
    private array $commands = [];

    private function service(array $responses, ?AdminAuthorization $authorization = null): CognitoAdminService
    {
        config(['cognito.admin.enabled' => true]);
        $handler = new MockHandler;
        foreach ($responses as $response) {
            $handler->append($response instanceof \Throwable ? $response : new Result($response));
        }
        $client = new CognitoIdentityProviderClient(['version' => 'latest', 'region' => 'eu-west-2', 'credentials' => ['key' => 'test', 'secret' => 'test'], 'retries' => 0, 'handler' => function ($command, $request) use ($handler) {
            $this->commands[] = $command;

            return $handler($command, $request);
        }]);
        $authorization ??= new class implements AdminAuthorization
        {
            public function authorize(string $action, string $username): void {}

            public function audit(string $action, string $username, array $context): void {}
        };

        return new CognitoAdminService($client, $this->app->make(Settings::class), $authorization);
    }

    private function remote(string $username = 'remote', string $email = 'user@example.test'): array
    {
        return ['Username' => $username, 'Enabled' => true, 'UserAttributes' => [['Name' => 'email', 'Value' => $email], ['Name' => 'sub', 'Value' => 'subject']]];
    }

    public function test_paginated_email_lookup_preserves_matches_and_escapes_filter(): void
    {
        $email = '"quote\""@example.test';
        $service = $this->service([['Users' => [$this->remote('first')], 'PaginationToken' => 'next'], ['Users' => [$this->remote('second')]]]);
        $users = $service->byEmail($email);
        $this->assertCount(2, $users);
        $this->assertSame('next', $this->commands[1]['PaginationToken']);
        $this->assertSame('email = "\\"quote\\\\\\"\\"@example.test"', $this->commands[0]['Filter']);
    }

    #[DataProvider('awsFailures')]
    public function test_outage_is_not_not_found(string $code, string $reason): void
    {
        $error = new AwsException('sensitive provider message', new Command('AdminGetUser'), ['code' => $code]);
        $service = $this->service([$error]);
        if ($reason === 'not_found') {
            $this->assertNull($service->get('remote'));

            return;
        }
        try {
            $service->get('remote');
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('sensitive', (string) $e);
            $this->assertNull($e->getPrevious());
        }
    }

    public static function awsFailures(): array
    {
        return [['UserNotFoundException', 'not_found'], ['AccessDeniedException', 'permission_denied'], ['TooManyRequestsException', 'throttled'], ['InternalErrorException', 'temporary_failure'], ['AliasExistsException', 'validation_conflict']];
    }

    public function test_ambiguous_email_is_never_preferred_heuristically(): void
    {
        $service = $this->service([$this->remote(), ['Users' => [$this->remote(), $this->remote('other')]]]);
        $this->expectExceptionMessage('ambiguous_identity');
        $service->usernameOrEmail('remote', 'user@example.test');
    }

    public function test_username_owned_by_different_email_is_rejected(): void
    {
        $service = $this->service([$this->remote(), ['Users' => []]]);
        $this->expectExceptionMessage('identity_collision');
        $service->usernameOrEmail('remote', 'different@example.test');
    }

    public function test_username_and_email_conflict_is_rejected(): void
    {
        $service = $this->service([$this->remote(), ['Users' => [$this->remote('other')]]]);
        $this->expectExceptionMessage('identity_collision');
        $service->usernameOrEmail('remote', 'user@example.test');
    }

    public function test_lookup_and_linking_have_no_write_or_password_side_effect(): void
    {
        $service = $this->service([$this->remote(), ['Users' => [$this->remote()]]]);
        $this->assertSame('remote', $service->usernameOrEmail('remote', 'user@example.test')->username);
        $this->assertSame(['AdminGetUser', 'ListUsers'], array_map(fn ($c) => $c->getName(), $this->commands));
    }

    public function test_admin_disabled_and_feature_guards_require_no_network(): void
    {
        $service = $this->service([]);
        config(['cognito.admin.enabled' => false]);
        try {
            $service->get('remote');
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('admin_disabled', $e->reason);
        }
        config(['cognito.admin.enabled' => true]);
        try {
            $service->deleteIdentity('remote');
            $this->fail();
        } catch (CognitoException $e) {
            $this->assertSame('admin_feature_disabled', $e->reason);
        }
        $this->assertSame([], $this->commands);
    }

    public function test_host_authorization_denies_writes_before_network(): void
    {
        config(['cognito.admin.features.delete_identity' => true]);
        $authorization = new class implements AdminAuthorization
        {
            public function authorize(string $action, string $username): void
            {
                throw new CognitoException('host_denied');
            }

            public function audit(string $action, string $username, array $context): void
            {
                throw new \LogicException;
            }
        };
        $service = $this->service([], $authorization);
        $this->expectExceptionMessage('host_denied');
        try {
            $service->deleteIdentity('remote');
        } finally {
            $this->assertSame([], $this->commands);
        }
    }

    public function test_update_is_allowlisted_and_changed_email_clears_verification(): void
    {
        config(['cognito.admin.features.update' => true, 'cognito.admin.update_attributes' => ['email', 'name']]);
        $service = $this->service([$this->remote(), ['Users' => []], []]);
        $service->update('remote', ['email' => 'new@example.test']);
        $this->assertSame([['Name' => 'email', 'Value' => 'new@example.test'], ['Name' => 'email_verified', 'Value' => 'false']], $this->commands[2]['UserAttributes']);
        $this->assertSame('remote', $this->commands[2]['Username']);
        $this->assertSame(['AdminGetUser', 'ListUsers', 'AdminUpdateUserAttributes'], array_map(fn ($c) => $c->getName(), $this->commands));
    }

    public function test_no_auto_verification_or_other_app_role_writes(): void
    {
        config(['cognito.admin.features.update' => true, 'cognito.admin.update_attributes' => ['name', 'email_verified']]);
        $service = $this->service([]);
        foreach ([['email_verified' => 'true'], ['custom:guestlist_role' => 'administrator'], ['name' => true]] as $attributes) {
            try {
                $service->update('remote', $attributes);
                $this->fail();
            } catch (CognitoException $e) {
                $this->assertSame('attribute_not_allowed', $e->reason);
            }
        }
        $this->assertSame([], $this->commands);
    }

    public function test_manual_verification_rechecks_subject_and_current_email(): void
    {
        config(['cognito.admin.features.verify_email' => true]);
        $service = $this->service([$this->remote()]);
        $this->expectExceptionMessage('identity_changed');
        $service->verifyEmail('remote', 'wrong', 'user@example.test');
    }

    public function test_successful_manual_verification_audit_failure_is_partial_failure(): void
    {
        config(['cognito.admin.features.verify_email' => true]);
        $authorization = new class implements AdminAuthorization
        {
            public function authorize(string $action, string $username): void {}

            public function audit(string $action, string $username, array $context): void
            {
                throw new \RuntimeException('audit unavailable');
            }
        };
        $service = $this->service([$this->remote(), []], $authorization);
        $this->expectExceptionMessage('remote_success_audit_failed');
        try {
            $service->verifyEmail('remote', 'subject', 'user@example.test');
        } finally {
            $this->assertCount(2, $this->commands);
        }
    }

    public function test_password_failure_propagates(): void
    {
        config(['cognito.admin.features.set_password' => true]);
        $service = $this->service([$this->remote(), new AwsException('failure', new Command('AdminSetUserPassword'), ['code' => 'InvalidPasswordException'])]);
        $this->expectExceptionMessage('validation_conflict');
        $service->setPermanentPassword('remote', 'invalid');
    }

    public function test_tri_state_email_verification(): void
    {
        $remote = $this->remote();
        $verified = $remote;
        $verified['UserAttributes'][] = ['Name' => 'email_verified', 'Value' => 'true'];
        $unverified = $remote;
        $unverified['UserAttributes'][] = ['Name' => 'email_verified', 'Value' => 'false'];
        $service = $this->service([$verified, $unverified, $remote]);
        $this->assertTrue($service->emailVerificationStatus('remote'));
        $this->assertFalse($service->emailVerificationStatus('remote'));
        $this->assertNull($service->emailVerificationStatus('remote'));
    }

    public function test_alias_cannot_bypass_immutable_username_authorization(): void
    {
        $service = $this->service([$this->remote('immutable-remote')]);
        $this->expectExceptionMessage('immutable_username_required');
        $service->get('email-alias@example.test');
    }

    public function test_explicit_create_never_sets_verification_or_permanent_password(): void
    {
        config(['cognito.admin.features.create' => true, 'cognito.admin.create_attributes' => ['email', 'name']]);
        $missing = new AwsException('missing', new Command('AdminGetUser'), ['code' => 'UserNotFoundException']);
        $service = $this->service([$missing, ['Users' => []], ['User' => $this->remote()]]);
        $user = $service->create('remote', ['email' => 'user@example.test', 'name' => 'Example']);
        $this->assertSame('remote', $user->username);
        $command = $this->commands[2];
        $this->assertSame('AdminCreateUser', $command->getName());
        $this->assertSame('SUPPRESS', $command['MessageAction']);
        $this->assertSame(['email', 'name'], array_column($command['UserAttributes'], 'Name'));
        $this->assertFalse(isset($command['TemporaryPassword']));
    }

    public function test_attribute_deletion_confirmation_and_global_delete_are_explicit(): void
    {
        config(['cognito.admin.features.delete_attributes' => true, 'cognito.admin.features.confirm_signup' => true, 'cognito.admin.features.delete_identity' => true, 'cognito.admin.delete_attributes' => ['nickname']]);
        $service = $this->service([$this->remote(), [], $this->remote(), [], $this->remote(), []]);
        $service->deleteAttributes('remote', ['nickname']);
        $service->confirmSignup('remote');
        $service->deleteIdentity('remote');
        $this->assertSame(['AdminGetUser', 'AdminDeleteUserAttributes', 'AdminGetUser', 'AdminConfirmSignUp', 'AdminGetUser', 'AdminDeleteUser'], array_map(fn ($c) => $c->getName(), $this->commands));
        $this->assertSame(['nickname'], $this->commands[1]['UserAttributeNames']);
    }
}
