<?php

namespace RSL\LaravelCognito\Tests;

use Dotenv\Dotenv;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\WebsiteSettings;

final class WebsiteSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
        $this->app->useEnvironmentPath($this->directory);
    }

    private function administrator(): void
    {
        Gate::define('cognito-manage-settings', fn ($user) => $user->getAuthIdentifier() === 1);
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    private function input(): array
    {
        return app(WebsiteSettings::class)->values();
    }

    public function test_only_explicitly_authorized_administrators_can_read_or_save(): void
    {
        $this->get('/cognito/settings')->assertForbidden();
        $this->post('/cognito/settings', $this->input())->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->get('/cognito/settings')->assertForbidden();
        $this->post('/cognito/settings', $this->input())->assertForbidden();
        $this->assertFileDoesNotExist(app(WebsiteSettings::class)->path());
        $this->administrator();
        $this->get('/cognito/settings')->assertOk()->assertSee('Save Cognito settings')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_connection_and_typed_options_save_to_environment_and_refresh_config(): void
    {
        $this->administrator();
        $data = array_replace($this->input(), ['domain' => 'new.example.test', 'clock_skew' => '45', 'broker_compatibility' => '0', 'public_paths' => "about\nlegal/*", 'client_secret' => 'new-client-secret']);
        $this->post('/cognito/settings', $data)->assertRedirect('/')->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('https://new.example.test', app(Settings::class)->domain());
        $this->assertSame(45, app(Settings::class)->integer('clock_skew', 0, 120));
        $this->assertFalse(app(Settings::class)->get('broker_compatibility'));
        $this->assertSame(['about', 'legal/*'], app(Settings::class)->get('public_paths'));
        $this->assertSame('new-client-secret', app(Settings::class)->get('client_secret'));
        $this->assertSame('new.example.test', config('cognito.domain'));
        $environment = Dotenv::parse(file_get_contents($this->app->environmentFilePath()));
        $this->assertSame('new-client-secret', $environment['COGNITO_CLIENT_SECRET']);
        $this->assertSame('about,legal/*', $environment['COGNITO_PUBLIC_PATHS']);
        $this->assertSame(0600, fileperms($this->app->environmentFilePath()) & 0777);
        $this->assertFileDoesNotExist(app(WebsiteSettings::class)->path());
        $this->assertFalse(app(WebsiteSettings::class)->pending());
        $this->get('/cognito/settings')->assertDontSee('new-client-secret');
        $this->post('/cognito/settings', $this->input())->assertSessionHasNoErrors();
        $this->assertSame('new-client-secret', app(Settings::class)->get('client_secret'));
        $this->post('/cognito/settings', $this->input() + ['clear_client_secret' => '1'])->assertSessionHasNoErrors();
        $this->assertNull(app(Settings::class)->get('client_secret'));
    }

    public function test_invalid_connection_does_not_persist_or_flash_secret(): void
    {
        $this->administrator();
        $this->post('/cognito/settings', array_replace($this->input(), ['pool_id' => 'us-east-1_WRONG', 'client_secret' => 'private-secret']))
            ->assertRedirect('/cognito/settings')->assertSessionHasErrors('connection')->assertSessionMissing('_old_input.client_secret');
        $this->assertFileDoesNotExist(app(WebsiteSettings::class)->path());
        $this->post('/cognito/settings', array_replace($this->input(), ['clock_skew' => 999]))->assertSessionHasErrors('clock_skew');
        $this->post('/cognito/settings', array_replace($this->input(), ['callback_uri' => 'http://evil.example.test/callback']))->assertSessionHasErrors('connection');
    }

    public function test_malformed_input_can_be_rendered_safely_after_validation(): void
    {
        $this->administrator();
        $this->post('/cognito/settings', array_replace($this->input(), ['region' => ['invalid'], 'public_paths' => [['nested']]]))
            ->assertSessionHasErrors(['region', 'public_paths.0']);
        $this->get('/cognito/settings')->assertOk();
    }

    public function test_client_secret_is_removed_from_json_and_query_input_even_when_validation_fails(): void
    {
        $this->administrator();
        $this->postJson('/cognito/settings?client_secret=query-secret', array_replace($this->input(), ['region' => 'invalid', 'client_secret' => 'json-secret']))
            ->assertRedirect()->assertSessionMissing('_old_input.client_secret');
        $this->assertNull(app('request')->input('client_secret'));
        $this->assertNull(app('request')->query('client_secret'));
        $this->get('/cognito/settings')->assertOk()->assertDontSee('json-secret')->assertDontSee('query-secret');
    }

    public function test_saved_settings_are_consistent_within_a_scope_and_refresh_in_the_next_scope(): void
    {
        $settings = app(WebsiteSettings::class);
        $settings->save($this->input(), null);
        $original = app(Settings::class)->domain();
        (new WebsiteSettings)->save(array_replace($this->input(), ['domain' => 'next.example.test']), null);
        $this->assertSame($original, app(Settings::class)->domain());
        $this->app->forgetScopedInstances();
        $this->assertSame('https://next.example.test', app(Settings::class)->domain());
    }

    public function test_invalid_saved_ciphertext_never_falls_back_to_environment_settings(): void
    {
        $settings = app(WebsiteSettings::class);
        mkdir(dirname($settings->path()), 0700, true);
        file_put_contents($settings->path(), 'tampered');
        $this->expectException(DecryptException::class);
        app(Settings::class)->get('client_id');
    }

    public function test_upgrade_redirects_administrator_until_configuration_is_confirmed(): void
    {
        $this->administrator();
        Route::middleware('web')->get('/', fn () => response('<html><body>Application home</body></html>'));
        Route::middleware('web')->get('/dashboard', fn () => response('<html><body>Dashboard</body></html>'));
        $this->get('/dashboard')->assertRedirect('/cognito/settings');
        $this->get('/cognito/settings')->assertOk()->assertSee('Cognito setup needs your review');
        $this->followingRedirects()->post('/cognito/settings', array_replace($this->input(), [
            'public_paths' => '',
            'public_routes' => '',
            'blocked_roles' => '',
        ]))
            ->assertOk()->assertSee('Application home')->assertDontSee('configuration needs review');
        $this->get('/dashboard')->assertOk()->assertDontSee('configuration needs review');
        file_put_contents(app(WebsiteSettings::class)->confirmationPath(), json_encode(['version' => 'old-release']));
        $this->get('/dashboard')->assertRedirect('/cognito/settings');
        $this->getJson('/dashboard')->assertOk();
    }

    public function test_guests_see_notice_without_blocking_host_login_or_allowing_settings_access(): void
    {
        Route::middleware('web')->get('/host-login', fn () => response('<html><body>Log in</body></html>'));
        $this->get('/host-login')->assertOk()->assertSee('Cognito configuration needs review');
        $this->get('/cognito/settings')->assertForbidden();
        $this->app->instance('env', 'production');
        config(['cognito.setup.public_access' => true]);
        $this->get('/cognito/settings')->assertForbidden();
    }

    public function test_environment_writer_preserves_unrelated_multiline_values_and_escapes_secrets(): void
    {
        $this->administrator();
        $path = $this->app->environmentFilePath();
        $original = "# Keep this comment\nAPP_NAME=Example\nUNRELATED=\"first\nCOGNITO_DOMAIN=inside-unrelated-value\nlast\"\n";
        file_put_contents($path, $original."COGNITO_DOMAIN=old.example.test\nCOGNITO_DOMAIN=duplicate.example.test\n");
        $secret = 'secret$with${APP_NAME}#quotes"and\\slashes';
        $this->post('/cognito/settings', $this->input() + ['client_secret' => $secret])->assertSessionHasNoErrors();
        $content = file_get_contents($path);
        $this->assertStringStartsWith($original, $content);
        $parsed = Dotenv::parse($content);
        $this->assertSame($secret, $parsed['COGNITO_CLIENT_SECRET']);
        $this->assertSame('test.auth.eu-west-2.amazoncognito.com', $parsed['COGNITO_DOMAIN']);
    }

    public function test_saving_clears_cached_configuration_and_imports_legacy_file(): void
    {
        $this->administrator();
        $settings = app(WebsiteSettings::class);
        mkdir(dirname($settings->path()), 0700, true);
        file_put_contents($settings->path(), Crypt::encryptString(json_encode(['domain' => 'legacy.example.test', 'client_secret' => 'legacy-secret'])));
        $this->assertSame('legacy.example.test', $this->input()['domain']);
        $cache = $this->directory.'/cached-config.php';
        // Use the framework's supported cache-path environment override.
        Env::getRepository()->set('APP_CONFIG_CACHE', $cache);
        try {
            file_put_contents($cache, '<?php return [];');
            $this->post('/cognito/settings', $this->input())->assertSessionHasNoErrors();
            $this->assertFileDoesNotExist($cache);
            $this->assertFileDoesNotExist($settings->path());
            $this->assertSame('legacy-secret', Dotenv::parse(file_get_contents($this->app->environmentFilePath()))['COGNITO_CLIENT_SECRET']);
        } finally {
            Env::getRepository()->clear('APP_CONFIG_CACHE');
        }
    }

    public function test_invalid_environment_is_not_overwritten_or_confirmed_and_does_not_expose_values(): void
    {
        $this->administrator();
        $original = 'BROKEN="private-environment-value';
        file_put_contents($this->app->environmentFilePath(), $original);
        $this->post('/cognito/settings', $this->input() + ['client_secret' => 'submitted-private-secret'])
            ->assertSessionHasErrors('settings')->assertSessionMissing('_old_input.client_secret');
        $this->assertSame($original, file_get_contents($this->app->environmentFilePath()));
        $this->assertTrue(app(WebsiteSettings::class)->pending());
        $this->get('/cognito/settings')->assertDontSee('private-environment-value')->assertDontSee('submitted-private-secret');
    }

    public function test_local_guest_settings_require_explicit_opt_in_and_csrf(): void
    {
        $this->app->instance('env', 'local');
        $this->get('/cognito/settings')->assertForbidden();
        config(['cognito.setup.public_access' => true]);
        $this->get('/cognito/setup')->assertRedirect('/cognito/settings');
        $this->get('/cognito/settings')->assertOk();
        $this->post('/cognito/settings', $this->input())->assertStatus(419);
        $this->post('/cognito/settings', $this->input() + ['_token' => session()->token()])->assertSessionHasNoErrors();
        $this->assertGuest();
    }

    public function test_local_guest_setup_does_not_authorize_signed_in_users_to_manage_settings(): void
    {
        $this->app->instance('env', 'local');
        config(['cognito.setup.public_access' => true]);
        Route::middleware('web')->get('/dashboard', fn () => response('<html><body>Dashboard</body></html>'));
        $this->actingAs(new GenericUser(['id' => 2]));

        $this->get('/dashboard')->assertOk()->assertSee('Cognito configuration needs review');
        $this->get('/cognito/settings')->assertForbidden();
        $this->post('/cognito/settings', $this->input() + ['_token' => session()->token()])->assertForbidden();
        $this->assertFileDoesNotExist(app(WebsiteSettings::class)->confirmationPath());

        $this->administrator();
        $this->get('/dashboard')->assertRedirect('/cognito/settings');
        $this->get('/cognito/settings')->assertOk();
    }

    public function test_saved_environment_values_reload_with_their_original_types(): void
    {
        $settings = app(WebsiteSettings::class);
        $settings->save(array_replace($this->input(), ['attempt_limit' => '7', 'protect_web_routes' => true, 'broker_compatibility' => false, 'public_routes' => ['health', 'public.*']]), null);
        $environment = Dotenv::parse(file_get_contents($this->app->environmentFilePath()));
        $repository = Env::getRepository();
        $previous = [];
        foreach ($environment as $key => $value) {
            $previous[$key] = $repository->get($key);
            $repository->set($key, $value);
        }
        try {
            config(['cognito' => array_replace(require __DIR__.'/../config/defaults.php', require __DIR__.'/../config/cognito.php')]);
            $this->app->forgetScopedInstances();
            $this->assertSame(7, app(Settings::class)->integer('attempt_limit', 1, 20));
            $this->assertTrue(app(Settings::class)->get('protect_web_routes'));
            $this->assertFalse(app(Settings::class)->get('broker_compatibility'));
            $this->assertSame(['health', 'public.*'], app(Settings::class)->get('public_routes'));
            $this->assertSame('https://test.auth.eu-west-2.amazoncognito.com', app(Settings::class)->domain());
        } finally {
            foreach ($previous as $key => $value) {
                $value === null ? $repository->clear($key) : $repository->set($key, $value);
            }
        }
    }

    public function test_encoded_external_redirects_are_not_saved(): void
    {
        $this->administrator();
        foreach (['//evil.example', '/%2f%2fevil.example', '/%5cevil.example', '/%0d%0aLocation:evil'] as $path) {
            $this->post('/cognito/settings', array_replace($this->input(), ['fallback' => $path]))->assertSessionHasErrors('fallback');
        }
    }

    public function test_settings_save_requires_csrf(): void
    {
        $this->administrator();
        $this->app->instance('env', 'local');
        $this->get('/cognito/settings')->assertOk();
        $this->post('/cognito/settings', $this->input())->assertStatus(419);
        $this->post('/cognito/settings', $this->input() + ['_token' => session()->token()])->assertSessionHasNoErrors();
    }
}
