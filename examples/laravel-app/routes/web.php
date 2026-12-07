<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'home')->name('home');
Route::view('/account', 'account')->middleware('cognito')->block(120, 10);
