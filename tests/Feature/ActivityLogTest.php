<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_in_and_sign_out_are_recorded_with_where_they_came_from(): void
    {
        $member = $this->member(attributes: ['email' => 'ada@example.com']);

        $this->withHeader('User-Agent', 'TestBrowser/1.0')
            ->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])->assertRedirect('/');
        $sessionId = session()->getId();
        $this->post('/sign-out');

        $entries = ActivityEntry::orderBy('id')->get();
        $this->assertSame(['access.signed_in', 'access.signed_out'], $entries->pluck('action')->all());
        foreach ($entries as $entry) {
            $this->assertSame($member->id, $entry->user_id);
            $this->assertNull($entry->tenant_id, 'access is a platform-level entry');
            $this->assertSame('127.0.0.1', $entry->ip_address);
            $this->assertSame('TestBrowser/1.0', $entry->device);
            $this->assertSame(16, strlen($entry->session));
            $this->assertStringNotContainsString($entry->session, $sessionId);
        }
    }

    public function test_entries_cannot_be_changed_or_deleted(): void
    {
        $entry = ActivityEntry::record('company.created', $this->company());

        try {
            $entry->update(['action' => 'nothing.happened']);
            $this->fail('update was allowed');
        } catch (LogicException) {
        }

        try {
            $entry->delete();
            $this->fail('delete was allowed');
        } catch (LogicException) {
        }

        $this->assertSame('company.created', $entry->fresh()->action);
    }

    public function test_an_entry_without_a_person_is_written_as_the_system(): void
    {
        $entry = ActivityEntry::record('contract.updated');

        $this->assertNull($entry->user_id);
        $this->assertSame('system', $entry->actor);
    }
}
