<?php

namespace Tests\Feature;

use App\Catalog\Fetcher;
use App\Catalog\Sources;
use App\Console\Commands\Work;
use App\Jobs\FetchSources;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\Support\SlowJob;
use Tests\Support\TouchFileJob;
use Tests\TestCase;

/**
 * The background worker runs apart from the scheduler, and every job ends
 * before its limit (quality review H1). The last test drives a real worker
 * in its own process, so it commits rows instead of using RefreshDatabase.
 */
class QueueWorkerTest extends TestCase
{
    public function test_the_scheduler_runs_its_tasks_but_never_the_queue(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('heartbeat')
            ->expectsOutputToContain('cleanup')
            ->expectsOutputToContain('connector-housekeeping')
            ->expectsOutputToContain('source-fetch-retry')
            ->doesntExpectOutputToContain('queue')
            ->assertSuccessful();
        $this->assertStringNotContainsString('queue:work', file_get_contents(base_path('routes/console.php')));
        $this->assertArrayHasKey('brainbank:work', Artisan::all());
    }

    public function test_every_job_has_a_limit_the_queue_respects(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $jobs = $this->queuedClasses('Jobs');
        $this->assertNotEmpty($jobs);
        foreach ($jobs as $class) {
            $timeout = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null;
            $this->assertIsInt($timeout, "{$class} names its time limit");
            $this->assertLessThanOrEqual(Work::JOB_TIMEOUT_CEILING, $timeout, "{$class} stays under the ceiling");
        }
        // Queued mail names no limit, so the worker's applies.
        foreach ($this->queuedClasses('Mail') as $class) {
            $this->assertNull((new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null, $class);
        }
        $this->assertLessThanOrEqual(Work::JOB_TIMEOUT_CEILING, Work::TIMEOUT);
        // A job still running is never handed to a second worker.
        $this->assertGreaterThan(Work::JOB_TIMEOUT_CEILING + 10, $retryAfter);
        // A run ends before the next-but-one starts, so at most two run at once.
        $this->assertLessThan(120, Work::MAX_TIME + Work::JOB_TIMEOUT_CEILING);
    }

    public function test_a_run_stops_taking_jobs_before_php_runs_out_of_memory(): void
    {
        $used = (int) ceil(memory_get_usage(true) / 1048576);
        $limit = ini_get('memory_limit');
        try {
            // No PHP limit: the run may grow by MEMORY_GROWTH from where it starts.
            ini_set('memory_limit', '-1');
            $this->assertEqualsWithDelta($used + Work::MEMORY_GROWTH, Work::memoryCap(), 2);
            // A PHP limit: the run stops at 90% of it, before PHP would end it inside a job.
            ini_set('memory_limit', ($used + 50).'M');
            $this->assertSame((int) floor(($used + 50) * 0.9), Work::memoryCap());
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    public function test_a_source_fetch_round_ends_before_its_job_limit(): void
    {
        $worst = Sources::FETCH_WINDOW + Fetcher::$pause / 1e6 + Fetcher::DEADLINE + Fetcher::LOOKUP_ALLOWANCE + Sources::STORE_ALLOWANCE;
        $this->assertLessThan((new FetchSources(1))->timeout, $worst);
    }

    public function test_a_job_past_its_limit_ends_only_its_worker_and_the_next_run_goes_on(): void
    {
        if (! Work::limitsEnforced()) {
            $this->markTestSkipped('PHP here lacks pcntl or posix, so the worker cannot enforce limits (CI has both).');
        }
        if (! Schema::hasTable('jobs')) {
            Artisan::call('migrate', ['--force' => true]);
        }
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->delete();
        $marker = storage_path('framework/testing-worker-'.getmypid());
        @unlink($marker);

        try {
            Queue::connection('database')->push(new SlowJob);
            $started = microtime(true);
            $run = $this->worker();
            $this->assertTrue($run->hasBeenSignaled(), 'the worker ended itself');
            $this->assertSame(9, $run->getTermSignal());
            $this->assertLessThan(5, microtime(true) - $started, 'it did not wait for the job');
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertStringContainsString('SlowJob', (string) DB::table('failed_jobs')->value('payload'));
            $this->assertStringContainsString('TimeoutExceededException', (string) DB::table('failed_jobs')->value('exception'));

            // No lock is left behind: the next minute's run works at once.
            Queue::connection('database')->push(new TouchFileJob($marker));
            $this->assertTrue($this->worker()->isSuccessful());
            $this->assertFileExists($marker);
        } finally {
            DB::table('jobs')->delete();
            DB::table('failed_jobs')->delete();
            @unlink($marker);
        }
    }

    private function worker(): Process
    {
        $env = array_merge(array_filter($_ENV, 'is_string'), ['QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'array']);
        $process = new Process([PHP_BINARY, 'artisan', 'brainbank:work'], base_path(), $env, null, 30);
        try {
            $process->run();
        } catch (ProcessSignaledException) {
            // A job past its limit: Laravel ends the worker with SIGKILL.
        }

        return $process;
    }

    /** @return list<class-string> the queued classes in app/<folder> */
    private function queuedClasses(string $folder): array
    {
        $classes = [];
        foreach (glob(app_path($folder.'/*.php')) as $file) {
            $class = 'App\\'.$folder.'\\'.basename($file, '.php');
            $reflection = new ReflectionClass($class);
            if (! $reflection->isAbstract() && $reflection->implementsInterface(ShouldQueue::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }
}
