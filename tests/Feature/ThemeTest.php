<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The theme switch (App\Support\Theme, ThemeController): Light, Dark or System,
 * kept on the account when signed in and in a cookie of the browser always,
 * rendered on <html> by the server so nothing flashes before paint.
 */
class ThemeTest extends TestCase
{
    use RefreshDatabase;

    /** The data-theme on <html>, or null for "system". */
    private function htmlTheme(string $html): ?string
    {
        $this->assertMatchesRegularExpression('/<html lang="en"[^>]*>/', $html);
        preg_match('/<html lang="en"([^>]*)>/', $html, $tag);

        return preg_match('/data-theme="([a-z]+)"/', $tag[1], $theme) ? $theme[1] : null;
    }

    /** The choices shown pressed on a page (one per switch on it). */
    private function pressed(string $html): array
    {
        preg_match_all('/<button type="submit" class="segment" name="theme" value="([a-z]+)" aria-pressed="true"/', $html, $match);

        return $match[1];
    }

    // Defaults

    public function test_by_default_the_device_setting_applies(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertNull($this->htmlTheme($html));
        $this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $html);
        $this->assertStringContainsString('media="(prefers-color-scheme: dark)"', $html);
        $this->assertSame(['system'], $this->pressed($html));

        $user = $this->member();
        $html = $this->actingAs($user)->get('/profile')->assertOk()->getContent();
        $this->assertNull($this->htmlTheme($html));
        $this->assertSame(['system', 'system'], $this->pressed($html)); // account menu and My profile
        $this->assertNull($user->fresh()->theme);
    }

    // Signed out

    public function test_a_guest_choice_is_kept_in_this_browser_and_goes_back_to_the_page(): void
    {
        $this->get('/forgot-password')->assertOk();

        $response = $this->from('/forgot-password')->put('/theme', ['theme' => 'dark'])
            ->assertRedirect('/forgot-password')
            ->assertSessionHas('status', 'Theme: Dark.')
            ->assertCookie(Theme::COOKIE, 'dark', false);

        $cookie = collect($response->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === Theme::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertGreaterThan(now()->addDays(360)->getTimestamp(), $cookie->getExpiresTime());

        $html = $this->withUnencryptedCookie(Theme::COOKIE, 'dark')->get('/forgot-password')->assertOk()->assertSee('Theme: Dark.')->getContent();
        $this->assertSame('dark', $this->htmlTheme($html));
        $this->assertStringContainsString('<meta name="color-scheme" content="dark">', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="#0B1513">', $html);
        $this->assertStringNotContainsString('prefers-color-scheme', $html);
        $this->assertSame(['dark'], $this->pressed($html));
    }

    public function test_light_is_forced_the_same_way(): void
    {
        $html = $this->withUnencryptedCookie(Theme::COOKIE, 'light')->get('/')->getContent();

        $this->assertSame('light', $this->htmlTheme($html));
        $this->assertStringContainsString('<meta name="theme-color" content="#F3F6F4">', $html);
        $this->assertSame(['light'], $this->pressed($html));
    }

    public function test_the_guest_help_pages_carry_the_switch(): void
    {
        $html = $this->withUnencryptedCookie(Theme::COOKIE, 'dark')->get('/help')->assertOk()->getContent();

        $this->assertSame('dark', $this->htmlTheme($html));
        $this->assertSame(['dark'], $this->pressed($html));
    }

    public function test_a_cookie_with_any_other_value_is_ignored(): void
    {
        foreach (['blue', 'DARK', '', 'dark"><script>', 'system '] as $value) {
            $html = $this->withUnencryptedCookie(Theme::COOKIE, $value)->get('/')->assertOk()->getContent();
            $this->assertNull($this->htmlTheme($html), "cookie {$value}");
            $this->assertStringNotContainsString('<script>', $html);
        }
    }

    public function test_only_the_three_choices_are_accepted(): void
    {
        $user = $this->member();
        foreach (['blue', 'DARK', '', null, ['dark']] as $value) {
            $this->actingAs($user)->from('/profile')->put('/theme', ['theme' => $value])
                ->assertRedirect('/profile')->assertSessionHasErrors('theme')->assertCookieMissing(Theme::COOKIE);
        }
        $this->assertNull($user->fresh()->theme);
    }

    public function test_the_switch_is_a_web_form_with_its_token(): void
    {
        // CSRF and the session come with the web group (the framework skips the token check in tests).
        $this->assertContains('web', \Illuminate\Support\Facades\Route::getRoutes()->getByName('theme')->gatherMiddleware());
        $this->assertSame(['PUT'], \Illuminate\Support\Facades\Route::getRoutes()->getByName('theme')->methods());
        $this->assertMatchesRegularExpression('/<form class="theme-switch[^"]*" method="post" action="'.preg_quote(route('theme'), '/').'">\s*<input type="hidden" name="_token"/', $this->get('/')->getContent());
    }

    public function test_it_never_goes_back_to_another_site(): void
    {
        $this->from('https://evil.example/page')->put('/theme', ['theme' => 'dark'])->assertRedirect(url('/'));
        $this->from(url('/').'.evil.example/page')->put('/theme', ['theme' => 'dark'])->assertRedirect(url('/'));
    }

    // Signed in

    public function test_a_signed_in_choice_is_kept_on_the_account_and_in_the_browser(): void
    {
        $user = $this->member();

        $this->actingAs($user)->from('/profile')->put('/theme', ['theme' => 'dark'])
            ->assertRedirect('/profile')
            ->assertCookie(Theme::COOKIE, 'dark', false);
        $this->assertSame('dark', $user->fresh()->theme);

        // Another browser, without the cookie: the account's choice.
        $html = $this->actingAs($user->fresh())->get('/profile')->assertOk()->assertSee('Theme: Dark.')->getContent();
        $this->assertSame('dark', $this->htmlTheme($html));
        $this->assertSame(['dark', 'dark'], $this->pressed($html));

        $this->actingAs($user->fresh())->put('/theme', ['theme' => 'system']);
        $this->assertSame('system', $user->fresh()->theme);
        $this->assertNull($this->htmlTheme($this->actingAs($user->fresh())->get('/profile')->getContent()));
    }

    public function test_the_account_choice_wins_over_the_browser_and_brings_the_browser_in_step(): void
    {
        $user = $this->member(attributes: ['theme' => 'light']);

        $response = $this->actingAs($user)->withUnencryptedCookie(Theme::COOKIE, 'dark')->get('/profile')->assertOk();
        $this->assertSame('light', $this->htmlTheme($response->getContent()));
        $response->assertCookie(Theme::COOKIE, 'light', false); // signs out to the same theme
    }

    public function test_a_browser_already_in_step_gets_no_new_cookie(): void
    {
        $user = $this->member(attributes: ['theme' => 'light']);

        $this->actingAs($user)->withUnencryptedCookie(Theme::COOKIE, 'light')->get('/profile')->assertOk()->assertCookieMissing(Theme::COOKIE);
    }

    public function test_an_account_that_never_chose_keeps_the_browser_choice(): void
    {
        $user = $this->member();

        $response = $this->actingAs($user)->withUnencryptedCookie(Theme::COOKIE, 'dark')->get('/profile')->assertOk();
        $this->assertSame('dark', $this->htmlTheme($response->getContent()));
        $response->assertCookieMissing(Theme::COOKIE);
        $this->assertNull($user->fresh()->theme);
    }

    public function test_the_choice_is_not_an_account_change_that_ends_trusted_browsers(): void
    {
        $user = $this->member();
        $user->trustedBrowsers()->create(['selector' => str_repeat('a', 32), 'token_hash' => str_repeat('b', 64), 'label' => 'Chrome on Windows', 'expires_at' => now()->addDays(30)]);

        $this->actingAs($user)->put('/theme', ['theme' => 'dark']);

        $this->assertSame(1, $user->trustedBrowsers()->count());
    }

    public function test_a_member_of_a_paused_company_can_still_switch(): void
    {
        $user = $this->member($this->company('Paused Co', null));
        $this->actingAs($user)->get('/profile')->assertForbidden()->assertSee('Theme');

        $this->actingAs($user)->put('/theme', ['theme' => 'dark'])->assertRedirect();
        $this->assertSame('dark', $user->fresh()->theme);
    }

    public function test_while_two_step_setup_is_required_the_switch_is_not_offered(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $html = $this->actingAs($admin)->get('/account/two-step')->assertOk()->getContent();
        $this->assertSame([], $this->pressed($html));

        // The setup comes first, as for every other address.
        $this->actingAs($admin)->put('/theme', ['theme' => 'dark'])->assertRedirect(route('account.two-step'));
        $this->assertNull($admin->fresh()->theme);
    }

    // Markup and other pages

    public function test_the_switch_is_one_labelled_group_of_three_pressable_buttons(): void
    {
        $html = $this->get('/')->getContent();

        $this->assertSame(1, substr_count($html, '<legend class="theme-switch-legend">Theme</legend>'));
        $this->assertSame(3, preg_match_all('/class="segment" name="theme" value="(light|dark|system)" aria-pressed="(true|false)"/', $html));
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PUT">', $html);
        foreach (['Light', 'Dark', 'System'] as $label) {
            $this->assertStringContainsString('<span class="segment-label">'.$label.'</span>', $html);
        }
    }

    public function test_the_updating_page_reads_the_browser_choice_without_a_session(): void
    {
        request()->cookies->set(Theme::COOKIE, 'dark');
        $html = view('errors.updating', ['again' => url('/')])->render();
        $this->assertSame('dark', $this->htmlTheme($html));
        $this->assertStringContainsString('<meta name="color-scheme" content="dark">', $html);

        request()->cookies->remove(Theme::COOKIE);
        $this->assertNull($this->htmlTheme(view('errors.updating', ['again' => url('/')])->render()));
    }

    public function test_error_pages_follow_the_browser_and_have_no_switch(): void
    {
        $html = $this->actingAs($this->member())->withUnencryptedCookie(Theme::COOKIE, 'dark')->get('/no-such-page')->assertNotFound()->getContent();

        $this->assertSame('dark', $this->htmlTheme($html));
        $this->assertSame([], $this->pressed($html));
    }

    public function test_the_theme_cookie_is_not_encrypted_but_others_still_are(): void
    {
        $middleware = app(\Illuminate\Cookie\Middleware\EncryptCookies::class);
        $this->assertTrue($middleware->isDisabled(Theme::COOKIE));
        $this->assertFalse($middleware->isDisabled(config('session.cookie')));
    }
}
