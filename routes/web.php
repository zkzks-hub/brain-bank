<?php

use App\Http\Controllers\Platform\CompanyController;
use App\Http\Controllers\Platform\ContractController;
use App\Http\Controllers\ReviewSessionController;
use App\Http\Controllers\SignInController;
use App\Http\Controllers\WorkspaceController;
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

// Switch the company you work in (members), or open one (Super Admin).
Route::post('/workspace', [WorkspaceController::class, 'switch'])->middleware('auth')->name('workspace.switch');

// Platform: companies and their contracts. Super Admin only; anyone else gets "not found".
Route::middleware(['auth', 'super-admin'])->prefix('platform/companies')->name('platform.')->group(function () {
    Route::get('/', [CompanyController::class, 'index'])->name('companies');
    Route::get('/new', [CompanyController::class, 'create'])->name('companies.create');
    Route::post('/', [CompanyController::class, 'store'])->name('companies.store');
    Route::get('/{company}', [CompanyController::class, 'show'])->whereNumber('company')->name('companies.show');
    Route::get('/{company}/edit', [CompanyController::class, 'edit'])->whereNumber('company')->name('companies.edit');
    Route::put('/{company}', [CompanyController::class, 'update'])->whereNumber('company')->name('companies.update');
    Route::get('/{company}/contracts/new', [ContractController::class, 'create'])->whereNumber('company')->name('contracts.create');
    Route::post('/{company}/contracts', [ContractController::class, 'store'])->whereNumber('company')->name('contracts.store');
    Route::get('/{company}/contracts/{contract}/edit', [ContractController::class, 'edit'])->whereNumber(['company', 'contract'])->name('contracts.edit');
    Route::put('/{company}/contracts/{contract}', [ContractController::class, 'update'])->whereNumber(['company', 'contract'])->name('contracts.update');
});

// Any other address: guests go back to /, signed-in users get "not found".
Route::fallback(fn () => auth()->check() ? abort(404) : redirect('/'))
    ->where('fallbackPlaceholder', '^(?!api(/|$)).*');
