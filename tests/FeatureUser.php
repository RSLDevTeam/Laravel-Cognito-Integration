<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User;
use Spatie\Permission\Traits\HasRoles;

final class FeatureUser extends User
{
    use HasRoles, SoftDeletes;

    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'disabled' => 'boolean', 'email_verified_at' => 'datetime'];
    }
}
