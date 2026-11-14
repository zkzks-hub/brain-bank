<?php

use App\Http\Controllers\ReviewSessionController;
use App\Http\Controllers\SignInController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Guests see the sign-in screen at / and nothing else.
Route::get('/', [SignInController::class, 'show'])->name('login');

Route::post('/sign-in', [SignInController::class, 'store'])->middleware('guest')->name('sign-in');

// The design system reference: Super Admin only; anyone else gets "not found".
Route::get('/design', fn (Request $request) => $request->user()->is_super_admin ? view('design') : abort(404))
    ->middleware('auth')->name('design');

Route::post('/sign-out', [SignInController::class, 'destroy'])->middleware('auth')->name('sign-out');

// Review card session (B4). A prototype with sample cards for now: Super Admin only.
Route::middleware('auth')->controller(ReviewSessionController::class)->group(function () {
    Route::get('/review', 'show')->name('review');
    Route::post('/review/restart', 'restart')->name('review.restart');
    Route::post('/review/{card}', 'decide')->whereNumber('card')->name('review.decide');
    Route::post('/review/{card}/undo', 'undo')->whereNumber('card')->name('review.undo');
});

// Any other address: guests go back to /, signed-in users get "not found".
Route::fallback(fn () => auth()->check() ? abort(404) : redirect('/'))
    ->where('fallbackPlaceholder', '^(?!api(/|$)).*');
