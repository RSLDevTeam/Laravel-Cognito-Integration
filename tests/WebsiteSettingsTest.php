<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Gate;
use RSL\LaravelCognito\Services\Settings;
use RSL\LaravelCognito\Services\WebsiteSettings;

final class WebsiteSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->useStoragePath($this->directory.'/storage');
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

    public function test_connection_and_typed_options_persist_encrypted_without_changing_config(): void
    {
        $this->administrator();
        $data = array_replace($this->input(), ['domain' => 'new.example.test', 'clock_skew' => '45', 'broker_compatibility' => '0', 'public_paths' => "about\nlegal/*", 'client_secret' => 'new-client-secret']);
        $this->post('/cognito/settings', $data)->assertRedirect('/cognito/settings')->assertSessionHasNoErrors();
        $this->assertSame('https://new.example.test', app(Settings::class)->domain());
        $this->assertSame(45, app(Settings::class)->integer('clock_skew', 0, 120));
        $this->assertFalse(app(Settings::class)->get('broker_compatibility'));
        $this->assertSame(['about', 'legal/*'], app(Settings::class)->get('public_paths'));
        $this->assertSame('new-client-secret', app(Settings::class)->get('client_secret'));
        $this->assertSame('test.auth.eu-west-2.amazoncognito.com', config('cognito.domain'));
        $this->assertStringNotContainsString('new-client-secret', file_get_contents(app(WebsiteSettings::class)->path()));
        $this->assertSame(0600, fileperms(app(WebsiteSettings::class)->path()) & 0777);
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
            ->assertSessionHasErrors('connection')->assertSessionMissing('_old_input.client_secret');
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
