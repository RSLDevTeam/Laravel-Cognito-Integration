<?php

use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Controllers\MigrationController;
use RSL\LaravelCognito\Http\Middleware\MigrationSignature;

// Server-to-server endpoints: no web session or CSRF middleware.
Route::prefix('api/cognito-migrate/v1')->middleware(['throttle:cognito-migration', MigrationSignature::class])->group(function () {
    Route::post('verify', [MigrationController::class, 'verify'])->name('cognito.migration.verify');
    Route::post('lookup', [MigrationController::class, 'lookup'])->name('cognito.migration.lookup');
});
