<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_are_on_pages_redirects_and_errors(): void
    {
        $responses = [
            $this->get('/'),
            $this->get('/somewhere'),
            $this->getJson('/api/me'),
            $this->actingAs(User::factory()->create())->get('/missing'),
        ];

        foreach ($responses as $response) {
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('Referrer-Policy', 'same-origin');
            $this->assertStringContainsString("default-src 'none'", $response->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString("font-src 'self'", $response->headers->get('Content-Security-Policy'));
            $this->assertStringNotContainsString('unsafe-inline', $response->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_session_cookie_is_secure_http_only_and_lax(): void
    {
        $cookie = collect($this->get('/')->headers->getCookies())
            ->firstWhere(fn ($c) => $c->getName() === config('session.cookie'));

        $this->assertNotNull($cookie);
        $this->assertSame('brain_bank_session', $cookie->getName());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function test_settings_come_from_the_private_folder_not_the_repository(): void
    {
        $this->assertSame('tests/no-private-folder', app()->environmentPath());
        $this->assertFileDoesNotExist(base_path('.env'));
    }

    public function test_two_database_connections_with_core_as_default(): void
    {
        $this->assertSame('core', config('database.default'));
        $this->assertSame('bb_core_test', config('database.connections.core.database'));
        $this->assertSame('bb_public_test', config('database.connections.public.database'));
        $this->assertSame('utf8mb4', config('database.connections.public.charset'));
    }

    public function test_name_is_one_config_value(): void
    {
        $this->assertSame('Brain Bank', config('app.name'));
        $this->get('/')->assertSee('<title>Sign in · Brain Bank</title>', false);
    }

    public function test_scheduler_has_the_heartbeat_and_the_queue_worker(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('heartbeat')
            ->expectsOutputToContain('queue-worker')
            ->assertSuccessful();
    }
}
