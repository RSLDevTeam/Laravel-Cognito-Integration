<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\Settings;

final class InstallerSetupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
        Route::middleware('web')->get('/installer-home', fn () => response('<html><body>Protected content</body></html>'))->middleware('cognito');
    }

    public function test_discovery_and_first_time_artisan_setup_do_not_grant_guest_access(): void
    {
        $this->artisan('package:discover')->assertSuccessful();
        $this->artisan('cognito:setup')->assertSuccessful();

        $this->get('/installer-home')->assertRedirect('/cognito/login');
        $this->assertGuestCannotSetUpRoles();
        $this->assertDirectoryDoesNotExist(storage_path('app/cognito'));
    }

    public function test_upgrade_ignores_legacy_installer_state_and_preserves_saved_mapping(): void
    {
        $setup = app(RoleSetup::class);
        $setup->save(['student' => ['learner']]);
        $previous = $setup->saved();
        $previous['version'] = 'previous-release';
        $mapping = json_encode($previous, JSON_THROW_ON_ERROR);
        file_put_contents($setup->path(), $mapping);
        config(['cognito.setup.public_access' => true]);

        $token = str_repeat('a', 64);
        $grant = str_repeat('b', 64);
        $dir = dirname($setup->path());
        $mappingHash = hash('sha256', $mapping);
        file_put_contents($dir.'/setup-installation.json', json_encode([
            'version' => 'previous-release', 'pending' => true, 'mapping_hash' => $mappingHash,
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir.'/setup-link.json', json_encode([
            'token_hash' => hash('sha256', $token), 'grant_hash' => hash('sha256', $grant),
            'expires_at' => now()->addMinutes(30)->getTimestamp(), 'mapping_hash' => $mappingHash,
        ], JSON_THROW_ON_ERROR));

        $this->artisan('package:discover')->assertSuccessful();
        $this->assertTrue($setup->pending());
        $this->get('/cognito/role-setup?setup_token='.$token)->assertForbidden();
        $this->withSession(['cognito.role_setup_grant' => $grant]);
        $this->assertGuestCannotSetUpRoles();
        $this->assertSame($previous, $setup->saved());
        $this->assertFileDoesNotExist($dir.'/setup-link.txt');
    }

    public function test_guest_can_save_role_setup_only_when_local_development_opts_in(): void
    {
        $this->app->instance('env', 'local');
        $this->get('/cognito/role-setup')->assertForbidden();

        config(['cognito.setup.public_access' => true]);
        $this->get('/cognito/setup')->assertRedirect('/cognito/role-setup');
        $this->get('/cognito/role-setup')->assertOk()->assertSee('Save setup and role mapping')
            ->assertSee('https://app.example.test/cognito/callback')
            ->assertSee('https://app.example.test/cognito/signed-out')
            ->assertDontSee('Edit URLs in Cognito settings');
        $this->post('/cognito/role-setup', ['mappings' => []])->assertStatus(419);
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());

        $payload = ['mappings' => [], '_token' => session()->token()];
        $this->post('/cognito/role-setup', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], app(RoleSetup::class)->saved()['map']);
        $this->assertGuest();

        $this->app->instance('env', 'production');
        $this->get('/cognito/setup')->assertForbidden();
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/role-setup', $payload)->assertForbidden();
    }

    public function test_local_guest_can_save_urls_used_for_cognito_sign_in_and_sign_out(): void
    {
        $this->app->instance('env', 'local');
        config(['cognito.setup.public_access' => true, 'cognito.allow_local_http' => true]);
        $callback = 'http://localhost:8019/cognito/callback';
        $logout = 'http://127.0.0.1:8019/cognito/signed-out';

        $this->get('/cognito/role-setup')->assertOk()->assertSee('name="local_urls[callback_uri]"', false);
        $payload = ['mappings' => [], 'local_urls' => ['callback_uri' => $callback, 'logout_uri' => $logout]];
        $this->post('/cognito/role-setup', $payload)->assertStatus(419);
        $this->post('/cognito/role-setup', $payload + ['_token' => session()->token()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertGuest();

        $this->assertStringContainsString('redirect_uri='.rawurlencode($callback), $this->get('/cognito/login')->assertRedirect()->headers->get('Location'));
        $this->assertStringContainsString('logout_uri='.rawurlencode($logout), $this->post('/cognito/logout', ['_token' => session()->token()])->assertRedirect()->headers->get('Location'));

        $this->post('/cognito/role-setup', ['mappings' => [], '_token' => session()->token()])->assertRedirect();
        $this->assertSame($callback, app(Settings::class)->uri('callback_uri'));
        $this->post('/cognito/role-setup', ['mappings' => [], '_token' => session()->token(), 'local_urls' => ['callback_uri' => null]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(config('cognito.callback_uri'), app(Settings::class)->uri('callback_uri'));
        $this->assertSame($logout, app(Settings::class)->uri('logout_uri'));
        $this->app->instance('env', 'production');
        $this->assertSame(config('cognito.logout_uri'), app(Settings::class)->uri('logout_uri'));
    }

    public function test_local_guest_cannot_save_a_nonlocal_or_mismatched_url(): void
    {
        $this->app->instance('env', 'local');
        config(['cognito.setup.public_access' => true]);
        $this->get('/cognito/role-setup')->assertOk();
        foreach (['https://other.example.test/cognito/callback', 'https://localhost/cognito/signed-out', 'http://localhost/cognito/callback'] as $callback) {
            $this->post('/cognito/role-setup', [
                'mappings' => [], '_token' => session()->token(), 'local_urls' => ['callback_uri' => $callback],
            ])->assertRedirect()->assertSessionHasErrors('local_urls.callback_uri');
        }
        $this->assertFileDoesNotExist(app(RoleSetup::class)->path());
    }

    private function assertGuestCannotSetUpRoles(): void
    {
        $this->get('/cognito/setup')->assertForbidden();
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertForbidden();
        $this->postJson('/cognito/role-setup/roles', ['name' => 'Unauthorized'])->assertForbidden();
    }
}
