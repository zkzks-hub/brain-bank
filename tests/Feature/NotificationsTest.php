<?php

namespace Tests\Feature;

use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Mail\NoticesMail;
use App\Models\ActivityEntry;
use App\Models\AiBoost;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Notice;
use App\Models\NoticeDigest;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use App\Work\Digests;
use App\Work\Notices;
use App\Work\Tasks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Notifications (S8 part 2, system plan 13.5 and 7; docs/WORK.md "Part 2"):
 * written from the activity log entry of each event, once per person, never
 * to the person who acted; the bell and opening a notice; email right away,
 * daily or weekly, or none; kinds switched off; the board news; the weekly
 * summary for the CEO and the Super Admin; stopping the emails from their
 * link; and tenant isolation.
 */
class NotificationsTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    /** Monday 16 November 2026, 08:00 in Toronto (EST, UTC-5). */
    private const MONDAY_8_TORONTO = '2026-11-16 13:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['brainbank.timezone' => 'America/Toronto']);
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
        Mail::fake();
    }

    protected function at(string $utc): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    }

    /** @return array{0: CatalogFamily, 1: Card} a family with one conflict card (T1) */
    protected function catalog(Tenant $company): array
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-'.$company->id.'.pdf', 'outside');
        $this->said($page, 'Read range', '6', 'm');
        $this->said($sheet, 'Read range', '8', 'm');
        CrossCheck::product($company->id, 10);
        Cards::family($family);

        return [$family, Card::query()->where('tenant_id', $company->id)->where('kind', 'conflict')->firstOrFail()];
    }

    protected function engineer(Tenant $company, string $name, array $attributes = []): User
    {
        return $this->member($company, ['name' => $name] + $attributes, department: 'Site Engineer');
    }

    /** $user forwards the card on their screen to $to (p:id, d:id, board). */
    protected function forward(User $user, string $to): void
    {
        $this->actingAs($user)->post(route('review.start'))->assertRedirect();
        $session = ReviewSession::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->get(route('review.session', $session))->assertOk();
        $this->post(route('review.decide', [$session, $session->refresh()->card_id]), ['action' => 'forward', 'to' => $to])->assertSessionHasNoErrors();
    }

    /** $user decides the card on their screen. */
    protected function decide(User $user, string $action, array $input = []): ReviewSession
    {
        $this->actingAs($user)->post(route('review.start'))->assertRedirect();
        $session = ReviewSession::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->get(route('review.session', $session))->assertOk();
        $this->post(route('review.decide', [$session, $session->refresh()->card_id]), ['action' => $action] + $input)->assertSessionHasNoErrors();

        return $session;
    }

    protected function notices(User $user): \Illuminate\Support\Collection
    {
        return Notice::query()->where('user_id', $user->id)->orderBy('id')->get();
    }

    public function test_a_forward_tells_the_person_once_on_the_bell_and_opening_it_opens_the_task(): void
    {
        $company = $this->company('RFID North');
        [, $card] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');

        $this->forward($ena, 'p:'.$eli->id);
        $task = Task::query()->where('card_id', $card->id)->sole();
        $entry = ActivityEntry::query()->where('action', 'task.forwarded')->sole();

        $this->assertCount(0, $this->notices($ena), 'never the person who acted');
        $notice = $this->notices($eli)->sole();
        $this->assertSame(['task_mine', 'Ena Engineer forwarded a review card to you', 'Family: Tags', '/tasks/'.$task->id, 'waiting', $company->id, $entry->id, 'activity:'.$entry->id],
            [$notice->type, $notice->title, $notice->body, $notice->link, $notice->mail, (int) $notice->tenant_id, (int) $notice->activity_id, $notice->key]);

        // The same entry again tells nobody twice.
        Notices::fromEntry($entry);
        $this->assertCount(1, $this->notices($eli));

        // The bell: the count, on every screen, and the list.
        $this->actingAs($eli)->get('/')->assertOk()
            ->assertSee('aria-label="Notifications, 1 unread"', false)->assertSee('class="bell-count"', false);
        $this->get(route('notices'))->assertOk()->assertSee('Ena Engineer forwarded a review card to you')
            ->assertSee('Unread: ', false)->assertSee(route('notices.open', $notice->id), false)->assertSee('RFID North');

        // Opening: read, then the exact task.
        $this->get(route('notices.open', $notice->id))->assertRedirect('/tasks/'.$task->id);
        $this->assertNotNull($notice->fresh()->read_at);
        $this->get('/')->assertSee('aria-label="Notifications"', false)->assertDontSee('class="bell-count"', false);
        $this->get(route('notices'))->assertSee('Nothing unread');
        $this->get(route('notices', ['show' => 'all']))->assertSee('Ena Engineer forwarded a review card to you');

        // Someone else's notice is not found.
        $this->actingAs($ena)->get(route('notices.open', $notice->id))->assertNotFound();
    }

    public function test_the_ceo_is_told_of_a_task_forwarded_twice_and_of_a_flagged_task(): void
    {
        $company = $this->company();
        [, $card] = $this->catalog($company);
        $ceo = $this->ceo($company, ['name' => 'Cleo CEO']);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $eve = $this->engineer($company, 'Eve Engineer');

        $this->forward($ena, 'p:'.$eli->id);
        $task = Task::query()->where('card_id', $card->id)->sole();
        $this->actingAs($eli)->post(route('tasks.forward', $task), ['to' => 'p:'.$eve->id])->assertSessionHasNoErrors();
        $this->assertNotNull($task->fresh()->escalated_at);

        $alert = $this->notices($ceo)->sole();
        $this->assertSame(['task_alert', 'Review card forwarded twice without an answer: now on the open board'], [$alert->type, $alert->title]);
        $this->assertStringContainsString('With: The open board', $alert->body);
        $this->assertCount(0, $this->notices($eve), 'the escalated forward reached the board, not Eve');

        // Waiting 7 days on the board: flagged once, the CEO is told once.
        $this->travel(Tasks::FLAG_DAYS + 1)->days();
        Tasks::flag($company);
        Tasks::flag($company);
        $this->assertSame(['task_alert', 'task_alert'], $this->notices($ceo)->pluck('type')->all());
        $this->assertSame('Review card waiting 7 days with one owner', $this->notices($ceo)->last()->title);
    }

    public function test_the_author_is_told_of_decisions_on_an_added_statement_and_of_an_undo(): void
    {
        $company = $this->company();
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);
        $ana = $this->member($company, ['name' => 'Ana Author'], department: 'Site Engineer');
        $ena = $this->engineer($company, 'Ena Engineer');
        $this->draftCard($family, 'T2', 'It reads at 8 m.', ['kind' => 'added', 'added_by' => $ana->id]);

        $session = $this->decide($ena, 'approve');
        $notice = $this->notices($ana)->sole();
        $this->assertSame(['contribution', 'A statement you added was found true', 'Family: Tags', '/review/added'],
            [$notice->type, $notice->title, $notice->body, $notice->link]);
        $this->assertCount(0, $this->notices($ena));

        $decision = Decision::query()->where('review_session_id', $session->id)->sole();
        $this->post(route('review.undo', [$session, $decision]))->assertRedirect();
        $this->assertSame('A decision on a statement you added was undone: it waits for review again', $this->notices($ana)->last()->title);
        $this->assertCount(2, $this->notices($ana));
    }

    public function test_boost_requests_reach_the_ceos_or_for_a_ceo_the_super_admin_and_the_answer_reaches_the_person(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['name' => 'Cleo CEO']);
        $other = $this->ceo($company, ['name' => 'Otto CEO']);
        $admin = User::factory()->superAdmin()->create();
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales');

        $this->actingAs($sam)->post(route('boosts.ask'), ['effort' => 'deep', 'request_reason' => 'Tender'])->assertSessionHasNoErrors();
        $this->assertSame('Sam Sales asks for an AI boost', $this->notices($ceo)->sole()->title);
        $this->assertSame('/boosts', $this->notices($other)->sole()->link);
        $this->assertCount(0, $this->notices($admin));

        $this->actingAs($ceo)->post(route('boosts.grant', AiBoost::sole()), ['effort' => 'deep', 'cost_limit' => 2, 'hours' => 8, 'reason' => 'Fine'])
            ->assertSessionHasNoErrors();
        $answer = $this->notices($sam)->sole();
        $this->assertSame(['boost_answer', 'Your AI boost request was granted', '/profile#my-ai'], [$answer->type, $answer->title, $answer->link]);

        // A CEO's request: only the Super Admin may boost a CEO.
        $this->actingAs($other)->post(route('boosts.ask'), ['effort' => 'deep', 'request_reason' => 'Board pack'])->assertSessionHasNoErrors();
        $this->assertSame('Otto CEO asks for an AI boost', $this->notices($admin)->sole()->title);
        $this->assertCount(1, $this->notices($ceo));
    }

    public function test_lockouts_and_caps_reach_the_super_admin_and_lockouts_stay_on_the_bell(): void
    {
        $admin = User::factory()->superAdmin()->create(['notify_email' => 'instant']);
        $company = $this->company();
        $sam = $this->member($company, ['email' => 'sam@example.com']);

        ActivityEntry::record('access.locked_out', subject: $sam, after: ['account' => 'sam@example.com', 'lock' => 'this browser'], actor: null, kind: 'guest');
        ActivityEntry::record('access.locked_out', after: ['lock' => 'this browser'], actor: null, kind: 'guest'); // a guessed address
        $lockout = $this->notices($admin)->sole();
        $this->assertSame(['lockout', 'Sign-in locked for sam@example.com', 'none', '/platform/accounts/'.$sam->id, null],
            [$lockout->type, $lockout->title, $lockout->mail, $lockout->link, $lockout->tenant_id]);
        Mail::assertNothingSent();

        ActivityEntry::record('ai.cap_reached', after: ['cap' => 'Platform', 'spent' => '$10.00', 'limit' => '$10.00'], kind: 'system');
        $cap = $this->notices($admin)->last();
        $this->assertSame(['ai_cap', 'AI spending cap reached: Platform', '$10.00 of $10.00 this month', 'sent'],
            [$cap->type, $cap->title, $cap->body, $cap->fresh()->mail]);
        Mail::assertSent(NoticesMail::class, fn (NoticesMail $m) => $m->hasTo($admin->email) && $m->kind === 'instant' && $m->total() === 1);

        // Opening a platform notice leaves the company workspace.
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])
            ->get(route('notices.open', $lockout->id))->assertRedirect('/platform/accounts/'.$sam->id)->assertSessionMissing(Workspace::SESSION_KEY);
    }

    public function test_how_people_are_told_right_away_daily_weekly_or_not_by_email_and_kinds_switched_off(): void
    {
        $company = $this->company('RFID North');
        [, $card] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $ceo = $this->ceo($company, ['name' => 'Cleo CEO', 'notify_email' => 'bell']);
        $instant = $this->engineer($company, 'Ian Instant', ['notify_email' => 'instant']);
        $bell = $this->engineer($company, 'Bea Bell', ['notify_email' => 'bell']);
        $off = $this->engineer($company, 'Otto Off', ['notify_off' => ['task_mine']]);
        $this->forward($ena, 'board');
        $task = Task::query()->where('card_id', $card->id)->sole();
        foreach ([$instant, $bell, $off] as $person) {
            $this->actingAs($ceo)->post(route('tasks.assign', $task), ['to' => 'p:'.$person->id])->assertSessionHasNoErrors();
        }

        // Right away: one email with a link that opens it.
        $mail = Mail::sent(NoticesMail::class)->filter(fn ($m) => $m->hasTo($instant->email))->sole();
        $this->assertSame('Cleo CEO gave you a review card', $mail->envelope()->subject);
        $text = $mail->render();
        $this->assertStringContainsString('- Cleo CEO gave you a review card', $text);
        $this->assertStringContainsString(route('notices.open', $this->notices($instant)->first()->id), $text);
        $this->assertStringContainsString('You get these emails right away.', $text);
        $this->assertStringContainsString($mail->stopUrl, $text);
        $this->assertSame('<'.$mail->stopUrl.'>', $mail->headers()->text['List-Unsubscribe']);
        $this->assertSame('sent', $this->notices($instant)->first()->mail);

        // The bell only: on the bell, never mailed. Switched off: nothing.
        $this->assertSame('none', $this->notices($bell)->sole()->mail);
        $this->assertCount(0, $this->notices($off));
        Mail::assertSent(NoticesMail::class, 1);
    }

    public function test_the_daily_digest_goes_once_a_day_from_the_persons_hour_and_the_weekly_one_on_their_day(): void
    {
        $company = $this->company('RFID North');
        [, $card] = $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer');
        $wes = $this->engineer($company, 'Wes Weekly', ['notify_email' => 'weekly', 'weekly_day' => 3]);

        $this->at('2026-11-15 20:00:00'); // Sunday, 15:00 in Toronto
        $this->forward($ena, 'p:'.$eli->id);
        $this->assertSame('waiting', $this->notices($eli)->sole()->mail);
        Mail::assertNothingSent();

        $this->at('2026-11-16 12:59:00'); // Monday, 07:59 in Toronto
        $this->assertSame(0, Digests::plan());
        $this->at(self::MONDAY_8_TORONTO);
        $this->assertGreaterThan(0, Digests::plan());
        $this->assertSame(0, Digests::plan(), 'the same day runs once');

        $mail = Mail::sent(NoticesMail::class)->filter(fn ($m) => $m->hasTo($eli->email))->sole();
        $this->assertSame('Your Brain Bank day: 1 notification', $mail->envelope()->subject);
        $this->assertStringContainsString('Since your last daily email, one thing is new for you', $mail->render());
        $this->assertStringContainsString('once a day, from 08:00 (America/Toronto)', $mail->render());
        $this->assertSame('sent', $this->notices($eli)->sole()->mail);
        $row = NoticeDigest::query()->where('user_id', $eli->id)->sole();
        $this->assertSame(['2026-11-16', 'sent', 1], [$row->period, $row->status, $row->notices]);
        // Nothing new for the others: no email.
        $this->assertSame('nothing', NoticeDigest::query()->where('user_id', $ena->id)->sole()->status);
        Mail::assertSent(NoticesMail::class, 1);

        // The next day: nothing new, nothing sent.
        $this->at('2026-11-17 13:00:00');
        Digests::plan();
        Mail::assertSent(NoticesMail::class, 1);

        // Weekly: only on the person's day (Wednesday), from their hour.
        $task = Task::query()->where('card_id', $card->id)->sole();
        $this->actingAs($eli)->post(route('tasks.forward', $task), ['to' => 'p:'.$wes->id])->assertSessionHasNoErrors();
        $this->at('2026-11-17 23:00:00');
        Digests::plan();
        $this->assertFalse(NoticeDigest::query()->where('user_id', $wes->id)->exists());
        $this->at('2026-11-18 13:30:00');
        Digests::plan();
        $weekly = Mail::sent(NoticesMail::class)->filter(fn ($m) => $m->hasTo($wes->email))->sole();
        $this->assertSame('Your Brain Bank week: 1 notification', $weekly->envelope()->subject);
        $this->assertSame('2026-W47', NoticeDigest::query()->where('user_id', $wes->id)->sole()->period);
    }

    public function test_a_mail_server_that_fails_leaves_the_notices_waiting_and_old_runs_and_notices_are_dropped(): void
    {
        $company = $this->company();
        $eli = $this->engineer($company, 'Eli Engineer');
        // The clock first: a notice written at the real date would outlive the clean-up below once that date is past Monday.
        $this->at(self::MONDAY_8_TORONTO);
        $notice = Notice::query()->create(['user_id' => $eli->id, 'tenant_id' => $company->id, 'type' => 'task_mine', 'key' => 'k1',
            'title' => 'One', 'link' => '/board', 'mail' => 'waiting', 'created_at' => now()->subMinute()]);
        $row = NoticeDigest::query()->create(['user_id' => $eli->id, 'period' => '2026-11-16', 'status' => 'queued']);

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));
        try {
            Digests::run($row->id);
            $this->fail('the job must see the failure, to try again');
        } catch (\RuntimeException $e) {
            $this->assertSame('SMTP down', $e->getMessage());
        }
        $this->assertSame(['waiting', null], [$notice->fresh()->mail, $notice->fresh()->mail_batch]);
        $this->assertSame(['queued', 1], [$row->fresh()->status, $row->fresh()->attempts]);
        Digests::failed($row->id, $e);
        $this->assertSame(['failed', 'RuntimeException: SMTP down'], [$row->fresh()->status, $row->fresh()->error]);

        // A run the queue held too long is dropped; the notice waits for the next one.
        $late = NoticeDigest::query()->create(['user_id' => $eli->id, 'period' => '2026-11-17', 'status' => 'queued']);
        $this->travel(Digests::LATE_HOURS + 1)->hours();
        Digests::run($late->id);
        $this->assertSame('late', $late->fresh()->status);
        $this->assertSame('waiting', $notice->fresh()->mail);

        // Kept 90 days once read, 180 days in any case (the hourly clean-up).
        $notice->forceFill(['read_at' => now()])->save();
        $this->travel(Notices::KEEP_READ_DAYS + 1)->days();
        $this->assertSame(1, Notices::prune());
        $this->assertSame(0, Notice::query()->count());
    }

    public function test_the_board_news_tells_who_may_claim_once_per_digest(): void
    {
        $company = $this->company('RFID North');
        $this->catalog($company);
        $ena = $this->engineer($company, 'Ena Engineer');
        $eli = $this->engineer($company, 'Eli Engineer', ['notify_email' => 'bell']);
        $sam = $this->member($company, ['name' => 'Sam Sales'], department: 'Sales'); // no topic T1, but T1 has holders

        $this->at('2026-11-15 20:00:00');
        $this->forward($ena, 'board');
        $this->at(self::MONDAY_8_TORONTO);
        Digests::plan();

        $news = $this->notices($eli)->sole();
        $this->assertSame(['task_news', '1 new task you can claim in RFID North', '/board', 'none'], [$news->type, $news->title, $news->link, $news->mail]);
        $this->assertCount(0, $this->notices($sam));

        // The next day: nothing new since the last news.
        $this->at('2026-11-17 13:00:00');
        Digests::plan();
        $this->assertCount(1, $this->notices($eli));
    }

    public function test_the_weekly_summary_reaches_the_ceo_and_the_super_admin_with_last_weeks_numbers(): void
    {
        $company = $this->company('RFID North');
        $ceo = $this->ceo($company, ['name' => 'Cleo CEO']);
        $admin = User::factory()->superAdmin()->create();
        $ena = $this->engineer($company, 'Ena Engineer');
        $other = $this->company('Other Co');
        $stranger = $this->member($other, ['name' => 'Stan Stranger']);
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100']]);

        // Last week (9 to 15 November, Toronto): two sign-ins by Ena, one session with a fast approval, a lockout.
        $this->at('2026-11-10 15:00:00');
        ActivityEntry::record('access.signed_in', actor: $ena);
        ActivityEntry::record('access.signed_in', actor: $ena);
        ActivityEntry::record('access.signed_in', actor: $stranger);
        ActivityEntry::record('access.locked_out', subject: $ena, after: ['account' => $ena->email, 'lock' => 'this browser'], actor: null, kind: 'guest');
        $session = ReviewSession::query()->create(['tenant_id' => $company->id, 'user_id' => $ena->id, 'started_at' => now(), 'last_at' => now(),
            'decided' => 2, 'seconds' => 125]);
        foreach ([['approve', 1, true], ['reject', 40, false], ['skip', 3, false]] as [$action, $seconds, $fast]) {
            Decision::query()->create(['tenant_id' => $company->id, 'review_session_id' => $session->id, 'card_id' => $this->draftCard($family, 'T2', "Card {$action}")->id,
                'user_id' => $ena->id, 'action' => $action, 'reach' => 'topic', 'seconds' => $seconds, 'fast' => $fast, 'created_at' => now()]);
        }
        // This week: not counted.
        $this->at('2026-11-16 10:00:00');
        ActivityEntry::record('access.signed_in', actor: $ena);

        $this->at(self::MONDAY_8_TORONTO);
        Digests::plan();
        $line = '2 sign-ins · 1 review session · 2 cards decided · 1 lockout · 1 fast approval (under 3 s)';
        $summary = $this->notices($ceo)->firstWhere('type', 'weekly_summary');
        $this->assertSame(['Weekly summary of RFID North, 9 to 15 Nov 2026', $line, '/activity/summary?week=2026-W46'],
            [$summary->title, $summary->body, $summary->link]);
        $platform = $this->notices($admin)->firstWhere('type', 'weekly_summary');
        $this->assertSame('Weekly summary of the platform, 9 to 15 Nov 2026', $platform->title);
        $this->assertStringStartsWith('2 companies: 3 sign-ins', $platform->body);
        $this->assertCount(0, $this->notices($ena)->where('type', 'weekly_summary'));
        // The CEO's daily digest carried it, in the same email.
        $mail = Mail::sent(NoticesMail::class)->filter(fn ($m) => $m->hasTo($ceo->email))->sole();
        $this->assertStringContainsString($line, $mail->render());

        // The page: the CEO's company only; members get "not found".
        $this->actingAs($ceo)->get(route('notices.open', $summary->id))->assertRedirect('/activity/summary?week=2026-W46');
        $this->get('/activity/summary?week=2026-W46')->assertOk()
            ->assertSee('Weekly summary')->assertSee('9 to 15 Nov 2026')->assertSee('Ena Engineer')->assertDontSee('Stan Stranger');
        $this->get('/activity/summary?week=1999-W01')->assertOk()->assertSee('9 to 15 Nov 2026', false); // unknown weeks show the last one
        $this->actingAs($ena)->get(route('activity.summary'))->assertNotFound();
        $this->actingAs($ceo)->get(route('platform.activity.summary'))->assertNotFound();
        $this->actingAs($admin)->get(route('platform.activity.summary', ['week' => '2026-W46']))->assertOk()
            ->assertSee('RFID North')->assertSee('Other Co');
    }

    public function test_settings_on_the_profile_and_stopping_the_emails_from_their_link(): void
    {
        $company = $this->company();
        $ena = $this->engineer($company, 'Ena Engineer');

        $this->actingAs($ena)->get(route('profile'))->assertOk()->assertSee('id="notifications"', false)
            ->assertSee('Daily digest')->assertSee('A task is given or forwarded to me')->assertDontSee('Sign-in lockouts')->assertDontSee('Someone asks for an AI boost');
        $this->put(route('profile.notifications'), ['notify_email' => 'sometimes'])->assertSessionHasErrors('notify_email');
        $this->put(route('profile.notifications'), ['notify_email' => 'weekly', 'notify' => ['task_mine', 'lockout']])->assertSessionHasErrors('notify.1');
        $this->put(route('profile.notifications'), ['notify_email' => 'weekly', 'notify' => ['task_mine', 'task_news', 'boost_answer', 'mention', 'discussion', 'badge', 'asked', 'pilot']])
            ->assertRedirect(route('profile').'#notifications');
        $ena->refresh();
        $this->assertSame(['weekly', ['contribution']], [$ena->notify_email, $ena->notify_off]);
        $entry = ActivityEntry::query()->where('action', 'account.notifications_changed')->sole();
        $this->assertSame(['email' => 'Weekly digest', 'switched_off' => 'Decisions on the statements I added'], $entry->after);

        // Stopping from the email: signed, no sign-in, one-click for mail apps; the bell stays.
        Notice::query()->create(['user_id' => $ena->id, 'type' => 'task_mine', 'key' => 'x', 'title' => 'T', 'link' => '/board', 'mail' => 'waiting', 'created_at' => now()]);
        $url = Notices::stopUrl($ena);
        auth()->logout();
        $this->get(URL::to('/notifications/email/stop/'.$ena->id))->assertForbidden();
        $this->get($url)->assertOk()->assertSee('Stop notification emails?');
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertNoContent();
        $this->assertSame('bell', $ena->fresh()->notify_email);
        $this->assertSame('none', Notice::query()->where('user_id', $ena->id)->sole()->mail);
        $this->post($url)->assertOk()->assertSee('Notification emails stopped');
        $this->assertSame(2, ActivityEntry::query()->where('action', 'account.notifications_changed')->count(), 'stopping twice logs once');

        // The Super Admin, who gets no weekly email, chooses the digest's day, hour and time zone here.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('profile'))->assertOk()->assertSee('Day of the weekly digest')->assertSee('Sign-in lockouts');
        $this->put(route('profile.notifications'), ['notify_email' => 'weekly', 'notify' => array_keys(Notices::typesFor($admin)),
            'weekly_day' => 5, 'weekly_hour' => 7, 'timezone' => 'Europe/Paris'])->assertSessionHasNoErrors();
        $this->assertSame([5, 7, 'Europe/Paris', null], [$admin->fresh()->weekly_day, $admin->fresh()->weekly_hour, $admin->fresh()->timezone, $admin->fresh()->notify_off]);
        $this->put(route('profile.notifications'), ['notify_email' => 'weekly', 'weekly_day' => 5, 'weekly_hour' => 7, 'timezone' => 'Mars/Base'])
            ->assertSessionHasErrors('timezone');
    }

    public function test_a_notice_of_a_company_left_behind_does_not_open_it_and_mark_all_read(): void
    {
        $north = $this->company('RFID North');
        $south = $this->company('RFID South');
        $ena = $this->engineer($north, 'Ena Engineer');
        $membership = $this->membershipOf($ena, $north);
        \App\Models\Membership::query()->create(['tenant_id' => $south->id, 'user_id' => $ena->id, 'level' => 'member', 'permissions' => []]);
        foreach ([$north, $south] as $i => $company) {
            Notice::query()->create(['user_id' => $ena->id, 'tenant_id' => $company->id, 'type' => 'task_news', 'key' => "k{$i}",
                'title' => "News {$company->name}", 'link' => '/board', 'created_at' => now()]);
        }
        [$first, $second] = $this->notices($ena)->all();

        // Opening a notice of the other company switches to it.
        $this->actingAs($ena)->withSession([Workspace::SESSION_KEY => $north->id])
            ->get(route('notices.open', $second->id))->assertRedirect('/board')->assertSessionHas(Workspace::SESSION_KEY, $south->id);

        // A company left behind: not opened.
        $membership->forceFill(['status' => 'disabled'])->save();
        $this->get(route('notices.open', $first->id))->assertRedirect(route('notices', ['show' => 'all']))
            ->assertSessionHas('warning')->assertSessionHas(Workspace::SESSION_KEY, $south->id);

        Notice::query()->create(['user_id' => $ena->id, 'type' => 'task_news', 'key' => 'k3', 'title' => 'Three', 'link' => '//evil.example/x', 'created_at' => now()]);
        $this->assertSame('/notifications', Notices::target(Notice::query()->where('key', 'k3')->sole()), 'only addresses inside the app');
        $this->post(route('notices.read'))->assertRedirect(route('notices'))->assertSessionHas('status', '1 notification marked as read.');
        $this->assertSame(0, Notices::unread($ena));
    }

    public function test_the_bell_and_the_list_take_a_fixed_number_of_queries(): void
    {
        $north = $this->company('RFID North');
        $south = $this->company('RFID South');
        $ena = $this->engineer($north, 'Ena Engineer');
        $count = function (int $notices) use ($ena, $north, $south): int {
            Notice::query()->where('user_id', $ena->id)->delete();
            for ($i = 0; $i < $notices; $i++) {
                Notice::query()->create(['user_id' => $ena->id, 'tenant_id' => ($i % 2 ? $north : $south)->id, 'type' => 'task_mine',
                    'key' => "k{$i}", 'title' => "Notice {$i}", 'link' => '/board', 'created_at' => now()]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($ena)->get(route('notices', ['show' => 'all']))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count(1); // the first request of the test sets up the session
        $this->assertSame($count(2), $count(25));
        $this->actingAs($ena)->get('/')->assertSee('Notifications, 25 unread');
    }

    public function test_a_failing_notice_never_stops_the_work_it_follows(): void
    {
        $company = $this->company();
        $ena = $this->engineer($company, 'Ena Engineer');
        // A forwarded task whose row is gone by the time its entry is written: no notice, no error.
        ActivityEntry::record('task.forwarded', $company, null, after: ['owner' => 'Nobody'], actor: $ena);
        $this->assertSame(0, Notice::query()->count());

        $this->assertSame(1, ActivityEntry::query()->where('action', 'task.forwarded')->count());
    }
}
