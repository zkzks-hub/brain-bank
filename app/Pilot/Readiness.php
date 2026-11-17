<?php

namespace App\Pilot;

use App\Ai\Router;
use App\Ai\Tasks;
use App\Knowledge\Queue;
use App\Models\Card;
use App\Models\Membership;
use App\Models\Pilot;
use App\Models\Tenant;

/**
 * What must be in place for a pilot's people to do real work on its family
 * (docs/PILOT.md "Before it starts"). Nothing here blocks planning: each item
 * says what is missing and where it is fixed. Shown while the pilot is
 * planned or running.
 */
final class Readiness
{
    /** The AI tasks a reviewer's own actions start during a pilot: correct a card, add what they know, test. */
    public const TASKS = ['restate_correction', 'split_added_text', 'test_answer'];

    /**
     * @return list<array{key: string, ok: bool, label: string, detail: string}>
     */
    public static function for(Pilot $pilot, Tenant $company): array
    {
        $family = $pilot->family;
        $counts = Results::family($pilot);
        $people = $pilot->people()->get(['users.id', 'users.name', 'users.last_sign_in_at']);
        $memberships = Membership::query()->where('tenant_id', $company->id)->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id');
        $reviewers = Queue::reviewers($company->id);
        $items = [];

        $items[] = ['key' => 'products', 'ok' => $counts['has_export'] && $counts['products'] > 0, 'label' => 'The family\'s products are in Brain Bank',
            'detail' => $counts['has_export'] && $counts['products'] > 0
                ? number_format($counts['products']).' '.str('product')->plural($counts['products']).' from the site\'s latest export.'
                : 'Send the family from the site\'s Brain Bank connector (press Send next to the family).'];

        $items[] = ['key' => 'facts', 'ok' => $counts['facts'] > 0, 'label' => 'Facts are built from the sources',
            'detail' => $counts['facts'] > 0
                ? number_format($counts['facts']).' '.str('fact')->plural($counts['facts']).', '.number_format($counts['conflicts']).' with sources that disagree.'
                : 'Check the family and read its sources on the Families screen; facts are built from what the sources say.'];

        $items[] = ['key' => 'cards', 'ok' => $counts['waiting'] > 0, 'label' => 'Cards are waiting for review',
            'detail' => $counts['waiting'] > 0
                ? number_format($counts['waiting']).' '.str('card')->plural($counts['waiting']).' in the family\'s queue.'
                : 'No card of the family waits for a person. Cards are made once the facts are built and the answers drafted.'];

        $notIn = $people->filter(fn ($p) => ! ($memberships[$p->id] ?? null) || $memberships[$p->id]->status !== 'active' || ! $memberships[$p->id]->allows('R1'));
        $items[] = ['key' => 'review', 'ok' => $people->isNotEmpty() && $notIn->isEmpty(), 'label' => 'Everyone may review cards',
            'detail' => match (true) {
                $people->isEmpty() => 'Nobody is in the pilot.',
                $notIn->isEmpty() => 'Every person is an active member who may review cards.',
                default => $notIn->pluck('name')->implode(', ').': not an active member who may review cards (R1). Change it on People.',
            }];

        $never = $people->filter(fn ($p) => $p->last_sign_in_at === null);
        $items[] = ['key' => 'signed_in', 'ok' => $people->isNotEmpty() && $never->isEmpty(), 'label' => 'Everyone has signed in',
            'detail' => $never->isEmpty() ? 'Every person has signed in at least once.'
                : $never->pluck('name')->implode(', ').': not signed in yet. An invitation may still be waiting.'];

        // Cards of topics no pilot person holds would wait for someone outside the pilot.
        $held = $people->flatMap(fn ($p) => $reviewers[(int) $p->id]['topics'] ?? [])->unique()->all();
        $topics = Card::query()->where('tenant_id', $company->id)->where('catalog_family_id', $pilot->catalog_family_id)->waiting()
            ->whereNull('assignee_id')->toBase()->selectRaw('topic, count(*) as n')->groupBy('topic')->pluck('n', 'topic');
        $outside = $topics->except($held);
        $items[] = ['key' => 'topics', 'ok' => $outside->isEmpty(), 'label' => 'The pilot\'s people hold the family\'s topics',
            'detail' => $outside->isEmpty() ? 'Every waiting card is in a topic one of them holds.'
                : number_format($outside->sum()).' waiting '.str('card')->plural($outside->sum()).' in '.$outside->keys()->sort()->implode(', ')
                    .', which nobody in the pilot holds. Add the topic on People, or give the cards to someone in the Queue.'];

        $router = app(Router::class);
        $missing = collect(self::TASKS)->filter(fn (string $task) => $router->candidates($task, $company, Tasks::internal($task))[0] === [])
            ->map(fn (string $task) => '"'.Tasks::get($task)['label'].'"');
        $items[] = ['key' => 'ai', 'ok' => $missing->isEmpty(), 'label' => 'A model takes the tasks reviewers start',
            'detail' => $missing->isEmpty() ? 'Correcting a card, adding knowledge and testing each have a model this company may use.'
                : $missing->implode(', ').': no model this company may use. The Super Admin routes them under AI > Task routing.'];

        return $items;
    }
}
