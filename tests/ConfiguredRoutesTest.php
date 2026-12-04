<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Services\Settings;

final class ConfiguredRoutesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set(['cognito.routes.prefix' => 'sso', 'cognito.routes.name_prefix' => 'sso.']);
    }

    public function test_custom_route_prefix_names_and_cached_configuration_are_serializable(): void
    {
        $this->assertSame('sso/callback', $this->app['router']->getRoutes()->getByName('sso.callback')->uri());
        $this->get('/sso/login')->assertRedirect();
        $this->get('/cognito/login')->assertNotFound();
        $config = config('cognito');
        $restored = eval('return '.var_export($config, true).';');
        $this->assertSame($config, $restored);
    }

    public function test_automatic_protection_respects_custom_cognito_route_names_without_exempting_the_whole_prefix(): void
    {
        config(['cognito.protect_web_routes' => true]);
        Route::middleware('web')->get('/sso/private', fn () => 'private')->name('sso.private');
        $this->get('/sso/private')->assertRedirect('/sso/login');
        $this->get('/sso/callback')->assertForbidden();
        $this->get('/sso/signed-out')->assertOk();
    }

    public function test_sign_in_urls_default_to_the_configured_application_url_and_named_routes(): void
    {
        config(['app.url' => 'https://example.test/laravel/', 'cognito.callback_uri' => null, 'cognito.logout_uri' => '']);
        $callback = 'https://example.test/laravel/sso/callback';
        $login = $this->get('/sso/login', ['Host' => 'other.example.test'])->assertRedirect();
        $this->assertStringContainsString('redirect_uri='.rawurlencode($callback), $login->headers->get('Location'));
        $this->assertSame('https://example.test/laravel/sso/signed-out', app(Settings::class)->uri('logout_uri'));

        config(['cognito.callback_uri' => 'https://custom.example.test/callback']);
        $this->assertSame('https://custom.example.test/callback', app(Settings::class)->uri('callback_uri'));
    }
}
