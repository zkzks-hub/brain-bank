<?php

use App\Http\Controllers\Account\SecurityController;
use App\Http\Controllers\Account\TwoStepController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\Platform\CompanyController;
use App\Http\Controllers\Platform\ContractController;
use App\Http\Controllers\Platform\InvitationController as PlatformInvitationController;
use App\Http\Controllers\ReviewSessionController;
use App\Http\Controllers\SignInController;
use App\Http\Controllers\TwoStepChallengeController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Guests see the sign-in screen at / and nothing else.
Route::get('/', [SignInController::class, 'show'])->name('login');

Route::post('/sign-in', [SignInController::class, 'store'])->middleware('guest')->name('sign-in');

// Guests: the two-step code after the password, forgotten password, invitation links.
Route::middleware('guest')->group(function () {
    Route::get('/sign-in/code', [TwoStepChallengeController::class, 'show'])->name('two-step.challenge');
    Route::post('/sign-in/code', [TwoStepChallengeController::class, 'store'])->name('two-step.verify');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'send'])->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->name('password.update');
    Route::get('/invitation/{token}', [InvitationController::class, 'show'])->name('invitation.show');
    Route::post('/invitation/{token}', [InvitationController::class, 'accept'])->name('invitation.accept');
});

// Your own account: password, two-step verification, open sessions.
Route::middleware('auth')->prefix('account')->name('account.')->group(function () {
    Route::get('/security', [SecurityController::class, 'show'])->name('security');
    Route::put('/password', [SecurityController::class, 'password'])->name('password');
    Route::post('/sessions/end-others', [SecurityController::class, 'endOtherSessions'])->name('sessions.end');
    Route::get('/two-step', [TwoStepController::class, 'show'])->name('two-step');
    Route::post('/two-step', [TwoStepController::class, 'store'])->name('two-step.store');
    Route::delete('/two-step', [TwoStepController::class, 'destroy'])->name('two-step.destroy');
    Route::get('/two-step/recovery-codes', [TwoStepController::class, 'codes'])->name('recovery-codes');
    Route::post('/two-step/recovery-codes', [TwoStepController::class, 'replaceCodes'])->name('recovery-codes.replace');
});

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
    Route::get('/{company}/invitations/new', [PlatformInvitationController::class, 'create'])->whereNumber('company')->name('invitations.create');
    Route::post('/{company}/invitations', [PlatformInvitationController::class, 'store'])->whereNumber('company')->name('invitations.store');
    Route::post('/{company}/invitations/{invitation}/resend', [PlatformInvitationController::class, 'resend'])->whereNumber(['company', 'invitation'])->name('invitations.resend');
    Route::delete('/{company}/invitations/{invitation}', [PlatformInvitationController::class, 'destroy'])->whereNumber(['company', 'invitation'])->name('invitations.destroy');
});

// Any other address: guests go back to /, signed-in users get "not found".
Route::fallback(fn () => auth()->check() ? abort(404) : redirect('/'))
    ->where('fallbackPlaceholder', '^(?!api(/|$)).*');
