<?php

namespace RSL\LaravelCognito\Tests;

use RSL\LaravelCognito\CognitoServiceProvider;

final class MinimalConfigurationTest extends TestCase
{
    private function connectionSettings(): array
    {
        return array_intersect_key(config('cognito'), require __DIR__.'/../config/cognito.php');
    }

    public function test_seven_connection_values_are_enough_to_start_broker_login(): void
    {
        config(['cognito' => $this->connectionSettings()]);
        (new CognitoServiceProvider($this->app))->register();

        $response = $this->get('/cognito/login')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('testclient', $query['client_id']);
        $this->assertSame(['client_id', 'response_type', 'scope', 'redirect_uri', 'state'], array_keys($query));
        $this->assertFalse(config('cognito.password.enabled'));
        $this->assertFalse(config('cognito.migration.enabled'));
        $this->assertFalse(config('cognito.sync.registration'));
    }

    public function test_host_can_add_only_needed_options_without_losing_nested_defaults(): void
    {
        config(['cognito' => $this->connectionSettings() + [
            'roles' => ['enabled' => true, 'map' => ['writer' => ['editor']], 'preserve' => []],
            'routes' => ['prefix' => 'sso'],
            'public_routes' => ['health'],
        ]]);
        (new CognitoServiceProvider($this->app))->register();

        $this->assertTrue(config('cognito.roles.enabled'));
        $this->assertSame('custom:user_role', config('cognito.roles.claim'));
        $this->assertSame(['writer' => ['editor']], config('cognito.roles.map'));
        $this->assertSame([], config('cognito.roles.preserve'));
        $this->assertSame('sso', config('cognito.routes.prefix'));
        $this->assertSame('cognito.', config('cognito.routes.name_prefix'));
        $this->assertTrue(config('cognito.routes.enabled'));
        $this->assertSame(['health'], config('cognito.public_routes'));
    }
}
