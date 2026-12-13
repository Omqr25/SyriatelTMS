<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});
Route::view('/reset-password', 'auth.reset-password')
    ->middleware(\App\Http\Middleware\RequireSecureTransport::class)
    ->name('password.reset');
