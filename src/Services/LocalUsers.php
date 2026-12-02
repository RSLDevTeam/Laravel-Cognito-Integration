<?php

namespace RSL\LaravelCognito\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use RSL\LaravelCognito\Exceptions\CognitoException;

/** Default Eloquent adapter. Host schemas can override the model or replace UserResolver. */
final class LocalUsers
{
    public function __construct(private Settings $settings) {}

    /** Resolve the Eloquent model behind the configured Laravel guard, unless explicitly overridden. */
    public function modelClass(): string
    {
        $class = $this->settings->get('provisioning.model');
        if ($class === null) {
            $provider = config('auth.guards.'.$this->settings->get('guard').'.provider');
            if (! is_string($provider) || config('auth.providers.'.$provider.'.driver') !== 'eloquent') {
                throw new CognitoException('eloquent_user_model_required');
            }
            $class = config('auth.providers.'.$provider.'.model');
        }
        if (! is_string($class) || ! is_a($class, Model::class, true) || ! is_a($class, Authenticatable::class, true)) {
            throw new CognitoException('eloquent_user_model_required');
        }

        return $class;
    }

    public function model(): Model&Authenticatable
    {
        $class = $this->modelClass();
        $model = new $class;
        if ($model->getConnectionName() !== null && $model->getConnectionName() !== DB::getDefaultConnection()) {
            throw new CognitoException('identity_connection_must_match_user');
        }

        return $model;
    }

    /** @return Builder<Model&Authenticatable> */
    public function query(): Builder
    {
        return $this->model()->newQuery()->withoutGlobalScope(SoftDeletingScope::class);
    }

    public function column(string $name): ?string
    {
        return $this->settings->get('provisioning.columns.'.$name);
    }

    public function active(Model $user): bool
    {
        $disabled = $this->column('disabled');
        if ($disabled === null && array_key_exists('disabled', $user->getAttributes())) {
            $disabled = 'disabled';
        }

        return (! method_exists($user, 'trashed') || ! $user->trashed()) && (! $disabled || ! $user->getAttribute($disabled));
    }

    public function identity(Authenticatable $user): ?object
    {
        $links = DB::table($this->settings->get('provisioning.identity_table'))->where('issuer', $this->settings->issuer())->where('user_id', $user->getAuthIdentifier())->get();
        if ($links->count() > 1) {
            throw new CognitoException('ambiguous_identity');
        }

        return $links->first();
    }

    public function link(Authenticatable $user, string $subject): void
    {
        if ($subject === '' || strlen($subject) > 64) {
            throw new CognitoException('invalid_remote_subject');
        }
        $table = DB::table($this->settings->get('provisioning.identity_table'));
        $existing = (clone $table)->where('issuer', $this->settings->issuer())->where('subject', $subject)->first();
        if ($existing) {
            if ((string) $existing->user_id !== (string) $user->getAuthIdentifier()) {
                throw new CognitoException('identity_already_owned');
            }

            return;
        }
        $table->insert(['issuer' => $this->settings->issuer(), 'subject' => $subject, 'user_id' => $user->getAuthIdentifier(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function find(string $login): (Model&Authenticatable)|null
    {
        $email = $this->column('email');
        $username = $this->settings->get('migration.username_column');
        $query = $this->query();
        $query->where(function (Builder $query) use ($email, $username, $login) {
            $query->whereRaw('lower('.$query->getQuery()->getGrammar()->wrap($email).') = ?', [strtolower($login)]);
            if ($username) {
                $query->orWhere($username, $login);
            }
        });
        $query->limit(2);
        $users = $query->get();
        if ($users->count() !== 1 || ! $this->active($users->first())) {
            return null;
        }

        return $users->first();
    }

    /** Deliberately allowlisted output; no model serialization or password hashes. */
    public function migrationFields(Model $user): array
    {
        $verified = $this->column('verified_at');
        $username = $this->settings->get('migration.username_column');
        $fields = ['id' => (string) $user->getKey(), 'email' => $user->getAttribute($this->column('email')), 'email_verified' => $verified !== null && $user->getAttribute($verified) !== null];
        if ($username) {
            $fields['username'] = $user->getAttribute($username);
        }
        if ($name = $this->column('name')) {
            $fields['name'] = $user->getAttribute($name);
        }

        return $fields;
    }
}
