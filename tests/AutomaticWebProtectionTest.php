<?php

namespace RSL\LaravelCognito\Tests;

use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Controllers\PasswordController;

final class AutomaticWebProtectionTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set(['auth.providers.users.model' => FeatureUser::class, 'cognito.broker_compatibility' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        (require __DIR__.'/../examples/laravel-app/database/migrations/2026_12_01_000000_create_users.php')->up();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Route::middleware('web')->group(function () {
            Route::get('/', fn () => 'home')->name('home');
            Route::get('/dashboard', fn () => 'dashboard')->name('dashboard');
            Route::get('/unnamed', fn () => 'unnamed');
            Route::get('/contact', fn () => 'contact')->name('public.contact');
            Route::get('/about', fn () => 'about');
            Route::get('/about-team', fn () => 'team');
            Route::get('/legal/terms', fn () => 'terms');
            Route::get('/cognito/private', fn () => 'private')->name('cognito.private');
            Route::get('/unguarded-password', [PasswordController::class, 'show']);
            Route::get('/existing-auth', fn () => 'account')->middleware('auth');
            Route::get('/explicit', fn () => 'explicit')->middleware('cognito');
            Route::post('/submit', fn () => 'submitted');
        });
        Route::middleware('api')->get('/api/ping', fn () => response()->json(['ok' => true]));
    }

    public function test_all_web_routes_are_protected_without_per_route_middleware(): void
    {
        config(['cognito.protect_web_routes' => true]);
        foreach (['/', '/dashboard', '/unnamed'] as $path) {
            $this->get($path)->assertRedirect('/cognito/login');
        }
        $this->getJson('/dashboard')->assertUnauthorized()->assertExactJson(['error' => 'cognito_authentication_required']);
    }

    public function test_existing_auth_middleware_cannot_redirect_guests_to_a_missing_local_login_route(): void
    {
        config(['cognito.protect_web_routes' => true]);
        $this->get('/existing-auth')->assertRedirect('/cognito/login');
        $this->getJson('/existing-auth')->assertUnauthorized()->assertExactJson(['error' => 'cognito_authentication_required']);
    }

    public function test_route_name_and_path_exceptions_allow_only_configured_pages(): void
    {
        config(['cognito.protect_web_routes' => true, 'cognito.public_routes' => ['public.*'], 'cognito.public_paths' => ['/', '/about', 'legal/*']]);
        foreach (['/', '/contact', '/about?tab=one', '/legal/terms'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/about-team')->assertRedirect('/cognito/login');
        $this->get('/dashboard')->assertRedirect('/cognito/login');
    }

    public function test_only_real_cognito_endpoints_are_exempt_not_every_route_under_its_prefix(): void
    {
        config(['cognito.protect_web_routes' => true]);
        $this->get('/cognito/private')->assertRedirect('/cognito/login');
        $this->get('/unguarded-password')->assertRedirect('/cognito/login');
        $this->get('/cognito/login')->assertRedirect();
        $this->get('/cognito/callback')->assertForbidden();
        $this->get('/cognito/signed-out')->assertOk()->assertSee('Signed out');
        $this->get('/cognito/reauthenticate')->assertRedirect();
        $this->post('/cognito/logout')->assertRedirect();
        Http::assertNothingSent();
    }

    public function test_non_web_api_routes_keep_their_own_authentication(): void
    {
        config(['cognito.protect_web_routes' => true]);
        $this->getJson('/api/ping')->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_local_authentication_alone_does_not_bypass_automatic_cognito_protection(): void
    {
        config(['cognito.protect_web_routes' => true]);
        $user = FeatureUser::create(['name' => 'Local', 'email' => 'local@example.test', 'password' => 'local-password']);
        $this->actingAs($user)->get('/dashboard')->assertRedirect('/cognito/login');
        $this->get('/existing-auth')->assertRedirect('/cognito/login');
    }

    public function test_default_preserves_public_pages_and_laravel_login_while_allowing_explicit_protection(): void
    {
        Route::middleware('web')->group(function () {
            Route::get('/login', fn () => 'local login')->name('login');
            Route::post('/login', function (Request $request) {
                abort_unless(Auth::attempt($request->only('email', 'password')), 422);
                $request->session()->regenerate();

                return redirect('/existing-auth');
            });
        });
        FeatureUser::create(['name' => 'Local', 'email' => 'local@example.test', 'password' => 'local-password']);

        $this->assertFalse(config('cognito.protect_web_routes'));
        $this->get('/')->assertOk();
        $this->get('/dashboard')->assertOk();
        $this->get('/existing-auth')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('local login');
        $this->post('/login', ['email' => 'local@example.test', 'password' => 'local-password'])->assertRedirect('/existing-auth');
        $this->get('/existing-auth')->assertOk();
        $this->get('/explicit')->assertRedirect('/cognito/login');
    }

    public function test_protected_post_does_not_replace_a_saved_get_destination(): void
    {
        config(['cognito.protect_web_routes' => true]);
        $this->withSession(['url.intended' => '/dashboard?tab=original'])->post('/submit')->assertRedirect('/cognito/login');
        $this->assertSame('/dashboard?tab=original', session('url.intended'));
    }

    public function test_guest_returns_to_intended_page_after_a_real_signed_login_without_loops(): void
    {
        config(['cognito.protect_web_routes' => true, 'cognito.provisioning.create_users' => true]);
        $this->get('/dashboard?tab=one')->assertRedirect('/cognito/login');
        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->withCookie(config('session.cookie'), session()->getId());
        $claims = $this->claims();
        unset($claims['nonce']);
        Http::fake([
            'https://test.auth.*' => Http::response(['id_token' => JWT::encode($claims, Keys::private(), 'RS256', 'test-key')]),
            'https://cognito-idp.*' => Http::response(['keys' => [Keys::jwk()]]),
        ]);
        $this->get('/cognito/callback?'.http_build_query(['code' => 'code', 'state' => $query['state']]))->assertRedirect('/dashboard?tab=one');
        $this->get('/dashboard?tab=one')->assertOk()->assertSee('dashboard');
        $this->get('/existing-auth')->assertOk();
        $this->post('/cognito/logout')->assertRedirect();
        $this->get('/dashboard')->assertRedirect('/cognito/login');
    }
}
