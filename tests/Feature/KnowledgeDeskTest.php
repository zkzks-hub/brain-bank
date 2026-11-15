<?php

namespace Tests\Feature;

use App\Catalog\Sources;
use App\Knowledge\Cards;
use App\Knowledge\CrossCheck;
use App\Knowledge\Drafter;
use App\Knowledge\FactDesk;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\Fact;
use App\Models\FactEvent;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The knowledge desk, part 1 (S6, docs/KNOWLEDGE.md "Knowledge desk"): every
 * change in the fact history, decisions (approve, correct, reject, back for
 * review), visibility, the bulk approval of manufacturer specs and its undo,
 * the screens, who may open them, and tenant isolation.
 */
class KnowledgeDeskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tenant_files');
        Http::preventStrayRequests();
    }

    private function family(Tenant $company, array $products, string $slug = 'tags'): CatalogFamily
    {
        $export = CatalogExport::query()->create([
            'tenant_id' => $company->id, 'export_key' => 'key-'.$slug.'-'.$company->id, 'family_slug' => $slug, 'family_name' => ucfirst($slug),
            'status' => 'complete', 'chunks_expected' => 1, 'chunks_received' => 1, 'items_expected' => count($products), 'items_received' => count($products),
            'completed_at' => now(),
        ]);
        foreach ($products as $siteId => [$title, $sku]) {
            CatalogItem::query()->create(['tenant_id' => $company->id, 'catalog_export_id' => $export->id, 'chunk' => 1, 'site_id' => $siteId,
                'kind' => 'product', 'sku' => $sku, 'title' => $title, 'status' => 'publish', 'url' => "http://rfid.local/p/{$siteId}/", 'fields_sha256' => str_repeat('a', 64)]);
        }

        return CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => $slug, 'name' => ucfirst($slug),
            'current_export_id' => $export->id, 'latest_export_id' => $export->id]);
    }

    private function source(Tenant $company, int $siteId, string $kind, string $url): CatalogSource
    {
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => 'site',
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => (string) parse_url($url, PHP_URL_HOST), 'status' => 'waiting']);
        Sources::store($source, "copy of {$url}", 'text/plain', 'site');

        return $source->refresh();
    }

    private function said(CatalogSource $source, string $attribute, string $value, ?string $unit = null, string $kind = 'spec'): Statement
    {
        $reading = Extraction::query()->firstOrCreate(
            ['tenant_id' => $source->tenant_id, 'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id],
            ['site_id' => $source->site_id, 'status' => 'done'],
        );

        return Statement::query()->create([
            'tenant_id' => $source->tenant_id, 'extraction_id' => $reading->id, 'site_id' => $source->site_id,
            'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id, 'part' => 1,
            'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
            'quote' => trim("{$attribute}: {$value} ".($unit ?? '')), 'result' => 'verified', 'match_kind' => 'exact',
        ]);
    }

    private function fact(Tenant $company, int $siteId, string $attributeKey, string $kind = 'spec'): Fact
    {
        return Fact::query()->where('tenant_id', $company->id)->where('site_id', $siteId)->where('attribute_key', $attributeKey)->where('kind', $kind)->firstOrFail();
    }

    /**
     * Product 10: read range (two datasheets disagree: a tie), operating temperature (the datasheet outranks the page),
     * IP rating (datasheet and page agree), weight (datasheet only), frequency (page only), an application (page) and
     * a limit (datasheet). Product 11: chip (manufacturer page only).
     */
    private function catalog(Tenant $company): CatalogFamily
    {
        $family = $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']]);
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/');
        $sheet = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100.pdf');
        $sheet2 = $this->source($company, 10, 'datasheet', 'https://maker.example/mt100-v2.pdf');
        $maker = $this->source($company, 11, 'manufacturer', 'https://maker.example/mt200');
        $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet2, 'Read range', '8', 'm');
        $this->said($sheet, 'Operating temperature', '-40 to 85', '°C');
        $this->said($page, 'Operating temperature', '-20 to 70', '°C');
        $this->said($sheet, 'IP rating', 'IP68');
        $this->said($page, 'IP rating', 'IP68');
        $this->said($sheet, 'Weight', '2.5', 'g');
        $this->said($page, 'Frequency', '902-928', 'MHz');
        $this->said($page, 'Mounting surface', 'metal containers', null, 'application');
        $this->said($sheet, 'Not suitable for', 'autoclave', null, 'limitation');
        $this->said($maker, 'Chip', 'Monza R6');
        CrossCheck::product($company->id, 10);
        CrossCheck::product($company->id, 11);

        return $family;
    }

    /** A member with the platform team's switches (K1 to K4), working in $company. */
    private function deskMember(Tenant $company, ?array $permissions = null): User
    {
        return $this->member($company, ['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()],
            permissions: $permissions ?? ['K1', 'K2', 'K3', 'K4']);
    }

    private function actions(Fact $fact): array
    {
        return FactEvent::query()->where('fact_id', $fact->id)->orderBy('id')->pluck('action')->all();
    }

    // History written by the cross-check

    public function test_the_cross_check_writes_what_it_finds_and_changes_into_each_fact_history(): void
    {
        $company = $this->company();
        $this->family($company, [3 => ['Tag', 'T-3']]);
        $page = $this->source($company, 3, 'page', 'http://rfid.local/p/3/');
        $this->said($page, 'Read range', '5', 'm');
        $this->said($page, 'Chip', 'Monza R6');
        CrossCheck::product($company->id, 3);
        $range = $this->fact($company, 3, 'read range');
        $this->assertSame(['found'], $this->actions($range));
        $this->assertSame(['value' => '5 m', 'agreement' => 'single', 'sources' => 1], FactEvent::query()->where('fact_id', $range->id)->sole()->after);

        // Nothing new: no history line.
        CrossCheck::product($company->id, 3);
        $this->assertSame(['found'], $this->actions($range));

        // The datasheet disagrees: the change is in the history, before and after.
        $sheet = $this->source($company, 3, 'datasheet', 'https://maker.example/3.pdf');
        $this->said($sheet, 'Read range', '6', 'm');
        CrossCheck::product($company->id, 3);
        $event = FactEvent::query()->where('fact_id', $range->id)->where('action', 'sources_changed')->sole();
        $this->assertSame(['value' => '5 m', 'agreement' => 'single', 'sources' => 1], $event->before);
        $this->assertSame(['value' => '6 m', 'agreement' => 'conflict', 'sources' => 2], $event->after);
        $this->assertNull($event->user_id);
        $this->assertSame(['The sources say' => ['5 m', '6 m'], 'Agreement' => ['One source', 'Sources disagree'], 'Sources' => ['1', '2']], $event->differences());

        // A draft no source supports any more goes with its history.
        $chip = $this->fact($company, 3, 'chip');
        Statement::query()->where('attribute', 'Chip')->delete();
        CrossCheck::product($company->id, 3);
        $this->assertNull(Fact::query()->find($chip->id));
        $this->assertSame(0, FactEvent::query()->where('fact_id', $chip->id)->count());
    }

    public function test_a_reviewed_fact_whose_sources_move_waits_for_a_person_again_and_goes_internal(): void
    {
        $company = $this->company();
        $this->family($company, [3 => ['Tag', 'T-3']]);
        $sheet = $this->source($company, 3, 'datasheet', 'https://maker.example/3.pdf');
        $range = $this->said($sheet, 'Read range', '6', 'm');
        $this->said($sheet, 'IP rating', 'IP68');
        $color = $this->said($sheet, 'Colour', 'white');
        CrossCheck::product($company->id, 3);
        Fact::query()->update(['status' => 'approved', 'visibility' => 'public']);
        Fact::query()->where('attribute_key', 'color')->update(['status' => 'rejected', 'visibility' => 'internal']);

        // A second source agrees: more evidence, the decision stands.
        $page = $this->source($company, 3, 'page', 'http://rfid.local/p/3/');
        $this->said($page, 'IP rating', 'IP 68');
        CrossCheck::product($company->id, 3);
        $ip = $this->fact($company, 3, 'ip rating');
        $this->assertSame(['agree', 'approved', 'public'], [$ip->agreement, $ip->status, $ip->visibility]);
        $this->assertSame(['found', 'sources_changed'], $this->actions($ip));

        // The datasheet now says another range: approved and public no more.
        $range->update(['value' => '8']);
        CrossCheck::product($company->id, 3);
        $fact = $this->fact($company, 3, 'read range');
        $this->assertSame(['8 m', 'changed', 'internal'], [$fact->shown(), $fact->status, $fact->visibility]);
        $event = FactEvent::query()->where('fact_id', $fact->id)->where('action', 'sources_changed')->sole();
        $this->assertSame(['approved', 'public'], [$event->before['status'], $event->before['visibility']]);
        $this->assertSame(['changed', 'internal'], [$event->after['status'], $event->after['visibility']]);

        // No source says the colour any more: a rejected fact stays rejected; an approved one waits again.
        $color->delete();
        Statement::query()->where('attribute', 'IP rating')->delete();
        CrossCheck::product($company->id, 3);
        $this->assertSame(['none', 'rejected'], [$this->fact($company, 3, 'color')->agreement, $this->fact($company, 3, 'color')->status]);
        $this->assertSame(['none', 'changed', 'internal'], [$this->fact($company, 3, 'ip rating')->agreement, $this->fact($company, 3, 'ip rating')->status, $this->fact($company, 3, 'ip rating')->visibility]);
        $this->assertSame(['found', 'sources_gone'], $this->actions($this->fact($company, 3, 'color')));
    }

    // Decisions

    public function test_each_decision_is_in_the_history_with_who_why_and_the_values_and_settles_the_review_card(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        Cards::family($family);
        $person = $this->deskMember($company, ['K1']);
        $range = $this->fact($company, 10, 'read range');
        $card = Card::query()->where('fact_id', $range->id)->sole();
        $this->assertSame('open', $card->status);

        $this->actingAs($person)->post(route('knowledge.facts.decide', $range->id), ['action' => 'correct', 'value' => '7', 'unit' => 'm', 'reason' => 'Measured on steel, 2026.'])
            ->assertRedirect(route('knowledge.facts.show', $range->id))->assertSessionHas('status', 'Corrected: Read range is now 7 m.');
        $range->refresh();
        $this->assertSame(['corrected', '7', 'm', '7 m', '6 m', $person->id], [$range->status, $range->own_value, $range->own_unit, $range->current(), $range->shown(), $range->reviewed_by]);
        $event = FactEvent::query()->where('fact_id', $range->id)->where('action', 'corrected')->sole();
        $this->assertSame([$person->id, 'Measured on steel, 2026.'], [$event->user_id, $event->reason]);
        $this->assertSame(['value' => '6 m', 'own' => null, 'status' => 'draft'], $event->before);
        $this->assertSame(['value' => '6 m', 'own' => '7 m', 'status' => 'corrected'], $event->after);
        $this->assertSame(['done', true], [$card->refresh()->status, $card->reviewed_at !== null]);
        $entry = ActivityEntry::query()->where('action', 'knowledge.fact_corrected')->sole();
        $this->assertSame([$company->id, $person->id, $range->id], [$entry->tenant_id, $entry->user_id, $entry->subject_id]);
        $this->assertStringNotContainsString('Measured on steel', json_encode($entry->after), 'the reason stays in the fact history');

        // Approving takes the sources' value back.
        $this->actingAs($person)->post(route('knowledge.facts.decide', $range->id), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', null, '6 m'], [$range->refresh()->status, $range->own_value, $range->current()]);

        // Back for review: the card waits again.
        $this->actingAs($person)->post(route('knowledge.facts.decide', $range->id), ['action' => 'draft'])->assertSessionHasNoErrors();
        $this->assertSame(['draft', null, null], [$range->refresh()->status, $range->reviewed_by, $range->reviewed_at]);
        $this->assertSame(['open', null], [$card->refresh()->status, $card->reviewed_at]);

        $this->actingAs($person)->post(route('knowledge.facts.decide', $range->id), ['action' => 'reject', 'reason' => 'Not this model.'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $range->refresh()->status);
        $this->assertSame(['found', 'corrected', 'approved', 'back_to_draft', 'rejected'], $this->actions($range));
        $this->assertSame(4, ActivityEntry::query()->where('action', 'like', 'knowledge.fact_%')->count());
    }

    public function test_decisions_that_make_no_sense_are_refused_with_a_reason(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $person = $this->deskMember($company, ['K1']);
        $range = $this->fact($company, 10, 'read range');
        $go = fn (array $data) => $this->actingAs($person)->from(route('knowledge.facts.show', $range->id))->post(route('knowledge.facts.decide', $range->id), $data);

        $go(['action' => 'correct', 'value' => '7', 'unit' => 'm'])->assertSessionHasErrors(['reason' => 'Say why, so the next person understands the correction.']);
        $go(['action' => 'correct', 'value' => '', 'reason' => 'x'])->assertSessionHasErrors('value');
        $go(['action' => 'correct', 'value' => '6', 'unit' => 'm', 'reason' => 'same'])->assertSessionHasErrors(['value' => 'That is what the sources say. Approve the fact instead.']);
        $go(['action' => 'reject'])->assertSessionHasErrors(['reason' => 'Say why this is not true for the product.']);
        $go(['action' => 'reject', 'reason' => str_repeat('a', 501)])->assertSessionHasErrors('reason');
        $go(['action' => 'draft'])->assertSessionHasErrors(['reason' => 'Nobody has reviewed this fact yet.']);
        $go(['action' => 'delete'])->assertSessionHasErrors('action');
        $go(['action' => 'approve'])->assertSessionHasNoErrors();
        $go(['action' => 'approve'])->assertSessionHasErrors(['reason' => 'This fact is approved already.']);

        // No source left: it cannot be approved, only corrected or rejected.
        Fact::query()->whereKey($range->id)->update(['agreement' => 'none', 'status' => 'changed']);
        $go(['action' => 'approve'])->assertSessionHasErrors(['reason' => 'No source says this any more. Correct it with the true value, or reject it.']);
        $this->assertSame(['found', 'approved'], $this->actions($range), 'refused decisions write nothing');
    }

    public function test_visibility_public_needs_k3_and_a_decided_fact_and_anyone_who_sees_it_keeps_it_internal(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $editor = $this->deskMember($company, ['K1']);
        $publisher = $this->deskMember($company, ['K3']);
        $ceo = $this->ceo($company);
        $ip = $this->fact($company, 10, 'ip rating');
        $go = fn (User $who, array $data) => $this->actingAs($who)->from(route('knowledge.facts.show', $ip->id))->put(route('knowledge.facts.visibility', $ip->id), $data);

        $go($editor, ['visibility' => 'public', 'reason' => 'On the datasheet.'])->assertNotFound();
        $go($publisher, ['visibility' => 'public', 'reason' => 'On the datasheet.'])->assertSessionHasErrors(['reason' => 'Only an approved or corrected fact can be made public.']);
        FactDesk::decide($ip, $editor, $company, 'approve');
        $go($publisher, ['visibility' => 'public'])->assertSessionHasErrors(['reason' => 'Say why this may be shown to customers.']);
        // Only inside the signed policy (docs/PUBLISHING.md).
        $go($publisher, ['visibility' => 'public', 'reason' => 'On the datasheet.'])->assertSessionHasErrors(['reason' => 'The policy table is not signed yet, so no fact can be made public.']);
        $this->signedPolicy($company, ['spec' => 'internal']);
        $go($publisher, ['visibility' => 'public', 'reason' => 'On the datasheet.'])->assertSessionHasErrors(['reason' => 'The signed policy keeps specification facts internal.']);
        $this->signedPolicy($company);
        $go($publisher, ['visibility' => 'public', 'reason' => 'On the datasheet.'])->assertSessionHasNoErrors();
        $this->assertSame('public', $ip->refresh()->visibility);
        $go($publisher, ['visibility' => 'public', 'reason' => 'again'])->assertSessionHasErrors(['reason' => 'This fact is public already.']);

        // The CEO holds no K switch but can pull it back with one tap.
        $go($ceo, ['visibility' => 'internal'])->assertSessionHasNoErrors();
        $this->assertSame('internal', $ip->refresh()->visibility);
        $events = FactEvent::query()->where('fact_id', $ip->id)->whereIn('action', ['made_public', 'made_internal'])->orderBy('id')->get();
        $this->assertSame([['made_public', $publisher->id, 'On the datasheet.'], ['made_internal', $ceo->id, null]],
            $events->map(fn ($e) => [$e->action, $e->user_id, $e->reason])->all());

        // Rejecting or sending back a public fact makes it internal.
        $go($publisher, ['visibility' => 'public', 'reason' => 'ok'])->assertSessionHasNoErrors();
        FactDesk::decide($ip->refresh(), $editor, $company, 'reject', ['reason' => 'Wrong product.']);
        $this->assertSame(['rejected', 'internal'], [$ip->refresh()->status, $ip->visibility]);
    }

    // Bulk approval

    public function test_bulk_approval_takes_only_manufacturer_specs_nobody_decided_and_writes_one_batch(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $this->catalog($other = $this->company('Other Co'));
        $person = $this->deskMember($company, ['K2']);
        FactDesk::decide($this->fact($company, 10, 'weight'), User::factory()->superAdmin()->create(), $company, 'reject', ['reason' => 'Old datasheet.']);

        // Ticked: a conflict, a page-only claim, a limit and another company's fact are ignored.
        $ticked = [$this->fact($company, 10, 'ip rating')->id, $this->fact($company, 10, 'read range')->id, $this->fact($company, 10, 'frequency')->id,
            $this->fact($company, 10, 'not suitable for', 'limitation')->id, $this->fact($other, 11, 'chip')->id];
        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'ticked', 'ids' => $ticked])
            ->assertRedirect(route('knowledge.facts', ['view' => 'bulk']))->assertSessionHas('status', '1 fact is approved.');
        $this->assertSame('approved', $this->fact($company, 10, 'ip rating')->status);
        foreach ([['read range', 'spec'], ['frequency', 'spec'], ['not suitable for', 'limitation']] as [$key, $kind]) {
            $this->assertSame('draft', $this->fact($company, 10, $key, $kind)->status, $key);
        }
        $this->assertSame('draft', $this->fact($other, 11, 'chip')->status);

        // All, with the family filter: the chip (manufacturer page); the rejected weight stays rejected.
        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'all', 'family' => $family->id])->assertSessionHas('status', '1 fact is approved.');
        $chip = $this->fact($company, 11, 'chip');
        $this->assertSame(['approved', $person->id], [$chip->status, $chip->reviewed_by]);
        $this->assertSame('rejected', $this->fact($company, 10, 'weight')->status);
        $event = FactEvent::query()->where('fact_id', $chip->id)->where('action', 'bulk_approved')->sole();
        $this->assertSame([$person->id, 36], [$event->user_id, strlen($event->batch)]);
        $this->assertSame(2, ActivityEntry::query()->where('action', 'knowledge.facts_bulk_approved')->count());

        // Nothing left: nothing approved, no history line.
        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'all'])
            ->assertSessionHas('status', 'Nothing was approved: none of these facts can be approved in bulk any more.');
        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'ticked'])->assertSessionHasErrors('ids');
        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'ticked', 'ids' => range(1, 201)])->assertSessionHasErrors('ids');
    }

    public function test_a_bulk_approval_can_be_undone_except_for_facts_that_changed_since(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $person = $this->deskMember($company, ['K1', 'K2']);
        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'all']);
        $batch = FactEvent::query()->where('action', 'bulk_approved')->value('batch');
        $ip = $this->fact($company, 10, 'ip rating');
        $weight = $this->fact($company, 10, 'weight');
        $chip = $this->fact($company, 11, 'chip');
        $this->assertSame(['approved', 'approved', 'approved'], [$ip->status, $weight->status, $chip->status]);
        FactDesk::decide($weight, $person, $company, 'correct', ['value' => '2.6', 'unit' => 'g', 'reason' => 'Weighed it.']);

        $this->actingAs($person)->from(route('knowledge.facts'))->post(route('knowledge.facts.undo', $batch))
            ->assertRedirect(route('knowledge.facts'))->assertSessionHas('status', '2 facts are back for review. 1 changed since and was left as it is.');
        $this->assertSame(['draft', 'corrected', 'draft'], [$ip->refresh()->status, $weight->refresh()->status, $chip->refresh()->status]);
        $this->assertSame(['found', 'bulk_approved', 'bulk_undone'], $this->actions($ip));
        $this->assertSame(1, ActivityEntry::query()->where('action', 'knowledge.facts_bulk_undone')->count());

        // Again: nothing left to undo. Unknown and malformed batches are not found.
        $this->actingAs($person)->post(route('knowledge.facts.undo', $batch))->assertSessionHas('status', '0 facts are back for review. 3 changed since and were left as they are.');
        $this->actingAs($person)->post(route('knowledge.facts.undo', '00000000-0000-0000-0000-000000000000'))->assertNotFound();
        $this->actingAs($person)->post(route('knowledge.facts.undo', 'nope'))->assertNotFound();
        $this->actingAs($this->deskMember($company, ['K1']))->post(route('knowledge.facts.undo', $batch))->assertNotFound();
    }

    // What the drafting may use

    public function test_drafting_never_uses_a_rejected_fact_and_uses_corrections_and_settled_conflicts(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $admin = User::factory()->superAdmin()->create();
        $sent = fn () => collect(Drafter::facts($company->id, $family->current_export_id))->pluck('line', 'fact_id');
        $ip = $this->fact($company, 10, 'ip rating');
        $temp = $this->fact($company, 10, 'operating temperature');
        $range = $this->fact($company, 10, 'read range');
        $this->assertArrayHasKey($ip->id, $sent()->all());
        $this->assertArrayNotHasKey($temp->id, $sent()->all(), 'an open conflict is never sent');

        FactDesk::decide($ip, $admin, $company, 'reject', ['reason' => 'Not sealed.']);
        FactDesk::decide($temp, $admin, $company, 'approve');
        FactDesk::decide($range, $admin, $company, 'correct', ['value' => '7', 'unit' => 'm', 'reason' => 'Measured.']);
        $lines = $sent();
        $this->assertArrayNotHasKey($ip->id, $lines->all());
        $this->assertStringContainsString('Operating temperature: -40 to 85 °C', $lines[$temp->id]);
        $this->assertStringContainsString('Read range: 7 m | "Corrected by the company"', $lines[$range->id]);
    }

    // Screens

    public function test_the_facts_screen_lists_filters_and_offers_the_bulk_approval(): void
    {
        $company = $this->company();
        $family = $this->catalog($company);
        $person = $this->deskMember($company);
        FactDesk::decide($this->fact($company, 10, 'frequency'), $person, $company, 'approve');

        $this->actingAs($person)->get(route('knowledge.facts'))->assertOk()
            ->assertSee('To review 7')->assertSee('Approved 1')->assertSee('All 8')
            ->assertSee('Manufacturer specs ready to approve')->assertSee('Read range: 6 m')->assertDontSee('Frequency: 902-928')
            ->assertSee('MT-100 tag');
        $this->actingAs($person)->get(route('knowledge.facts', ['show' => 'approved']))->assertSee('Frequency: 902-928 MHz')->assertDontSee('Read range: 6 m');
        $this->actingAs($person)->get(route('knowledge.facts', ['show' => 'all', 'kind' => 'limitation']))->assertSee('Not suitable for: autoclave')->assertDontSee('IP rating: IP68');
        $this->actingAs($person)->get(route('knowledge.facts', ['show' => 'all', 'agreement' => 'conflict', 'family' => $family->id]))
            ->assertSee('Read range: 6 m')->assertSee('Operating temperature')->assertDontSee('Weight: 2.5 g');
        $this->actingAs($person)->get(route('knowledge.facts', ['view' => 'bulk']))->assertOk()
            ->assertSee('Approve all 3')->assertSee('name="ids[]"', false)->assertSee('Weight: 2.5 g')->assertDontSee('Read range: 6 m');

        // Without K2 there is no bulk approval; nonsense filters are ignored.
        $reader = $this->deskMember($company, ['K1']);
        $this->actingAs($reader)->get(route('knowledge.facts', ['view' => 'bulk', 'family' => 999, 'kind' => 'nope', 'show' => 'x']))->assertOk()
            ->assertDontSee('Manufacturer specs ready to approve')->assertDontSee('name="ids[]"', false)->assertSee('To review 7');
        $this->actingAs($reader)->post(route('knowledge.facts.bulk'), ['scope' => 'all'])->assertNotFound();
    }

    public function test_the_facts_screen_takes_the_same_number_of_queries_whatever_the_page_holds(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $person = $this->deskMember($company);
        $count = function () use ($person) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($person)->get(route('knowledge.facts', ['show' => 'all']))->assertOk();
            DB::disableQueryLog();

            return array_map(fn ($q) => preg_replace(['/\d+/', '/\?(, \?)+/'], ['N', '?'], $q['query']), DB::getQueryLog());
        };
        $count(); // the first request of a session reads the account once
        $few = $count();
        $this->family($company, array_combine(range(100, 139), array_map(fn ($i) => ["Tag {$i}", "T-{$i}"], range(100, 139))), 'more');
        foreach (range(100, 139) as $site) {
            $this->said($this->source($company, $site, 'datasheet', "https://maker.example/{$site}.pdf"), 'Read range', (string) $site, 'cm');
            CrossCheck::product($company->id, $site);
        }
        $this->assertSame($few, $count()); // the same queries: none per fact
    }

    public function test_the_fact_page_shows_sources_quotes_history_and_only_the_allowed_actions(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $range = $this->fact($company, 10, 'read range');
        $editor = $this->deskMember($company, ['K1', 'K2', 'K3']);
        $this->signedPolicy($company);
        FactDesk::decide($range, $editor, $company, 'correct', ['value' => '7', 'unit' => 'm', 'reason' => 'Measured on <b>steel</b>.']);

        $this->actingAs($editor)->get(route('knowledge.facts.show', $range->id))->assertOk()
            ->assertSee('Read range: 7 m')->assertSee('The sources say 6 m.')->assertSee('MT-100 tag')->assertSee('Tags')
            ->assertSee('Read range: 6 m', false)->assertSee('Read range: 8 m', false)->assertSee('maker.example')
            ->assertSee('Corrected')->assertSee('Measured on &lt;b&gt;steel&lt;/b&gt;.', false)->assertSee('Brain Bank')
            ->assertSee('Save the correction')->assertSee('Make public')->assertSee('Send back for review')
            ->assertSee('href="'.url('/knowledge/sources/'), false)->assertDontSee('/platform/companies', false);

        // The CEO sees it all but decides nothing; the internal switch only shows on a public fact.
        $this->actingAs($this->ceo($company))->get(route('knowledge.facts.show', $range->id))->assertOk()
            ->assertSee('Edit facts and sources')->assertDontSee('Save the correction')->assertDontSee('Make public');

        // The Super Admin in the company gets the desk source pages too.
        $this->actingAs(User::factory()->superAdmin()->create())->withSession([Workspace::SESSION_KEY => $company->id])
            ->get(route('knowledge.facts.show', $range->id))->assertOk()->assertSee('href="'.url('/knowledge/sources/'), false);
    }

    public function test_only_people_with_a_knowledge_switch_or_the_ceo_open_the_desk(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $range = $this->fact($company, 10, 'read range');
        $reviewer = $this->member($company, department: 'Sales');
        $this->actingAs($reviewer)->get(route('knowledge.facts'))->assertNotFound();
        $this->actingAs($reviewer)->get(route('knowledge.facts.show', $range->id))->assertNotFound();
        $this->actingAs($reviewer)->get(route('profile'))->assertOk()->assertDontSee(route('knowledge.facts'), false);

        $this->actingAs($this->deskMember($company, ['K5']))->get(route('knowledge.facts'))->assertOk();
        $this->actingAs($this->deskMember($company, ['K3']))->post(route('knowledge.facts.decide', $range->id), ['action' => 'approve'])->assertNotFound();
        $this->actingAs($this->deskMember($company, ['K1']))->get(route('profile'))->assertOk()->assertSee(route('knowledge.facts'), false);

        // The Super Admin must open the company first.
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('knowledge.facts'))->assertNotFound();
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('knowledge.facts'))->assertOk();
        $this->post(route('sign-out'));
        $this->get(route('knowledge.facts'))->assertRedirect(route('login'));
    }

    public function test_companies_never_see_or_change_each_others_facts(): void
    {
        $company = $this->company();
        $this->catalog($company);
        $other = $this->company('Other Co');
        $this->catalog($other);
        $theirs = $this->fact($other, 10, 'read range');
        $person = $this->deskMember($company);

        $this->actingAs($person)->get(route('knowledge.facts.show', $theirs->id))->assertNotFound();
        $this->actingAs($person)->post(route('knowledge.facts.decide', $theirs->id), ['action' => 'approve'])->assertNotFound();
        $this->actingAs($person)->put(route('knowledge.facts.visibility', $theirs->id), ['visibility' => 'internal'])->assertNotFound();
        $this->actingAs($person)->get(route('knowledge.facts', ['show' => 'all']))->assertSee('All 8');
        $this->assertSame('draft', $theirs->refresh()->status);

        $this->actingAs($person)->post(route('knowledge.facts.bulk'), ['scope' => 'all']);
        $batch = FactEvent::query()->where('tenant_id', $company->id)->where('action', 'bulk_approved')->value('batch');
        $this->actingAs($this->deskMember($other))->post(route('knowledge.facts.undo', $batch))->assertNotFound();
        $this->assertSame(0, Fact::query()->where('tenant_id', $other->id)->where('status', '!=', 'draft')->count());
    }

    public function test_decisions_are_refused_when_the_fact_belongs_to_another_company(): void
    {
        $company = $this->company();
        $other = $this->company('Other Co');
        $this->catalog($other);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        FactDesk::decide($this->fact($other, 10, 'read range'), User::factory()->superAdmin()->create(), $company, 'approve');
    }
}
