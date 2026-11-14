<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_sees_the_sign_in_screen_at_the_root(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Sign in')
            ->assertSee('action="'.url('/sign-in').'"', false)
            ->assertDontSee('<script', false)
            ->assertDontSee('Register');
    }

    public function test_every_other_address_sends_guests_back_to_the_root(): void
    {
        foreach (['/home', '/register', '/password/reset', '/dashboard', '/up', '/sign-in', '/storage/x', '/.env', '/vendor/autoload.php'] as $path) {
            $this->get($path)->assertRedirect('/');
        }
    }

    public function test_sign_out_needs_a_session(): void
    {
        $this->post('/sign-out')->assertRedirect('/');
    }

    public function test_api_answers_guests_with_401(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->get('/api/me')->assertUnauthorized();
        $this->get('/api/anything/else')->assertUnauthorized();
        $this->get('/api')->assertUnauthorized();
    }

    public function test_there_is_no_registration_or_password_reset_route(): void
    {
        $uris = collect(app('router')->getRoutes()->getRoutes())->map->uri();

        $this->assertSame(
            ['/', 'api', 'api/me', 'api/{fallbackPlaceholder}', 'design',
                'platform/companies', 'platform/companies', 'platform/companies/new', 'platform/companies/{company}',
                'platform/companies/{company}', 'platform/companies/{company}/contracts', 'platform/companies/{company}/contracts/new',
                'platform/companies/{company}/contracts/{contract}', 'platform/companies/{company}/contracts/{contract}/edit',
                'platform/companies/{company}/edit',
                'review', 'review/restart', 'review/{card}', 'review/{card}/undo', 'sign-in', 'sign-out', 'workspace', '{fallbackPlaceholder}'],
            $uris->sort()->values()->all(),
        );
    }
}
