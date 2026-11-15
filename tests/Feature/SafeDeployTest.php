<?php

namespace Tests\Feature;

use App\Console\Commands\Work;
use App\Support\Deploy;
use App\Support\Health;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\LandDeployJob;
use Tests\Support\TouchFileJob;
use Tests\TestCase;

/**
 * New code never serves anyone before its migrations have run (quality review
 * M1): "updating" answers, the worker holds, cron migrates, a failed migration
 * is not repeated. A deploy is simulated with an extra migration folder.
 */
class SafeDeployTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/bb-deploy-'.Str::random(8);
        mkdir($this->dir);
        Deploy::$marker = $this->dir.'.marker';
        Cache::forget('test:migration-runs');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        @unlink(Deploy::$marker);
        Deploy::$marker = null;
        parent::tearDown();
    }

    /** A deploy that brings one new migration; $body is the up() body. */
    private function deploy(string $name = '2099_01_01_000000_test_update', string $body = ''): void
    {
        file_put_contents("{$this->dir}/{$name}.php", "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n"
            ."    public function up(): void { Illuminate\\Support\\Facades\\Cache::increment('test:migration-runs'); {$body} }\n};\n");
        app('migrator')->path($this->dir);
    }

    public function test_requests_pass_and_later_ones_skip_the_database_once_the_marker_matches(): void
    {
        $this->get('/')->assertOk();
        $this->assertSame(Deploy::fingerprint(), file_get_contents(Deploy::$marker));

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->get('/')->assertOk();
        $this->assertSame([], array_filter($queries, fn ($sql) => str_contains($sql, 'migrations')));
    }

    public function test_a_deploy_with_a_new_migration_answers_updating_until_cron_runs_it(): void
    {
        $this->get('/')->assertOk();
        $this->deploy();

        $page = $this->get('/');
        $page->assertStatus(503)
            ->assertHeader('Retry-After', '30')
            ->assertSee('Brain Bank is being updated')
            ->assertSee('Try again')
            ->assertDontSee('http-equiv="refresh"', false)
            ->assertCookieMissing(config('session.cookie'));
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'none'", $page->headers->get('Content-Security-Policy'));

        // Signed-in pages and the site connector are held the same way, before anything reads a table.
        $this->postJson('/api/connector/ping')->assertStatus(503)->assertExactJson(['error' => 'updating'])->assertHeader('Retry-After', '30');
        $this->get('/platform/companies')->assertStatus(503);

        $this->assertTrue(Deploy::migrate());
        $this->assertSame(1, Cache::get('test:migration-runs'));
        $this->assertSame(['2099_01_01_000000_test_update'], Cache::get(Deploy::LAST_RUN)['migrations']);
        $this->assertTrue(DB::table('migrations')->where('migration', '2099_01_01_000000_test_update')->exists());
        $this->get('/')->assertOk();

        // Nothing more to do: no second run.
        $this->assertTrue(Deploy::migrate());
        $this->assertSame(1, Cache::get('test:migration-runs'));
    }

    public function test_a_failed_migration_is_reported_and_not_run_again_by_cron(): void
    {
        $this->deploy(body: "throw new RuntimeException('Duplicate column name status');");

        $this->assertFalse(Deploy::migrate());
        $this->assertFalse(Deploy::migrate());
        $this->assertSame(1, Cache::get('test:migration-runs'), 'cron must not repeat a migration that may have done half its work');

        $failed = Deploy::failure();
        $this->assertSame(['2099_01_01_000000_test_update'], $failed['pending']);
        $this->assertSame('RuntimeException: Duplicate column name status', $failed['error']);
        $this->get('/')->assertStatus(503);

        $problems = Health::problems(['scheduler', 'worker', 'queue']);
        $this->assertSame('An update could not finish', $problems['update'][0]);
        $this->assertStringContainsString('Duplicate column name status', $problems['update'][1]);
        $this->assertStringContainsString('php artisan migrate --force --isolated', $problems['update'][1]);

        $this->artisan('brainbank:check')
            ->expectsOutputToContain('FAIL Database matches the code (no migration waiting)  (1 waiting: 2099_01_01_000000_test_update; the automatic run failed')
            ->assertFailed();

        // The fix: a run by hand that succeeds opens the site and forgets the failure.
        file_put_contents("{$this->dir}/2099_01_01_000000_test_update.php", "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n};\n");
        (new \ReflectionProperty(\Illuminate\Database\Migrations\Migrator::class, 'requiredPathCache'))->setValue(null, []); // a new process on the server
        Artisan::call('migrate', ['--force' => true]);
        $this->get('/')->assertOk();
        $this->assertNull(Cache::get(Deploy::FAILED));
        $this->assertArrayNotHasKey('update', Health::problems(['scheduler', 'worker', 'queue']));
    }

    public function test_with_automatic_migration_off_cron_only_reports_the_waiting_update(): void
    {
        config(['brainbank.auto_migrate' => false]);
        $this->deploy();

        $this->assertFalse(Deploy::migrate());
        $this->assertNull(Cache::get('test:migration-runs'));
        $this->assertSame('An update waits for migrate', Health::problems(['scheduler', 'worker', 'queue'])['update'][0]);
        $this->artisan('brainbank:check')->expectsOutputToContain('automatic migration is off')->assertFailed();
    }

    public function test_the_worker_takes_no_job_while_a_deploy_waits_for_its_tables(): void
    {
        config(['brainbank.auto_migrate' => false]);
        $this->deploy();
        dispatch((new TouchFileJob($file = "{$this->dir}/ran.txt"))->onConnection('database'));

        $this->artisan('brainbank:work')->expectsOutputToContain('Held: a deploy waits')->assertSuccessful();

        $this->assertFileDoesNotExist($file);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertIsArray(Cache::get(Work::HEARTBEAT), 'a held worker still reports that it runs');
    }

    public function test_the_worker_migrates_a_fresh_deploy_then_works(): void
    {
        $this->deploy();
        dispatch((new TouchFileJob($file = "{$this->dir}/ran.txt"))->onConnection('database'));

        $this->artisan('brainbank:work')->assertSuccessful();

        $this->assertSame(1, Cache::get('test:migration-runs'));
        $this->assertFileExists($file);
    }

    public function test_a_deploy_landing_during_a_run_ends_it_after_the_current_job(): void
    {
        app('migrator')->path($this->dir);
        dispatch((new LandDeployJob("{$this->dir}/2099_01_01_000000_landed.php"))->onConnection('database'));
        dispatch((new TouchFileJob($file = "{$this->dir}/ran.txt"))->onConnection('database'));

        $started = microtime(true);
        $this->artisan('brainbank:work')->assertSuccessful();

        $this->assertFileDoesNotExist($file, 'the job after the deploy waits for the next run');
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertLessThan(2, microtime(true) - $started, 'the run ends at once, without the idle pause');
    }

    public function test_hourly_tasks_wait_for_the_tables_but_the_heartbeat_does_not(): void
    {
        $events = collect(app(Schedule::class)->events())->keyBy(fn ($event) => $event->description);
        foreach (['cleanup', 'connector-housekeeping', 'source-fetch-retry'] as $task) {
            $this->assertTrue($events[$task]->filtersPass($this->app), $task);
        }

        config(['brainbank.auto_migrate' => false]);
        $this->deploy();
        foreach (['cleanup', 'connector-housekeeping', 'source-fetch-retry'] as $task) {
            $this->assertFalse($events[$task]->filtersPass($this->app), $task);
        }
        $this->assertTrue($events['heartbeat']->filtersPass($this->app));
    }

    public function test_a_database_that_cannot_be_read_is_not_treated_as_an_update(): void
    {
        $this->deploy();
        config(['database.connections.core.database' => 'bb_no_such_database']);
        DB::purge('core');

        try {
            $this->assertFalse(Deploy::migrate());
            $this->assertNull(Cache::get(Deploy::FAILED), 'a database outage is not a failed migration');
            $this->assertNull(Cache::get('test:migration-runs'));
            $this->get('/')->assertOk(); // goes on as without the check (the sign-in screen needs no table), not "updating"
        } finally {
            config(['database.connections.core.database' => env('DB_CORE_DATABASE')]);
            DB::purge('core');
        }
    }
}
