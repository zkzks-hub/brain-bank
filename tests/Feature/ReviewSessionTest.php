<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReviewSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_go_back_to_sign_in_and_members_get_not_found(): void
    {
        $this->get('/review')->assertRedirect('/');
        $this->post('/review/1', ['action' => 'approve'])->assertRedirect('/');

        $member = User::factory()->create();
        $this->actingAs($member)->get('/review')->assertNotFound();
        $this->actingAs($member)->post('/review/1', ['action' => 'approve'])->assertNotFound();
        $this->actingAs($member)->post('/review/1/undo')->assertNotFound();
        $this->actingAs($member)->post('/review/restart')->assertNotFound();
    }

    public function test_the_first_card_shows_its_statement_sources_and_three_main_actions(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())->get('/review')
            ->assertOk()
            ->assertSee('Card 1 of 5')
            ->assertSee('Disagrees')
            ->assertSee('value="approve"', false)
            ->assertSee('value="skip"', false)
            ->assertSee('step=correct', false)
            ->assertSee('Forward to someone')
            ->assertSee('Keep internal')
            ->assertDontSee('<script', false)
            ->assertDontSee('style="', false);
    }

    public function test_approve_moves_on_and_undo_brings_the_card_back(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post('/review/1', ['action' => 'approve'])->assertRedirect(route('review', ['card' => 2]));
        $this->get(route('review', ['card' => 2]))
            ->assertSee('Card 2 of 5')
            ->assertSee('Approved. +1 point.')
            ->assertSee(route('review.undo', 1), false);

        $this->post('/review/1/undo')->assertRedirect(route('review', ['card' => 1]));
        $this->get(route('review', ['card' => 1]))->assertSee('Card 1 of 5')->assertDontSee('Approved. +1 point.');
    }

    public function test_each_step_asks_for_what_it_needs(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post('/review/1', ['action' => 'correct', 'statement' => ''])->assertSessionHasErrors('statement');
        $this->post('/review/1', ['action' => 'forward', 'to' => 'someone-else'])->assertSessionHasErrors('to');
        $this->post('/review/1', ['action' => 'internal'])->assertSessionHasErrors('reason');
        $this->post('/review/1', ['action' => 'delete'])->assertSessionHasErrors('action');
        $this->post('/review/9', ['action' => 'approve'])->assertNotFound();

        $this->get(route('review', ['card' => 1, 'step' => 'forward']))->assertSee('Who should answer it')->assertSee('Open board');
        $this->get(route('review', ['card' => 1, 'step' => 'internal']))->assertSee('Customers and the public advisor never do');
    }

    public function test_deciding_every_card_ends_with_a_summary_and_points(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post('/review/1', ['action' => 'approve']);
        $this->post('/review/2', ['action' => 'correct', 'statement' => 'Corrected text.']);
        $this->post('/review/3', ['action' => 'forward', 'to' => 'board']);
        $this->post('/review/4', ['action' => 'internal', 'reason' => 'unconfirmed']);
        $this->post('/review/5', ['action' => 'skip']);

        $this->get('/review')
            ->assertOk()
            ->assertSee('Session done')
            ->assertSee('+1 point')
            ->assertSee('10 more once your correction is accepted.');

        $this->post('/review/restart')->assertRedirect(route('review'));
        $this->get('/review')->assertSee('Card 1 of 5');
    }
}
