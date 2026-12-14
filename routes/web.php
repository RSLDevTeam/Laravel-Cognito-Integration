<?php

use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;
use RSL\LaravelCognito\Http\Controllers\InstallerSetupController;
use RSL\LaravelCognito\Http\Controllers\PasswordController;
use RSL\LaravelCognito\Http\Controllers\RoleSetupController;
use RSL\LaravelCognito\Http\Controllers\SettingsController;
use RSL\LaravelCognito\Http\Middleware\RecentAuthentication;
use RSL\LaravelCognito\Http\Middleware\RoleSetupAccess;

Route::middleware('web')->prefix(config('cognito.routes.prefix'))->name(config('cognito.routes.name_prefix'))->group(function () {
    Route::get('settings', [SettingsController::class, 'show'])->name('settings');
    Route::post('settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('settings/return', [SettingsController::class, 'returnToApplication'])->name('settings.return');
    Route::get('setup', [InstallerSetupController::class, 'show'])->name('setup');
    Route::middleware(RoleSetupAccess::class)->group(function () {
        Route::post('settings/roles', [RoleSetupController::class, 'saveChoices'])->name('settings.roles');
        Route::get('role-setup', [RoleSetupController::class, 'show'])->name('role-setup');
        Route::post('role-setup/initialize', [RoleSetupController::class, 'initialize'])->name('role-setup.initialize');
        Route::post('role-setup/roles', [RoleSetupController::class, 'createRole'])->name('role-setup.roles');
        Route::patch('role-setup/roles', [RoleSetupController::class, 'renameRole'])->name('role-setup.roles.rename');
        Route::delete('role-setup/roles', [RoleSetupController::class, 'deleteRole'])->name('role-setup.roles.delete');
        Route::post('role-setup', [RoleSetupController::class, 'save'])->name('role-setup.save');
    });
    // Hold the session lock for the complete callback, including network and local resolution.
    Route::get('login', [AuthenticationController::class, 'login'])->block(120, 10)->name('login');
    Route::get('callback', [AuthenticationController::class, 'callback'])->block(120, 10)->name('callback');
    Route::post('logout', [AuthenticationController::class, 'logout'])->block(120, 10)->name('logout');
    Route::get('reauthenticate', [AuthenticationController::class, 'reauthenticate'])->block(120, 10)->name('reauthenticate');
    if (config('cognito.password.enabled')) {
        Route::middleware([RecentAuthentication::class, 'throttle:cognito-password'])->group(function () {
            Route::get('password', [PasswordController::class, 'show'])->block(120, 10)->name('password');
            Route::post('password', [PasswordController::class, 'update'])->block(120, 10)->name('password.update');
        });
    }
    Route::get('signed-out', [AuthenticationController::class, 'signedOut'])->name('signed-out');
});
