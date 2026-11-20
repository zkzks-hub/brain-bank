<?php

namespace App\Http\Controllers\Review;

use App\Chat\Messages;
use App\Http\Controllers\Controller;
use App\Knowledge\Adding;
use App\Knowledge\FamilySummary;
use App\Knowledge\Questions;
use App\Knowledge\Routing;
use App\Models\Addition;
use App\Models\AdditionStatement;
use App\Models\AskedQuestion;
use App\Models\CatalogFamily;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use App\Work\Discussions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Add (S7 part 2, system plan B5, switch R2; docs/KNOWLEDGE.md "Review app,
 * part 2"): write what you know about a family, check how it was split into
 * statements, send the ones you keep for review. The work is
 * App\Knowledge\Adding; the split runs in the background.
 *
 * Who: the company's active people with R2, their own texts only. Everyone
 * else, and anyone else's text, gets "not found".
 */
class AddController extends Controller
{
    /** Seconds between checks while a text is read, and how long the page keeps checking by itself. */
    public const CHECK_SECONDS = 5;

    public const CHECK_FOR_SECONDS = 180;

    public function create(Request $request, int $family): View
    {
        [, $company] = $this->author($request);
        $family = $this->family($company, $family);
        $question = $request->query('question');
        // Started from a comment of theirs in a discussion (docs/WORK.md "Part 3"): the text starts as the comment.
        $comment = Discussions::forAdding($company, $request->user(), $request->query('comment'), $family);
        // Started from a message of theirs in Messages (docs/MESSAGES.md "Part 2"): the text starts as the message.
        $message = $comment ? null : Messages::forAdding($company, $request->user(), $request->query('message'));
        // Opened from a question sent from Ask (docs/ASK.md): the text answers it.
        $asked = $this->asked($company, $family, $request->query('asked'));

        return view('review.add.create', [
            'active' => 'review',
            'company' => $company,
            'family' => $family,
            'products' => Adding::products($family),
            'question' => is_string($question) && Questions::exists($question) ? $question : '',
            'product' => ctype_digit((string) $request->query('product')) ? (int) $request->query('product') : null,
            'comment' => $comment,
            'fromMessage' => $message, // not "message": @error keeps its own $message in a view
            'asked' => $asked,
        ]);
    }

    public function store(Request $request, int $family): RedirectResponse
    {
        [$user, $company] = $this->author($request);
        $family = $this->family($company, $family);
        $data = $request->validate([
            'text' => ['required', 'string', 'max:'.(Adding::TEXT_MAX + 500)],
            'question' => ['nullable', 'string', 'max:32'],
            'product' => ['nullable', 'integer'],
            'comment' => ['nullable', 'integer'],
            'message' => ['nullable', 'integer'],
            'asked' => ['nullable', 'integer'],
        ], ['text.required' => 'Write what you know, in your own words.', 'text.max' => 'The text can have at most '.number_format(Adding::TEXT_MAX).' characters.']);
        $asked = isset($data['asked']) ? AskedQuestion::query()->where('tenant_id', $company->id)->find((int) $data['asked']) : null;
        if (isset($data['asked']) && ! $asked) {
            abort(404);
        }
        $addition = Adding::create($user, $company, $family, isset($data['product']) ? (int) $data['product'] : null,
            ($data['question'] ?? '') === '' ? null : $data['question'], $data['text'], $asked);
        if (isset($data['comment']) && Discussions::forAdding($company, $user, $data['comment'], $family)) {
            Discussions::addedAsKnowledge($company, $user, (int) $data['comment'], $addition->id);
        } elseif (isset($data['message']) && Messages::forAdding($company, $user, (string) $data['message'])) {
            Messages::addedAsKnowledge($company, $user, (int) $data['message'], $addition->id);
        }

        return redirect()->route('review.added.show', $addition);
    }

    public function index(Request $request): View
    {
        [$user, $company] = $this->author($request);
        $texts = FamilySummary::texts($company->id, $user, null, 30);

        return view('review.add.index', [
            'active' => 'review',
            'company' => $company,
            'texts' => $texts,
            'familyNames' => CatalogFamily::query()->where('tenant_id', $company->id)->whereIn('id', $texts->pluck('catalog_family_id')->unique())->pluck('name', 'id'),
        ]);
    }

    public function show(Request $request, int $addition): View
    {
        [$user, $company] = $this->author($request);
        $addition = $this->addition($company, $user, $addition);
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->find($addition->catalog_family_id);
        $statements = in_array($addition->status, ['ready', 'sent', 'discarded'], true)
            ? AdditionStatement::query()->where('tenant_id', $company->id)->where('addition_id', $addition->id)->orderBy('position')->get()
            : collect();
        $siteIds = $statements->pluck('site_id')->push($addition->site_id)->filter()->unique();
        // By site id (an Eloquent collection's only() reads primary keys, so a plain one).
        $products = $family && $siteIds->isNotEmpty() ? collect(Adding::products($family)->all())->only($siteIds->all()) : collect();
        $checking = $addition->busy() && $request->query('wait') !== 'off'
            && $addition->created_at->gt(now()->subSeconds(self::CHECK_FOR_SECONDS));

        return view('review.add.show', [
            'active' => 'review',
            'company' => $company,
            'addition' => $addition,
            'family' => $family,
            'statements' => $statements,
            'products' => $products,
            'reach' => $statements->isNotEmpty() ? $this->reach($company, $user, $statements->where('result', 'kept')->pluck('topic')->unique()->values()->all()) : [],
            'checking' => $checking,
            'checkSeconds' => self::CHECK_SECONDS,
        ]);
    }

    public function send(Request $request, int $addition): RedirectResponse
    {
        [$user, $company] = $this->author($request);
        $addition = $this->addition($company, $user, $addition);
        $data = $request->validate(['keep' => ['nullable', 'array', 'max:'.(Adding::MAX_STATEMENTS + 5)], 'keep.*' => ['integer']]);
        $sent = Adding::send($addition, $user, $company, $data['keep'] ?? []);

        return redirect()->route('review.added.show', $addition)
            ->with('status', $sent === 1 ? 'Sent: 1 card waits for a colleague to review it.' : "Sent: {$sent} cards wait for colleagues to review them.");
    }

    public function discard(Request $request, int $addition): RedirectResponse
    {
        [$user, $company] = $this->author($request);
        $addition = $this->addition($company, $user, $addition);
        $done = Adding::discard($addition, $user, $company);

        return redirect()->route('review.added.show', $addition)
            ->with('status', $done ? 'Discarded. Nothing of this text goes for review.' : 'This text cannot be discarded now.');
    }

    public function again(Request $request, int $addition): RedirectResponse
    {
        [$user, $company] = $this->author($request);
        $addition = $this->addition($company, $user, $addition);
        $done = Adding::again($addition, $user, $company);

        return redirect()->route('review.added.show', $addition)
            ->with('status', $done ? 'It is being read again.' : 'This text is not waiting to be read again.');
    }

    /**
     * Who the statements will reach, by topic: the departments that hold it,
     * every reviewer (nobody holds it), or nobody else yet.
     *
     * @param  list<string>  $topics
     * @return array<string, string>
     */
    private function reach(Tenant $company, User $user, array $topics): array
    {
        $map = Routing::map($company->id)['topics'];
        $sole = Routing::soleHolders($company->id);
        $others = collect(Routing::holderIds($company->id))->reject(fn ($id) => $id === $user->id)->count();
        $out = [];
        foreach ($topics as $topic) {
            $route = $map[$topic] ?? null;
            $out[$topic] = match (true) {
                $others === 0 => 'Nobody else in '.$company->name.' reviews cards yet, so it waits until someone does.',
                ! $route || $route['outside'] => 'Nobody holds '.$topic.', so every reviewer gets it.',
                ($sole[$topic] ?? null) === $user->id => 'You are the only one who holds '.$topic.', so every other reviewer gets it.',
                default => 'Goes to '.($route['departments'] ? implode(', ', $route['departments']) : 'the people who hold '.$topic).', never back to you.',
            };
        }

        return $out;
    }

    /** @return array{0: User, 1: Tenant} */
    private function author(Request $request): array
    {
        $company = Workspace::current()?->tenant;
        abort_unless($company && Adding::canAdd($request->user(), $company), 404);

        return [$request->user(), $company];
    }

    private function family(Tenant $company, int $id): CatalogFamily
    {
        return CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')->findOrFail($id);
    }

    private function addition(Tenant $company, User $user, int $id): Addition
    {
        return Addition::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->findOrFail($id);
    }

    /** A question sent from Ask of this family that still waits for an answer, from the address; else none. */
    private function asked(Tenant $company, CatalogFamily $family, mixed $id): ?AskedQuestion
    {
        return ctype_digit((string) $id) ? AskedQuestion::query()->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)
            ->whereNull('withdrawn_at')->find((int) $id) : null;
    }
}
