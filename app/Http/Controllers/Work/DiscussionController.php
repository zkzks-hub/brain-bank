<?php

namespace App\Http\Controllers\Work;

use App\Http\Controllers\Controller;
use App\Knowledge\Adding;
use App\Knowledge\FactDesk;
use App\Knowledge\Review;
use App\Models\Card;
use App\Models\Comment;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Tenant;
use App\Work\Discussions;
use App\Work\Tasks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Discussion (B10, system plan 14.1; docs/WORK.md "Part 3"): the comment
 * thread of a review card, a fact or a gap, with mentions. The rules are
 * App\Work\Discussions.
 *
 * - /discussions/{card|fact|gap}/{id}: what it is about, the comments (newest
 *   page, oldest first on it; earlier ones behind a link), and the form.
 * - Who: whoever sees the object (Discussions::canSee). Everyone else, another
 *   company's object, and an object that is gone get "not found".
 */
class DiscussionController extends Controller
{
    public function show(Request $request, string $type, int $id): View|RedirectResponse
    {
        [$company, $subject] = $this->thread($request, $type, $id);
        if (Discussions::about($subject) !== $subject) {
            $fact = Discussions::about($subject);

            return redirect()->route('discussions.show', [Discussions::typeOf($fact), $fact->getKey()]);
        }
        $user = $request->user();
        $before = ctype_digit((string) $request->query('before')) ? (int) $request->query('before') : null;
        $page = Discussions::page($subject, $before);
        $families = Discussions::families($company, $subject);

        return view('work.discussion', [
            'active' => $this->active($type),
            'company' => $company,
            'type' => $type,
            'subject' => $subject,
            'label' => Discussions::label($subject),
            'title' => Discussions::title($subject),
            'families' => $families,
            'open' => $this->open($request, $company, $subject),
            'comments' => $page['comments'],
            'earlier' => $page['earlier'],
            'paged' => $before !== null,
            'people' => Discussions::people($company, $subject)->except($user->id),
            'canAdd' => Adding::canAdd($user, $company) && $families->isNotEmpty(),
            'addContext' => Discussions::addContext($subject),
            'canModerate' => $user->managesPeopleIn($company),
        ]);
    }

    public function store(Request $request, string $type, int $id): RedirectResponse
    {
        [$company, $subject] = $this->thread($request, $type, $id);
        $subject = Discussions::about($subject);
        abort_unless(Discussions::canSee($request->user(), $company, $subject), 404);
        [$type, $id] = [Discussions::typeOf($subject), (int) $subject->getKey()];
        $data = $request->validate([
            'body' => ['required', 'string', 'max:'.(Discussions::BODY_MAX + 500)],
            'mention' => ['nullable', 'array', 'max:'.(Discussions::MENTIONS_MAX + 5)],
            'mention.*' => ['integer'],
        ], [
            'body.required' => 'Write your comment.',
            'body.max' => 'A comment can have at most '.number_format(Discussions::BODY_MAX).' characters.',
            'mention.max' => 'A comment can tell at most '.Discussions::MENTIONS_MAX.' people.',
            'mention.*' => 'Choose people from the list.',
        ]);
        $comment = Discussions::comment($company, $request->user(), $subject, $data['body'], $data['mention'] ?? []);
        $told = $comment->mentioned()->count();

        return redirect()->to(route('discussions.show', [$type, $id]).'#comment-'.$comment->id)
            ->with('status', $told === 0 ? 'Comment added.' : ($told === 1 ? 'Comment added. 1 person is told.' : "Comment added. {$told} people are told."));
    }

    public function remove(Request $request, int $comment): RedirectResponse
    {
        $company = $this->company();
        $row = Comment::query()->where('tenant_id', $company->id)->findOrFail($comment);
        $subject = Discussions::subject($company, $row->subject_type, (int) $row->subject_id);
        abort_unless($subject && Discussions::canSee($request->user(), $company, $subject), 404);
        $status = Discussions::remove($company, $request->user(), $row->id);

        return redirect()->to(route('discussions.show', [$row->subject_type, $row->subject_id]).'#comment-'.$row->id)->with('status', $status);
    }

    /** The company and the object, for someone who sees its thread; else "not found". */
    private function thread(Request $request, string $type, int $id): array
    {
        $company = $this->company();
        $subject = Discussions::subject($company, $type, $id);
        abort_unless($subject && Discussions::canSee($request->user(), $company, $subject), 404);

        return [$company, $subject];
    }

    /** The side menu item that stays lit. */
    private function active(string $type): string
    {
        return $type === 'fact' ? 'facts' : 'review';
    }

    /**
     * Where the reader works on the object, when they may open it: its live
     * task, the fact on the knowledge desk, their added text, the gaps.
     *
     * @return ?array{0: string, 1: string} [address, words]
     */
    private function open(Request $request, Tenant $company, Model $subject): ?array
    {
        $user = $request->user();
        $task = Discussions::liveTask($company, $subject);
        if ($task && Tasks::canSee($task, $user, $company)) {
            return [route('tasks.show', $task), 'Open the task'];
        }
        $desk = FactDesk::canSee($user, $company);
        if ($subject instanceof Fact) {
            return $desk ? [route('knowledge.facts.show', $subject), 'Open the fact'] : null;
        }
        if ($subject instanceof Gap) {
            return $desk ? [route('knowledge.gaps', ['family' => $subject->catalog_family_id]), 'Open the gaps of the family'] : null;
        }
        /** @var Card $subject */
        if ($subject->kind === 'added' && (int) $subject->added_by === $user->id && $subject->addition_id) {
            return [route('review.added.show', $subject->addition_id), 'Open your text'];
        }
        if ($subject->fact_id && $desk) {
            return [route('knowledge.facts.show', $subject->fact_id), 'Open the fact'];
        }
        if (Review::canOpen($user, $company)) {
            return [route('review.families.show', $subject->catalog_family_id), 'Open the family'];
        }

        return null;
    }
}
