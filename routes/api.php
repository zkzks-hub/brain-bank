<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Called by the signed-in browser (session + CSRF). Guests get 401 everywhere.
Route::middleware('auth')->group(function () {
    Route::get('/me', fn (Request $request) => [
        'id' => $request->user()->id,
        'name' => $request->user()->name,
    ]);
});

Route::any('/', fn () => abort(auth()->check() ? 404 : 401));
Route::fallback(fn () => abort(auth()->check() ? 404 : 401));
