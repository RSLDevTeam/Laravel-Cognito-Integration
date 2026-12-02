<?php

namespace RSL\LaravelCognito\Tests;

use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;

final class RoutesDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cognito.routes.enabled', false);
    }

    protected function defineRoutes($router): void
    {
        Route::middleware('web')->get('/own-login', [AuthenticationController::class, 'login'])->block(120, 10)->name('cognito.login');
    }

    public function test_routes_are_opt_in_and_custom_controller_routes_work(): void
    {
        $this->get('/cognito/login')->assertNotFound();
        $this->get('/own-login')->assertRedirect();
    }
}
