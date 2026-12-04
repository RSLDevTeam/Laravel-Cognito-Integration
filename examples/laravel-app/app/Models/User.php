<?php

namespace Example\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property bool $disabled
 * @property CarbonInterface|null $email_verified_at
 */
final class User extends Authenticatable
{
    use HasRoles;
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token'];

    /** @return Builder<static> */
    public static function includingDeleted(): Builder
    {
        return self::query()->withoutGlobalScope(SoftDeletingScope::class);
    }

    protected function casts(): array
    {
        return ['password' => 'hashed', 'disabled' => 'boolean', 'email_verified_at' => 'datetime'];
    }
}
