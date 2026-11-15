<?php

namespace Tests\Feature;

use App\Auth\RecoveryCodes;
use App\Auth\SignIn;
use App\Auth\Totp;
use App\Auth\TrustedBrowsers;
use App\Http\Controllers\Account\TwoStepMoveController;
use App\Mail\TwoStepMoved;
use App\Models\ActivityEntry;
use App\Models\Setting;
use App\Models\TrustedBrowser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Quality review M12: move two-step verification to a new phone, also for accounts that must keep it on. */
class TwoStepMoveTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        Setting::forget();
        Mail::fake();
    }

    /** Each request starts with no queued cookies, as a new PHP process does on the server. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['cookie']->flushQueuedCookies();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function code(string $secret = self::OLD): string
    {
        return Totp::code($secret, intdiv(now()->getTimestamp(), 30));
    }

    /** A CEO (two-step required) signed in with the password and a code. */
    private function signedInCeo(bool $trust = false): User
    {
        $ceo = $this->ceo($this->company(), ['email' => 'ceo@example.com', 'two_factor_secret' => self::OLD]);
        $this->post('/sign-in', ['email' => $ceo->email, 'password' => 'password'])->assertRedirect(route('two-step.challenge'));
        $this->post(route('two-step.verify'), ['code' => $this->code()] + ($trust ? ['trust' => '1'] : []))->assertRedirect('/');
        $this->travel(31)->seconds(); // the next code step, as a person typing again would be

        return $ceo;
    }

    private function newSecret(): string
    {
        return Crypt::decryptString(session(TwoStepMoveController::SESSION)['secret']);
    }

    public function test_the_security_page_offers_the_move_also_to_accounts_that_must_keep_two_step(): void
    {
        $this->signedInCeo();

        $this->get(route('account.security'))->assertOk()
            ->assertSee('Move to a new phone')
            ->assertSee('Code from the old phone, or a recovery code')
            ->assertDontSee('Turn off two-step verification');
    }

    public function test_a_ceo_moves_two_step_with_a_code_from_the_old_phone(): void
    {
        $ceo = $this->signedInCeo();

        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()])
            ->assertRedirect(route('account.two-step.move'));
        $new = $this->newSecret();
        $this->assertNotSame(self::OLD, $new);
        $this->assertSame(self::OLD, $ceo->fresh()->two_factor_secret, 'the old phone works until the move is confirmed');

        $this->get(route('account.two-step.move'))->assertOk()
            ->assertSee('Add Brain Bank to the new phone')
            ->assertSee(Totp::grouped($new))
            ->assertSee('Move to this phone')
            ->assertDontSee('You used a recovery code');

        $this->put(route('account.two-step.move.finish'), ['code' => $this->code($new)])
            ->assertRedirect(route('account.security'))
            ->assertSessionHas('status', 'Two-step verification moved to your new phone. Codes from the old phone no longer work.');

        $ceo->refresh();
        $this->assertSame($new, $ceo->two_factor_secret);
        $this->assertNull(session(TwoStepMoveController::SESSION));
        $this->assertAuthenticatedAs($ceo);
        $this->assertSame(['method' => 'old phone'], ActivityEntry::where('action', 'access.two_step_moved')->sole()->after);
        Mail::assertQueued(TwoStepMoved::class, fn ($mail) => $mail->hasTo('ceo@example.com'));

        // The old phone's codes no longer sign in; the new phone's do.
        $this->post('/sign-out');
        $this->travel(31)->seconds();
        $this->post('/sign-in', ['email' => 'ceo@example.com', 'password' => 'password']);
        $this->post(route('two-step.verify'), ['code' => $this->code()])->assertSessionHasErrors('code');
        $this->post(route('two-step.verify'), ['code' => $this->code($new)])->assertRedirect('/');
        $this->assertAuthenticatedAs($ceo);
    }

    public function test_a_recovery_code_proves_it_when_the_old_phone_is_gone_and_is_used_up(): void
    {
        $ceo = $this->signedInCeo();
        $codes = RecoveryCodes::replace($ceo);

        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $codes[0]])
            ->assertRedirect(route('account.two-step.move'));
        $this->assertSame(RecoveryCodes::COUNT - 1, RecoveryCodes::left($ceo->fresh()));
        $this->app['auth']->forgetGuards(); // a new request reads the account again, as on the server
        $this->get(route('account.two-step.move'))->assertOk()->assertSee('You used a recovery code. 7 of 8 are left.');

        $this->put(route('account.two-step.move.finish'), ['code' => $this->code($this->newSecret())])->assertRedirect(route('account.security'));
        $this->assertSame(['method' => 'recovery code'], ActivityEntry::where('action', 'access.two_step_moved')->sole()->after);
        $this->assertSame(RecoveryCodes::COUNT - 1, RecoveryCodes::left($ceo->fresh()), 'the other recovery codes stay');

        // The used recovery code is gone.
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $codes[0]])->assertSessionHasErrors('code', null, 'move');
    }

    public function test_a_wrong_password_or_code_is_refused_and_nothing_changes(): void
    {
        $ceo = $this->signedInCeo();

        $this->from(route('account.security'))->post(route('account.two-step.move.start'), ['password' => 'wrong', 'code' => $this->code()])
            ->assertRedirect(route('account.security'))
            ->assertSessionHasErrorsIn('move', ['password' => 'That is not your current password.']);
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => '000000'])
            ->assertSessionHasErrorsIn('move', 'code');
        $this->post(route('account.two-step.move.start'), ['password' => '', 'code' => ''])
            ->assertSessionHasErrorsIn('move', ['password', 'code']);

        $this->assertNull(session(TwoStepMoveController::SESSION));
        $this->get(route('account.two-step.move'))->assertRedirect(route('account.security'));
        $this->assertSame(self::OLD, $ceo->fresh()->two_factor_secret);
        $this->assertSame(0, ActivityEntry::where('action', 'access.two_step_moved')->count());
    }

    public function test_five_wrong_tries_make_the_form_wait_but_never_lock_sign_in(): void
    {
        $ceo = $this->signedInCeo();

        for ($i = 0; $i < TwoStepMoveController::MAX_TRIES; $i++) {
            $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => '000000']);
        }
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()])
            ->assertSessionHasErrorsIn('move', ['code' => 'Too many wrong tries. Wait 15 minutes and try again.']);
        $this->assertNull(session(TwoStepMoveController::SESSION), 'even a right code waits');

        $this->assertNull(SignIn::codeLockMessage($ceo), 'the sign-in code step is not locked');
        $this->assertSame(0, ActivityEntry::where('action', 'access.locked_out')->count());

        $this->travel(TwoStepMoveController::LIMIT_SECONDS + 1)->seconds();
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()])
            ->assertRedirect(route('account.two-step.move'));
    }

    public function test_a_wrong_code_from_the_new_phone_keeps_the_old_phone(): void
    {
        $ceo = $this->signedInCeo();
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()]);

        $this->from(route('account.two-step.move'))->put(route('account.two-step.move.finish'), ['code' => $this->code()])
            ->assertRedirect(route('account.two-step.move'))->assertSessionHasErrors('code');
        $this->assertSame(self::OLD, $ceo->fresh()->two_factor_secret);
        $this->assertNotNull(session(TwoStepMoveController::SESSION), 'the person can try the new phone again');
    }

    public function test_the_move_runs_out_after_ten_minutes(): void
    {
        $ceo = $this->signedInCeo();
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()]);
        $new = $this->newSecret();

        $this->travel(TwoStepMoveController::MOVE_SECONDS + 1)->seconds();
        $this->put(route('account.two-step.move.finish'), ['code' => $this->code($new)])
            ->assertRedirect(route('account.security'))
            ->assertSessionHas('warning', 'The move took longer than 10 minutes. Start it again; your old phone still works.');
        $this->assertSame(self::OLD, $ceo->fresh()->two_factor_secret);
        $this->get(route('account.two-step.move'))->assertRedirect(route('account.security'));
    }

    public function test_cancel_keeps_the_old_phone(): void
    {
        $ceo = $this->signedInCeo();
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()]);

        $this->delete(route('account.two-step.move.cancel'))->assertRedirect(route('account.security'));
        $this->assertNull(session(TwoStepMoveController::SESSION));
        $this->assertSame(self::OLD, $ceo->fresh()->two_factor_secret);
    }

    public function test_the_move_forgets_trusted_browsers_and_keeps_this_session(): void
    {
        $ceo = $this->signedInCeo(trust: true);
        $this->assertSame(1, TrustedBrowser::count());

        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()]);
        $response = $this->put(route('account.two-step.move.finish'), ['code' => $this->code($this->newSecret())]);

        $this->assertSame(0, TrustedBrowser::count());
        $this->assertTrue($response->getCookie(TrustedBrowsers::COOKIE)?->isCleared() ?? false, 'the browser drops its key');
        $this->get(route('account.security'))->assertOk();
        $this->assertAuthenticatedAs($ceo);
    }

    public function test_accounts_without_two_step_cannot_start_a_move(): void
    {
        $member = $this->member($this->company());

        $this->actingAs($member)->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => '123456'])->assertNotFound();
        $this->get(route('account.two-step.move'))->assertRedirect(route('account.security'));
    }

    public function test_a_move_started_by_another_account_in_the_same_session_is_ignored(): void
    {
        $ceo = $this->signedInCeo();
        $this->post(route('account.two-step.move.start'), ['password' => 'password', 'code' => $this->code()]);
        $other = User::factory()->withTwoStep()->create();

        $this->actingAs($other)->get(route('account.two-step.move'))->assertRedirect(route('account.security'));
        $this->assertSame(self::OLD, $ceo->fresh()->two_factor_secret);
    }
}
