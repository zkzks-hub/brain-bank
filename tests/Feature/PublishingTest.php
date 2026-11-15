<?php

namespace Tests\Feature;

use App\Jobs\PublishBatch as PublishBatchJob;
use App\Jobs\WithdrawPublicFacts;
use App\Knowledge\CrossCheck;
use App\Knowledge\FactDesk;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\Notice;
use App\Models\PublishBatch;
use App\Models\PublishItem;
use App\Models\PublishPolicy;
use App\Models\PublishWithdrawal;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\Batches;
use App\Publishing\Policy;
use App\Publishing\PublicCopy;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * Publishing (S9 part 1, docs/PUBLISHING.md): the policy table and its
 * signature, publish batches (prepare, sign, publish, roll back), the public
 * copy in its own database, withdrawals, who may do what, the screens and
 * tenant isolation. The acceptance rule: only approved public facts allowed
 * by the signed policy reach the public database.
 */
class PublishingTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    /**
     * Product 10 (in the family): read range 6 m and IP68 from the datasheet, an application from the page, "colour"
     * (other) from the page. Product 99 is not in any family (an old product). Facts built without AI.
     */
    private function catalog(Tenant $company): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf');
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet, 'IP rating', 'IP68');
        $this->said($page, 'Mounting surface', 'metal containers', null, 'application');
        $this->said($page, 'Colour', 'black', null, 'other');
        $sheet11 = $this->source($company, 11, 'datasheet', 'https://maker.example/mt200.pdf');
        $this->said($sheet11, 'Chip', 'Monza R6');
        $old = $this->source($company, 99, 'datasheet', 'https://maker.example/old.pdf');
        $this->said($old, 'Chip', 'Monza 4');
        foreach ([10, 11, 99] as $site) {
            CrossCheck::product($company->id, $site);
        }

        return $family;
    }

    private function fact(Tenant $company, int $siteId, string $key): Fact
    {
        return Fact::query()->where('tenant_id', $company->id)->where('site_id', $siteId)->where('attribute_key', $key)->firstOrFail();
    }

    /** Approve and make public (as a K1 + K3 person would). */
    private function publicFact(Tenant $company, int $siteId, string $key, User $editor): Fact
    {
        $fact = $this->fact($company, $siteId, $key);
        FactDesk::decide($fact, $editor, $company, 'approve');
        FactDesk::visibility($fact->refresh(), $editor, $company, 'public', 'On the datasheet.');

        return $fact->refresh();
    }

    private function editor(Tenant $company): User
    {
        return $this->member($company, ['name' => 'Pia Prepare', 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()],
            permissions: ['K1', 'K3', 'K4']);
    }

    /** The public rows of $company, as fact id => "attribute: value". */
    private function publicRows(Tenant $company): array
    {
        return DB::connection('public')->table('public_facts')->where('tenant_id', $company->id)->orderBy('fact_id')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->fact_id => $r->attribute.': '.Fact::join($r->value, $r->unit)])->all();
    }

    /** Every public row is a fact that may be shown, with the company's value (the acceptance rule). */
    private function assertPublicCopyHoldsOnlyAllowedFacts(Tenant $company): void
    {
        $kinds = Policy::publicKinds($company);
        foreach (PublicCopy::rows($company->id) as $id => $row) {
            $fact = Fact::query()->find($id);
            $this->assertNotNull($fact, "fact {$id} is gone");
            $this->assertNull(PublicCopy::reason($fact, $kinds, $row), "fact {$id} may not be public");
        }
    }

    private function prepareAndSign(Tenant $company, User $preparer, User $signer): PublishBatch
    {
        $batch = Batches::prepare($company, $preparer);
        $this->actingAs($signer)->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertSessionHasNoErrors();

        return $batch->refresh();
    }

    // The policy table

    public function test_the_policy_is_proposed_then_signed_by_a_company_member_with_k5_and_versions_are_kept(): void
    {
        $company = $this->company();
        $preparer = $this->editor($company);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);
        $admin = User::factory()->superAdmin()->create();
        $reviewer = $this->member($company, permissions: ['R1']);

        // Nothing is signed: nothing may be public.
        $this->assertSame([], Policy::publicKinds($company));

        $this->actingAs($preparer)->post(route('publish.policy.propose'), ['rules' => ['spec' => 'public']])->assertSessionHasErrors('rules');
        $this->post(route('publish.policy.propose'), ['rules' => Policy::DEFAULTS])->assertSessionHasNoErrors()->assertRedirect(route('publish.policy'));
        $draft = PublishPolicy::query()->sole();
        $this->assertSame(['draft', 1, $preparer->id], [$draft->status, $draft->version, (int) $draft->proposed_by]);
        // The CEO is told on the bell; the person who proposed it is not.
        $this->assertSame([$ceo->id], Notice::query()->where('type', 'signoff')->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        // Only a member with K5 signs: not the preparer, not the Super Admin; the password is checked.
        $this->post(route('publish.policy.sign', $draft->id), ['password' => 'password'])->assertNotFound();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->post(route('publish.policy.sign', $draft->id), ['password' => 'password'])->assertNotFound();
        $this->expectsNoSignatureFrom($admin, $company, $draft);
        $this->actingAs($reviewer)->get(route('publish.policy'))->assertNotFound();
        $this->actingAs($ceo)->post(route('publish.policy.sign', $draft->id), ['password' => 'wrong'])->assertSessionHasErrors(['password' => 'That is not your password.']);
        $this->post(route('publish.policy.sign', $draft->id), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(['signed', $ceo->id], [$draft->refresh()->status, (int) $draft->signed_by]);
        $this->assertEqualsCanonicalizing(['spec', 'application', 'compatibility', 'limitation'], Policy::publicKinds($company));

        // A proposal that says what the signed policy says is refused; a change makes version 2 and replaces version 1 when signed.
        $this->post(route('publish.policy.propose'), ['rules' => Policy::DEFAULTS])->assertSessionHasErrors(['rules' => 'This is what the signed policy says already. Change at least one rule.']);
        $this->post(route('publish.policy.propose'), ['rules' => ['limitation' => 'internal'] + Policy::DEFAULTS])->assertSessionHasNoErrors();
        $two = PublishPolicy::query()->where('version', 2)->sole();
        $this->post(route('publish.policy.sign', $two->id), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(['replaced', 'signed'], [$draft->refresh()->status, $two->refresh()->status]);
        $this->assertNotContains('limitation', Policy::publicKinds($company));

        // Discarding a proposal leaves the signed policy.
        $this->post(route('publish.policy.propose'), ['rules' => ['other' => 'public'] + $two->rules])->assertSessionHasNoErrors();
        $three = Policy::proposal($company);
        $this->post(route('publish.policy.discard', $three->id))->assertRedirect(route('publish.policy'));
        $this->assertSame(['discarded', $two->id], [$three->refresh()->status, Policy::current($company)->id]);

        $this->get(route('publish.policy'))->assertOk()->assertSee('Version 2, signed by Cleo Ceo', false)->assertSee('Earlier versions')
            ->assertSee('Always internal')->assertSee('Never stored');
        $this->assertSame(['publish.policy_proposed', 'publish.policy_signed', 'publish.policy_proposed', 'publish.policy_signed', 'publish.policy_proposed', 'publish.policy_discarded'],
            ActivityEntry::query()->where('action', 'like', 'publish.%')->orderBy('id')->pluck('action')->all());
    }

    private function expectsNoSignatureFrom(User $user, Tenant $company, PublishPolicy $draft): void
    {
        try {
            Policy::sign($company, $user, $draft->id);
            $this->fail('The Super Admin signed the policy.');
        } catch (ValidationException $e) {
            $this->assertSame('draft', $draft->refresh()->status);
        }
    }

    public function test_making_a_fact_public_needs_the_signed_policy_to_allow_its_kind(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $colour = $this->fact($company, 10, 'color');
        FactDesk::decide($colour, $editor, $company, 'approve');
        $this->signedPolicy($company);

        $this->actingAs($editor)->get(route('knowledge.facts.show', $colour->id))->assertOk()
            ->assertSee('The signed policy keeps other facts internal')->assertDontSee('Why customers may see it');
        $this->put(route('knowledge.facts.visibility', $colour->id), ['visibility' => 'public', 'reason' => 'x'])
            ->assertSessionHasErrors(['reason' => 'The signed policy keeps other facts internal.']);
        $this->assertSame('internal', $colour->refresh()->visibility);
    }

    // Batches

    public function test_a_batch_lists_only_approved_public_facts_the_policy_allows_and_a_second_person_signs_it(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company, ['name' => 'Cleo Ceo']);

        // Before the policy is signed nothing can be prepared.
        $this->actingAs($editor)->post(route('publish.prepare'))->assertSessionHasErrors(['batch' => 'The policy table is not signed yet. Nothing can be published before it is.']);
        $this->signedPolicy($company);
        $this->post(route('publish.prepare'))->assertSessionHasErrors(['batch' => 'Nothing to publish: the public copy already holds every approved public fact.']);

        $range = $this->publicFact($company, 10, 'read range', $editor);
        $use = $this->publicFact($company, 10, 'mounting surface', $editor);
        FactDesk::decide($this->fact($company, 10, 'ip rating'), $editor, $company, 'approve'); // approved, still internal
        $chip = $this->fact($company, 11, 'chip');
        $chip->forceFill(['visibility' => 'public'])->save(); // public but not approved
        $old = $this->fact($company, 99, 'chip');
        $old->forceFill(['status' => 'approved', 'visibility' => 'public'])->save(); // in no family
        $held = $this->fact($company, 10, 'color');
        $held->forceFill(['status' => 'approved', 'visibility' => 'public'])->save(); // kind "other" is internal in the policy

        $this->post(route('publish.prepare'))->assertSessionHasNoErrors();
        $batch = PublishBatch::query()->sole();
        $this->assertSame(['prepared', 1, 2, 0, 0], [$batch->status, $batch->number, $batch->added, $batch->changed, $batch->removed]);
        $this->assertEqualsCanonicalizing([$range->id, $use->id], PublishItem::query()->pluck('fact_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['site_id' => 10, 'kind' => 'spec', 'attribute' => 'Read range', 'value' => '6', 'unit' => 'm'],
            PublishItem::query()->where('fact_id', $range->id)->sole()->after);
        $this->assertSame([$ceo->id], Notice::query()->where('type', 'signoff')->where('link', route('publish.batch', $batch->id, false))->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        // One open batch at a time.
        $this->post(route('publish.prepare'))->assertSessionHasErrors(['batch' => 'Batch 1 is still open. Finish or discard it first.']);

        // The preparer reads it but cannot sign; the CEO signs with the password; nothing is public before that.
        $this->get(route('publish.batch', $batch->id))->assertOk()->assertSee('You prepared this batch')->assertDontSee('Sign and publish');
        $this->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertNotFound();
        $this->assertSame([], $this->publicRows($company));
        $this->actingAs($ceo)->get(route('publish.batch', $batch->id))->assertOk()->assertSee('Sign and publish')->assertSee('MT-100 tag')->assertSee('metal containers');
        $this->post(route('publish.sign', $batch->id), ['password' => ''])->assertSessionHasErrors(['password' => 'Type your password to sign.']);
        $this->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertSessionHasNoErrors();

        // The job ran (the queue is synchronous in tests): the public copy holds exactly the two facts.
        $batch->refresh();
        $this->assertSame(['published', $ceo->id, 0], [$batch->status, (int) $batch->signed_by, $batch->skipped]);
        $this->assertSame([$range->id => 'Read range: 6 m', $use->id => 'Mounting surface: metal containers'], $this->publicRows($company));
        $entity = DB::connection('public')->table('public_entities')->where('tenant_id', $company->id)->sole();
        $this->assertSame([10, 'MT-100 tag', 'MT-100', ['Tags'], 2], [(int) $entity->site_id, $entity->title, $entity->sku, json_decode($entity->families, true), (int) $entity->facts]);
        $meta = PublicCopy::stats($company->id);
        $this->assertSame([1, 1, 2, 1], [(int) $meta->batch_number, (int) $meta->policy_version, (int) $meta->facts, (int) $meta->entities]);
        $this->assertSame(['published'], PublishItem::query()->distinct()->pluck('outcome')->all());
        $this->assertEqualsCanonicalizing([$editor->id, $ceo->id], Notice::query()->where('type', 'publish_news')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->assertPublicCopyHoldsOnlyAllowedFacts($company);

        $this->get(route('publish'))->assertOk()->assertSee('In the public copy')->assertSee('Batch 1')->assertSee('Published');
        $this->assertSame(['publish.batch_prepared', 'publish.batch_signed', 'publish.batch_published'],
            ActivityEntry::query()->where('action', 'like', 'publish.batch%')->orderBy('id')->pluck('action')->all());
    }

    public function test_signing_refuses_a_batch_the_knowledge_changed_since_and_publishing_leaves_out_what_is_no_longer_allowed(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->signedPolicy($company);
        $range = $this->publicFact($company, 10, 'read range', $editor);
        $batch = Batches::prepare($company, $editor);

        // Another fact was made public after the batch was prepared: the list is out of date.
        $this->publicFact($company, 10, 'ip rating', $editor);
        $this->actingAs($ceo)->post(route('publish.sign', $batch->id), ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'The knowledge or the policy changed since this batch was prepared, so it is out of date. Prepare a new batch.']);
        $this->assertSame('stale', $batch->refresh()->status);
        $this->get(route('publish.batch', $batch->id))->assertOk()->assertSee('Out of date')->assertDontSee('Sign and publish');

        // Signed, then the fact is made internal before the job runs: it is left out.
        Queue::fake([PublishBatchJob::class, WithdrawPublicFacts::class]);
        $next = Batches::prepare($company, $editor);
        Batches::sign($company, $ceo, $next->id);
        Queue::assertPushed(PublishBatchJob::class, 1);
        FactDesk::visibility($range->refresh(), $ceo, $company, 'internal', null);
        $this->assertTrue(Batches::work($next->id));
        $next->refresh();
        $this->assertSame(['published', 1], [$next->status, $next->skipped]);
        $this->assertSame(['ip rating'], Fact::query()->whereIn('id', array_keys($this->publicRows($company)))->pluck('attribute_key')->all());
        $this->assertSame('skipped', PublishItem::query()->where('publish_batch_id', $next->id)->where('fact_id', $range->id)->value('outcome'));
        $this->assertPublicCopyHoldsOnlyAllowedFacts($company);
    }

    public function test_facts_leave_the_public_copy_at_once_when_they_may_no_longer_be_shown(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->signedPolicy($company);
        $range = $this->publicFact($company, 10, 'read range', $editor);
        $ip = $this->publicFact($company, 10, 'ip rating', $editor);
        $use = $this->publicFact($company, 10, 'mounting surface', $editor);
        $chip = $this->publicFact($company, 11, 'chip', $editor);
        $this->prepareAndSign($company, $editor, $ceo);
        $this->assertCount(4, $this->publicRows($company));

        // One tap: keep internal.
        $this->actingAs($ceo)->put(route('knowledge.facts.visibility', $ip->id), ['visibility' => 'internal'])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey($ip->id, $this->publicRows($company));

        // A correction: the old value leaves now, the new one waits for a batch.
        FactDesk::decide($range->refresh(), $editor, $company, 'correct', ['value' => '7', 'unit' => 'm', 'reason' => 'Measured on steel.']);
        $this->assertArrayNotHasKey($range->id, $this->publicRows($company));

        // The sources move: the fact waits for a person again and leaves.
        Statement::query()->where('attribute', 'Mounting surface')->update(['value' => 'plastic crates']);
        CrossCheck::product($company->id, 10);
        $this->assertSame('changed', $use->refresh()->status);
        $this->assertArrayNotHasKey($use->id, $this->publicRows($company));

        // A new policy turns specs internal: the chip leaves when it is signed.
        $this->actingAs($editor)->post(route('publish.policy.propose'), ['rules' => ['spec' => 'internal'] + Policy::DEFAULTS]);
        $this->actingAs($ceo)->post(route('publish.policy.sign', Policy::proposal($company)->id), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->publicRows($company));
        $this->assertSame(0, DB::connection('public')->table('public_entities')->where('tenant_id', $company->id)->count());
        $this->assertSame(0, (int) PublicCopy::stats($company->id)->facts);

        $this->assertSame(['internal', 'value', 'not_approved', 'kind'], PublishWithdrawal::query()->orderBy('id')->pluck('reason')->all());
        $this->assertSame([$ip->id, $range->id, $use->id, $chip->id], PublishWithdrawal::query()->orderBy('id')->pluck('fact_id')->map(fn ($id) => (int) $id)->all());
        $this->get(route('publish'))->assertOk()->assertSee('Withdrawn this week')->assertSee('Made internal')->assertSee('Its kind is internal in the signed policy');

        // The corrected value goes out with the next batch, as an addition; so does the chip once specs may be public again.
        $this->signedPolicy($company);
        $batch = Batches::prepare($company, $editor);
        $this->assertSame([$range->id => 'add', $chip->id => 'add'], PublishItem::query()->where('publish_batch_id', $batch->id)->orderBy('fact_id')->pluck('action', 'fact_id')->all());
        $this->assertSame(['site_id' => 10, 'kind' => 'spec', 'attribute' => 'Read range', 'value' => '7', 'unit' => 'm'],
            PublishItem::query()->where('publish_batch_id', $batch->id)->where('fact_id', $range->id)->sole()->after);
    }

    public function test_the_sweep_withdraws_what_a_decision_missed_and_reports_batches_the_job_stopped_on(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->signedPolicy($company);
        $range = $this->publicFact($company, 10, 'read range', $editor);
        $this->prepareAndSign($company, $editor, $ceo);

        // Changed behind the desk's back (no history line, no check): the sweep finds it.
        Fact::query()->whereKey($range->id)->update(['visibility' => 'internal']);
        $this->assertCount(1, $this->publicRows($company));
        Batches::sweep();
        $this->assertSame([], $this->publicRows($company));

        // A batch the job stopped on: publishing becomes failed (nothing written), a lost signed one is sent again.
        Queue::fake([PublishBatchJob::class]);
        $this->publicFact($company, 10, 'ip rating', $editor);
        $batch = Batches::prepare($company, $editor);
        $batch->forceFill(['status' => 'publishing'])->save();
        PublishBatch::query()->whereKey($batch->id)->update(['updated_at' => now()->subMinutes(20)]);
        Batches::sweep();
        $this->assertSame('failed', $batch->refresh()->status);
        $this->actingAs($ceo)->get(route('publish.batch', $batch->id))->assertOk()->assertSee('nothing was written')->assertSee('Try again');
        $this->post(route('publish.retry', $batch->id))->assertRedirect(route('publish.batch', $batch->id));
        $this->assertSame('signed', $batch->refresh()->status);
        Queue::assertPushed(PublishBatchJob::class, 1);
        PublishBatch::query()->whereKey($batch->id)->update(['updated_at' => now()->subMinutes(20)]);
        Batches::sweep();
        Queue::assertPushed(PublishBatchJob::class, 2);
    }

    public function test_the_latest_published_batch_rolls_back_and_never_puts_back_what_may_no_longer_be_shown(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->signedPolicy($company);
        $range = $this->publicFact($company, 10, 'read range', $editor);
        $ip = $this->publicFact($company, 10, 'ip rating', $editor);
        $first = $this->prepareAndSign($company, $editor, $ceo);

        // Batch 2: the chip is added, the IP rating removed (its product leaves the family), the range renamed (a change).
        $chip = $this->publicFact($company, 11, 'chip', $editor);
        Fact::query()->whereKey($range->id)->update(['attribute' => 'Read distance']);
        $ip->forceFill(['site_id' => 99])->save();
        $second = $this->prepareAndSign($company, $editor, $ceo);
        $this->assertSame([1, 1, 1], [$second->added, $second->changed, $second->removed]);
        $this->assertSame([$range->id => 'Read distance: 6 m', $chip->id => 'Chip: Monza R6'], $this->publicRows($company));
        $this->get(route('publish.batch', $second->id))->assertOk()->assertSee('Read range → Read distance')->assertSee('Roll back batch 2');

        // Only the latest, and only with a reason.
        $this->get(route('publish.batch', $first->id))->assertOk()->assertSee('Only the latest published batch can be rolled back')->assertDontSee('Roll back batch 1');
        $this->post(route('publish.roll-back', $first->id), ['reason' => 'x'])->assertSessionHasErrors(['reason' => 'Only the latest published batch can be rolled back. Roll back the later ones first.']);
        $this->post(route('publish.roll-back', $second->id), ['reason' => ''])->assertSessionHasErrors(['reason' => 'Say why this batch is rolled back.']);

        // The removed IP rating comes back only while it may be shown: here it moved back into the family, so it does.
        $ip->forceFill(['site_id' => 10])->save();
        $this->post(route('publish.roll-back', $second->id), ['reason' => 'Signed too early.'])->assertSessionHasNoErrors();
        $second->refresh();
        $this->assertSame(['rolled_back', 2, 0, 'Signed too early.'], [$second->status, $second->restored, $second->left_out, $second->reason]);
        $this->assertSame([$range->id => 'Read range: 6 m', $ip->id => 'IP rating: IP68'], $this->publicRows($company));
        $this->assertSame(1, (int) PublicCopy::stats($company->id)->batch_number);
        // The preparer and the CEO (who signed and rolled it back) are told when the background work is done.
        $this->assertEqualsCanonicalizing([$editor->id, $ceo->id], Notice::query()->where('type', 'publish_news')->where('title', 'Publish batch 2 is rolled back')->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        // Batch 1 is the latest now; rolling it back takes its additions out, and a fact made internal since is not put back.
        FactDesk::visibility($chip->refresh(), $ceo, $company, 'internal', null);
        $this->post(route('publish.roll-back', $first->id), ['reason' => 'Start again.'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->publicRows($company));
        $this->assertSame(0, (int) PublicCopy::stats($company->id)->batch_number);
        $this->assertPublicCopyHoldsOnlyAllowedFacts($company);
    }

    public function test_discarding_and_who_may_open_and_act(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->signedPolicy($company);
        $this->publicFact($company, 10, 'read range', $editor);
        $batch = Batches::prepare($company, $editor);

        $publisher = $this->member($company, permissions: ['K3']);
        $reviewer = $this->member($company, permissions: ['R1', 'T1']);
        $admin = User::factory()->superAdmin()->create();

        // K3 reads, but neither prepares, signs, discards nor rolls back.
        $this->actingAs($publisher)->get(route('publish'))->assertOk()->assertDontSee('Prepare a batch');
        $this->get(route('publish.batch', $batch->id))->assertOk()->assertDontSee('Discard this batch');
        $this->post(route('publish.discard', $batch->id))->assertNotFound();
        $this->post(route('publish.prepare'))->assertNotFound();
        $this->post(route('publish.policy.propose'), ['rules' => Policy::DEFAULTS])->assertNotFound();
        // Everyone else gets "not found", and no menu entry.
        $this->actingAs($reviewer)->get(route('publish'))->assertNotFound();
        $this->get(route('publish.batch', $batch->id))->assertNotFound();
        $this->get(route('review'))->assertOk()->assertDontSee(route('publish'));
        $this->actingAs($ceo)->get(route('publish'))->assertOk()->assertSee('href="'.route('publish').'"', false);

        // The Super Admin prepares and reads inside the company, never signs.
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('publish.batch', $batch->id))
            ->assertOk()->assertDontSee('Sign and publish');
        $this->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertNotFound();

        // Discard: nothing published.
        $this->actingAs($ceo)->post(route('publish.discard', $batch->id))->assertRedirect(route('publish'));
        $this->assertSame('discarded', $batch->refresh()->status);
        $this->post(route('publish.sign', $batch->id), ['password' => 'password'])->assertSessionHasErrors(['password' => 'This batch is not waiting for a signature any more.']);
        $this->assertSame([], $this->publicRows($company));
        $this->get(route('publish'))->assertOk()->assertSee('Discarded');
    }

    public function test_companies_never_see_or_write_each_other_s_public_copy(): void
    {
        $company = $this->company();
        $other = $this->company('Other Co');
        $this->catalog($company);
        $this->catalog($other);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $theirCeo = $this->ceo($other);
        $theirEditor = $this->editor($other);
        $this->signedPolicy($company);
        $this->signedPolicy($other);
        $this->publicFact($company, 10, 'read range', $editor);
        $theirs = $this->publicFact($other, 10, 'ip rating', $theirEditor);
        $batch = $this->prepareAndSign($company, $editor, $ceo);
        $this->prepareAndSign($other, $theirEditor, $theirCeo);

        $this->assertCount(1, $this->publicRows($company));
        $this->assertSame([$theirs->id => 'IP rating: IP68'], $this->publicRows($other));
        $this->actingAs($theirCeo)->get(route('publish.batch', $batch->id))->assertNotFound();
        $this->post(route('publish.roll-back', $batch->id), ['reason' => 'x'])->assertNotFound();

        // A withdrawal in one company leaves the other's copy alone.
        FactDesk::visibility($theirs->refresh(), $theirCeo, $other, 'internal', null);
        $this->assertSame([], $this->publicRows($other));
        $this->assertCount(1, $this->publicRows($company));
        $this->assertSame(1, DB::connection('public')->table('public_entities')->where('tenant_id', $company->id)->count());
    }

    public function test_the_screens_open_on_a_phone_sized_page_with_a_fixed_number_of_queries(): void
    {
        Queue::fake([WithdrawPublicFacts::class]);
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->editor($company);
        $ceo = $this->ceo($company);
        $this->signedPolicy($company);
        foreach (['read range', 'ip rating', 'mounting surface'] as $key) {
            $this->publicFact($company, 10, $key, $editor);
        }
        $this->publicFact($company, 11, 'chip', $editor);
        $batch = $this->prepareAndSign($company, $editor, $ceo);

        $this->actingAs($ceo);
        $count = function (string $url) {
            DB::connection('core')->flushQueryLog();
            DB::connection('core')->enableQueryLog();
            $this->get($url)->assertOk();
            $n = count(DB::connection('core')->getQueryLog());
            DB::connection('core')->disableQueryLog();

            return $n;
        };
        $few = $count(route('publish.batch', $batch->id));
        $this->assertLessThan(40, $few);
        $this->assertLessThan(40, $count(route('publish')));
        $this->assertLessThan(40, $count(route('publish.policy')));
        $this->get(route('publish.batch', ['batch' => $batch->id, 'show' => 'add']))->assertOk()->assertSee('Added 4')->assertSee('MT-200 tag');
        $this->get(route('publish.batch', ['batch' => $batch->id, 'show' => 'nonsense']))->assertOk();
    }
}
