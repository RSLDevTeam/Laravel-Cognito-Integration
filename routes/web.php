<?php

use Illuminate\Support\Facades\Route;
use RSL\LaravelCognito\Http\Controllers\AuthenticationController;

Route::middleware('web')->prefix(config('cognito.routes.prefix'))->name(config('cognito.routes.name_prefix'))->group(function () {
    // Hold the session lock for the complete callback, including network and local resolution.
    Route::get('login', [AuthenticationController::class, 'login'])->block(120, 10)->name('login');
    Route::get('callback', [AuthenticationController::class, 'callback'])->block(120, 10)->name('callback');
    Route::post('logout', [AuthenticationController::class, 'logout'])->block(120, 10)->name('logout');
    Route::get('signed-out', [AuthenticationController::class, 'signedOut'])->name('signed-out');
});
