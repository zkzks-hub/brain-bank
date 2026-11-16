<?php

namespace Tests\Feature;

use App\Mail\HealthAlert;
use App\Models\User;
use App\Support\Health;
use App\Support\Release;
use Carbon\CarbonImmutable;
use ErrorException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\TouchFileJob;
use Tests\Support\TouchReleaseJob;
use Tests\TestCase;

/**
 * A deploy writes its files under running cron processes; the run that finds
 * a code file missing in that moment is expected, not an error to email
 * (App\Support\Release). Seen on the server 2026-11-15 13:59 and 21:43 UTC:
 * "ErrorException at vendor/composer/ClassLoader.php:576 (background)",
 * seconds after a deploy, with nothing in the log.
 */
class DeployInterruptionTest extends TestCase
{
    use RefreshDatabase;

    private string $marker;

    /** The message PHP gives when an include finds no file, as the server had it. */
    private const MISSING = 'include(%s/vendor/laravel/framework/src/Illuminate/Queue/Worker.php): Failed to open stream: No such file or directory';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-15 13:59:00'));
        User::factory()->create(['is_super_admin' => true, 'email' => 'saad@example.com',
            'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        $this->marker = sys_get_temp_dir().'/bb-release-'.Str::random(8);
        Release::$markers = [sys_get_temp_dir().'/bb-release-none-'.Str::random(8), $this->marker];
        Cache::forever(Health::SCHEDULER, now()->toIso8601String());
        Cache::forever(\App\Console\Commands\Work::HEARTBEAT, ['at' => now()->toIso8601String(), 'php' => PHP_VERSION, 'limits' => true]);
    }

    protected function tearDown(): void
    {
        @unlink($this->marker);
        parent::tearDown();
    }

    /** A deploy landed $seconds ago (by the app's clock). */
    private function landed(int $seconds): void
    {
        file_put_contents($this->marker, 'release');
        touch($this->marker, now()->getTimestamp() - $seconds);
    }

    private function missingFile(): ErrorException
    {
        return new ErrorException(sprintf(self::MISSING, base_path()), 0, E_WARNING, base_path('vendor/composer/ClassLoader.php'), 576);
    }

    private function watch(): void
    {
        Health::watch('scheduler', CarbonImmutable::now()->subMinute());
    }

    public function test_the_errors_a_missing_or_half_written_code_file_causes_are_told_apart(): void
    {
        $this->assertTrue(Release::isCodeFileError($this->missingFile()));
        $this->assertTrue(Release::isCodeFileError(new ErrorException('require_once(/x/app/Models/Gap.php): Failed to open stream: No such file or directory')));
        $this->assertTrue(Release::isCodeFileError(new \ParseError('syntax error, unexpected end of file')));
        $this->assertTrue(Release::isCodeFileError(new \Error('Class "App\Models\Gap" not found')));
        $this->assertTrue(Release::isCodeFileError(new \Error('Interface "App\Ai\Task" not found')));
        $this->assertTrue(Release::isCodeFileError(new RuntimeException('a view failed', 0, $this->missingFile())), 'wrapped, as a view or job error');

        $this->assertFalse(Release::isCodeFileError(new RuntimeException('Failed to open stream')));
        $this->assertFalse(Release::isCodeFileError(new ErrorException('fopen(/x/storage/export.json): Failed to open stream: Permission denied')));
        $this->assertFalse(Release::isCodeFileError(new ErrorException('Undefined array key "id"')));
        $this->assertFalse(Release::isCodeFileError(new \Error('Call to undefined method App\Models\Gap::nope()')));
    }

    public function test_a_real_autoload_of_a_file_that_is_gone_gives_the_error_the_server_had(): void
    {
        $loader = require base_path('vendor/autoload.php');
        $class = 'Tests\\Gone\\C'.Str::random(8);
        $loader->addClassMap([$class => base_path('app/Gone/'.class_basename($class).'.php')]);

        try {
            class_exists($class);
            $this->fail('the include should have failed');
        } catch (ErrorException $e) {
            $this->assertStringEndsWith('vendor/composer/ClassLoader.php', $e->getFile());
            $this->assertTrue(Release::isCodeFileError($e), $e->getMessage());
        }
    }

    public function test_right_after_a_deploy_it_is_logged_as_a_warning_and_not_emailed(): void
    {
        $this->landed(7);
        Log::spy();

        $this->assertFalse(Health::recordError($this->missingFile()));
        $this->assertFalse(Health::recordError($this->missingFile()));
        $this->watch();

        Mail::assertNothingSent();
        $this->assertSame(0, (int) Cache::get(Health::ERROR_COUNT, 0));
        $last = Release::lastInterruption();
        $this->assertSame(2, $last['count']);
        $this->assertSame('background', $last['where']);
        $this->assertSame('ErrorException: include(vendor/laravel/framework/src/Illuminate/Queue/Worker.php): Failed to open stream: No such file or directory', $last['error']);
        Log::shouldHaveReceived('warning')->with(\Mockery::pattern('/^A deploy replaced the code while this ran \(background\): ErrorException: include\(vendor\//'))->twice();

        $this->artisan('brainbank:check')->expectsOutputToContain('NOTE Deploys interrupted 2 runs, the last at 2026-11-15T13:59:00+00:00 (background): ErrorException: include(vendor/');
    }

    public function test_through_the_exception_handler_laravel_does_not_log_it_again_as_an_error(): void
    {
        $this->landed(3);
        Route::get('/test-deploy-gap', fn () => throw $this->missingFile())->name('test.deploy');
        Log::spy();

        $this->get('/test-deploy-gap')->assertStatus(500);

        Log::shouldNotHaveReceived('error');
        Log::shouldHaveReceived('warning')->with(\Mockery::pattern('/\(test\.deploy\): ErrorException/'))->once();
        $this->assertSame(0, (int) Cache::get(Health::ERROR_COUNT, 0));
    }

    public function test_the_same_error_with_no_deploy_or_after_the_window_is_a_real_error(): void
    {
        // No deploy marker at all (development, or a host without one).
        $this->assertTrue(Health::recordError($this->missingFile()));

        // A deploy long enough ago: the file is really missing.
        $this->landed(Release::SETTLE);
        $this->assertTrue(Health::recordError($this->missingFile()));

        $this->watch();
        $this->assertSame('Brain Bank: errors in the last hour', Mail::sent(HealthAlert::class)->sole()->subjectText());
        $this->assertStringContainsString('2 errors since', Mail::sent(HealthAlert::class)->sole()->render());
        $this->assertNull(Release::lastInterruption());
    }

    public function test_other_errors_right_after_a_deploy_still_count(): void
    {
        $this->landed(5);

        $this->assertTrue(Health::recordError(new RuntimeException('a real bug')));

        $this->assertSame(1, (int) Cache::get(Health::ERROR_COUNT));
        $this->assertNull(Release::lastInterruption());
    }

    public function test_a_deploy_without_migrations_landing_during_a_run_ends_it_after_the_current_job(): void
    {
        file_put_contents($this->marker, 'old release');
        touch($this->marker, time() - 600);
        dispatch((new TouchReleaseJob($this->marker))->onConnection('database'));
        dispatch((new TouchFileJob($file = $this->marker.'.ran'))->onConnection('database'));

        $this->artisan('brainbank:work')->assertSuccessful();

        $this->assertFileDoesNotExist($file, 'the next job waits for a run that starts on the new code');
        $this->assertSame(1, DB::table('jobs')->count());

        $this->artisan('brainbank:work')->assertSuccessful();
        $this->assertFileExists($file);
        @unlink($file);
    }
}
