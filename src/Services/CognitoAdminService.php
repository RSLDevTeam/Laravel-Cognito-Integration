<?php

namespace RSL\LaravelCognito\Services;

use Aws\CognitoIdentityProvider\CognitoIdentityProviderClient;
use Aws\Exception\AwsException;
use RSL\LaravelCognito\Contracts\AdminAuthorization;
use RSL\LaravelCognito\Data\RemoteUser;
use RSL\LaravelCognito\Exceptions\CognitoException;

final class CognitoAdminService
{
    public function __construct(private CognitoIdentityProviderClient $client, private Settings $settings, private AdminAuthorization $authorization) {}

    private function enabled(): void
    {
        if ($this->settings->get('admin.enabled') !== true) {
            throw new CognitoException('admin_disabled');
        }
    }

    private function call(string $method, #[\SensitiveParameter] array $args): array
    {
        $this->enabled();
        try {
            return $this->client->{$method}(['UserPoolId' => $this->settings->get('pool_id')] + $args)->toArray();
        } catch (AwsException $e) {
            throw new CognitoException(match ($e->getAwsErrorCode()) {
                'UserNotFoundException' => 'not_found',
                'AccessDeniedException','NotAuthorizedException' => 'permission_denied',
                'TooManyRequestsException','LimitExceededException' => 'throttled',
                'UsernameExistsException','AliasExistsException','InvalidParameterException','InvalidPasswordException','PasswordHistoryPolicyViolationException' => 'validation_conflict',
                default => 'temporary_failure',
            });
        } catch (\Throwable) {
            throw new CognitoException('temporary_failure');
        }
    }

    public function get(string $username): ?RemoteUser
    {
        $this->validateUsername($username);
        $this->enabled();
        $this->authorization->authorize('read', $username);
        try {
            $user = RemoteUser::fromArray($this->call('adminGetUser', ['Username' => $username]));
            if ($user->username !== $username) {
                throw new CognitoException('immutable_username_required');
            }

            return $user;
        } catch (CognitoException $e) {
            if ($e->reason === 'not_found') {
                return null;
            } throw $e;
        }
    }

    /** All matches, across all pages. Caller must deliberately choose among multiple accounts. */
    public function byEmail(string $email): array
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 320) {
            throw new CognitoException('invalid_email');
        }
        $this->enabled();
        $this->authorization->authorize('list', '');
        $users = [];
        $next = null;
        $seen = [];
        do {
            $args = ['Filter' => 'email = "'.str_replace(['\\', '"'], ['\\\\', '\\"'], $email).'"', 'Limit' => 60];
            if ($next !== null) {
                $args['PaginationToken'] = $next;
            }
            $result = $this->call('listUsers', $args);
            foreach ($result['Users'] ?? [] as $user) {
                $parsed = RemoteUser::fromArray($user);
                $users[$parsed->username] = $parsed;
            }
            $next = $result['PaginationToken'] ?? null;
            if ($next !== null && (! is_string($next) || isset($seen[$next]))) {
                throw new CognitoException('invalid_admin_response');
            }
            if ($next !== null) {
                $seen[$next] = true;
            }
        } while ($next !== null && $next !== '');

        return array_values($users);
    }

    /** Resolve immutable identity, never an email/username alias supplied by the browser. */
    public function bySubject(string $subject): ?RemoteUser
    {
        if (! preg_match('/^[a-f0-9-]{36}$/D', $subject)) {
            throw new CognitoException('invalid_remote_subject');
        }
        $this->enabled();
        $this->authorization->authorize('list', '');
        $result = $this->call('listUsers', ['Filter' => 'sub = "'.$subject.'"', 'Limit' => 2]);
        if (count($result['Users'] ?? []) !== 1 || ! empty($result['PaginationToken'])) {
            if (empty($result['Users']) && empty($result['PaginationToken'])) {
                return null;
            }
            throw new CognitoException('ambiguous_identity');
        }
        $candidate = RemoteUser::fromArray($result['Users'][0]);
        $fresh = $this->get($candidate->username);
        if (! $fresh || ($fresh->attributes['sub'] ?? null) !== $subject) {
            throw new CognitoException('identity_changed');
        }

        return $fresh;
    }

    public function usernameOrEmail(string $username, string $email): ?RemoteUser
    {
        $named = $this->get($username);
        $matches = $this->byEmail($email);
        if (count($matches) > 1) {
            throw new CognitoException('ambiguous_identity');
        }
        $emailed = $matches[0] ?? null;
        if ($named && (($emailed && $named->username !== $emailed->username) || strcasecmp($named->attributes['email'] ?? '', $email) !== 0)) {
            throw new CognitoException('identity_collision');
        }

        return $named ?? $emailed;
    }

    public function listByEmails(array $emails): array
    {
        $result = [];
        foreach (array_unique($emails) as $email) {
            if (! is_string($email)) {
                throw new CognitoException('invalid_email');
            } $result[$email] = $this->byEmail($email);
        }

        return $result;
    }

    public function emailVerificationStatus(string $username): ?bool
    {
        return $this->get($username)?->emailVerified();
    }

    private function validateUsername(string $username): void
    {
        if ($username === '' || strlen($username) > 128 || preg_match('/[\x00-\x20\x7f]/', $username)) {
            throw new CognitoException('invalid_username');
        }
    }

    private function permit(string $action, string $username): void
    {
        $this->enabled();
        if ($this->settings->get('admin.features.'.$action) !== true) {
            throw new CognitoException('admin_feature_disabled');
        }
        $this->authorization->authorize($action, $username);
    }

    private function attributes(array $values, string $list): array
    {
        if ($values === []) {
            throw new CognitoException('invalid_attributes');
        }
        $result = [];
        foreach ($values as $name => $value) {
            if (! is_string($name) || ! is_string($value) || ! in_array($name, $this->settings->get('admin.'.$list, []), true) || in_array($name, ['sub', 'email_verified', 'phone_number_verified'], true)) {
                throw new CognitoException('attribute_not_allowed');
            }
            $result[] = ['Name' => $name, 'Value' => $value];
        }

        return $result;
    }

    private function existing(string $username): RemoteUser
    {
        return $this->get($username) ?? throw new CognitoException('not_found');
    }

    private function audit(string $action, string $username, array $context = []): void
    {
        try {
            $this->authorization->audit($action, $username, $context);
        } catch (\Throwable) {
            throw new CognitoException('remote_success_audit_failed');
        }
    }

    public function create(string $username, array $attributes): RemoteUser
    {
        $this->validateUsername($username);
        $this->permit('create', $username);
        $values = $this->attributes($attributes, 'create_attributes');
        if ($this->get($username) !== null) {
            throw new CognitoException('identity_collision');
        }
        if (isset($attributes['email']) && $this->byEmail($attributes['email']) !== []) {
            throw new CognitoException('identity_collision');
        }
        $result = $this->call('adminCreateUser', ['Username' => $username, 'UserAttributes' => $values, 'MessageAction' => 'SUPPRESS']);
        $this->audit('create', $username);

        return RemoteUser::fromArray($result['User'] ?? []);
    }

    public function update(string $username, array $attributes): void
    {
        $this->permit('update', $username);
        $values = $this->attributes($attributes, 'update_attributes');
        $user = $this->existing($username);
        if (isset($attributes['email'])) {
            foreach ($this->byEmail($attributes['email']) as $match) {
                if ($match->username !== $user->username) {
                    throw new CognitoException('identity_collision');
                }
            }
        }
        // A changed email loses verification; ordinary updates cannot mark any attribute verified.
        if (isset($attributes['email']) && $attributes['email'] !== ($user->attributes['email'] ?? null)) {
            $values[] = ['Name' => 'email_verified', 'Value' => 'false'];
        }
        if (isset($attributes['phone_number']) && $attributes['phone_number'] !== ($user->attributes['phone_number'] ?? null)) {
            $values[] = ['Name' => 'phone_number_verified', 'Value' => 'false'];
        }
        $this->call('adminUpdateUserAttributes', ['Username' => $user->username, 'UserAttributes' => $values]);
        $this->audit('update', $user->username, ['attributes' => array_keys($attributes)]);
    }

    public function deleteAttributes(string $username, array $names): void
    {
        $this->permit('delete_attributes', $username);
        if ($names === []) {
            throw new CognitoException('invalid_attributes');
        }
        foreach ($names as $name) {
            if (! is_string($name) || ! in_array($name, $this->settings->get('admin.delete_attributes', []), true) || in_array($name, ['sub', 'email_verified', 'phone_number_verified'], true)) {
                throw new CognitoException('attribute_not_allowed');
            }
        }
        $user = $this->existing($username);
        $this->call('adminDeleteUserAttributes', ['Username' => $user->username, 'UserAttributeNames' => array_values($names)]);
        $this->audit('delete_attributes', $user->username, ['attributes' => $names]);
    }

    public function confirmSignup(string $username): void
    {
        $this->permit('confirm_signup', $username);
        $user = $this->existing($username);
        $this->call('adminConfirmSignUp', ['Username' => $user->username]);
        $this->audit('confirm_signup', $user->username);
    }

    public function setPermanentPassword(string $username, #[\SensitiveParameter] string $password, ?string $expectedSubject = null): void
    {
        $this->permit('set_password', $username);
        $user = $this->existing($username);
        if ($expectedSubject !== null && ($user->attributes['sub'] ?? null) !== $expectedSubject) {
            throw new CognitoException('identity_changed');
        }
        $this->call('adminSetUserPassword', ['Username' => $user->username, 'Password' => $password, 'Permanent' => true]);
        $this->audit('set_password', $user->username);
    }

    public function deleteIdentity(string $username): void
    {
        $this->permit('delete_identity', $username);
        $user = $this->existing($username);
        $this->call('adminDeleteUser', ['Username' => $user->username]);
        $this->audit('delete_identity', $user->username);
    }

    public function verifyEmail(string $username, string $expectedSubject, string $expectedEmail): void
    {
        $this->permit('verify_email', $username);
        $user = $this->existing($username);
        if (($user->attributes['sub'] ?? null) !== $expectedSubject || ($user->attributes['email'] ?? null) !== $expectedEmail) {
            throw new CognitoException('identity_changed');
        }
        $this->call('adminUpdateUserAttributes', ['Username' => $user->username, 'UserAttributes' => [['Name' => 'email_verified', 'Value' => 'true']]]);
        $this->audit('verify_email', $user->username, ['subject' => $expectedSubject, 'email' => $expectedEmail]);
    }
}
