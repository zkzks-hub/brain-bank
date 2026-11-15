<?php

namespace Tests\Feature;

use App\Console\Commands\Work;
use App\Mail\HealthAlert;
use App\Models\User;
use App\Support\Deploy;
use App\Support\Health;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Super Admins are emailed when background work stops and when it works
 * again, and about errors at most hourly (quality review M2).
 */
class HealthAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-15 06:00:00'));
        $this->admin = User::factory()->create(['is_super_admin' => true, 'email' => 'saad@example.com',
            'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        User::factory()->create(['is_super_admin' => true, 'status' => 'disabled', 'email' => 'old-admin@example.com']);
        User::factory()->create(['email' => 'member@example.com']);
    }

    /** Both cron lines ran just now. */
    private function bothRunning(): void
    {
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());
        Cache::forever(Work::HEARTBEAT, ['at' => now()->toIso8601String(), 'php' => PHP_VERSION, 'limits' => true]);
    }

    /** One scheduler minute that ran a minute after the last. */
    private function schedulerWatch(): void
    {
        Health::watch('scheduler', CarbonImmutable::now()->subMinute());
    }

    /** @return \Illuminate\Support\Collection<int, HealthAlert> */
    private function alerts()
    {
        return Mail::sent(HealthAlert::class);
    }

    public function test_the_scheduler_emails_active_super_admins_at_once_when_the_worker_stops(): void
    {
        $this->bothRunning();
        $this->schedulerWatch();
        Mail::assertNothingSent();

        $this->travel(6)->minutes();
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());
        $this->schedulerWatch();

        Mail::assertSent(HealthAlert::class, 1);
        Mail::assertNothingQueued();
        $mail = $this->alerts()->first();
        $this->assertTrue($mail->hasTo('saad@example.com'));
        $this->assertSame('Brain Bank: The background worker stopped', $mail->subjectText());
        $text = $mail->render();
        $this->assertStringContainsString('The background worker (cron line 2, brainbank:work) has not run since 2026-11-15 06:00 UTC.', $text);
        $this->assertStringContainsString('Emails, defect checks and source fetches wait', $text);
        $this->assertStringNotContainsString('&quot;', $text);

        // Every minute after: no repeat.
        $this->travel(1)->minutes();
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 1);
    }

    public function test_a_reminder_each_day_and_one_email_when_it_works_again(): void
    {
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 1);

        $this->travel(24)->hours();
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());
        $this->schedulerWatch();
        $this->assertSame('Brain Bank: Still: The background worker stopped', $this->alerts()->last()->subjectText());
        $this->assertStringContainsString('Open since 2026-11-15 06:00 UTC', $this->alerts()->last()->render());

        $this->travel(10)->minutes();
        $this->bothRunning();
        $this->schedulerWatch();
        $last = $this->alerts()->last();
        $this->assertSame('Brain Bank: The background worker runs again', $last->subjectText());
        $this->assertStringContainsString('Open from 2026-11-15 06:00 UTC to 2026-11-16 06:10 UTC.', $last->render());
        Mail::assertSent(HealthAlert::class, 3);

        $this->travel(1)->minutes();
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 3);
    }

    public function test_the_worker_tells_when_the_scheduler_stops(): void
    {
        $this->bothRunning();
        $this->travel(10)->minutes();
        Cache::forever(Work::HEARTBEAT, ['at' => now()->toIso8601String()]);

        Health::watch('worker', CarbonImmutable::now()->subMinute());

        $this->assertSame('Brain Bank: The scheduler stopped', $this->alerts()->sole()->subjectText());
        $this->assertStringContainsString('The scheduler (cron line 1, schedule:run) has not run since 2026-11-15 06:00 UTC.', $this->alerts()->sole()->render());
    }

    public function test_after_a_stop_of_its_own_a_process_does_not_judge_the_other_yet_and_reports_the_gap(): void
    {
        // Both lines were down for an hour (or the server was); the scheduler starts first.
        $this->bothRunning();
        $stopped = CarbonImmutable::now();
        $this->travel(1)->hours();
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());

        Health::watch('scheduler', $stopped);

        $mail = $this->alerts()->sole();
        $this->assertSame('Brain Bank: background work was stopped', $mail->subjectText());
        $this->assertStringContainsString('The scheduler (cron line 1, schedule:run) did not run from 2026-11-15 06:00 UTC to 2026-11-15 07:00 UTC. It runs again now.', $mail->render());
        $this->assertStringNotContainsString('worker', $mail->render());

        // The worker starts in the same minute: nothing else to say.
        Cache::forever(Work::HEARTBEAT, ['at' => now()->toIso8601String()]);
        $this->travel(1)->minutes();
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 1);
    }

    public function test_jobs_waiting_too_long_are_reported_only_while_the_worker_runs(): void
    {
        $this->bothRunning();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(12)->getTimestamp(), 'created_at' => now()->subMinutes(12)->getTimestamp()]);

        $this->schedulerWatch();
        $this->assertSame('Brain Bank: Background jobs are waiting', $this->alerts()->sole()->subjectText());
        $this->assertStringContainsString('has waited 12 minutes', $this->alerts()->sole()->render());

        Cache::forget(Work::HEARTBEAT);
        $this->assertSame(['worker'], array_keys(Health::problems(['scheduler'])));
    }

    public function test_errors_are_counted_and_emailed_at_most_once_an_hour_without_paths(): void
    {
        $this->bothRunning();
        Route::get('/test-error/{token}', fn () => throw new RuntimeException('secret-token-in-message'))->name('test.error');

        $this->get('/test-error/invitation-token-abc')->assertStatus(500);
        $this->get('/test-error/invitation-token-abc')->assertStatus(500);
        $this->schedulerWatch();

        $mail = $this->alerts()->sole();
        $this->assertSame('Brain Bank: errors in the last hour', $mail->subjectText());
        $text = $mail->render();
        $this->assertStringContainsString('2 errors since 2026-11-15 06:00 UTC. Latest: RuntimeException at tests/Feature/HealthAlertsTest.php:', $text);
        $this->assertStringContainsString('(test.error, 06:00)', $text);
        $this->assertStringNotContainsString('invitation-token-abc', $text);
        $this->assertStringNotContainsString('secret-token-in-message', $text);

        // More errors within the hour wait; after the hour they come in one email.
        $this->travel(10)->minutes();
        $this->bothRunning();
        $this->get('/test-error/x');
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 1);

        $this->travel(51)->minutes();
        $this->bothRunning();
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 2);
        $this->assertStringContainsString('1 error since 2026-11-15 06:00 UTC', $this->alerts()->last()->render());

        // Nothing new: nothing sent.
        $this->travel(2)->hours();
        $this->bothRunning();
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 2);
    }

    public function test_jobs_that_failed_after_all_tries_are_listed_by_name(): void
    {
        $this->bothRunning();
        $this->schedulerWatch();
        $failed = fn (string $name) => ['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => $name]), 'exception' => 'x', 'failed_at' => now()->addSecond()];
        DB::table('failed_jobs')->insert([$failed('App\Jobs\FetchSources'), $failed('App\Jobs\FetchSources'), $failed('App\Jobs\CheckFamily')]);
        $this->travel(1)->minutes();
        $this->bothRunning();

        $this->schedulerWatch();

        $this->assertStringContainsString('3 background jobs failed after all tries since 2026-11-15 06:00 UTC: FetchSources ×2, CheckFamily.', $this->alerts()->sole()->render());
    }

    public function test_a_mail_server_that_fails_is_logged_and_shown_by_check(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Connection could not be established with host smtp'));
        Log::spy();
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());

        $this->schedulerWatch();

        Log::shouldHaveReceived('error')->withArgs(fn ($message) => $message === 'Health: alert email could not be sent');
        $state = Cache::get(Health::STATE);
        $this->assertSame(['sent' => 0, 'failed' => 1], array_intersect_key($state['mail'], ['sent' => 1, 'failed' => 1]));
        $this->assertArrayHasKey('worker', $state['open'], 'the problem stays open; the reminder comes in a day');
    }

    public function test_only_one_watch_runs_at_a_time(): void
    {
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());
        $lock = Cache::lock('brainbank:health:watch', 60);
        $lock->get();

        $this->schedulerWatch();
        Mail::assertNothingSent();

        $lock->release();
        $this->schedulerWatch();
        Mail::assertSent(HealthAlert::class, 1);
    }

    public function test_the_super_admin_sees_a_banner_when_background_work_stopped_and_members_do_not(): void
    {
        $this->bothRunning();
        $this->actingAs($this->admin)->get('/platform/companies')->assertOk()->assertDontSee('Background work needs attention');

        // Both lines stopped: nobody could email, the page still tells.
        $this->travel(6)->minutes();
        $this->actingAs($this->admin)->get('/platform/companies')->assertOk()
            ->assertSee('Background work needs attention.')
            ->assertSee('The scheduler stopped. The background worker stopped. Run');

        $member = $this->member();
        $this->actingAs($member)->get('/')->assertOk()->assertDontSee('Background work needs attention');
    }

    public function test_the_scheduler_minute_beats_migrates_watches_and_pings_the_outside_check(): void
    {
        Http::fake(['hc-ping.com/*' => Http::response('OK')]);
        config(['brainbank.ping_url' => 'https://hc-ping.com/0b1e7a52-check']);
        Cache::forever(Work::HEARTBEAT, ['at' => now()->toIso8601String()]);

        Health::schedulerMinute();

        $this->assertSame(now()->toIso8601String(), Cache::get(Health::SCHEDULER));
        Http::assertSent(fn ($request) => $request->url() === 'https://hc-ping.com/0b1e7a52-check' && $request->method() === 'GET');

        // Only https addresses.
        Http::fake();
        config(['brainbank.ping_url' => 'http://hc-ping.com/plain']);
        Health::schedulerMinute();
        Http::assertNothingSent();
    }

    public function test_an_outside_check_that_cannot_be_reached_does_not_stop_the_minute(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        config(['brainbank.ping_url' => 'https://hc-ping.com/down']);

        Health::schedulerMinute();

        $this->assertSame(now()->toIso8601String(), Cache::get(Health::SCHEDULER));
    }

    public function test_check_explains_where_alerts_go(): void
    {
        $this->bothRunning();
        config(['mail.default' => 'log']);
        $this->artisan('brainbank:check')
            ->expectsOutputToContain('NOTE Alert emails are not sent (MAIL_MAILER=log)')
            ->expectsOutputToContain('NOTE No outside check')
            ->expectsOutputToContain('OK   Database matches the code (no migration waiting)');

        config(['mail.default' => 'smtp', 'brainbank.ping_url' => 'https://hc-ping.com/abc']);
        $this->artisan('brainbank:check')
            ->expectsOutputToContain('OK   Alert emails go to the active Super Admins  (1 by smtp)')
            ->expectsOutputToContain('OK   Outside check pinged every minute (hc-ping.com)');

        config(['brainbank.ping_url' => 'hc-ping.com/abc']);
        $this->artisan('brainbank:check')->expectsOutputToContain('FAIL Outside check address (BRAINBANK_PING_URL)');
    }

    public function test_alert_mail_is_never_queued(): void
    {
        $this->assertNotContains(\Illuminate\Contracts\Queue\ShouldQueue::class, class_implements(HealthAlert::class));
    }
}
