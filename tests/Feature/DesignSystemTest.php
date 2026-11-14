<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DesignSystemTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_load_the_tokens_and_components_from_this_site(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(asset('css/tokens.css'), false)
            ->assertSee(asset('css/app.css'), false)
            ->assertSee(asset('fonts/source-sans-3-latin.woff2'), false)
            ->assertDontSee('fonts.googleapis.com', false)
            ->assertDontSee('style="', false);
    }

    public function test_the_brand_name_comes_from_config(): void
    {
        config(['app.name' => 'Knowledge Vault Test']);

        $this->get('/')->assertSee('<span class="brand-name">Knowledge Vault Test</span>', false);
    }

    public function test_font_and_style_files_exist(): void
    {
        foreach (['css/tokens.css', 'css/app.css', 'fonts/fraunces-latin.woff2', 'fonts/source-sans-3-latin.woff2',
            'fonts/OFL-Fraunces.txt', 'fonts/OFL-SourceSans3.txt', 'img/favicon.svg', 'img/apple-touch-icon.png'] as $file) {
            $this->assertFileExists(public_path($file));
        }
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
    }

    public function test_guests_cannot_open_the_design_page(): void
    {
        $this->get('/design')->assertRedirect('/');
    }

    public function test_members_get_not_found_on_the_design_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/design')->assertNotFound();
    }

    public function test_the_super_admin_sees_the_design_page(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get('/design')
            ->assertOk()
            ->assertSee('Design system')
            ->assertSee('--color-primary')
            ->assertDontSee('style="', false);
    }

    public function test_the_super_admin_home_links_to_the_design_page(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())->get('/')->assertSee(route('design'), false);
        $this->actingAs(User::factory()->create())->get('/')->assertDontSee(route('design'), false);
    }
}
