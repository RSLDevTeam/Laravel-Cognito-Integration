<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\RoleSetupLink;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class InstallerCodeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
        Route::middleware('web')->get('/installer-home', fn () => response('<html><body>Protected content</body></html>'));
        Route::middleware('web')->get('/installer-public', fn () => response('<html><body>Public content</body></html>'))->name('installer.public');
        config(['cognito.public_routes' => ['installer.public']]);
    }

    private function install(): string
    {
        return app(RoleSetupLink::class)->ensureForVersion(app(RoleSetup::class)->version());
    }

    public function test_installation_output_contains_the_code_once_and_only_its_hash_is_stored(): void
    {
        $output = new BufferedOutput;
        event(new CommandFinished('package:discover', new ArrayInput([]), $output, 0));
        $text = $output->fetch();
        $this->assertMatchesRegularExpression('/Installer code: [A-F0-9]{5}(?:-[A-F0-9]{5}){3}/', $text);
        $this->assertStringContainsString('/cognito/setup', $text);
        preg_match('/Installer code: ([A-F0-9-]+)/', $text, $matches);
        $stored = file_get_contents(storage_path('app/cognito/setup-installation.json'));
        $this->assertStringNotContainsString($matches[1], $stored);
        $this->assertStringNotContainsString(str_replace('-', '', $matches[1]), $stored);
        event(new CommandFinished('package:discover', new ArrayInput([]), $output, 0));
        $this->assertSame('', $output->fetch());
    }

    public function test_guests_see_the_button_without_gaining_access_to_protected_pages_or_setup_actions(): void
    {
        $code = $this->install();
        $this->get('/installer-home')->assertOk()->assertSee('Set up Cognito role mapping')->assertSee('Sign in to continue')->assertDontSee('Protected content')->assertDontSee($code);
        $this->get('/installer-public')->assertOk()->assertSee('Public content')->assertSee('/cognito/setup')->assertDontSee($code);
        $this->getJson('/installer-home')->assertUnauthorized();
        $this->get('/cognito/setup')->assertOk()->assertSee('Installer code')->assertDontSee($code)->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertForbidden();
        $this->assertGuest();
    }

    public function test_code_unlocks_guest_setup_can_be_reentered_after_expiry_and_is_revoked_on_save(): void
    {
        $code = $this->install();
        $this->post('/cognito/setup', ['installer_code' => strtolower($code)])->assertRedirect('/cognito/role-setup');
        $this->assertGuest();
        $this->get('/cognito/role-setup')->assertOk();
        $this->travel(31)->minutes();
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->post('/cognito/setup', ['installer_code' => $code])->assertRedirect('/cognito/role-setup');
        $this->post('/cognito/role-setup', ['mappings' => []])->assertOk();
        $this->assertFalse(app(RoleSetupLink::class)->installerPending());
        $this->post('/cognito/setup', ['installer_code' => $code])->assertRedirect('/cognito/setup')->assertSessionHasErrors('installer_code');
        $this->get('/cognito/role-setup')->assertForbidden();
        $this->get('/installer-public')->assertDontSee('Set up Cognito role mapping');
        $this->get('/installer-home')->assertRedirect('/cognito/login');
        // Removing a saved mapping must not restore a previously revoked code.
        unlink(app(RoleSetup::class)->path());
        $this->assertNull(app(RoleSetupLink::class)->claimInstallerCode($code));
    }

    public function test_invalid_codes_are_not_flashed_and_attempts_are_rate_limited(): void
    {
        $this->install();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/cognito/setup', ['installer_code' => 'wrong-code'])->assertRedirect('/cognito/setup')->assertSessionHasErrors('installer_code');
        }
        $this->assertNull(session()->getOldInput('installer_code'));
        $this->assertNull(session(RoleSetupLink::SESSION_KEY));
        $this->post('/cognito/setup', ['installer_code' => 'wrong-code'])->assertStatus(429);
        $this->get('/cognito/setup')->assertDontSee('wrong-code');
    }

    public function test_updated_release_replaces_the_code_and_renews_the_button(): void
    {
        $old = $this->install();
        $this->post('/cognito/setup', ['installer_code' => $old])->assertRedirect();
        $this->post('/cognito/role-setup', ['mappings' => []])->assertOk();
        $new = app(RoleSetupLink::class)->ensureForVersion('new-release');
        $this->assertNotSame($old, $new);
        $this->get('/installer-public')->assertSee('Set up Cognito role mapping');
        $this->post('/cognito/setup', ['installer_code' => $old])->assertSessionHasErrors('installer_code');
        $this->post('/cognito/setup', ['installer_code' => $new])->assertRedirect('/cognito/role-setup');
    }

    public function test_unlock_requires_csrf_and_the_code_never_goes_in_a_redirect_url(): void
    {
        foreach ([ValidateCsrfToken::class, VerifyCsrfToken::class] as $middleware) {
            $this->app->bind($middleware, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            });
        }
        $code = $this->install();
        $this->get('/cognito/setup')->assertOk();
        $this->post('/cognito/setup', ['installer_code' => $code])->assertStatus(419);
        $this->post('/cognito/setup', ['installer_code' => $code, '_token' => session()->token()])->assertRedirect('/cognito/role-setup');
    }
}
