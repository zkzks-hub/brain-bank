<?php

namespace Tests\Feature;

use App\Catalog\FetchFailed;
use App\Catalog\Fetcher;
use App\Console\Commands\Work;
use App\Models\User;
use App\Support\Cleanup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Clean-up, the worker checks, fetch deadlines and queued invitation mail (quality review H1, M3, L10). */
class BackgroundWorkTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        \App\Support\PublicHost::$resolver = null;
        Fetcher::$pause = 300000;
        parent::tearDown();
    }

    public function test_cleanup_deletes_expired_cache_rows_and_old_failed_jobs_only(): void
    {
        $now = now()->getTimestamp();
        DB::table('cache')->insert([
            ['key' => 'old-limit', 'value' => 'i:1;', 'expiration' => $now - 60],
            ['key' => 'live-limit', 'value' => 'i:1;', 'expiration' => $now + 60],
            ['key' => 'heartbeat', 'value' => 's:1:"x";', 'expiration' => $now + 315360000],
        ]);
        DB::table('cache_locks')->insert([
            ['key' => 'old-lock', 'owner' => 'a', 'expiration' => $now - 1],
            ['key' => 'live-lock', 'owner' => 'b', 'expiration' => $now + 600],
        ]);
        $failed = fn (string $uuid, $at) => ['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => $at];
        DB::table('failed_jobs')->insert([$failed((string) Str::uuid(), now()->subDays(31)), $failed($recent = (string) Str::uuid(), now()->subDays(29))]);

        $this->assertSame(['cache' => 1, 'locks' => 1, 'addresses' => 0, 'notices' => 0, 'advisor' => 0, 'messages' => 0], Cleanup::run());

        $this->assertSame(['heartbeat', 'live-limit'], DB::table('cache')->orderBy('key')->pluck('key')->all());
        $this->assertSame(['live-lock'], DB::table('cache_locks')->pluck('key')->all());
        $this->assertSame([$recent], DB::table('failed_jobs')->pluck('uuid')->all());
    }

    public function test_check_reports_the_worker_its_time_limits_and_a_stuck_queue(): void
    {
        Artisan::call('brainbank:check');
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/FAIL\s+Queue worker ran in the last 5 minutes.*never/', $out);
        $this->assertMatchesRegularExpression('/OK\s+No job waiting longer than 10 minutes.*queue empty/', $out);

        Cache::forever(Work::HEARTBEAT, ['at' => now()->subMinute()->toIso8601String(), 'php' => '8.3.6', 'limits' => false]);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(25)->getTimestamp(), 'created_at' => now()->subMinutes(25)->getTimestamp()]);
        Artisan::call('brainbank:check');
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/OK\s+Queue worker ran in the last 5 minutes/', $out);
        $this->assertMatchesRegularExpression('/FAIL\s+Job time limits enforced.*lacks pcntl or posix/', $out);
        $this->assertMatchesRegularExpression('/FAIL\s+No job waiting longer than 10 minutes.*oldest waiting 25 min/', $out);

        Cache::forever(Work::HEARTBEAT, ['at' => now()->toIso8601String(), 'php' => '8.3.6', 'limits' => true]);
        Artisan::call('brainbank:check');
        $this->assertMatchesRegularExpression('/OK\s+Job time limits enforced/', Artisan::output());
    }

    public function test_one_fetch_has_one_deadline_for_all_its_redirects(): void
    {
        \App\Support\PublicHost::$resolver = fn () => ['93.184.216.34'];
        Http::fake([
            'https://maker.com/a' => function () {
                usleep(700000);

                return Http::response('', 302, ['Location' => '/b']);
            },
            'https://maker.com/b' => Http::response('<html>b</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        try {
            Fetcher::get('https://maker.com/a', ['maker.com'], 1.5);
            $this->fail('The second hop must not start.');
        } catch (FetchFailed $e) {
            $this->assertSame('No full answer from maker.com within 1.5 seconds.', $e->getMessage());
        }
        Http::assertSentCount(1);

        // With time left, the same chain is followed.
        $this->assertSame('https://maker.com/b', Fetcher::get('https://maker.com/a', ['maker.com'])['url']);
    }

    public function test_the_invitation_mail_is_queued_and_its_link_is_encrypted_in_the_queue(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'array']);
        $company = $this->company();
        $this->actingAs(User::factory()->superAdmin()->create());

        $response = $this->post(route('platform.invitations.store', $company), ['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'level' => 'member']);
        $sent = $response->baseResponse->getSession()->get('invitation_link');

        $this->assertTrue($sent['mailed']);
        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertStringContainsString('SendQueuedMailable', $payload);
        $this->assertStringNotContainsString(Str::afterLast($sent['link'], '/'), $payload);
        $this->assertStringNotContainsString('grace@example.com', json_decode($payload, true)['data']['command']);
        $this->get(route('platform.companies.show', $company))->assertSee('The invitation email is on its way');
    }
}
