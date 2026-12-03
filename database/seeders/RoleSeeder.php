<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roles = [
            'instructor',
            'provisional_instructor',
            'parent',
            'learner',
            'group_leader',
            'contributor',
            'editor',
            'author',
            'administrator',
            'examiner',
            'shop_manager',
            'subscriber',
        ];

        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => config('cognito.guard', config('auth.defaults.guard', 'web'))]);
        }
    }
}
