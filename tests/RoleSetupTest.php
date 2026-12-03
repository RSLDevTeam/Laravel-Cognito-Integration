<?php

namespace RSL\LaravelCognito\Tests;

use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Services\RoleModelSetup;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;

final class RoleSetupTest extends TestCase
{
    public function test_published_role_seeder_creates_standard_roles_and_can_be_run_again(): void
    {
        $this->app->useDatabasePath($this->directory.'/database');
        $this->app->useStoragePath($this->directory.'/storage');
        (new CognitoServiceProvider($this->app))->boot();
        $this->artisan('vendor:publish', ['--tag' => 'cognito-seeders'])->assertSuccessful();
        $file = $this->directory.'/database/seeders/RoleSeeder.php';
        $this->assertFileExists($file);
        require_once $file;
        (require __DIR__.'/../vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();

        $this->seed(RoleSeeder::class);
        $existing = Role::pluck('id', 'name')->all();
        $this->seed(RoleSeeder::class);

        $this->assertEqualsCanonicalizing([
            'instructor', 'provisional_instructor', 'parent', 'learner',
            'group_leader', 'contributor', 'editor', 'author',
            'administrator', 'examiner', 'shop_manager', 'subscriber',
        ], Role::pluck('name')->all());
        $this->assertSame($existing, Role::pluck('id', 'name')->all());
    }

    protected function getPackageProviders($app): array
    {
        return [PermissionServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    private function fixture(string $body = ''): array
    {
        $appPath = $this->directory.'/app';
        mkdir($appPath, 0700, true);
        $this->app->useAppPath($appPath);
        $name = 'SetupUser'.bin2hex(random_bytes(4));
        $file = $appPath.'/'.$name.'.php';
        $source = '<?php namespace CognitoSetupFixtures; final class '.$name.' extends \\Illuminate\\Foundation\\Auth\\User { '.$body.' }';
        file_put_contents($file, $source);
        require $file;
        config(['auth.providers.users.model' => 'CognitoSetupFixtures\\'.$name]);

        return ['CognitoSetupFixtures\\'.$name, $file, $source];
    }

    public function test_setup_adds_trait_without_replacing_model_contents_and_is_idempotent(): void
    {
        [$class, $file, $source] = $this->fixture("protected \$table = 'users';");
        $setup = app(RoleModelSetup::class);
        $this->assertTrue($setup->install($class));
        $patched = file_get_contents($file);
        $this->assertStringContainsString('use \\Spatie\\Permission\\Traits\\HasRoles;', $patched);
        $this->assertStringContainsString("protected \$table = 'users';", $patched);
        $this->assertFalse($setup->install($class));
        $this->assertSame($patched, file_get_contents($file));
        $this->assertNotSame($source, $patched);
    }

    public function test_setup_preserves_existing_role_implementations(): void
    {
        [$class, $file, $source] = $this->fixture('public function roles() { return []; }');
        $this->expectExceptionMessage('existing_role_api_requires_custom_adapter');
        try {
            app(RoleModelSetup::class)->install($class);
        } finally {
            $this->assertSame($source, file_get_contents($file));
        }
    }

    public function test_setup_command_prepares_spatie_without_automatically_running_migrations(): void
    {
        [$class, $file] = $this->fixture();
        config(['cognito.roles.enabled' => true]);
        // Keep published files inside this test's temporary application paths.
        mkdir($this->directory.'/config');
        mkdir($this->directory.'/database/migrations', 0700, true);
        $this->app->useConfigPath($this->directory.'/config');
        $this->app->useDatabasePath($this->directory.'/database');
        $this->app->useStoragePath($this->directory.'/storage');
        // Re-register publishing paths for the isolated host.
        (new PermissionServiceProvider($this->app))->boot();
        (new CognitoServiceProvider($this->app))->boot();
        $this->artisan('cognito:setup')->expectsOutputToContain('Temporary role setup link saved privately.')->doesntExpectOutputToContain('setup_token=')->assertSuccessful();
        $this->assertFileExists($this->directory.'/storage/app/cognito/setup-link.txt');
        $this->assertStringContainsString('use \\Spatie\\Permission\\Traits\\HasRoles;', file_get_contents($file));
        $this->assertFileExists($this->directory.'/config/permission.php');
        $this->assertFileExists($this->directory.'/database/seeders/RoleSeeder.php');
        $this->assertNotEmpty(glob($this->directory.'/database/migrations/*create_permission_tables.php'));
        $this->assertFalse(Schema::hasTable('roles'));
    }
}
