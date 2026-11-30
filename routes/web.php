<?php

use App\Http\Controllers\Account\SecurityController;
use App\Http\Controllers\AdvisorController;
use App\Http\Controllers\AdvisorTestController;
use App\Http\Controllers\AskController;
use App\Http\Controllers\Account\TwoStepController;
use App\Http\Controllers\Account\TwoStepMoveController;
use App\Http\Controllers\Company\ActivityController;
use App\Http\Controllers\Company\BoostController;
use App\Http\Controllers\Company\DepartmentController;
use App\Http\Controllers\Company\PeopleController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\Knowledge\FactController as DeskFactController;
use App\Http\Controllers\Knowledge\FamilyController as DeskFamilyController;
use App\Http\Controllers\Knowledge\GapController;
use App\Http\Controllers\Knowledge\QueueController;
use App\Http\Controllers\Publish\PreviewController;
use App\Http\Controllers\Publish\PublishController;
use App\Http\Controllers\Publish\SiteSyncController;
use App\Http\Controllers\Knowledge\SourceController as DeskSourceController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PilotController;
use App\Http\Controllers\Platform\AccountController;
use App\Http\Controllers\Platform\ActivityController as PlatformActivityController;
use App\Http\Controllers\Platform\AiAccountController;
use App\Http\Controllers\Platform\AiCallController;
use App\Http\Controllers\Platform\AiCapController;
use App\Http\Controllers\Platform\AiConsentController;
use App\Http\Controllers\Platform\AiModelController;
use App\Http\Controllers\Platform\AiProviderController;
use App\Http\Controllers\Platform\AiTaskController;
use App\Http\Controllers\Platform\AiUsageController;
use App\Http\Controllers\Platform\CardController;
use App\Http\Controllers\Platform\CatalogFamilyController;
use App\Http\Controllers\Platform\CatalogSourceController;
use App\Http\Controllers\Platform\CompanyController;
use App\Http\Controllers\Platform\ContractController;
use App\Http\Controllers\Platform\BillingController;
use App\Http\Controllers\Platform\FactController;
use App\Http\Controllers\Platform\InvitationController as PlatformInvitationController;
use App\Http\Controllers\Platform\SiteConnectorController;
use App\Http\Controllers\Platform\StatementController;
use App\Http\Controllers\Platform\TrustedBrowserPolicyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\Rewards\PointsController;
use App\Http\Controllers\Review\AddController as ReviewAddController;
use App\Http\Controllers\Review\FamilyController as ReviewFamilyController;
use App\Http\Controllers\Review\TestController as ReviewTestController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\SignInController;
use App\Http\Controllers\SummaryController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\TwoStepChallengeController;
use App\Http\Controllers\WeeklyEmailController;
use App\Http\Controllers\UsageController;
use App\Http\Controllers\Work\DiscussionController;
use App\Http\Controllers\Work\TaskController;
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

// The weekly email (S7 part 4, docs/KNOWLEDGE.md "Review app, part 4"). The sign-in link: opening it
// shows a button, pressing it signs in once (App\Knowledge\WeeklyEmails). Stopping the email: a signed
// address, no sign-in, which also takes mail apps' one-click POST (so it has no CSRF token).
Route::middleware('throttle:20,1')->group(function () {
    Route::get('/sign-in/link/{token}', [WeeklyEmailController::class, 'link'])->name('weekly-link.show');
    Route::post('/sign-in/link/{token}', [WeeklyEmailController::class, 'signIn'])->name('weekly-link.use');
    Route::get('/weekly-email/stop/{user}', [WeeklyEmailController::class, 'stopPage'])->whereNumber('user')->middleware('signed:relative')->name('weekly-email.stop');
    Route::post('/weekly-email/stop/{user}', [WeeklyEmailController::class, 'stop'])->whereNumber('user')->middleware('signed:relative')->name('weekly-email.stop.confirm');
});

// Notifications (S8 part 2, docs/WORK.md "Part 2"). Stopping the emails from their link: a signed
// address, no sign-in, which also takes mail apps' one-click POST (so it has no CSRF token).
Route::middleware('throttle:20,1')->group(function () {
    Route::get('/notifications/email/stop/{user}', [NoticeController::class, 'stopPage'])->whereNumber('user')->middleware('signed:relative')->name('notices.stop');
    Route::post('/notifications/email/stop/{user}', [NoticeController::class, 'stop'])->whereNumber('user')->middleware('signed:relative')->name('notices.stop.confirm');
});

// The bell: my notifications, across my companies. Opening one opens its company, then its object.
Route::middleware('auth')->group(function () {
    Route::get('/notifications', [NoticeController::class, 'index'])->name('notices');
    Route::post('/notifications/read', [NoticeController::class, 'readAll'])->name('notices.read');
    Route::get('/notifications/{notice}/open', [NoticeController::class, 'open'])->whereNumber('notice')->name('notices.open');
    Route::put('/profile/notifications', [NoticeController::class, 'update'])->name('profile.notifications');
});

// Your own account: password, two-step verification, open sessions.
Route::middleware('auth')->prefix('account')->name('account.')->group(function () {
    Route::get('/security', [SecurityController::class, 'show'])->name('security');
    Route::put('/password', [SecurityController::class, 'password'])->name('password');
    Route::post('/sessions/end-others', [SecurityController::class, 'endOtherSessions'])->name('sessions.end');
    Route::delete('/trusted-browsers/{browser}', [SecurityController::class, 'forgetBrowser'])->whereNumber('browser')->name('trusted-browsers.forget');
    Route::delete('/trusted-browsers', [SecurityController::class, 'forgetAllBrowsers'])->name('trusted-browsers.forget-all');
    Route::get('/two-step', [TwoStepController::class, 'show'])->name('two-step');
    Route::post('/two-step', [TwoStepController::class, 'store'])->name('two-step.store');
    Route::delete('/two-step', [TwoStepController::class, 'destroy'])->name('two-step.destroy');
    Route::post('/two-step/move', [TwoStepMoveController::class, 'start'])->name('two-step.move.start');
    Route::get('/two-step/move', [TwoStepMoveController::class, 'show'])->name('two-step.move');
    Route::put('/two-step/move', [TwoStepMoveController::class, 'finish'])->name('two-step.move.finish');
    Route::delete('/two-step/move', [TwoStepMoveController::class, 'cancel'])->name('two-step.move.cancel');
    Route::get('/two-step/recovery-codes', [TwoStepController::class, 'codes'])->name('recovery-codes');
    Route::post('/two-step/recovery-codes', [TwoStepController::class, 'replaceCodes'])->name('recovery-codes.replace');
});

// The design system reference: Super Admin only; anyone else gets "not found".
Route::get('/design', fn (Request $request) => $request->user()->is_super_admin ? view('design') : abort(404))
    ->middleware('auth')->name('design');

// Help: the user manual (docs/help). Signed in: the pages for your role. Guests: the
// sign-in pages only; any other help address sends them to sign in (HelpController).
Route::get('/help', [HelpController::class, 'index'])->name('help');
Route::get('/help/{page}', [HelpController::class, 'show'])->where('page', \App\Help\Manual::NAME)->name('help.show');

// Light, dark or the device setting: kept on the account when signed in, in this browser always (App\Support\Theme).
Route::put('/theme', ThemeController::class)->name('theme');

Route::post('/sign-out', [SignInController::class, 'destroy'])->middleware('auth')->name('sign-out');

// The review app (S7, B2 and B4): the Super Admin inside a company, and the company's people with R1
// (App\Knowledge\Review::canReview); everyone else, and anyone else's session, gets "not found".
Route::middleware('auth')->controller(ReviewController::class)->prefix('review')->name('review')->group(function () {
    Route::get('/', 'home');
    Route::post('/sessions', 'start')->name('.start');
    Route::get('/sessions/{session}', 'show')->whereNumber('session')->name('.session');
    Route::post('/sessions/{session}/cards/{card}', 'decide')->whereNumber(['session', 'card'])->name('.decide');
    Route::post('/sessions/{session}/decisions/{review}/undo', 'undo')->whereNumber(['session', 'review'])->name('.undo');
    Route::post('/sessions/{session}/end', 'end')->whereNumber('session')->name('.end');
});

// The review app, part 2 (S7, B3 and B5): a family's summary for reviewers (R1) and people who add
// knowledge (R2); Add, and the person's own texts, for R2 only. Anything else gets "not found".
Route::middleware('auth')->prefix('review')->name('review.')->group(function () {
    Route::get('/families', [ReviewFamilyController::class, 'index'])->name('families');
    Route::get('/families/{family}', [ReviewFamilyController::class, 'show'])->whereNumber('family')->name('families.show');
    Route::get('/families/{family}/add', [ReviewAddController::class, 'create'])->whereNumber('family')->name('add');
    Route::post('/families/{family}/add', [ReviewAddController::class, 'store'])->whereNumber('family')->name('add.store');
    Route::get('/added', [ReviewAddController::class, 'index'])->name('added');
    Route::get('/added/{addition}', [ReviewAddController::class, 'show'])->whereNumber('addition')->name('added.show');
    Route::post('/added/{addition}/send', [ReviewAddController::class, 'send'])->whereNumber('addition')->name('added.send');
    Route::post('/added/{addition}/discard', [ReviewAddController::class, 'discard'])->whereNumber('addition')->name('added.discard');
    Route::post('/added/{addition}/again', [ReviewAddController::class, 'again'])->whereNumber('addition')->name('added.again');
});

// The review app, part 3 (S7, B6): Test. People with R3 ask a customer question about a family, see the
// answer from what the company checked, with its sources, and rate it; the Super Admin inside the
// company looks. Rating and trying again: the person who asked that answer. Anything else: "not found".
Route::middleware('auth')->prefix('review')->name('review.')->controller(ReviewTestController::class)->group(function () {
    Route::get('/families/{family}/test', 'create')->whereNumber('family')->name('test');
    Route::post('/families/{family}/test', 'store')->whereNumber('family')->name('test.store');
    Route::get('/tests', 'index')->name('tests');
    Route::get('/tests/{case}', 'show')->whereNumber('case')->name('tests.show');
    Route::post('/tests/{case}/again', 'again')->whereNumber('case')->name('tests.again');
    Route::post('/tests/{case}/remove', 'remove')->whereNumber('case')->name('tests.remove');
    Route::post('/answers/{run}/rate', 'rate')->whereNumber('run')->name('answers.rate');
    Route::post('/answers/{run}/retry', 'retry')->whereNumber('run')->name('answers.retry');
});

// Switch the company you work in (members), or open one (Super Admin).
Route::post('/workspace', [WorkspaceController::class, 'switch'])->middleware('auth')->name('workspace.switch');

// Inside the current company: people, departments (the CEOs and the Super Admin),
// the activity log (scoped by permission switches) and my profile.
Route::middleware('auth')->group(function () {
    Route::get('/profile', ProfileController::class)->name('profile');
    Route::put('/profile/weekly-email', [WeeklyEmailController::class, 'update'])->name('profile.weekly');

    Route::controller(PeopleController::class)->prefix('people')->name('people')->group(function () {
        Route::get('/', 'index');
        Route::get('/{membership}', 'show')->whereNumber('membership')->name('.show');
        Route::put('/{membership}/department', 'department')->whereNumber('membership')->name('.department');
        Route::put('/{membership}/permissions', 'permissions')->whereNumber('membership')->name('.permissions');
        Route::put('/{membership}/level', 'level')->whereNumber('membership')->name('.level');
        Route::post('/{membership}/disable', 'disable')->whereNumber('membership')->name('.disable');
        Route::post('/{membership}/enable', 'enable')->whereNumber('membership')->name('.enable');
    });

    Route::controller(DepartmentController::class)->prefix('departments')->name('departments')->group(function () {
        Route::get('/', 'index');
        Route::get('/new', 'create')->name('.create');
        Route::post('/', 'store')->name('.store');
        Route::get('/{department}/edit', 'edit')->whereNumber('department')->name('.edit');
        Route::put('/{department}', 'update')->whereNumber('department')->name('.update');
        Route::post('/{department}/retire', 'retire')->whereNumber('department')->name('.retire');
        Route::post('/{department}/restore', 'restore')->whereNumber('department')->name('.restore');
    });

    Route::get('/activity', [ActivityController::class, 'index'])->name('activity');
    // The weekly summary (plan 7): the company's CEOs and the Super Admin.
    Route::get('/activity/summary', [SummaryController::class, 'forCompany'])->name('activity.summary');
    Route::get('/activity/export', [ActivityController::class, 'export'])->name('activity.export');

    // AI effort boosts (plan 8.7): a person asks; the company's CEOs and the Super Admin answer.
    Route::post('/profile/boost', [BoostController::class, 'ask'])->name('boosts.ask');
    Route::controller(BoostController::class)->prefix('boosts')->name('boosts')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->name('.store');
        Route::post('/{boost}/grant', 'grant')->whereNumber('boost')->name('.grant');
        Route::post('/{boost}/decline', 'decline')->whereNumber('boost')->name('.decline');
        Route::post('/{boost}/revoke', 'revoke')->whereNumber('boost')->name('.revoke');
    });
});

// Usage and invoices (docs/BILLING.md): the company's month at its price and its invoices, for its CEOs and the
// Super Admin inside it. Anyone else gets "not found".
Route::middleware('auth')->controller(UsageController::class)->prefix('usage')->name('usage')->group(function () {
    Route::get('/', 'index');
    Route::get('/invoices/{invoice}', 'invoice')->whereNumber('invoice')->name('.invoices.show');
    Route::get('/invoices/{invoice}/csv', 'csv')->whereNumber('invoice')->name('.invoices.csv');
});

// Ask (S10 part 3, docs/ASK.md): a person's own conversations with the company's knowledge, for the company's
// people with C1; their own only. The company's CEOs and the Super Admin open the list page to decide whether
// general answers are allowed. Anything else gets "not found".
Route::middleware('auth')->controller(AskController::class)->prefix('ask')->name('ask')->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store')->middleware('throttle:30,1')->name('.store');
    Route::put('/setting', 'setting')->name('.setting');
    Route::get('/{chat}', 'show')->whereNumber('chat')->name('.show');
    Route::post('/{chat}', 'follow')->whereNumber('chat')->middleware('throttle:30,1')->name('.follow');
    Route::post('/{chat}/delete', 'destroy')->whereNumber('chat')->name('.delete');
    Route::post('/answers/{message}/general', 'generalAnswer')->whereNumber('message')->middleware('throttle:30,1')->name('.general');
    Route::post('/answers/{message}/board', 'board')->whereNumber('message')->name('.board');
    Route::post('/answers/{message}/retry', 'retry')->whereNumber('message')->name('.retry');
    Route::post('/asked/{asked}/withdraw', 'withdraw')->whereNumber('asked')->name('.withdraw');
});

// Points and badges (S10, docs/REWARDS.md): everyone in the company sees their own and the department totals; the
// company's CEOs and the Super Admin see every line and every person, change the values, the badge thresholds and the
// ranking switch, and take a line back with a reason.
Route::middleware('auth')->controller(PointsController::class)->prefix('points')->name('points')->group(function () {
    Route::get('/', 'index');
    Route::put('/values', 'values')->name('.values');
    Route::put('/badges', 'badges')->name('.badges');
    Route::post('/{line}/take-back', 'takeBack')->whereNumber('line')->middleware('throttle:30,1')->name('.take-back');
});

// The knowledge desk inside the current company (S6, docs/KNOWLEDGE.md "Knowledge desk"): the
// Super Admin, CEOs and anyone with a knowledge switch (K1 to K5); everyone else gets "not found".
Route::middleware('auth')->controller(DeskFactController::class)->prefix('knowledge/facts')->name('knowledge.facts')->group(function () {
    Route::get('/', 'index');
    Route::post('/bulk-approve', 'bulk')->name('.bulk');
    Route::post('/bulk/{batch}/undo', 'undo')->name('.undo');
    Route::get('/{fact}', 'show')->whereNumber('fact')->name('.show');
    Route::post('/{fact}/decision', 'decide')->whereNumber('fact')->name('.decide');
    Route::put('/{fact}/visibility', 'visibility')->whereNumber('fact')->name('.visibility');
});

// Families and sources on the desk (S6 part 2): the platform's screens inside the current company.
// Seeing: as the facts above. Running a step, fetching, the allowed list: K1. The report CSV: K1 or M4.
Route::middleware('auth')->controller(DeskFamilyController::class)->prefix('knowledge/families')->name('knowledge.families')->group(function () {
    Route::get('/', 'index');
    Route::get('/{family}', 'show')->whereNumber('family')->name('.show');
    Route::post('/{family}/check', 'check')->whereNumber('family')->name('.check');
    Route::get('/{family}/defects.csv', 'csv')->whereNumber('family')->name('.csv');
    Route::post('/{family}/sources', 'sources')->whereNumber('family')->name('.sources');
    Route::post('/{family}/extract', 'extract')->whereNumber('family')->name('.extract');
    Route::get('/{family}/statements', 'statements')->whereNumber('family')->name('.statements');
    Route::get('/{family}/live', 'live')->whereNumber('family')->name('.live');
    Route::post('/{family}/reading/pause', 'pause')->whereNumber('family')->name('.reading.pause');
    Route::post('/{family}/reading/resume', 'resume')->whereNumber('family')->name('.reading.resume');
    Route::get('/{family}/cards', 'cards')->whereNumber('family')->name('.cards');
    Route::post('/{family}/cards/draft', 'draft')->whereNumber('family')->name('.cards.draft');
    Route::post('/{family}/cards/build', 'build')->whereNumber('family')->name('.cards.build');
});
Route::middleware('auth')->controller(DeskSourceController::class)->prefix('knowledge/sources')->name('knowledge.sources')->group(function () {
    Route::get('/', 'index');
    Route::post('/hosts', 'allow')->name('.allow');
    Route::delete('/hosts/{host}', 'disallow')->whereNumber('host')->name('.disallow');
    Route::get('/{source}', 'show')->whereNumber('source')->name('.show');
    Route::post('/{source}/fetch', 'fetch')->whereNumber('source')->name('.fetch');
    Route::get('/{source}/snapshots/{snapshot}', 'download')->whereNumber(['source', 'snapshot'])->name('.download');
});

// The review queue and gaps (S6 part 3). Seeing: as the facts above. Giving cards to a person:
// the Super Admin, CEOs and C4. Looking for gaps again, dismissing and reopening one: K1.
Route::middleware('auth')->controller(QueueController::class)->prefix('knowledge/queue')->name('knowledge.queue')->group(function () {
    Route::get('/', 'index');
    Route::post('/assign', 'assign')->name('.assign');
});
Route::middleware('auth')->controller(GapController::class)->prefix('knowledge/gaps')->name('knowledge.gaps')->group(function () {
    Route::get('/', 'index');
    Route::post('/refresh', 'refresh')->name('.refresh');
    Route::post('/{gap}/dismiss', 'dismiss')->whereNumber('gap')->name('.dismiss');
    Route::post('/{gap}/reopen', 'reopen')->whereNumber('gap')->name('.reopen');
});

// Work routing (S8 part 1, docs/WORK.md): the open board for people who review cards (R1) or add
// knowledge (R2); the task desk for the Super Admin, CEOs and C4; a task's page for whoever may see it.
Route::middleware('auth')->controller(TaskController::class)->group(function () {
    Route::get('/board', 'board')->name('board');
    Route::get('/tasks', 'index')->name('tasks');
    Route::get('/tasks/{task}', 'show')->whereNumber('task')->name('tasks.show');
    Route::post('/tasks/{task}/claim', 'claim')->whereNumber('task')->name('tasks.claim');
    Route::post('/tasks/{task}/give-back', 'giveBack')->whereNumber('task')->name('tasks.give-back');
    Route::post('/tasks/{task}/forward', 'forward')->whereNumber('task')->name('tasks.forward');
    Route::post('/tasks/{task}/assign', 'assign')->whereNumber('task')->name('tasks.assign');
});

// Discussion (S8 part 3, docs/WORK.md "Part 3"): the comment thread of a review card, a fact or a gap,
// with mentions, for whoever sees the object.
Route::middleware('auth')->controller(DiscussionController::class)->prefix('discussions')->name('discussions.')->group(function () {
    Route::get('/{type}/{id}', 'show')->where('type', 'card|fact|gap')->whereNumber('id')->name('show');
    Route::post('/{type}/{id}', 'store')->where('type', 'card|fact|gap')->whereNumber('id')->middleware('throttle:20,1')->name('store');
    Route::post('/comments/{comment}/remove', 'remove')->whereNumber('comment')->name('remove');
});

// Publishing (S9 part 1, docs/PUBLISHING.md): the policy table, publish batches and the public copy,
// for the Super Admin, CEOs and people with K3, K4 or K5; everyone else gets "not found". Signing
// asks for the password, at most 6 tries a minute.
Route::middleware('auth')->controller(PublishController::class)->prefix('publish')->name('publish')->group(function () {
    Route::get('/', 'index');
    Route::get('/policy', 'policy')->name('.policy');
    Route::post('/policy', 'propose')->name('.policy.propose');
    Route::post('/policy/{policy}/sign', 'signPolicy')->whereNumber('policy')->middleware('throttle:6,1')->name('.policy.sign');
    Route::post('/policy/{policy}/discard', 'discardPolicy')->whereNumber('policy')->name('.policy.discard');
    Route::post('/batches', 'prepare')->name('.prepare');
    Route::get('/batches/{batch}', 'show')->whereNumber('batch')->name('.batch');
    Route::post('/batches/{batch}/sign', 'sign')->whereNumber('batch')->middleware('throttle:6,1')->name('.sign');
    Route::post('/batches/{batch}/discard', 'discard')->whereNumber('batch')->name('.discard');
    Route::post('/batches/{batch}/retry', 'retry')->whereNumber('batch')->name('.retry');
    Route::post('/batches/{batch}/roll-back', 'rollBack')->whereNumber('batch')->name('.roll-back');
});

// The public preview (S9 part 3, CEO desk, docs/DESK.md): what the public advisor may say, from the public copy,
// for the people who open Publish; one tap keeps a fact internal (anyone who sees it), at most 30 taps a minute.
Route::middleware('auth')->controller(PreviewController::class)->prefix('publish/preview')->name('publish.preview')->group(function () {
    Route::get('/', 'index');
    Route::post('/internal', 'keepInternal')->middleware('throttle:30,1')->name('.internal');
});
// Site sync (S9 part 2, docs/SITE-SYNC.md): what the company's site shows, its change batches and their state,
// for the Super Admin, CEOs and people with W1 or W2; everyone else gets "not found". W1 prepares a full batch.
Route::middleware('auth')->controller(SiteSyncController::class)->prefix('site-sync')->name('site-sync')->group(function () {
    Route::get('/', 'index');
    Route::get('/batches/{batch}', 'show')->whereNumber('batch')->name('.batch');
    Route::post('/full', 'full')->middleware('throttle:6,1')->name('.full');
});

// The website advisor (S11 part 1, screen A14, docs/ADVISOR.md): its conversations, the questions it could not
// answer and its settings, for the Super Admin, CEOs and people with M3; settings: CEOs and the Super Admin.
Route::middleware('auth')->controller(AdvisorController::class)->prefix('advisor')->name('advisor')->group(function () {
    Route::get('/', 'index');
    Route::get('/questions', 'questions')->name('.questions');
    Route::get('/conversations/{conversation}', 'show')->whereNumber('conversation')->name('.show');
    Route::get('/settings', 'settings')->name('.settings');
    Route::put('/settings', 'save')->middleware('throttle:20,1')->name('.save');
});
// The advisor's test set and its runs (S11 part 3, plan A15 and 8.6, docs/ADVISOR.md "Test set and gates"):
// read by the same people; questions changed by CEOs, the Super Admin and people with R3; runs by CEOs and the Super Admin.
Route::middleware('auth')->controller(AdvisorTestController::class)->prefix('advisor/tests')->name('advisor.tests')->group(function () {
    Route::get('/', 'index');
    Route::post('/runs', 'start')->middleware('throttle:30,1')->name('.start'); // TestRuns: one at a time, DAY_MAX a day
    Route::get('/runs/{run}', 'run')->whereNumber('run')->name('.run');
    Route::post('/runs/{run}/stop', 'stop')->whereNumber('run')->middleware('throttle:30,1')->name('.stop');
    Route::get('/questions', 'questions')->name('.questions');
    Route::post('/questions', 'store')->middleware('throttle:60,1')->name('.store');
    Route::post('/questions/from-review', 'fromReview')->middleware('throttle:30,1')->name('.from-review');
    Route::post('/questions/standard', 'standard')->middleware('throttle:30,1')->name('.standard');
    Route::get('/questions/{case}/edit', 'edit')->whereNumber('case')->name('.edit');
    Route::put('/questions/{case}', 'update')->whereNumber('case')->middleware('throttle:60,1')->name('.update');
    Route::delete('/questions/{case}', 'destroy')->whereNumber('case')->middleware('throttle:60,1')->name('.destroy');
});

// The pilot (S12, system plan section 17, docs/PILOT.md): a trial of the review work on one family with a few
// people, its readiness and its results against the targets, for the company's CEOs and the Super Admin inside it.
Route::middleware('auth')->controller(PilotController::class)->prefix('pilot')->name('pilot')->group(function () {
    Route::get('/', 'index');
    Route::get('/new', 'create')->name('.create');
    Route::post('/', 'store')->middleware('throttle:20,1')->name('.store');
    Route::get('/{pilot}', 'show')->whereNumber('pilot')->name('.show');
    Route::get('/{pilot}/edit', 'edit')->whereNumber('pilot')->name('.edit');
    Route::put('/{pilot}', 'update')->whereNumber('pilot')->middleware('throttle:20,1')->name('.update');
    Route::post('/{pilot}/end', 'end')->whereNumber('pilot')->middleware('throttle:20,1')->name('.end');
    Route::post('/{pilot}/cancel', 'cancel')->whereNumber('pilot')->middleware('throttle:20,1')->name('.cancel');
    Route::post('/{pilot}/decision', 'decide')->whereNumber('pilot')->middleware('throttle:20,1')->name('.decide');
    Route::get('/{pilot}/report', 'report')->whereNumber('pilot')->name('.report');
    // One of the pilot's people: what the pilot is, and the feedback at its end (docs/PILOT.md "Feedback").
    Route::get('/{pilot}/feedback', 'feedback')->whereNumber('pilot')->name('.feedback');
    Route::post('/{pilot}/feedback', 'saveFeedback')->whereNumber('pilot')->middleware('throttle:20,1')->name('.feedback.save');
});

// Platform: every account, and the whole activity log. Super Admin only.
Route::middleware(['auth', 'super-admin'])->prefix('platform')->name('platform.')->group(function () {
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts');
    Route::get('/accounts/{account}', [AccountController::class, 'show'])->whereNumber('account')->name('accounts.show');
    Route::post('/accounts/{account}/disable', [AccountController::class, 'disable'])->whereNumber('account')->name('accounts.disable');
    Route::post('/accounts/{account}/enable', [AccountController::class, 'enable'])->whereNumber('account')->name('accounts.enable');
    Route::put('/accounts/trusted-browsers', [TrustedBrowserPolicyController::class, 'forPlatform'])->name('trusted-browsers');
    Route::post('/accounts/{account}/reset-two-step', [AccountController::class, 'resetTwoStep'])->whereNumber('account')->name('accounts.reset-two-step');
    Route::get('/activity', [PlatformActivityController::class, 'index'])->name('activity');
    Route::get('/activity/summary', [SummaryController::class, 'forPlatform'])->name('activity.summary');
    Route::get('/activity/export', [PlatformActivityController::class, 'export'])->name('activity.export');
});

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
    Route::put('/{company}/ai-consent', [AiConsentController::class, 'update'])->whereNumber('company')->name('companies.ai-consent');
    Route::put('/{company}/trusted-browsers', [TrustedBrowserPolicyController::class, 'forCompany'])->whereNumber('company')->name('companies.trusted-browsers');

    // The company's site connection and the catalog exports it pushed (docs/CONNECTOR.md).
    Route::get('/{company}/site', [SiteConnectorController::class, 'show'])->whereNumber('company')->name('companies.site');
    Route::put('/{company}/site', [SiteConnectorController::class, 'update'])->whereNumber('company')->name('companies.site.update');
    Route::post('/{company}/site/secret', [SiteConnectorController::class, 'secret'])->whereNumber('company')->name('companies.site.secret');
    Route::get('/{company}/site/exports/{export}', [SiteConnectorController::class, 'export'])->whereNumber(['company', 'export'])->name('companies.site.export');

    // Product families and their defect reports (docs/CATALOG.md).
    Route::get('/{company}/families', [CatalogFamilyController::class, 'index'])->whereNumber('company')->name('companies.families');
    Route::get('/{company}/families/{family}', [CatalogFamilyController::class, 'show'])->whereNumber(['company', 'family'])->name('companies.families.show');
    Route::post('/{company}/families/{family}/check', [CatalogFamilyController::class, 'check'])->whereNumber(['company', 'family'])->name('companies.families.check');
    Route::get('/{company}/families/{family}/defects.csv', [CatalogFamilyController::class, 'csv'])->whereNumber(['company', 'family'])->name('companies.families.csv');
    Route::post('/{company}/families/{family}/sources', [CatalogSourceController::class, 'find'])->whereNumber(['company', 'family'])->name('companies.families.sources');

    // Statements read from the family's sources, and the quote check (docs/KNOWLEDGE.md).
    Route::post('/{company}/families/{family}/extract', [StatementController::class, 'extract'])->whereNumber(['company', 'family'])->name('companies.families.extract');
    Route::get('/{company}/families/{family}/statements', [StatementController::class, 'index'])->whereNumber(['company', 'family'])->name('companies.families.statements');
    Route::get('/{company}/families/{family}/live', [CatalogFamilyController::class, 'live'])->whereNumber(['company', 'family'])->name('companies.families.live');
    Route::post('/{company}/families/{family}/reading/pause', [StatementController::class, 'pause'])->whereNumber(['company', 'family'])->name('companies.families.reading.pause');
    Route::post('/{company}/families/{family}/reading/resume', [StatementController::class, 'resume'])->whereNumber(['company', 'family'])->name('companies.families.reading.resume');

    // Facts: the cross-check of the statements, and the company's attribute names (docs/KNOWLEDGE.md, part 2).
    Route::get('/{company}/families/{family}/facts', [FactController::class, 'index'])->whereNumber(['company', 'family'])->name('companies.families.facts');
    Route::post('/{company}/families/{family}/facts/check', [FactController::class, 'check'])->whereNumber(['company', 'family'])->name('companies.families.facts.check');
    Route::post('/{company}/attribute-names', [FactController::class, 'addName'])->whereNumber('company')->name('companies.attribute-names.store');
    Route::delete('/{company}/attribute-names/{name}', [FactController::class, 'removeName'])->whereNumber(['company', 'name'])->name('companies.attribute-names.destroy');

    // Review cards: drafted answers to the family questions, conflicts and claims, by topic (docs/KNOWLEDGE.md, part 3).
    Route::get('/{company}/families/{family}/cards', [CardController::class, 'index'])->whereNumber(['company', 'family'])->name('companies.families.cards');
    Route::post('/{company}/families/{family}/cards/draft', [CardController::class, 'draft'])->whereNumber(['company', 'family'])->name('companies.families.cards.draft');
    Route::post('/{company}/families/{family}/cards/build', [CardController::class, 'build'])->whereNumber(['company', 'family'])->name('companies.families.cards.build');

    // Sources, their snapshots and the allowed source list (docs/CATALOG.md "Sources and snapshots").
    Route::get('/{company}/sources', [CatalogSourceController::class, 'index'])->whereNumber('company')->name('companies.sources');
    Route::post('/{company}/sources/hosts', [CatalogSourceController::class, 'allow'])->whereNumber('company')->name('companies.sources.allow');
    Route::delete('/{company}/sources/hosts/{host}', [CatalogSourceController::class, 'disallow'])->whereNumber(['company', 'host'])->name('companies.sources.disallow');
    Route::get('/{company}/sources/{source}', [CatalogSourceController::class, 'show'])->whereNumber(['company', 'source'])->name('companies.sources.show');
    Route::post('/{company}/sources/{source}/fetch', [CatalogSourceController::class, 'fetch'])->whereNumber(['company', 'source'])->name('companies.sources.fetch');
    Route::get('/{company}/sources/{source}/snapshots/{snapshot}', [CatalogSourceController::class, 'download'])->whereNumber(['company', 'source', 'snapshot'])->name('companies.sources.download');
});

// Platform: billing (docs/BILLING.md). Super Admin only; anyone else gets "not found".
Route::middleware(['auth', 'super-admin'])->prefix('platform/billing')->name('platform.billing')->controller(BillingController::class)->group(function () {
    Route::get('/', 'index');
    Route::put('/settings', 'settings')->middleware('throttle:20,1')->name('.settings');
    Route::get('/{company}', 'show')->whereNumber('company')->name('.show');
    Route::post('/{company}/invoices', 'issue')->whereNumber('company')->middleware('throttle:20,1')->name('.issue');
    Route::get('/{company}/invoices/{invoice}', 'invoice')->whereNumber(['company', 'invoice'])->name('.invoices.show');
    Route::get('/{company}/invoices/{invoice}/csv', 'csv')->whereNumber(['company', 'invoice'])->name('.invoices.csv');
    Route::post('/{company}/invoices/{invoice}/paid', 'paid')->whereNumber(['company', 'invoice'])->middleware('throttle:20,1')->name('.invoices.paid');
    Route::post('/{company}/invoices/{invoice}/cancel', 'void')->whereNumber(['company', 'invoice'])->middleware('throttle:20,1')->name('.invoices.void');
});

// Platform: AI providers and their models (system plan 8.5). Super Admin only.
Route::middleware(['auth', 'super-admin'])->prefix('platform/ai')->name('platform.ai')->group(function () {
    Route::get('/', [AiProviderController::class, 'index']);
    Route::get('/new', [AiProviderController::class, 'create'])->name('.create');
    Route::post('/', [AiProviderController::class, 'store'])->name('.store');
    Route::get('/{provider}', [AiProviderController::class, 'show'])->whereNumber('provider')->name('.show');
    Route::get('/{provider}/edit', [AiProviderController::class, 'edit'])->whereNumber('provider')->name('.edit');
    Route::put('/{provider}', [AiProviderController::class, 'update'])->whereNumber('provider')->name('.update');
    Route::post('/{provider}/test', [AiProviderController::class, 'test'])->whereNumber('provider')->name('.test');
    Route::get('/{provider}/models/new', [AiModelController::class, 'create'])->whereNumber('provider')->name('.models.create');
    Route::post('/{provider}/models', [AiModelController::class, 'store'])->whereNumber('provider')->name('.models.store');
    Route::get('/{provider}/models/{model}/edit', [AiModelController::class, 'edit'])->whereNumber(['provider', 'model'])->name('.models.edit');
    Route::put('/{provider}/models/{model}', [AiModelController::class, 'update'])->whereNumber(['provider', 'model'])->name('.models.update');

    // Task routing and the ledger (plan 8.1, 8.5).
    $tasks = array_keys(\App\Ai\Tasks::ALL);
    Route::get('/tasks', [AiTaskController::class, 'index'])->name('.tasks');
    Route::get('/tasks/{task}', [AiTaskController::class, 'show'])->whereIn('task', $tasks)->name('.tasks.show');
    Route::put('/tasks/{task}', [AiTaskController::class, 'update'])->whereIn('task', $tasks)->name('.tasks.update');
    Route::post('/tasks/{task}/try', [AiTaskController::class, 'try'])->whereIn('task', $tasks)->name('.tasks.try');
    Route::get('/calls', [AiCallController::class, 'index'])->name('.calls');

    // Usage and caps (plan 8.5).
    Route::get('/usage', [AiUsageController::class, 'index'])->name('.usage');
    Route::get('/caps', [AiCapController::class, 'index'])->name('.caps');
    Route::put('/caps', [AiCapController::class, 'update'])->name('.caps.update');

    // Model, effort and budget per account, department defaults (plan 8.7).
    Route::get('/accounts', [AiAccountController::class, 'index'])->name('.accounts');
    Route::put('/accounts/when-used', [AiAccountController::class, 'mode'])->name('.accounts.mode');
    Route::get('/accounts/{membership}', [AiAccountController::class, 'show'])->whereNumber('membership')->name('.accounts.show');
    Route::put('/accounts/{membership}', [AiAccountController::class, 'update'])->whereNumber('membership')->name('.accounts.update');
    Route::post('/accounts/{membership}/try', [AiAccountController::class, 'try'])->whereNumber('membership')->name('.accounts.try');
    Route::get('/departments/{department}', [AiAccountController::class, 'department'])->whereNumber('department')->name('.departments.show');
    Route::put('/departments/{department}', [AiAccountController::class, 'updateDepartment'])->whereNumber('department')->name('.departments.update');
});

// Any other address: guests go back to /, signed-in users get "not found".
Route::fallback(fn () => auth()->check() ? abort(404) : redirect('/'))
    ->where('fallbackPlaceholder', '^(?!api(/|$)).*');
