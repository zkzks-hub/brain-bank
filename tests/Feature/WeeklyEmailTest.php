<?php

namespace Tests\Feature;

use App\Auth\Totp;
use App\Knowledge\WeeklyEmails;
use App\Mail\WeeklyReminder;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyEmail;
use App\Tenancy\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * The weekly email (S7 part 4, docs/KNOWLEDGE.md "Review app, part 4"): who
 * gets it and when (day, hour, time zone, once a week), what it says, the
 * single-use sign-in link and what ends it, stopping it from the email,
 * the profile settings, and tenant isolation.
 */
class WeeklyEmailTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    /** Monday 16 November 2026, 08:00 in Toronto (EST, UTC-5). */
    private const MONDAY_8_TORONTO = '2026-11-16 13:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        config(['brainbank.timezone' => 'America/Toronto']);
        Mail::fake();
    }

    protected function at(string $utc): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    }

    /** A Site Engineer (R1, topics T1 T2 T3) with $cards drafted answers of topic T2 waiting in a family of $company. */
    protected function reviewerWithCards(Tenant $company, int $cards = 3, array $attributes = []): User
    {
        $user = $this->member($company, $attributes + ['name' => 'Ena Engineer'], department: 'Site Engineer');
        $this->cards($company, $cards);

        return $user;
    }

    protected function cards(Tenant $company, int $cards, string $slug = 'tags', string $topic = 'T2'): void
    {
        $family = \App\Models\CatalogFamily::query()->where('tenant_id', $company->id)->where('slug', $slug)->first()
            ?? $this->family($company, [10 + $company->id * 100 => ['MT-100 tag', 'MT-100']], $slug);
        for ($i = 1; $i <= $cards; $i++) {
            $this->draftCard($family, $topic, "Answer {$i} of {$slug} in {$company->id}.");
        }
    }

    protected function sent(): \Illuminate\Support\Collection
    {
        return Mail::sent(WeeklyReminder::class);
    }

    /** The plain link token of the latest weekly email to $user. */
    protected function linkOf(WeeklyReminder $mail): string
    {
        $this->assertNotNull($mail->link);

        return basename(parse_url($mail->link, PHP_URL_PATH));
    }

    public function test_it_goes_out_on_the_persons_day_and_hour_in_their_time_zone_once_a_week(): void
    {
        $company = $this->company('RFID North');
        $user = $this->reviewerWithCards($company, 3);

        $this->at('2026-11-16 12:59:00'); // 07:59 in Toronto
        $this->assertSame(0, WeeklyEmails::plan());
        $this->at('2026-11-15 13:00:00'); // Sunday, 08:00
        $this->assertSame(0, WeeklyEmails::plan());

        $this->at(self::MONDAY_8_TORONTO);
        $this->assertSame(1, WeeklyEmails::plan());
        $this->assertSame(0, WeeklyEmails::plan(), 'a second run in the same week sends nothing');
        $this->at('2026-11-16 22:00:00');
        $this->assertSame(0, WeeklyEmails::plan());

        Mail::assertSent(WeeklyReminder::class, 1);
        $mail = $this->sent()->first();
        $this->assertTrue($mail->hasTo($user->email));
        $this->assertSame('3 cards wait for you in RFID North (about 3 min)', $mail->envelope()->subject);
        $text = $mail->render();
        $this->assertStringContainsString('3 cards wait for you in RFID North. That is about 3 minutes of reviewing.', $text);
        $this->assertStringContainsString('- Tags: 3 cards', $text);
        $this->assertStringContainsString('works once and expires in 72 hours', $text);
        $this->assertStringContainsString($mail->link, $text);
        $this->assertStringContainsString('on Mondays from 08:00 (time zone America/Toronto)', $text);
        $this->assertStringContainsString($mail->stopUrl, $text);
        $this->assertStringNotContainsString('two-step code', $text);
        $headers = $mail->headers()->text;
        $this->assertSame('<'.$mail->stopUrl.'>', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);

        $row = WeeklyEmail::query()->sole();
        $this->assertSame(['sent', '2026-W47', 3, 3], [$row->status, $row->week, $row->cards, $row->minutes]);
        $this->assertSame(hash('sha256', $this->linkOf($mail)), $row->token_hash, 'only the hash of the link is kept');
        $this->assertSame('2026-11-19 13:00:00', $row->link_expires_at->toDateTimeString());

        // The next week again.
        $this->at('2026-11-23 13:15:00');
        $this->assertSame(1, WeeklyEmails::plan());
        $this->assertSame('2026-W48', WeeklyEmail::query()->latest('id')->first()->week);
    }

    public function test_each_person_chooses_day_hour_and_time_zone_and_daylight_saving_counts(): void
    {
        $company = $this->company('Acme Sensors', ['starts_on' => '2026-01-01']);
        $tokyo = $this->reviewerWithCards($company, 1, ['email' => 'tokyo@example.com', 'timezone' => 'Asia/Tokyo', 'weekly_day' => 2, 'weekly_hour' => 9]);

        $this->at('2026-11-16 23:59:00'); // Tuesday 08:59 in Tokyo
        $this->assertSame(0, WeeklyEmails::plan());
        $this->at('2026-11-17 00:00:00'); // Tuesday 09:00 in Tokyo, still Monday in UTC
        $this->assertSame(1, WeeklyEmails::plan());
        $this->assertTrue($this->sent()->first()->hasTo($tokyo->email));
        $this->assertSame('1 card waits for you in Acme Sensors (about 1 min)', $this->sent()->first()->envelope()->subject);

        // Summer time in Toronto (EDT, UTC-4): 08:00 is 12:00 UTC.
        $toronto = $this->member($company, ['email' => 'summer@example.com'], department: 'Site Engineer');
        $this->at('2026-06-15 11:59:00');
        $this->assertSame(0, WeeklyEmails::plan());
        $this->at('2026-06-15 12:00:00');
        $this->assertSame(1, WeeklyEmails::plan());
        $this->assertTrue($this->sent()->last()->hasTo($toronto->email));
    }

    public function test_nothing_waiting_turned_off_super_admin_no_r1_no_contract_or_disabled_get_no_email(): void
    {
        $company = $this->company();
        $idle = $this->member($company, ['email' => 'idle@example.com'], department: 'Site Engineer');     // nothing waits
        $this->member($company, ['email' => 'off@example.com', 'weekly_email' => false], department: 'Site Engineer');
        $this->member($company, ['email' => 'sales@example.com'], department: 'Sales');                    // R1, topics T4 T5 T6: T2 cards are not theirs
        $this->member($company, ['email' => 'none@example.com'], permissions: []);                          // no R1
        $disabled = $this->member($company, ['email' => 'gone@example.com'], department: 'Site Engineer');
        $disabled->forceFill(['status' => 'disabled'])->save();
        User::factory()->create(['email' => 'sa@example.com', 'is_super_admin' => true]);
        $paused = $this->company('Paused Co', null);
        $this->reviewerWithCards($paused, 2, ['email' => 'paused@example.com']);

        $this->at(self::MONDAY_8_TORONTO);
        $this->assertSame(2, WeeklyEmails::plan(), 'idle and sales are noted for the week');
        Mail::assertNothingSent();
        $this->assertSame(['nothing', 'nothing'], WeeklyEmail::query()->orderBy('id')->pluck('status')->all());
        $this->assertTrue(WeeklyEmail::query()->where('user_id', $idle->id)->whereNull('token_hash')->exists());

        // Cards arrive later that day: the week was noted, so nothing more goes out until next week.
        $this->cards($company, 2);
        $this->at('2026-11-16 15:00:00');
        $this->assertSame(0, WeeklyEmails::plan());
        Mail::assertNothingSent();
    }

    public function test_one_email_per_company_with_only_that_companys_cards(): void
    {
        $north = $this->company('North');
        $south = $this->company('South');
        $user = $this->reviewerWithCards($north, 2);
        \App\Models\Membership::create(['tenant_id' => $south->id, 'user_id' => $user->id, 'level' => 'member',
            'department_id' => $south->departments()->where('name', 'Site Engineer')->value('id'),
            'permissions' => \App\Models\Membership::startingPermissions('member', $south->departments()->where('name', 'Site Engineer')->first())]);
        $this->cards($south, 5, 'readers');

        $this->at(self::MONDAY_8_TORONTO);
        $this->assertSame(2, WeeklyEmails::plan());
        $subjects = $this->sent()->map(fn (WeeklyReminder $m) => $m->envelope()->subject)->sort()->values()->all();
        $this->assertSame(['2 cards wait for you in North (about 2 min)', '5 cards wait for you in South (about 4 min)'], $subjects);
        $south_mail = $this->sent()->first(fn (WeeklyReminder $m) => $m->company === 'South');
        $this->assertStringNotContainsString('Tags', $south_mail->render());

        // Each link opens its own company.
        $this->post(route('weekly-link.use', $this->linkOf($south_mail)))->assertRedirect(route('review'));
        $this->assertSame($south->id, session(Workspace::SESSION_KEY));
    }

    public function test_the_link_shows_a_button_signs_in_once_and_opens_review(): void
    {
        $company = $this->company();
        $user = $this->reviewerWithCards($company, 2);
        $this->at(self::MONDAY_8_TORONTO);
        WeeklyEmails::plan();
        $token = $this->linkOf($this->sent()->first());

        // Opening it (as a mail scanner would) uses nothing up.
        $this->get(route('weekly-link.show', $token))->assertOk()
            ->assertSee('Sign in and review')->assertSee($user->email)->assertSee('activity log', false);
        $this->get(route('weekly-link.show', $token))->assertOk();
        $this->assertGuest();

        $this->post(route('weekly-link.use', $token))->assertRedirect(route('review'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame($company->id, session(Workspace::SESSION_KEY));
        $this->get(route('review'))->assertOk()->assertSee('2');
        $this->assertTrue(ActivityEntry::query()->where('action', 'access.link_used')->where('user_id', $user->id)->exists());
        $this->assertSame(['method' => 'weekly email link'], ActivityEntry::query()->where('action', 'access.signed_in')->latest('id')->first()->after);
        $row = WeeklyEmail::query()->sole();
        $this->assertNull($row->token_hash);
        $this->assertNotNull($row->link_used_at);

        // Signed in already, as that person: the link just opens Review. Used: it no longer works.
        $this->get(route('weekly-link.show', $token))->assertStatus(410);
        $this->post(route('sign-out'));
        $this->get(route('weekly-link.show', $token))->assertStatus(410)->assertSee('This link no longer works');
        $this->post(route('weekly-link.use', $token))->assertStatus(410);
        $this->assertGuest();
        $this->get(route('weekly-link.show', str_repeat('a', 48)))->assertStatus(410);
        $this->get(route('weekly-link.show', 'short'))->assertStatus(410);
    }

    public function test_expired_replaced_new_password_disabled_or_left_ends_the_link(): void
    {
        $company = $this->company();
        $user = $this->reviewerWithCards($company, 1);
        $this->at(self::MONDAY_8_TORONTO);
        WeeklyEmails::plan();
        $first = $this->linkOf($this->sent()->last());

        // Expired after 72 hours.
        $this->travel(72)->hours();
        $this->post(route('weekly-link.use', $first))->assertStatus(410);

        // The next week's email replaces it.
        $this->at('2026-11-23 13:00:00');
        WeeklyEmails::plan();
        $second = $this->linkOf($this->sent()->last());
        $this->assertNotSame($first, $second);
        $this->assertSame(1, WeeklyEmail::query()->whereNotNull('token_hash')->count());

        // A new password ends it.
        $user->forceFill(['password' => 'a-whole-new-password-1'])->save();
        $this->post(route('weekly-link.use', $second))->assertStatus(410);
        $this->assertGuest();

        // Disabled in the company, or the whole account disabled.
        $this->at('2026-11-30 13:00:00');
        WeeklyEmails::plan();
        $third = $this->linkOf($this->sent()->last());
        $this->membershipOf($user, $company)->update(['status' => 'disabled']);
        $this->get(route('weekly-link.show', $third))->assertStatus(410);
        $this->membershipOf($user, $company)->update(['status' => 'active']);
        $this->get(route('weekly-link.show', $third))->assertOk();
        $user->forceFill(['status' => 'disabled'])->save();
        $this->post(route('weekly-link.use', $third))->assertStatus(410);
        $this->assertSame(0, WeeklyEmail::query()->whereNotNull('token_hash')->count());
        $this->assertGuest();
    }

    public function test_two_step_members_still_give_their_code_and_ceos_get_no_link(): void
    {
        $company = $this->company();
        $secret = Totp::newSecret();
        $member = $this->reviewerWithCards($company, 1, ['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()]);
        $ceo = $this->ceo($company, ['email' => 'ceo@example.com']);
        $this->membershipOf($ceo, $company)->update(['permissions' => array_merge($this->membershipOf($ceo, $company)->permissions, ['R1', 'T2'])]);

        $this->at(self::MONDAY_8_TORONTO);
        $this->assertSame(2, WeeklyEmails::plan());
        $ceoMail = $this->sent()->first(fn (WeeklyReminder $m) => $m->hasTo($ceo->email));
        $this->assertNull($ceoMail->link);
        $this->assertStringContainsString('Open Review and sign in as usual', $ceoMail->render());
        $this->assertNull(WeeklyEmail::query()->where('user_id', $ceo->id)->value('token_hash'));

        $mail = $this->sent()->first(fn (WeeklyReminder $m) => $m->hasTo($member->email));
        $this->assertStringContainsString('You will still be asked for your two-step code.', $mail->render());
        $this->get(route('weekly-link.show', $this->linkOf($mail)))->assertOk()->assertSee('asks for your code');
        $this->post(route('weekly-link.use', $this->linkOf($mail)))->assertRedirect(route('two-step.challenge'));
        $this->assertGuest();
        $this->post(route('two-step.verify'), ['code' => Totp::code($secret, intdiv(now()->getTimestamp(), 30))])->assertRedirect(route('review'));
        $this->assertAuthenticatedAs($member);
        $this->assertSame($company->id, session(Workspace::SESSION_KEY));
    }

    public function test_a_browser_signed_in_as_someone_else_is_told_so(): void
    {
        $company = $this->company();
        $user = $this->reviewerWithCards($company, 1);
        $other = $this->member($company, ['name' => 'Ola Other', 'email' => 'ola@example.com'], department: 'Sales');
        $this->at(self::MONDAY_8_TORONTO);
        WeeklyEmails::plan();
        $token = $this->linkOf($this->sent()->first());

        $this->actingAs($other)->get(route('weekly-link.show', $token))->assertStatus(409)
            ->assertSee('this browser is signed in as Ola Other')->assertDontSee('Sign in and review');
        $this->post(route('weekly-link.use', $token))->assertRedirect(route('weekly-link.show', $token));
        $this->assertAuthenticatedAs($other);
        $this->assertNotNull(WeeklyEmail::query()->where('user_id', $user->id)->value('token_hash'), 'not used up');

        // As the person: it opens Review without using the link.
        $this->actingAs($user)->get(route('weekly-link.show', $token))->assertRedirect(route('review'));
        $this->assertNotNull(WeeklyEmail::query()->where('user_id', $user->id)->value('token_hash'));
    }

    public function test_the_email_is_stopped_from_its_link_without_signing_in_and_by_one_click(): void
    {
        $company = $this->company();
        $user = $this->reviewerWithCards($company, 1);
        $url = WeeklyEmails::stopUrl($user);

        $this->get($url)->assertOk()->assertSee('Stop weekly emails?');
        $this->assertTrue($user->refresh()->weekly_email, 'opening the page changes nothing');
        $this->post($url)->assertOk()->assertSee('Weekly emails stopped');
        $this->assertFalse($user->refresh()->weekly_email);
        $entry = ActivityEntry::query()->where('action', 'account.weekly_email_changed')->sole();
        $this->assertSame(['weekly_email' => 'off', 'from' => 'the link in the email'], $entry->after);
        $this->get($url)->assertOk()->assertSee('Weekly emails are off')->assertDontSee('Stop weekly emails</button>', false);

        // A mail app's one-click unsubscribe: a POST with no session and no CSRF token.
        $user->forceFill(['weekly_email' => true])->save();
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertNoContent();
        $this->assertFalse($user->refresh()->weekly_email);

        // A changed or missing signature, or another person's id, is refused.
        $other = $this->member($company, ['email' => 'x@example.com']);
        $this->post(str_replace('/stop/'.$user->id, '/stop/'.$other->id, $url))->assertForbidden();
        $this->post(route('weekly-email.stop.confirm', $other))->assertForbidden();
        $this->assertTrue($other->refresh()->weekly_email);

        $this->at(self::MONDAY_8_TORONTO);
        WeeklyEmails::plan();
        Mail::assertNothingSent();
    }

    public function test_profile_settings_are_saved_validated_and_logged(): void
    {
        $company = $this->company('RFID North');
        $user = $this->reviewerWithCards($company, 1);
        $this->at('2026-11-15 15:00:00');

        $this->actingAs($user)->get(route('profile'))->assertOk()
            ->assertSee('Weekly email')->assertSee('From: RFID North.')
            ->assertSee('Monday 16 November, 08:00')->assertSee('Toronto (America)')
            ->assertSee('<option value="America/Toronto" selected>', false);

        $this->put(route('profile.weekly'), ['weekly_email' => '1', 'weekly_day' => '5', 'weekly_hour' => '7', 'timezone' => 'Europe/Paris'])
            ->assertRedirect(route('profile').'#weekly');
        $user->refresh();
        $this->assertSame([true, 5, 7, 'Europe/Paris'], [$user->weekly_email, $user->weekly_day, $user->weekly_hour, $user->timezone]);
        $entry = ActivityEntry::query()->where('action', 'account.weekly_email_changed')->sole();
        $this->assertSame(['day' => 'Monday', 'hour' => '08:00', 'timezone' => 'America/Toronto'], $entry->before);
        $this->assertSame(['day' => 'Friday', 'hour' => '07:00', 'timezone' => 'Europe/Paris'], $entry->after);
        $this->get(route('profile'))->assertSee('Saved. Your next weekly email: Friday 20 November at 07:00 (Paris (Europe)).');

        $this->put(route('profile.weekly'), ['weekly_email' => '1', 'weekly_day' => '5', 'weekly_hour' => '7', 'timezone' => 'Europe/Paris']);
        $this->get(route('profile'))->assertSee('Nothing changed.');

        $this->put(route('profile.weekly'), ['weekly_email' => '1', 'weekly_day' => '9', 'weekly_hour' => '24', 'timezone' => 'Mars/Olympus'])
            ->assertSessionHasErrors(['weekly_day' => 'Choose a day.', 'weekly_hour' => 'Choose an hour.', 'timezone' => 'Choose a time zone from the list.']);
        $this->assertSame('Europe/Paris', $user->refresh()->timezone);

        $this->put(route('profile.weekly'), ['weekly_email' => '0', 'weekly_day' => '5', 'weekly_hour' => '7', 'timezone' => 'Europe/Paris']);
        $this->assertFalse($user->refresh()->weekly_email);
        $this->get(route('profile'))->assertSee('Saved. You get no weekly email now.')->assertDontSee('Next:');

        // Friday 07:00 in Paris (CET, UTC+1) would have been the time.
        $user->forceFill(['weekly_email' => true])->save();
        $this->at('2026-11-20 06:00:00');
        $this->assertSame(1, WeeklyEmails::plan());
        $this->get(route('profile'))->assertSee('Last one from RFID North: Sent');
    }

    public function test_the_super_admin_has_no_weekly_email_setting_and_guests_cannot_save_one(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($admin)->get(route('profile'))->assertOk()->assertDontSee('Weekly email');
        $this->post(route('sign-out'));
        $this->put(route('profile.weekly'), ['weekly_email' => '0'])->assertRedirect('/');
    }

    public function test_a_failing_mail_server_is_tried_again_then_noted_and_the_link_ended(): void
    {
        $company = $this->company();
        $this->reviewerWithCards($company, 1);
        $this->at(self::MONDAY_8_TORONTO);
        // A mail server that refuses connections.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 1]);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));

        try {
            WeeklyEmails::plan();
            $this->fail('the job should have failed');
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $row = WeeklyEmail::query()->sole();
        $this->assertSame('failed', $row->status, 'the sync queue reports the last failure at once');
        $this->assertNull($row->token_hash);
        $this->assertStringStartsWith('TransportException: ', $row->error);
        $this->assertLessThanOrEqual(255, mb_strlen($row->error));

        // A row still queued (the worker stopped) is sent by the next try only once.
        $row->forceFill(['status' => 'queued'])->save();
        Mail::fake();
        WeeklyEmails::send($row->id);
        WeeklyEmails::send($row->id);
        Mail::assertSent(WeeklyReminder::class, 1);
        $this->assertSame('sent', $row->refresh()->status);

        // One the queue could not send for 12 hours is dropped: it would arrive on another day.
        $late = WeeklyEmail::query()->create(['tenant_id' => $company->id, 'user_id' => $row->user_id, 'week' => '2026-W46', 'status' => 'queued']);
        $this->travel(13)->hours();
        WeeklyEmails::send($late->id);
        $this->assertSame('late', $late->refresh()->status);
        Mail::assertSent(WeeklyReminder::class, 1);
    }

    public function test_cards_waiting_for_the_person_count_not_the_whole_company(): void
    {
        $company = $this->company();
        $user = $this->reviewerWithCards($company, 2);
        $this->member($company, ['email' => 'sales@example.com'], department: 'Sales');
        $this->cards($company, 4, 'readers', 'T5'); // Sales' topic: it reaches Sales only
        Card::query()->where('tenant_id', $company->id)->where('topic', 'T2')->limit(1)->update(['status' => 'done']);

        $this->at(self::MONDAY_8_TORONTO);
        WeeklyEmails::plan();
        $this->assertSame('1 card waits for you in Acme Sensors (about 1 min)', $this->sent()->first()->envelope()->subject);
        $this->assertStringNotContainsString('Readers', $this->sent()->first()->render());
        $this->assertSame(1, WeeklyEmail::query()->where('user_id', $user->id)->where('cards', 1)->count());
        $this->assertSame(4, WeeklyEmail::query()->where('user_id', '!=', $user->id)->value('cards'));
    }
}
