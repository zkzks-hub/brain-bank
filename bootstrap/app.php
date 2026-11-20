<?php

use App\Http\Middleware\AccountGuard;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\HoldDuringUpdate;
use App\Http\Middleware\ResolveWorkspace;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\StartSession;
use App\Http\Middleware\TrustedBrowserSignIn;
use App\Http\Middleware\VerifyConnectorSignature;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use App\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // The client site's connector: signed requests, no session (docs/CONNECTOR.md),
        // and the public advisor the site relays its visitors' questions to (docs/ADVISOR.md).
        then: function () {
            Route::prefix('api/connector/advisor')->middleware('advisor')->group(__DIR__.'/../routes/advisor.php');
            Route::prefix('api/connector')->middleware('connector')->group(__DIR__.'/../routes/connector.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Every response, including errors and redirects.
        $middleware->append(SecurityHeaders::class);
        // A deploy whose migrations have not run answers "updating" (App\Support\Deploy),
        // before the session and sign-in middleware read any table.
        $middleware->append(HoldDuringUpdate::class);

        // The API is called by the signed-in browser, so it shares the session and CSRF.
        $middleware->api(prepend: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ValidateCsrfToken::class,
        ]);

        // The company each signed-in request works in; members of a company
        // without a running contract are stopped here (docs/TENANCY.md).
        // Before that: disabled accounts and ended sessions are signed out, and
        // accounts that need two-step verification are sent to set it up.
        // First of all, a trusted browser signs its guest in (App\Auth\TrustedBrowsers).
        // The session is Laravel's, except that a page's own background check never writes it
        // (App\Http\Middleware\StartSession); the API above has the same one.
        $middleware->web(
            append: [TrustedBrowserSignIn::class, AccountGuard::class, ResolveWorkspace::class],
            replace: [\Illuminate\Session\Middleware\StartSession::class => StartSession::class],
        );
        // ...before the "auth" route middleware, so a link to any page opens that page.
        $middleware->prependToPriorityList(\Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, TrustedBrowserSignIn::class);
        $middleware->api(append: [AccountGuard::class, ResolveWorkspace::class]);

        // The theme cookie holds only light, dark or system, and is read before the
        // session by the "updating" page (App\Support\Theme).
        $middleware->encryptCookies(except: [\App\Support\Theme::COOKIE]);

        $middleware->alias(['super-admin' => EnsureSuperAdmin::class]);

        // Stopping the weekly email from its link: mail apps post there with no session
        // (RFC 8058 one-click unsubscribe). The signed address is the proof instead.
        $middleware->validateCsrfTokens(except: ['weekly-email/stop/*', 'notifications/email/stop/*']);

        // Requests from a client site: rate limited per address, then the signature.
        $middleware->group('connector', ['throttle:connector', VerifyConnectorSignature::class, SubstituteBindings::class]);
        // Visitor questions relayed by a site: their own, larger rate limit, then the same signature.
        $middleware->group('advisor', ['throttle:advisor', VerifyConnectorSignature::class, SubstituteBindings::class]);
        // Catalog fields are kept exactly as the site sent them: no trimming, '' stays ''.
        $connector = fn (Request $request) => $request->is('api/connector/*');
        $middleware->trimStrings(except: [$connector]);
        $middleware->convertEmptyStringsToNull(except: [$connector]);

        $middleware->redirectGuestsTo('/');
        $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // An expired sign-in form goes back to the sign-in screen, not to a 419 page.
        // (The handler turns TokenMismatchException into a 419 before callbacks run.)
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419 && $e->getPrevious() instanceof TokenMismatchException && ! $request->is('api/*')) {
                return redirect('/')->withErrors(['email' => 'The page expired. Sign in again.']);
            }
        });

        // Counted for the Super Admin's hourly error email (App\Support\Health). Reporting goes on as usual,
        // except for a run a deploy interrupted: false, logged once as a warning (App\Support\Release).
        $exceptions->report(fn (Throwable $e) => \App\Support\Health::recordError($e));

        $exceptions->dontFlash(['password', 'current_password', 'password_confirmation']);
    })->create();

// Secrets live outside the web root, in brain-bank-private/ next to the
// document root. BRAIN_BANK_PRIVATE overrides the folder (tests, other hosts).
$private = $_ENV['BRAIN_BANK_PRIVATE'] ?? $_SERVER['BRAIN_BANK_PRIVATE'] ?? getenv('BRAIN_BANK_PRIVATE');
$app->useEnvironmentPath($private ?: dirname(__DIR__, 2).'/brain-bank-private');

return $app;
