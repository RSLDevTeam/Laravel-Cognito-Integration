<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class InstallerSetupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
        Route::middleware('web')->get('/installer-home', fn () => response('<html><body>Protected content</body></html>'));
        Route::middleware('web')->get('/installer-public', fn () => response('<html><body>Public content</body></html>'))->name('installer.public');
        config(['cognito.public_routes' => ['installer.public']]);
        Queue::fake();
    }

    private function install(): void
    {
        app(RoleSetupLink::class)->ensureForVersion(app(RoleSetup::class)->version());
    }

    private function sync(bool $roles): array
    {
        return ['enabled' => true, 'region' => 'eu-west-2', 'pool_id' => 'eu-west-2_TEST', 'registration' => true, 'profile' => true, 'roles' => $roles, 'role_attribute' => 'custom:user_role', 'execution' => 'request'];
    }

    public function test_discovery_prints_a_direct_setup_url_without_a_code(): void
    {
        $output = new BufferedOutput;
        event(new CommandFinished('package:discover', new ArrayInput([]), $output, 0));
        $text = $output->fetch();
        $this->assertStringContainsString('/cognito/setup', $text);
        $this->assertStringNotContainsString('Installer code:', $text);
        $this->assertStringNotContainsString('code_hash', file_get_contents(storage_path('app/cognito/setup-installation.json')));
        event(new CommandFinished('package:discover', new ArrayInput([]), $output, 0));
        $this->assertSame('', $output->fetch());
    }

    public function test_pending_setup_opens_directly_and_asks_whether_to_sync_users(): void
    {
        $this->install();
        $this->get('/installer-home')->assertOk()->assertSee('Set up Cognito role mapping')->assertDontSee('Protected content');
        $this->getJson('/installer-home')->assertUnauthorized();
        $this->get('/cognito/setup')->assertRedirect('/cognito/role-setup');
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Do you want to sync users with Cognito?')->assertSee('Yes, enable user sync')->assertSee('No, keep user sync disabled')->assertDontSee('Installer code');
        $this->assertGuest();
        Queue::assertNothingPushed();
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
    }

    public function test_enabled_role_sync_without_mapping_cannot_be_saved_or_start_sync(): void
    {
        $this->install();
        $this->post('/cognito/role-setup', ['mappings' => [], 'sync' => $this->sync(true)])->assertRedirect()->assertSessionHasErrors('mappings');
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
        $this->assertTrue(app(RoleSetupLink::class)->installerPending());
        $this->get('/cognito/role-setup')->assertOk();
        Queue::assertNothingPushed();
    }

    public function test_registration_and_profile_sync_can_be_saved_without_role_mapping(): void
    {
        $this->install();
        $this->post('/cognito/role-setup', ['mappings' => [], 'sync' => $this->sync(false)])->assertOk()->assertSee('Public access is now closed');
        $this->assertSame([], app(RoleSetup::class)->saved()['map']);
        $this->assertFalse(app(RoleSetupLink::class)->installerPending());
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertForbidden();
        $this->get('/installer-public')->assertDontSee('Set up Cognito role mapping');
        Queue::assertNothingPushed();
    }

    public function test_completed_setup_stays_closed_until_a_new_release_is_installed(): void
    {
        $this->install();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertOk();
        $this->install();
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->get('/cognito/setup')->assertOk()->assertDontSee('Installer code')->assertSee('no pending setup');
        unlink(app(RoleSetup::class)->path());
        $this->assertFalse(app(RoleSetupLink::class)->installerPending());
        app(RoleSetupLink::class)->ensureForVersion('new-release');
        $this->get('/cognito/setup')->assertRedirect('/cognito/role-setup');
    }

    public function test_public_pending_setup_still_requires_csrf_to_save(): void
    {
        $this->app->instance('env', 'local');
        $this->install();
        $this->get('/cognito/role-setup')->assertOk();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertStatus(419);
        $this->assertTrue(app(RoleSetupLink::class)->installerPending());
        $this->post('/cognito/role-setup', ['mappings' => [], '_token' => session()->token()])->assertOk();
        $this->get('/cognito/role-setup')->assertForbidden();
    }
}
