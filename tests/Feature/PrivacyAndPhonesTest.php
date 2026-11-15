<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\Invitation;
use App\Models\Setting;
use App\Models\User;
use App\Support\Cleanup;
use App\Support\Retention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Quality review fix 6: privacy notice and retention (M6), the phone tab bar (L7), logged date-times (L12). */
class PrivacyAndPhonesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::forget();
    }

    // M6: notice and page

    public function test_sign_in_and_invitation_screens_show_the_privacy_notice_with_a_link_guests_can_open(): void
    {
        $notice = 'Addresses and browsers are removed after '.Retention::MONTHS.' months.';

        $this->get('/')->assertOk()->assertSee($notice)->assertSee(route('help.show', 'privacy'), false);

        $company = $this->company();
        $invitation = new Invitation(['tenant_id' => $company->id, 'email' => 'new@example.com', 'name' => 'New Person', 'level' => 'member']);
        $token = $invitation->issueToken();
        $invitation->save();
        $this->get(route('invitation.show', $token))->assertOk()->assertSee($notice);

        $this->get(route('help.show', 'privacy'))->assertOk()
            ->assertSee('What is kept')
            ->assertSee('There are no advertising,')
            ->assertDontSee('For the Super Admin: what to promise clients')
            ->assertSee('aria-label="Table 1 of 2"', false)
            ->assertSee('aria-label="Table 2 of 2"', false);
        $this->get(route('help'))->assertOk()->assertSee(route('help.show', 'privacy'), false);
    }

    public function test_the_privacy_page_states_the_months_the_app_keeps(): void
    {
        $page = file_get_contents(base_path('docs/help/privacy.md'));

        $this->assertStringContainsString('**'.Retention::MONTHS.' months**', $page);
        $this->assertStringContainsString('removed after **'.Retention::MONTHS.' months**', file_get_contents(base_path('docs/help/activity-log.md')));
    }

    // M6: retention

    private function entryAt(string $when, ?string $ip = '203.0.113.9', ?string $device = 'Firefox on Linux'): int
    {
        $id = ActivityEntry::record('access.signed_in', subject: User::factory()->create())->id;
        DB::table('activity_log')->where('id', $id)->update(['created_at' => $when, 'ip_address' => $ip, 'device' => $device]);

        return $id;
    }

    public function test_addresses_and_browsers_older_than_the_limit_are_blanked_and_the_entry_stays(): void
    {
        $old = $this->entryAt(now()->subMonths(Retention::MONTHS)->subDay()->toDateTimeString());
        $older = $this->entryAt(now()->subMonths(Retention::MONTHS + 6)->toDateTimeString(), device: null);
        $young = $this->entryAt(now()->subMonths(Retention::MONTHS)->addDay()->toDateTimeString());

        $this->assertSame(2, Cleanup::run()['addresses']);

        foreach ([$old, $older] as $id) {
            $row = DB::table('activity_log')->find($id);
            $this->assertNull($row->ip_address);
            $this->assertNull($row->device);
            $this->assertSame('access.signed_in', $row->action, 'the entry itself stays');
            $this->assertNotNull($row->subject_id);
        }
        $this->assertSame('203.0.113.9', DB::table('activity_log')->find($young)->ip_address);

        // The next run starts after the last old entry and finds nothing new.
        $this->assertSame($older > $old ? $older : $old, (int) Setting::get(Retention::MARK));
        $this->assertSame(0, Retention::run());

        // Once the young entry is old enough, it goes too.
        $this->travel(2)->days();
        $this->assertSame(1, Retention::run());
        $this->assertNull(DB::table('activity_log')->find($young)->ip_address);
    }

    public function test_retention_walks_large_logs_in_batches(): void
    {
        $when = now()->subMonths(Retention::MONTHS + 1)->toDateTimeString();
        $user = User::factory()->create();
        $rows = array_fill(0, 4500, ['action' => 'access.signed_in', 'actor' => 'person', 'user_id' => $user->id, 'ip_address' => '198.51.100.1', 'device' => 'Safari', 'created_at' => $when]);
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('activity_log')->insert($chunk);
        }
        $young = $this->entryAt(now()->toDateTimeString());

        $this->assertSame(4500, Retention::run());
        $this->assertSame(0, DB::table('activity_log')->whereNotNull('ip_address')->where('id', '<>', $young)->count());
        $this->assertSame('203.0.113.9', DB::table('activity_log')->find($young)->ip_address);
    }

    // L7: phone tab bar

    /** @return list<string> the labels in the phone tab bar */
    private function tabs(string $html): array
    {
        preg_match('#<nav class="tabbar".*?</nav>#s', $html, $nav);
        preg_match_all('#</span>([^<]+)</a>#', $nav[0] ?? '', $labels);

        return array_map('trim', $labels[1]);
    }

    /** @return list<string> the labels in the account menu */
    private function accountMenu(string $html): array
    {
        preg_match('#<details class="menu account-menu">.*?</details>#s', $html, $menu);
        preg_match_all('#<a class="menu-item"[^>]*>.*?</svg>\s*([^<]+)</a>#s', $menu[0] ?? '', $labels);

        return array_map('trim', $labels[1]);
    }

    public function test_the_tab_bar_holds_only_working_screens_and_a_ceo_reaches_boosts(): void
    {
        $company = $this->company();
        $html = $this->actingAs($this->ceo($company))->get('/')->assertOk()->getContent();

        // A CEO holds R3 (test the advisor), so Review is one of the five (review app, part 3).
        $this->assertSame(['Dashboard', 'Review', 'Families', 'Activity', 'People'], $this->tabs($html));
        $this->assertStringNotContainsString('<span class="tab" aria-disabled="true">', $html, 'no "Soon" places on phones');
        $this->assertContains('Boosts', $this->accountMenu($html));
        $this->assertStringNotContainsString('<span class="nav-soon">Soon</span>', $html, 'no planned items');
    }

    public function test_a_member_gets_no_boosts_and_no_planned_tabs(): void
    {
        $html = $this->actingAs($this->member($this->company()))->get('/')->assertOk()->getContent();

        $this->assertSame(['Dashboard', 'Activity'], $this->tabs($html));
        $this->assertNotContains('Boosts', $this->accountMenu($html));
    }

    public function test_when_the_tab_bar_is_full_boosts_is_in_the_account_menu(): void
    {
        $company = $this->company();
        $admin = User::factory()->superAdmin()->create(['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($admin)->post('/workspace', ['company' => $company->id]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSame(['Dashboard', 'Review', 'Families', 'Activity', 'People'], $this->tabs($html));
        $this->assertContains('Boosts', $this->accountMenu($html));
        $this->get(route('boosts'))->assertOk();
    }

    // L12: logged date-times keep their time

    public function test_logged_changes_keep_the_time_of_date_times_and_only_dates_for_dates(): void
    {
        $company = $this->company();
        $contract = $company->subscriptions()->sole();
        $contract->ends_on = '2027-03-31';
        [, $after] = ActivityEntry::changes($contract);
        $this->assertSame('2027-03-31', $after['ends_on']);

        $invitation = new Invitation(['tenant_id' => $company->id, 'email' => 'x@example.com', 'name' => 'X', 'level' => 'member']);
        $invitation->issueToken();
        $invitation->expires_at = '2026-11-15 08:00:00';
        $invitation->save();
        $invitation->expires_at = '2026-11-18 14:35:00';
        [$before, $after] = ActivityEntry::changes($invitation);
        $this->assertSame('2026-11-15 08:00', $before['expires_at']);
        $this->assertSame('2026-11-18 14:35', $after['expires_at']);
    }
}
