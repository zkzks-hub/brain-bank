<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Auth\Totp;
use App\Auth\TrustedBrowsers;
use App\Models\ActivityEntry;
use App\Models\Setting;
use App\Models\TrustedBrowser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TrustedBrowsersTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private const LAPTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        Setting::forget();
    }

    /** Each request starts with no queued cookies, as a new PHP process does on the server. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['cookie']->flushQueuedCookies();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function code(): string
    {
        return Totp::code(self::SECRET, intdiv(now()->getTimestamp(), 30));
    }

    private function admin(array $attributes = []): User
    {
        return User::factory()->superAdmin()->create($attributes + ['email' => 'owner@example.com', 'two_factor_secret' => self::SECRET]);
    }

    /** Password, then the code with "Trust this browser" ticked. Returns the key cookie the browser now holds. */
    private function signInAndTrust(User $user, bool $trust = true): ?string
    {
        $this->withHeader('User-Agent', self::LAPTOP)
            ->post('/sign-in', ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-step.challenge'));
        $response = $this->post(route('two-step.verify'), ['code' => $this->code()] + ($trust ? ['trust' => '1'] : []))->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        return $this->cookieFrom($response);
    }

    private function cookieFrom(TestResponse $response): ?string
    {
        $cookie = $response->getCookie(TrustedBrowsers::COOKIE);

        return $cookie && $cookie->getValue() !== '' && ! $cookie->isCleared() ? $cookie->getValue() : null;
    }

    /** The browser comes back later: its session is gone (closed, or idle too long), only its cookies are left. */
    private function comeBack(?string $cookie): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];
        if ($cookie !== null) {
            $this->withCookie(TrustedBrowsers::COOKIE, $cookie);
        }
    }

    public function test_the_code_page_offers_trust_and_ticking_it_trusts_this_browser(): void
    {
        $user = $this->admin();
        $this->post('/sign-in', ['email' => $user->email, 'password' => 'password']);
        $this->get(route('two-step.challenge'))->assertOk()->assertSee('Trust this browser for 30 days');

        $response = $this->post(route('two-step.verify'), ['code' => $this->code(), 'trust' => '1']);
        $cookie = $response->getCookie(TrustedBrowsers::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 120);

        $browser = TrustedBrowser::sole();
        [$selector, $key] = explode('|', $cookie->getValue());
        $this->assertSame($selector, $browser->selector);
        $this->assertSame(hash('sha256', $key), $browser->token_hash, 'only the hash of the key is stored');
        $this->assertStringNotContainsString($key, json_encode(TrustedBrowser::query()->toBase()->get()));
        $this->assertTrue($browser->expires_at->between(now()->addDays(30)->subMinute(), now()->addDays(30)->addMinute()));
        $this->assertSame(['device' => 'Browser', 'days' => 30], ActivityEntry::where('action', 'access.browser_trusted')->sole()->after);
        $this->assertSame($browser->id, session(TrustedBrowsers::SESSION));
    }

    public function test_without_the_tick_nothing_is_trusted(): void
    {
        $user = $this->admin();
        $this->assertNull($this->signInAndTrust($user, trust: false));
        $this->assertSame(0, TrustedBrowser::count());
        $this->assertNull(session(TrustedBrowsers::SESSION));
    }

    public function test_a_trusted_browser_signs_in_by_itself_and_its_key_changes(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);
        $label = TrustedBrowser::sole()->label;
        $this->assertSame('Chrome on Windows', $label);

        $this->travel(3)->days();
        $this->comeBack($cookie);
        $response = $this->get('/')->assertOk()->assertSee('Dashboard');
        $this->assertAuthenticatedAs($user);

        $next = $this->cookieFrom($response);
        $this->assertNotNull($next, 'a new key is sent');
        $this->assertNotSame($cookie, $next);
        $this->assertSame(explode('|', $cookie)[0], explode('|', $next)[0], 'same browser');
        $this->assertSame(hash('sha256', explode('|', $next)[1]), TrustedBrowser::sole()->token_hash);
        $this->assertSame(['method' => 'trusted browser'], ActivityEntry::where('action', 'access.signed_in')->latest('id')->first()->after);
        $this->assertNotNull(TrustedBrowser::sole()->last_used_at);
        $this->travelBack();
    }

    public function test_a_check_that_a_page_makes_by_itself_signs_nobody_in(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);
        $key = TrustedBrowser::sole()->token_hash;
        $signIns = ActivityEntry::where('action', 'access.signed_in')->count();

        // The session is gone, and a conversation that was left open asks for news. Such a request never saves its
        // session (App\Http\Middleware\StartSession): a sign-in there would not last, and would change the key of
        // the browser at every check. So it is answered as a guest: no sign-in, no new key, nothing in the log.
        $this->comeBack($cookie);
        $this->withCredentials(); // the page's script sends the cookies of the browser
        $response = $this->getJson(route('messages.news', [1, 'after' => 0]), ['X-Requested-With' => 'XMLHttpRequest'])->assertUnauthorized();
        $this->assertGuest();
        $this->assertNull($response->getCookie(TrustedBrowsers::COOKIE, decrypt: false), 'the key stays as it is');
        $this->assertSame($key, TrustedBrowser::sole()->token_hash);
        $this->assertSame($signIns, ActivityEntry::where('action', 'access.signed_in')->count());

        // The page, loaded again, signs in as ever.
        $this->comeBack($cookie);
        $this->get('/')->assertOk()->assertSee('Dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($key, TrustedBrowser::sole()->token_hash);
    }

    public function test_a_link_to_any_page_opens_that_page_on_a_trusted_browser(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);

        $this->comeBack($cookie);
        $this->get(route('account.security'))->assertOk()->assertSee('Trusted browsers');
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_session_of_a_trusted_browser_outlasts_the_12_hour_limit(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);

        $this->travel(13)->hours();
        $this->get(route('account.security'))->assertOk()->assertSee('This browser is trusted, so this session lasts until');
        $this->assertAuthenticatedAs($user);
        $this->travelBack();
    }

    public function test_an_untrusted_session_still_ends_after_12_hours(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user, trust: false);

        $this->travel(13)->hours();
        $this->get(route('account.security'))->assertRedirect('/');
        $this->assertGuest();
        $this->travelBack();
    }

    public function test_a_copied_old_key_forgets_the_browser(): void
    {
        $user = $this->admin();
        $old = $this->signInAndTrust($user);
        $this->comeBack($old);
        $new = $this->cookieFrom($this->get('/'));

        // Two minutes later, someone uses the old copy.
        $this->travel(2)->minutes();
        $this->comeBack($old);
        $response = $this->get('/')->assertOk()->assertSee('Sign in');
        $this->assertGuest();
        $this->assertTrue($response->getCookie(TrustedBrowsers::COOKIE, decrypt: false)->isCleared());
        $this->assertSame(0, TrustedBrowser::count());
        $entry = ActivityEntry::where('action', 'access.trusted_browser_reused')->sole();
        $this->assertSame('guest', $entry->actor);
        $this->assertSame($user->id, $entry->subject_id);

        // The real owner's newer key no longer works either.
        $this->comeBack($new);
        $this->get('/')->assertSee('Sign in');
        $this->assertGuest();
        $this->travelBack();
    }

    public function test_tabs_opened_at_the_same_moment_do_not_trip_the_copy_check(): void
    {
        $user = $this->admin();
        $old = $this->signInAndTrust($user);
        $this->comeBack($old);
        $this->get('/');

        // A second tab sent the same old key a few seconds later.
        $this->travel(10)->seconds();
        $this->comeBack($old);
        $response = $this->get('/')->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($this->cookieFrom($response), 'the newer key from the first tab stays');
        $this->assertSame(1, TrustedBrowser::count());
        $this->assertSame(0, ActivityEntry::where('action', 'access.trusted_browser_reused')->count());
        $this->travelBack();
    }

    public function test_only_page_loads_sign_in_and_not_invitation_or_password_links(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);

        $this->comeBack($cookie);
        $this->post('/sign-out')->assertRedirect('/');
        $this->assertGuest();

        $this->comeBack($cookie);
        $this->get(route('invitation.show', 'no-such-token'));
        $this->assertGuest();
        $this->get(route('password.reset', 'no-such-token'));
        $this->assertGuest();

        $this->assertSame(1, TrustedBrowser::count(), 'still trusted');
        $this->get('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_sign_in_lock_does_not_stop_a_trusted_browser(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);

        $this->comeBack(null);
        for ($i = 0; $i < SignIn::MAX_FAILURES; $i++) {
            $this->post('/sign-in', ['email' => $user->email, 'password' => 'wrong-password']);
        }
        $this->post('/sign-in', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many failed attempts.', session('errors')->first('email'));

        $this->comeBack($cookie);
        $this->get('/')->assertOk()->assertSee('Dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, TrustedBrowser::count(), 'a lockout does not forget trusted browsers');
    }

    public function test_trust_ends_after_its_days_and_is_not_extended_by_use(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);

        $this->travel(20)->days();
        $this->comeBack($cookie);
        $cookie = $this->cookieFrom($this->get('/'));
        $this->assertAuthenticatedAs($user);

        $this->travel(11)->days();
        $this->get('/')->assertRedirect('/');
        $this->assertGuest();
        $this->comeBack($cookie);
        $this->get('/')->assertSee('Sign in');
        $this->assertGuest();
        $this->assertSame(0, TrustedBrowser::count());
        $this->travelBack();
    }

    public function test_signing_out_stops_trusting_this_browser(): void
    {
        $user = $this->admin();
        $cookie = $this->signInAndTrust($user);

        $response = $this->post('/sign-out')->assertRedirect('/');
        $this->assertTrue($response->getCookie(TrustedBrowsers::COOKIE, decrypt: false)->isCleared());
        $this->assertSame(0, TrustedBrowser::count());
        $this->assertSame(['device' => 'Chrome on Windows'], ActivityEntry::where('action', 'access.browser_forgotten')->sole()->after);

        $this->comeBack($cookie);
        $this->get('/')->assertSee('Sign in');
        $this->assertGuest();
    }

    public function test_the_security_page_lists_trusted_browsers_and_forgets_one(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);
        $phone = TrustedBrowser::create(['user_id' => $user->id, 'selector' => str_repeat('p', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Safari on iPhone', 'last_ip' => '198.51.100.9', 'last_used_at' => now(), 'expires_at' => now()->addDays(10)]);
        $someoneElse = TrustedBrowser::create(['user_id' => User::factory()->withTwoStep()->create()->id, 'selector' => str_repeat('s', 32),
            'token_hash' => str_repeat('0', 64), 'label' => 'Firefox on Linux', 'expires_at' => now()->addDays(10)]);

        $this->get(route('account.security'))->assertOk()
            ->assertSee('Trusted browsers')
            ->assertSee('Chrome on Windows')
            ->assertSee('This browser')
            ->assertSee('Safari on iPhone')
            ->assertSee('198.51.100.9')
            ->assertDontSee('Firefox on Linux');

        $this->delete(route('account.trusted-browsers.forget', $someoneElse->id))->assertNotFound();
        $this->assertModelExists($someoneElse);

        $this->delete(route('account.trusted-browsers.forget', $phone->id))->assertRedirect(route('account.security'))
            ->assertSessionHas('status', 'Safari on iPhone is no longer trusted and was signed out.');
        $this->assertModelMissing($phone);
        $this->assertSame(['device' => 'Safari on iPhone'], ActivityEntry::where('action', 'access.browser_forgotten')->sole()->after);
        $this->assertAuthenticatedAs($user);
    }

    public function test_forgetting_a_browser_signs_out_its_session_at_once(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);
        TrustedBrowser::query()->delete(); // forgotten from another device

        $this->get(route('account.security'))->assertRedirect('/')->assertSessionHasErrors(['email' => 'Your session has ended. Sign in again.']);
        $this->assertGuest();
    }

    public function test_forgetting_this_browser_keeps_you_signed_in_for_now(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);
        $browser = TrustedBrowser::sole();

        $response = $this->delete(route('account.trusted-browsers.forget', $browser->id))
            ->assertSessionHas('status', 'This browser is no longer trusted. You stay signed in for now; next time it asks for your password and code.');
        $this->assertTrue($response->getCookie(TrustedBrowsers::COOKIE, decrypt: false)->isCleared());
        $this->get(route('account.security'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_forget_all_browsers(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);
        TrustedBrowser::create(['user_id' => $user->id, 'selector' => str_repeat('p', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Safari on iPhone', 'expires_at' => now()->addDays(10)]);

        $this->delete(route('account.trusted-browsers.forget-all'))
            ->assertSessionHas('status', 'No browser is trusted any more (2 forgotten). Browsers that were signed in by trust were signed out.');
        $this->assertSame(0, TrustedBrowser::count());
        $this->assertSame(['browsers' => 2], ActivityEntry::where('action', 'access.browsers_forgotten')->sole()->after);
        $this->get(route('account.security'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_sign_out_everywhere_else_forgets_the_other_browsers(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);
        $phone = TrustedBrowser::create(['user_id' => $user->id, 'selector' => str_repeat('p', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Safari on iPhone', 'expires_at' => now()->addDays(10)]);

        $this->post(route('account.sessions.end'))->assertSessionHas('status', 'There were no other sessions. 1 other trusted browser forgotten.');
        $this->assertModelMissing($phone);
        $this->assertSame(1, TrustedBrowser::count(), 'this browser stays trusted');
        $this->assertSame(['sessions' => 0, 'browsers' => 1], ActivityEntry::where('action', 'access.sessions_ended')->sole()->after);
        $this->get(route('account.security'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_disabling_someone_in_their_last_company_forgets_their_browsers(): void
    {
        $company = $this->company();
        $boss = $this->ceo($company);
        $person = $this->member($company, ['two_factor_secret' => Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        TrustedBrowser::create(['user_id' => $person->id, 'selector' => str_repeat('p', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Safari on iPhone', 'expires_at' => now()->addDays(10)]);

        $this->actingAs($boss)->post(route('people.disable', $this->membershipOf($person, $company)))->assertRedirect();
        $this->assertSame(0, $person->trustedBrowsers()->count());
    }

    public function test_changing_the_password_forgets_every_browser_and_keeps_this_session(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);
        TrustedBrowser::create(['user_id' => $user->id, 'selector' => str_repeat('p', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Safari on iPhone', 'expires_at' => now()->addDays(10)]);

        $this->travel(13)->hours(); // past the 12-hour limit of an ordinary session
        $this->put(route('account.password'), ['current_password' => 'password', 'password' => 'a-brand-new-passphrase', 'password_confirmation' => 'a-brand-new-passphrase'])
            ->assertRedirect(route('account.security'))
            ->assertSessionHas('status', 'Password changed. No browser is trusted any more; tick "Trust this browser" at your next sign-in.');
        $this->assertSame(0, TrustedBrowser::count());
        $this->get(route('account.security'))->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->travelBack();
    }

    public function test_a_password_reset_two_step_reset_and_disabling_forget_browsers(): void
    {
        $trust = fn (User $user) => TrustedBrowser::create(['user_id' => $user->id, 'selector' => \Illuminate\Support\Str::random(32),
            'token_hash' => str_repeat('0', 64), 'label' => 'Chrome on Mac', 'expires_at' => now()->addDays(10)]);

        $reset = User::factory()->withTwoStep()->create(['email' => 'reset@example.com']);
        $trust($reset);
        $token = Password::createToken($reset);
        $this->post(route('password.update'), ['token' => $token, 'email' => 'reset@example.com', 'password' => 'a-brand-new-passphrase', 'password_confirmation' => 'a-brand-new-passphrase']);
        $this->assertSame(0, $reset->trustedBrowsers()->count(), 'password reset');

        $admin = $this->admin();
        $lostPhone = User::factory()->withTwoStep()->create();
        $trust($lostPhone);
        $this->actingAs($admin)->post(route('platform.accounts.reset-two-step', $lostPhone))->assertRedirect();
        $this->assertSame(0, $lostPhone->trustedBrowsers()->count(), 'two-step reset');

        $leaver = User::factory()->withTwoStep()->create();
        $trust($leaver);
        $this->post(route('platform.accounts.disable', $leaver))->assertRedirect();
        $this->assertSame(0, $leaver->trustedBrowsers()->count(), 'account disabled');

        // Using a code on another browser changes only the last used step: trust stays.
        $kept = User::factory()->withTwoStep()->create();
        $trust($kept);
        $kept->forceFill(['two_factor_last_step' => 123, 'last_sign_in_at' => now()])->save();
        $this->assertSame(1, $kept->trustedBrowsers()->count());
    }

    public function test_turning_two_step_off_forgets_browsers_and_keeps_this_session(): void
    {
        $user = $this->member(attributes: ['email' => 'ada@example.com', 'two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()]);
        $this->signInAndTrust($user);

        $this->delete(route('account.two-step.destroy'), ['password' => 'password'])->assertRedirect(route('account.security'));
        $this->assertSame(0, TrustedBrowser::count());
        $this->get(route('account.security'))->assertOk()->assertSee('Turn on two-step verification to trust a browser.');
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_account_without_two_step_cannot_trust_a_browser(): void
    {
        $user = $this->member();

        $this->assertSame(0, TrustedBrowsers::daysFor($user));
        $this->assertNull(TrustedBrowsers::trust(request(), $user));
        $this->assertSame(0, TrustedBrowser::count());
    }

    public function test_an_account_keeps_at_most_ten_trusted_browsers(): void
    {
        $user = $this->admin();
        for ($i = 0; $i < TrustedBrowsers::MAX_PER_ACCOUNT; $i++) {
            TrustedBrowser::create(['user_id' => $user->id, 'selector' => \Illuminate\Support\Str::random(32), 'token_hash' => str_repeat('0', 64),
                'label' => "Old {$i}", 'expires_at' => now()->addDays(10)]);
        }
        $oldest = TrustedBrowser::orderBy('id')->first();
        $expired = TrustedBrowser::create(['user_id' => User::factory()->withTwoStep()->create()->id, 'selector' => str_repeat('x', 32),
            'token_hash' => str_repeat('0', 64), 'label' => 'Old', 'last_ip' => '198.51.100.1', 'expires_at' => now()->subMinute()]);

        $this->signInAndTrust($user);
        $this->assertSame(TrustedBrowsers::MAX_PER_ACCOUNT, TrustedBrowser::count());
        $this->assertModelMissing($oldest);
        $this->assertModelMissing($expired, 'expired rows of any account are deleted');
    }

    public function test_a_tampered_cookie_is_ignored_and_removed(): void
    {
        $user = $this->admin();
        $this->signInAndTrust($user);

        $this->comeBack(null);
        $response = $this->withUnencryptedCookie(TrustedBrowsers::COOKIE, str_repeat('a', 32).'|'.str_repeat('b', 64))->get('/');
        $response->assertSee('Sign in');
        $this->assertGuest();
        $this->assertTrue($response->getCookie(TrustedBrowsers::COOKIE, decrypt: false)->isCleared());

        $this->comeBack(str_repeat('a', 32).'|'.str_repeat('b', 64)); // well formed and encrypted, but no such browser
        $this->get('/')->assertSee('Sign in');
        $this->assertGuest();
        $this->assertSame(1, TrustedBrowser::count());
        $this->assertSame(0, ActivityEntry::where('action', 'access.trusted_browser_reused')->count());
    }

    public function test_the_super_admin_sets_the_days_and_0_turns_trust_off(): void
    {
        $admin = $this->admin();
        $this->signInAndTrust($admin);
        $member = User::factory()->withTwoStep()->create();
        TrustedBrowser::create(['user_id' => $member->id, 'selector' => str_repeat('m', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Edge on Windows', 'expires_at' => now()->addDays(25), 'created_at' => now()->subDays(5)]);
        TrustedBrowser::create(['user_id' => $member->id, 'selector' => str_repeat('n', 32), 'token_hash' => str_repeat('0', 64),
            'label' => 'Edge on Windows', 'expires_at' => now()->addDays(5), 'created_at' => now()->subDays(25)]);

        $this->get(route('platform.accounts'))->assertOk()->assertSee('Days a browser stays trusted')->assertSee('3 trusted now');
        $this->put(route('platform.trusted-browsers'), ['days' => 91])->assertSessionHasErrors('days', null, 'trust');
        $this->put(route('platform.trusted-browsers'), ['days' => 'x'])->assertSessionHasErrors('days', null, 'trust');

        // Shorter: browsers older than 7 days go, the others end 7 days after they were trusted.
        $this->put(route('platform.trusted-browsers'), ['days' => 7])->assertRedirect(route('platform.accounts'))
            ->assertSessionHas('status', 'Browsers can be trusted for 7 days. 3 trusted browsers changed to the new limit.');
        $this->assertSame(7, TrustedBrowsers::platformDays());
        $this->assertSame(['days' => 7, 'browsers' => 3], ActivityEntry::where('action', 'access.trusted_days_updated')->sole()->after);
        $this->assertSame(['days' => 30], ActivityEntry::where('action', 'access.trusted_days_updated')->sole()->before);
        $this->assertDatabaseMissing('trusted_browsers', ['selector' => str_repeat('n', 32)]);
        $this->assertTrue(TrustedBrowser::where('selector', str_repeat('m', 32))->sole()->expires_at->between(now()->addDays(2)->subMinute(), now()->addDays(2)->addMinute()));
        $this->assertTrue(TrustedBrowser::where('user_id', $admin->id)->sole()->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));

        // 0: nobody can trust a browser, and every one is forgotten (the Super Admin's own session ends too).
        $this->put(route('platform.trusted-browsers'), ['days' => 0])->assertSessionHas('status', 'Nobody can trust a browser now. 2 trusted browsers forgotten.');
        $this->assertSame(0, TrustedBrowser::count());
        $this->get('/')->assertRedirect('/');
        $this->assertGuest();

        $this->post('/sign-in', ['email' => $admin->email, 'password' => 'password']);
        $this->get(route('two-step.challenge'))->assertOk()->assertDontSee('Trust this browser');
        $this->post(route('two-step.verify'), ['code' => Totp::code(self::SECRET, intdiv(now()->getTimestamp(), 30) + 1), 'trust' => '1']);
        $this->assertAuthenticatedAs($admin);
        $this->assertSame(0, TrustedBrowser::count(), 'the tick is ignored when trust is off');
    }

    public function test_only_the_super_admin_sets_the_policy(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);

        $this->actingAs($ceo)->put(route('platform.trusted-browsers'), ['days' => 90])->assertNotFound();
        $this->put(route('platform.companies.trusted-browsers', $company), ['allowed' => '0'])->assertNotFound();
        $this->assertSame(30, TrustedBrowsers::platformDays());
        $this->assertTrue($company->fresh()->trusted_browsers);
    }

    public function test_a_company_can_turn_trust_off_for_its_people(): void
    {
        $admin = $this->admin();
        $company = $this->company('Acme Sensors');
        $other = $this->company('Beta Tags');
        $ceo = $this->ceo($company, ['two_factor_secret' => self::SECRET]);
        $both = $this->member($other, ['two_factor_secret' => Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        \App\Models\Membership::create(['tenant_id' => $company->id, 'user_id' => $both->id, 'level' => 'member', 'permissions' => []]);
        $elsewhere = $this->member($other, ['two_factor_secret' => Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        foreach ([$ceo, $both, $elsewhere] as $user) {
            TrustedBrowser::create(['user_id' => $user->id, 'selector' => \Illuminate\Support\Str::random(32), 'token_hash' => str_repeat('0', 64),
                'label' => 'Chrome on Mac', 'expires_at' => now()->addDays(10)]);
        }

        $this->actingAs($admin)->get(route('platform.companies.show', $company))->assertOk()->assertSee('People may trust their browsers');
        $this->put(route('platform.companies.trusted-browsers', $company), ['allowed' => '0'])->assertRedirect(route('platform.companies.show', $company))
            ->assertSessionHas('status', 'People in this company cannot trust browsers now. 2 trusted browsers forgotten.');

        $this->assertFalse($company->fresh()->trusted_browsers);
        $this->assertSame(0, $ceo->trustedBrowsers()->count());
        $this->assertSame(0, $both->trustedBrowsers()->count(), 'in two companies: the stricter one wins');
        $this->assertSame(1, $elsewhere->trustedBrowsers()->count());
        $entry = ActivityEntry::where('action', 'company.trusted_browsers_updated')->sole();
        $this->assertSame($company->id, $entry->tenant_id);
        $this->assertSame(['trusted_browsers' => false, 'browsers' => 2], $entry->after);

        $this->assertSame(0, TrustedBrowsers::daysFor($ceo));
        $this->assertSame(0, TrustedBrowsers::daysFor($both));
        $this->assertSame(30, TrustedBrowsers::daysFor($elsewhere));

        $this->put(route('platform.companies.trusted-browsers', $company), ['allowed' => '1'])->assertSessionHas('status', 'People in this company can trust their browsers.');
        $this->assertSame(30, TrustedBrowsers::daysFor($ceo->fresh()));
    }

    public function test_a_browser_of_someone_whose_company_turned_trust_off_does_not_sign_in(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['email' => 'ceo@example.com', 'two_factor_secret' => self::SECRET]);
        $cookie = $this->signInAndTrust($ceo);
        $company->forceFill(['trusted_browsers' => false])->save(); // turned off without the screen

        $this->comeBack($cookie);
        $this->get('/')->assertSee('Sign in');
        $this->assertGuest();
        $this->assertSame(0, TrustedBrowser::count());
    }
}
