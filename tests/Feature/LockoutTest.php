<?php

namespace Tests\Feature;

use App\Auth\KnownBrowsers;
use App\Auth\SignIn;
use App\Mail\LockoutAlert;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Sign-in locks (quality review H3): failures lock the place they come from,
 * so nobody can lock an account's owner out by typing wrong passwords.
 */
class LockoutTest extends TestCase
{
    use RefreshDatabase;

    private const NETWORK_LOCK = 'Too many failed attempts. Sign-in for this account is locked on this network for 15 more minutes.';

    private const BROWSER_LOCK = 'Too many failed attempts. Sign-in for this account is locked on this browser for 15 more minutes.';

    private const NEW_BROWSERS_LOCK = 'Too many failed attempts on this account. Sign-in from browsers it was not used on before is locked for 15 more minutes. '
        .'A browser you signed in with before still works, or set a new password with Forgot your password? to get in now.';

    /** A new browser: no cookies, no session, the given network address. */
    private function browser(string $ip, ?string $known = null): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];
        if ($known !== null) {
            $this->withCookie(KnownBrowsers::COOKIE, $known);
        }

        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function attempt(string $email, string $password): TestResponse
    {
        return $this->post('/sign-in', ['email' => $email, 'password' => $password]);
    }

    private function failMany(string $email, int $times = SignIn::MAX_FAILURES): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->attempt($email, 'wrong password');
        }
    }

    /** Sign in with the right password and return the known-browser cookie the browser now holds. */
    private function signInFrom(string $ip, string $email, ?string $known = null): string
    {
        $response = $this->browser($ip, $known)->attempt($email, 'password')->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertAuthenticated();

        return $response->getCookie(KnownBrowsers::COOKIE)->getValue();
    }

    public function test_five_failures_lock_that_network_for_fifteen_minutes(): void
    {
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        $this->browser('203.0.113.7')->failMany('ada@example.com');

        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
        $this->assertGuest();

        $this->travel(14)->minutes();
        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(2)->minutes();
        $this->attempt('ada@example.com', 'password')->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_failures_from_another_network_do_not_lock_the_owner(): void
    {
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        $this->browser('198.51.100.66')->failMany('ada@example.com');
        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);

        $this->browser('203.0.113.7')->attempt('ada@example.com', 'password')->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_attempts_from_many_networks_do_not_lock_the_owner_on_a_browser_they_used_before(): void
    {
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        $known = $this->signInFrom('203.0.113.7', 'ada@example.com');

        // A stranger with many addresses keeps going, round after round, for hours.
        for ($round = 0; $round < 8; $round++) {
            for ($i = 0; $i < SignIn::MAX_NEW_BROWSER_FAILURES; $i++) {
                $this->browser("198.51.100.{$i}")->attempt('ada@example.com', 'wrong password');
            }
            // New browsers are locked now, even from a fresh network, even with the right password...
            $this->browser('192.0.2.200')->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NEW_BROWSERS_LOCK]);
            $this->assertGuest();

            // ...but the owner's own browser signs in, from any network.
            $this->browser($round % 2 ? '203.0.113.7' : '192.0.2.99', $known)->attempt('ada@example.com', 'password')
                ->assertRedirect('/')->assertSessionHasNoErrors();
            $this->assertAuthenticatedAs($user);

            $this->travel(16)->minutes();
        }
    }

    public function test_the_lock_on_new_browsers_counts_all_networks_together(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        for ($i = 0; $i < SignIn::MAX_NEW_BROWSER_FAILURES - 1; $i++) {
            $this->browser("198.51.100.{$i}")->attempt('ada@example.com', 'wrong password')
                ->assertSessionHasErrors(['email' => 'Sign-in failed. Check the email and password and try again.']);
        }
        $this->browser('198.51.100.200')->attempt('ada@example.com', 'wrong password')->assertSessionHasErrors(['email' => self::NEW_BROWSERS_LOCK]);

        $this->assertSame(1, ActivityEntry::where('action', 'access.locked_out')->count());
        $this->assertSame(['account' => 'ada@example.com', 'lock' => 'new browsers'], ActivityEntry::where('action', 'access.locked_out')->sole()->after);
    }

    public function test_wrong_passwords_on_a_known_browser_lock_only_that_browser(): void
    {
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        $known = $this->signInFrom('203.0.113.7', 'ada@example.com');

        $this->browser('203.0.113.7', $known)->failMany('ada@example.com');
        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::BROWSER_LOCK]);
        $this->assertGuest();
        $this->assertSame(['account' => 'ada@example.com', 'lock' => 'this browser'], ActivityEntry::where('action', 'access.locked_out')->sole()->after);

        // They counted on that browser only: another browser on the same network still works.
        $this->browser('203.0.113.7')->attempt('ada@example.com', 'password')->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_known_browser_is_known_only_for_the_accounts_that_signed_in_on_it(): void
    {
        $this->member(attributes: ['email' => 'ada@example.com']);
        User::factory()->create(['email' => 'grace@example.com']);
        $known = $this->signInFrom('203.0.113.7', 'ada@example.com');

        $this->browser('203.0.113.7', $known)->failMany('grace@example.com');
        $this->attempt('grace@example.com', 'password')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
    }

    public function test_the_known_browser_cookie_is_encrypted_http_only_and_holds_no_email(): void
    {
        $this->member(attributes: ['email' => 'ada@example.com']);
        $response = $this->browser('203.0.113.7')->attempt('ada@example.com', 'password');

        $raw = $response->getCookie(KnownBrowsers::COOKIE, decrypt: false);
        $this->assertTrue($raw->isHttpOnly());
        $this->assertSame('lax', $raw->getSameSite());
        $this->assertStringNotContainsString('ada@example.com', base64_decode($raw->getValue()));
        $this->assertEqualsWithDelta(now()->addDays(KnownBrowsers::DAYS)->getTimestamp(), $raw->getExpiresTime(), 5);

        $value = json_decode($response->getCookie(KnownBrowsers::COOKIE)->getValue(), true);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $value['id']);
        $this->assertSame([sha1('ada@example.com')], array_keys($value['e']));
    }

    public function test_a_forged_or_broken_cookie_is_a_new_browser(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $forged = json_encode(['id' => str_repeat('a', 40), 'e' => [sha1('ada@example.com') => now()->getTimestamp()]]);

        // Without the app key the browser cannot make a cookie that the app reads.
        $this->browser('203.0.113.7')->withUnencryptedCookie(KnownBrowsers::COOKIE, $forged)->failMany('ada@example.com');
        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);

        $old = now()->subDays(KnownBrowsers::DAYS + 1)->getTimestamp();
        foreach (['', 'not json', '{"id":"short","e":[]}', json_encode(['id' => str_repeat('b', 40), 'e' => ['x' => 'y']]),
            json_encode(['id' => str_repeat('b', 40), 'e' => [sha1('ada@example.com') => (string) now()->getTimestamp()]]),
            json_encode(['id' => str_repeat('b', 40), 'e' => [sha1('ada@example.com') => $old]])] as $broken) {
            $this->assertNull(KnownBrowsers::id(Request::create('/', cookies: [KnownBrowsers::COOKIE => $broken]), 'ada@example.com'), $broken);
        }
        $good = json_encode(['id' => str_repeat('b', 40), 'e' => [sha1('ada@example.com') => now()->getTimestamp()]]);
        $this->assertSame(str_repeat('b', 40), KnownBrowsers::id(Request::create('/', cookies: [KnownBrowsers::COOKIE => $good]), 'ADA@example.com '));
    }

    public function test_a_known_browser_is_forgotten_after_a_year_without_a_sign_in(): void
    {
        $this->member(attributes: ['email' => 'ada@example.com']);
        $known = $this->signInFrom('203.0.113.7', 'ada@example.com');

        $this->travel(KnownBrowsers::DAYS + 1)->days();
        $this->browser('203.0.113.7', $known)->failMany('ada@example.com');
        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
    }

    public function test_a_browser_remembers_at_most_five_accounts(): void
    {
        $known = null;
        foreach (range(1, KnownBrowsers::MAX_ACCOUNTS + 1) as $i) {
            $this->member(attributes: ['email' => "person{$i}@example.com"]);
            $known = $this->signInFrom('203.0.113.7', "person{$i}@example.com", $known);
            $this->travel(1)->minutes();
        }

        $emails = array_keys(json_decode($known, true)['e']);
        $this->assertCount(KnownBrowsers::MAX_ACCOUNTS, $emails);
        $this->assertNotContains(sha1('person1@example.com'), $emails, 'the oldest is dropped');
        $this->assertContains(sha1('person6@example.com'), $emails);
    }

    public function test_failures_and_the_lockout_are_logged_without_the_typed_text(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->browser('203.0.113.7')->failMany('ada@example.com');

        $failed = ActivityEntry::where('action', 'access.sign_in_failed')->get();
        $this->assertCount(5, $failed);
        $this->assertSame([$user->id], $failed->pluck('subject_id')->unique()->values()->all());
        $this->assertSame(['guest'], $failed->pluck('actor')->unique()->values()->all());
        $this->assertNull($failed->first()->user_id);
        $locked = ActivityEntry::where('action', 'access.locked_out')->sole();
        $this->assertSame($user->id, $locked->subject_id);
        $this->assertSame(['account' => 'ada@example.com', 'lock' => 'this network'], $locked->after);
        $this->assertStringNotContainsString('wrong password', ActivityEntry::all()->toJson());
    }

    public function test_an_unknown_email_is_locked_the_same_way_and_its_text_is_not_kept(): void
    {
        $this->browser('203.0.113.7')->failMany('nobody@example.com');
        $this->attempt('nobody@example.com', 'x')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
        // Those 5 count toward new browsers too: 5 more from anywhere lock them.
        for ($i = 0; $i < SignIn::MAX_NEW_BROWSER_FAILURES - SignIn::MAX_FAILURES; $i++) {
            $this->browser("198.51.100.{$i}")->attempt('nobody@example.com', 'x');
        }
        $this->browser('192.0.2.1')->attempt('nobody@example.com', 'x')->assertSessionHasErrors(['email' => self::NEW_BROWSERS_LOCK]);

        $this->assertSame(SignIn::MAX_NEW_BROWSER_FAILURES, ActivityEntry::where('action', 'access.sign_in_failed')->whereNull('subject_id')->count());
        $this->assertSame(['this network', 'new browsers'], ActivityEntry::where('action', 'access.locked_out')->orderBy('id')->get()->pluck('after.lock')->all());
        $this->assertStringNotContainsString('nobody@example.com', ActivityEntry::all()->toJson());
    }

    public function test_a_success_clears_the_count_of_that_network_but_not_the_one_for_new_browsers(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->browser('203.0.113.7')->failMany('ada@example.com', 4);
        $this->attempt('ada@example.com', 'password')->assertRedirect('/');
        $this->assertAuthenticated();

        $this->browser('203.0.113.7')->failMany('ada@example.com', 4);
        $this->assertNull(SignIn::lockMessage(Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.7']), 'ada@example.com'));

        // 8 failures from new browsers so far; 2 more from anywhere lock new browsers.
        $this->browser('198.51.100.1')->failMany('ada@example.com', 2);
        $this->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NEW_BROWSERS_LOCK]);
    }

    public function test_ipv6_addresses_in_one_slash_64_count_as_one_network(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        for ($i = 1; $i <= SignIn::MAX_FAILURES; $i++) {
            $this->browser("2001:db8:1:2::{$i}")->attempt('ada@example.com', 'wrong');
        }
        $this->browser('2001:db8:1:2:ffff::9')->attempt('ada@example.com', 'password')->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
        $this->browser('2001:db8:1:3::1')->attempt('ada@example.com', 'password')->assertRedirect('/')->assertSessionHasNoErrors();
    }

    public function test_the_network_of_an_address(): void
    {
        $network = fn (string $ip) => SignIn::network(Request::create('/', server: ['REMOTE_ADDR' => $ip]));

        $this->assertSame('203.0.113.7', $network('203.0.113.7'));
        $this->assertSame('2001:db8:1:2::/64', $network('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        $this->assertSame('2001:db8:1:2::/64', $network('2001:DB8:1:2::1'));
        $this->assertSame('203.0.113.7', $network('::ffff:203.0.113.7'), 'IPv4 written as IPv6 is the IPv4 address');
    }

    public function test_twenty_attempts_a_minute_from_one_network_slow_it_down_for_all_emails(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->browser('2001:db8:9:9::'.dechex($i + 1))->attempt("person{$i}@example.com", 'wrong');
        }
        $this->browser('2001:db8:9:9::ff')->attempt('other@example.com', 'wrong')->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many attempts from this network.', session('errors')->first('email'));
        $this->browser('203.0.113.7')->attempt('other@example.com', 'wrong')
            ->assertSessionHasErrors(['email' => 'Sign-in failed. Check the email and password and try again.']);
    }

    public function test_repeated_lockouts_email_the_super_admin_once_a_day(): void
    {
        Mail::fake();
        User::factory()->superAdmin()->create(['email' => 'owner@example.com']);
        User::factory()->create(['email' => 'ada@example.com']);

        // Five networks, five locks: one email, not five.
        foreach (range(1, 5) as $network) {
            $this->browser("198.51.100.{$network}")->failMany('ada@example.com');
        }

        Mail::assertQueued(LockoutAlert::class, 1);
        Mail::assertQueued(LockoutAlert::class, fn ($mail) => $mail->hasTo('owner@example.com') && $mail->lockouts === 3 && $mail->reason === 'repeated');

        $this->travel(25)->hours();
        foreach (range(1, 3) as $network) {
            $this->browser("192.0.2.{$network}")->failMany('ada@example.com');
        }
        Mail::assertQueued(LockoutAlert::class, 2);
    }

    public function test_the_lockout_alert_says_what_the_lock_stops(): void
    {
        $text = (new LockoutAlert('Ada', 'ada@example.com', 3))->render();
        $this->assertStringContainsString('was locked out 3 times in the last 24 hours', $text);
        $this->assertStringContainsString('can still sign in from a browser they used before', $text);

        $codes = new LockoutAlert('Ada', 'ada@example.com', 1, 'codes');
        $this->assertStringContainsString('someone knows their password', $codes->render());
        $codes->assertHasSubject('Wrong two-step codes locked sign-in: ada@example.com');
    }

    public function test_the_activity_log_shows_what_was_locked(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->browser('203.0.113.7')->failMany('ada@example.com');

        $entry = ActivityEntry::where('action', 'access.locked_out')->sole();
        $html = (string) $this->blade('<x-activity-entry :entry="$entry" />', ['entry' => $entry]);
        $this->assertStringContainsString('was locked out of sign-in for 15 minutes', $html);
        $this->assertStringContainsString('<b>Locked</b> this network', $html);
    }

    public function test_a_forwarded_address_is_not_believed_unless_the_proxy_is_listed(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        for ($i = 0; $i < SignIn::MAX_FAILURES; $i++) {
            $this->browser('203.0.113.7')->withHeader('X-Forwarded-For', "198.51.100.{$i}")->attempt('ada@example.com', 'wrong');
        }
        $this->browser('203.0.113.7')->withHeader('X-Forwarded-For', '192.0.2.1')->attempt('ada@example.com', 'password')
            ->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
        $this->assertSame('203.0.113.7', ActivityEntry::where('action', 'access.sign_in_failed')->latest('id')->first()->ip_address);

        $seen = Cache::get(SignIn::PROXY_SEEN);
        $this->assertSame('203.0.113.7', $seen['address']);
        Artisan::call('brainbank:check');
        $this->assertStringContainsString('came from 203.0.113.7 with a forwarded address', Artisan::output());
    }

    public function test_behind_a_listed_proxy_each_visitor_counts_on_their_own(): void
    {
        config(['trustedproxy.proxies' => ['10.1.0.0/16']]);
        $user = User::factory()->create(['email' => 'ada@example.com']);
        for ($i = 0; $i < SignIn::MAX_FAILURES; $i++) {
            $this->browser('10.1.2.3')->withHeader('X-Forwarded-For', '198.51.100.66')->attempt('ada@example.com', 'wrong');
        }
        $this->browser('10.1.2.3')->withHeader('X-Forwarded-For', '198.51.100.66')->attempt('ada@example.com', 'password')
            ->assertSessionHasErrors(['email' => self::NETWORK_LOCK]);
        $this->assertSame('198.51.100.66', ActivityEntry::where('action', 'access.sign_in_failed')->latest('id')->first()->ip_address);

        $this->browser('10.1.2.3')->withHeader('X-Forwarded-For', '203.0.113.7')->attempt('ada@example.com', 'password')->assertRedirect('/')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->assertNull(Cache::get(SignIn::PROXY_SEEN));

        Artisan::call('brainbank:check');
        $this->assertStringContainsString('Visitor addresses read through the listed proxies  (10.1.0.0/16)', Artisan::output());
    }

    public function test_the_proxy_setting_ignores_a_wildcard_and_nonsense(): void
    {
        putenv('TRUSTED_PROXIES= *, 10.1.0.0/16 ,nonsense, **, 2001:db8::/32');
        try {
            $this->assertSame(['10.1.0.0/16', '2001:db8::/32'], (require config_path('trustedproxy.php'))['proxies']);
            putenv('TRUSTED_PROXIES=*');
            $this->assertNull((require config_path('trustedproxy.php'))['proxies']);
        } finally {
            putenv('TRUSTED_PROXIES');
        }
        $this->assertNull((require config_path('trustedproxy.php'))['proxies'], 'nothing set: no proxy is believed');
    }
}
