<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Schema;
use RSL\LaravelCognito\CognitoServiceProvider;
use RSL\LaravelCognito\Services\RoleModelSetup;
use Spatie\Permission\PermissionServiceProvider;

final class RoleSetupTest extends TestCase
{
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
        $this->artisan('cognito:setup')->expectsOutputToContain('Run php artisan migrate')->doesntExpectOutputToContain('setup_token=')->assertSuccessful();
        $this->assertFileDoesNotExist($this->directory.'/storage/app/cognito/setup-link.txt');
        $this->assertStringContainsString('use \\Spatie\\Permission\\Traits\\HasRoles;', file_get_contents($file));
        $this->assertFileExists($this->directory.'/config/permission.php');
        $this->assertDirectoryDoesNotExist($this->directory.'/database/seeders');
        $this->assertNotEmpty(glob($this->directory.'/database/migrations/*create_permission_tables.php'));
        $this->assertFalse(Schema::hasTable('roles'));
    }
}
