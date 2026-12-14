<?php

namespace RSL\LaravelCognito\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use RSL\LaravelCognito\Contracts\RoleAdapter;
use RSL\LaravelCognito\Exceptions\CognitoException;
use RSL\LaravelCognito\Services\Settings;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

final class SpatieRoleAdapter implements RoleAdapter
{
    public function __construct(private Settings $settings) {}

    private function check(Authenticatable $user): void
    {
        if (! $user instanceof Model || ! in_array(HasRoles::class, class_uses_recursive($user), true)) {
            throw new CognitoException('spatie_has_roles_trait_required');
        }
    }

    public function roles(Authenticatable $user): array
    {
        $this->check($user);
        if (! method_exists($user, 'roles')) {
            throw new CognitoException('spatie_has_roles_trait_required');
        }

        return $user->roles()->where('guard_name', $this->settings->get('guard'))->pluck('name')->all();
    }

    /** @return list<string> */
    public function existingRoles(array $roles): array
    {
        $model = config('permission.models.role');

        return $model::query()->where('guard_name', $this->settings->get('guard'))->whereIn('name', $roles)->pluck('name')->all();
    }

    public function assignDefault(Authenticatable $user, string $name): void
    {
        if (! $user instanceof Model || ! in_array(HasRoles::class, class_uses_recursive($user), true) || ! method_exists($user, 'assignRole')) {
            return;
        }
        $model = config('permission.models.role');
        try {
            $role = $model::findByName($name, $this->settings->get('guard'));
        } catch (RoleDoesNotExist) {
            return;
        }
        if ($this->roles($user) === []) {
            $user->unsetRelation('roles');
            $user->assignRole($role);
        }
    }

    public function replace(Authenticatable $user, array $roles): void
    {
        $this->check($user);
        if (! method_exists($user, 'syncRoles') || ! method_exists($user, 'roles')) {
            throw new CognitoException('spatie_has_roles_trait_required');
        }
        $model = config('permission.models.role');
        $models = collect();
        try {
            foreach (array_unique($roles) as $role) {
                $models->push($this->settings->get('roles.create_mapped') === true
                    ? $model::findOrCreate($role, $this->settings->get('guard'))
                    : $model::findByName($role, $this->settings->get('guard')));
            }
        } catch (RoleDoesNotExist) {
            throw new CognitoException('mapped_spatie_role_missing');
        }
        $otherGuards = $user->roles()->where('guard_name', '!=', $this->settings->get('guard'))->get();
        $user->syncRoles($models->merge($otherGuards));
    }
}
