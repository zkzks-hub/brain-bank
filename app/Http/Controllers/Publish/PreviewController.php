<?php

namespace App\Http\Controllers\Publish;

use App\Http\Controllers\Controller;
use App\Knowledge\FactDesk;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\Statement;
use App\Models\Tenant;
use App\Publishing\Batches;
use App\Publishing\Preview;
use App\Publishing\PublicCopy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The public preview (CEO desk, system plan 6.2; docs/DESK.md): what the
 * public advisor may say, from the public copy itself, searchable by product,
 * code, attribute or value, by kind and by family; and one tap to keep a fact
 * internal, which takes it out of the public copy at once.
 *
 * Who: as Publish (Batches::canSee: the Super Admin, CEOs, K3, K4, K5).
 * Keeping a fact internal is open to everyone who sees it (system plan 5.4);
 * making it public again stays K3's, on the fact's page, and goes out with
 * the next signed batch. Everyone else gets "not found".
 */
class PreviewController extends Controller
{
    /** Kept in the fact's history as the reason. */
    public const REASON = 'Kept internal from the public preview.';

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->get(['id', 'name']);
        $filter = $this->filter($request, $families);
        $familyName = $filter['family'] ? $families->firstWhere('id', $filter['family'])?->name : null;

        // The public database may be out of reach: the page still opens and says so.
        $products = null;
        $facts = collect();
        $stats = null;
        try {
            $stats = PublicCopy::stats($company->id) ?? false;
            $products = Preview::products($company->id, $filter['q'], $filter['kind'], $familyName)
                ->cursorPaginate(Preview::PER_PAGE)->withQueryString();
            $facts = Preview::facts($company->id, collect($products->items())->pluck('site_id')->map(fn ($id) => (int) $id)->all(), $filter['kind']);
        } catch (Throwable $e) {
            report($e);
            $products = null;
        }

        return view('publish.preview', [
            'active' => 'publish',
            'company' => $company,
            'filter' => $filter,
            'families' => $families,
            'products' => $products,
            'facts' => $facts,
            'stats' => $stats,
        ]);
    }

    /** One tap: keep this public fact internal. It leaves the public copy at once. */
    public function keepInternal(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        $data = $request->validate(['fact' => ['required', 'integer', 'min:1']]);
        $back = redirect()->route('publish.preview', $this->keep($request));
        $id = (int) $data['fact'];

        try {
            $row = Preview::row($company->id, $id);
        } catch (Throwable $e) {
            report($e);

            return $back->withErrors(['fact' => 'The public database cannot be reached right now. Try again in a moment.']);
        }
        if (! $row) {
            return $back->with('status', 'That fact is not in the public copy any more.');
        }
        $label = $this->label($company, $row);
        $fact = Fact::query()->where('tenant_id', $company->id)->find($id);

        if ($fact && $fact->visibility === 'public' && $fact->held_internal_at === null) {
            try {
                FactDesk::visibility($fact, $request->user(), $company, 'internal', self::REASON);
            } catch (ValidationException $e) {
                return $back->withErrors(['fact' => collect($e->errors())->flatten()->first() ?? 'This fact could not be kept internal.']);
            }
        } else {
            // Internal, held or gone already: the withdrawal has not run yet. Run it now.
            PublicCopy::recheck($company->id, [$id]);
        }

        $gone = rescue(fn () => Preview::row($company->id, $id) === null, false);

        return $back->with('status', $gone
            ? "{$label} is internal now and left the public copy. To show it again, a person who makes facts public does so on the fact's page; it goes out with the next signed batch."
            : "{$label} is internal now. It leaves the public copy within moments, once the publish in progress ends.");
    }

    /** The company, for someone who may open Publish. */
    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Batches::canSee($request->user(), $company), 404);

        return $company;
    }

    /** @return array{q: string, kind: ?string, family: ?int} */
    private function filter(Request $request, Collection $families): array
    {
        $q = $request->query('q');
        $q = is_string($q) ? trim(mb_substr(trim($q), 0, Preview::MAX_QUERY)) : '';
        $kind = $request->query('kind');
        $family = $request->query('family');
        $family = is_string($family) && ctype_digit($family) ? (int) $family : null;

        return [
            'q' => $q,
            'kind' => is_string($kind) && array_key_exists($kind, Statement::KINDS) ? $kind : null,
            'family' => $family !== null && $families->contains('id', $family) ? $family : null,
        ];
    }

    /** Back to the same search and page after a tap: only known, bounded values. */
    private function keep(Request $request): array
    {
        $q = $request->input('q');
        $kind = $request->input('kind');
        $family = $request->input('family');
        $cursor = $request->input('cursor');

        return array_filter([
            'q' => is_string($q) ? mb_substr(trim($q), 0, Preview::MAX_QUERY) : null,
            'kind' => is_string($kind) && array_key_exists($kind, Statement::KINDS) ? $kind : null,
            'family' => is_string($family) && ctype_digit($family) ? $family : null,
            'cursor' => is_string($cursor) && preg_match('/^[A-Za-z0-9_\-=]{1,512}$/', $cursor) ? $cursor : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** "Read range" of MT-100 tag, for the message. */
    private function label(Tenant $company, object $row): string
    {
        $title = rescue(fn () => Preview::title($company->id, (int) $row->site_id), null, false);

        return '"'.$row->attribute.'"'.($title ? ' of '.$title : '');
    }
}
