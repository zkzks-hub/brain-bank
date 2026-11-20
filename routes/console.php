<?php

use App\Support\Deploy;
use App\Support\Health;
use Illuminate\Support\Facades\Schedule;

/*
| Hostinger cron runs "php artisan schedule:run" every minute (docs/SETUP.md).
| Tasks run inside that process (Schedule::call), not as child processes, so
| they do not depend on proc_open being allowed. The queue has its own cron
| line (php artisan brainbank:work), so no task here may be slow.
*/

// Every minute, first: proof of life, the migrations of a fresh deploy
// (App\Support\Deploy), the watch that emails the Super Admins when the
// worker stops (App\Support\Health), and the optional outside ping.
Schedule::call(fn () => Health::schedulerMinute())
    ->everyMinute()
    ->name('heartbeat');

// The tasks below run new code on the tables: not while a deploy waits for its migrations.
$ready = fn () => rescue(fn () => Deploy::isCurrent(), false, false);

// Heavy work (imports, extraction, embeddings, publishing) is queued on the
// database queue and worked by its own cron line, "php artisan brainbank:work"
// (app/Console/Commands/Work.php). Never here: a job past its time limit ends
// the process that runs it, and that must not be the scheduler.

// Expired cache rows, failed jobs older than 30 days, and activity log addresses
// and browsers older than the privacy limit (app/Support/Cleanup.php).
Schedule::call(fn () => \App\Support\Cleanup::run())
    ->hourly()
    ->name('cleanup')
    ->when($ready)
    ->withoutOverlapping(10);

// A pilot's feedback has opened (its last days, or it ended): its people who have
// not answered are told once (docs/PILOT.md "Feedback"). A few small queries.
Schedule::call(fn () => \App\Pilot\Feedback::askDue())
    ->hourly()
    ->name('pilot-feedback')
    ->when($ready)
    ->withoutOverlapping(10);

// Site connector clean-up (docs/CONNECTOR.md): request ids older than the
// signature window are forgotten, and exports with no chunk for a day fail.
Schedule::call(fn () => \App\Connector\Housekeeping::run())
    ->hourly()
    ->name('connector-housekeeping')
    ->when($ready)
    ->withoutOverlapping(10);

// Outside sources still waiting (a fetch that failed once, a host allowed while
// the queue was idle) get another round every hour (docs/CATALOG.md).
Schedule::call(fn () => \App\Models\CatalogSource::query()->where('status', 'waiting')->where('origin', 'outside')
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\FetchSources::dispatch((int) $tenant)))
    ->hourly()
    ->name('source-fetch-retry')
    ->when($ready)
    ->withoutOverlapping(10);

// Readings of sources that wait for their next try (a part failed, the worker
// stopped) are picked up again every ten minutes (docs/KNOWLEDGE.md).
Schedule::call(fn () => \App\Models\Extraction::query()->whereIn('status', ['queued', 'running'])
    ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\ExtractStatements::dispatch((int) $tenant)))
    ->everyTenMinutes()
    ->name('extract-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Products whose facts must be built again (a reading ended, the company's
// attribute names changed) are picked up every ten minutes if their job was
// lost (docs/KNOWLEDGE.md, part 2).
Schedule::call(fn () => \App\Models\FactCheck::query()->where('status', 'due')
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\CrossCheckFacts::dispatch((int) $tenant)))
    ->everyTenMinutes()
    ->name('crosscheck-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Family questions waiting for their next try (an AI request failed, the
// worker stopped) are drafted again every ten minutes (docs/KNOWLEDGE.md, part 3).
Schedule::call(fn () => \App\Models\Draft::query()->whereIn('status', ['queued', 'running'])
    ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\DraftAnswers::dispatch((int) $tenant)))
    ->everyTenMinutes()
    ->name('draft-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Advisor test runs whose job was lost (the worker stopped) go on every ten
// minutes (docs/ADVISOR.md "Test set and gates").
Schedule::call(fn () => \App\Models\AdvisorTestRun::query()->whereIn('status', \App\Models\AdvisorTestRun::BUSY)
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\RunAdvisorTests::dispatch((int) $tenant)))
    ->everyTenMinutes()
    ->name('advisor-tests-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Review cards of families whose facts were checked after their cards were
// last built (the job after a cross-check round was lost) (docs/KNOWLEDGE.md, part 3).
Schedule::call(fn () => \App\Knowledge\Cards::behind()->each(fn ($tenant) => \App\Jobs\BuildCards::dispatch((int) $tenant)))
    ->everyTenMinutes()
    ->name('cards-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Texts people added (the review app's Add) whose reading waits for its next try,
// or whose job was lost, are picked up every minute: a person waits for them
// (docs/KNOWLEDGE.md, "Review app, part 2").
Schedule::call(fn () => \App\Models\Addition::query()->whereIn('status', \App\Models\Addition::BUSY)
    ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
    ->where('updated_at', '<=', now()->subSeconds(50))
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\SplitAddedText::dispatch((int) $tenant)))
    ->everyMinute()
    ->name('adding-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Test questions (the review app's Test) whose answer waits for its next try,
// or whose job was lost, are picked up every minute: a person waits for them
// (docs/KNOWLEDGE.md, "Review app, part 3").
Schedule::call(fn () => \App\Models\TestRun::query()->whereIn('status', \App\Models\TestRun::BUSY)
    ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
    ->where('updated_at', '<=', now()->subSeconds(50))
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\AnswerTestQuestion::dispatch((int) $tenant)))
    ->everyMinute()
    ->name('testing-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// Ask (docs/ASK.md): questions whose answer waits for its next try, or whose job was lost, are picked
// up every minute, as Test's are: a person waits for them.
Schedule::call(fn () => \App\Models\AiChatMessage::query()->whereIn('status', \App\Models\AiChatMessage::BUSY)
    ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
    ->where('updated_at', '<=', now()->subSeconds(50))
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\AnswerAsk::dispatch((int) $tenant)))
    ->everyMinute()
    ->name('ask-resume')
    ->when($ready)
    ->withoutOverlapping(10);

// The weekly email of the review app: every 15 minutes, the people whose day and hour came (in their
// own time zone) get a row for this week and a queued email; the queue sends it (docs/KNOWLEDGE.md,
// "Review app, part 4"). A missed run is caught up later the same local day.
Schedule::call(fn () => \App\Jobs\PlanWeeklyEmails::dispatch())
    ->everyFifteenMinutes()
    ->name('weekly-emails')
    ->when($ready)
    ->withoutOverlapping(10);

// Work routing (docs/WORK.md): every 15 minutes, tasks whose card was decided elsewhere end, claims
// with no answer for 3 days go back to the open board, and tasks waiting 7 days or past their due
// date are flagged for the CEO.
Schedule::call(fn () => \App\Jobs\SweepTasks::dispatch())
    ->everyFifteenMinutes()
    ->name('task-sweep')
    ->when($ready)
    ->withoutOverlapping(10);

// Notifications (docs/WORK.md "Part 2"): every 15 minutes, the people whose hour came (in their own
// time zone; weekly digests on their day) get their run: the weekly summary on their weekly day
// (CEOs, the Super Admin), the board news, then the daily or weekly digest email.
Schedule::call(fn () => \App\Jobs\PlanDigests::dispatch())
    ->everyFifteenMinutes()
    ->name('notice-digests')
    ->when($ready)
    ->withoutOverlapping(10);

// Publishing (docs/PUBLISHING.md): every five minutes, facts that may no longer be shown leave the
// public copy (in case the check right after a decision was missed), batches the job stopped
// working on are reported, and signed batches whose job was lost are sent again.
Schedule::call(fn () => \App\Publishing\Batches::sweep())
    ->everyFiveMinutes()
    ->name('publish-sweep')
    ->when($ready)
    ->withoutOverlapping(10);

// Site sync (docs/SITE-SYNC.md): every five minutes, each company with a site connection gets a change
// batch when its site shows something other than the public copy (in case the one after a change of the
// public copy was missed). The site pulls it; nothing is sent to the site from here.
Schedule::call(fn () => \App\Publishing\SiteSync::sweep())
    ->everyFiveMinutes()
    ->name('site-sync-sweep')
    ->when($ready)
    ->withoutOverlapping(10);
