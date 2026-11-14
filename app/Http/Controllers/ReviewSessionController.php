<?php

namespace App\Http\Controllers;

use App\Prototype\SampleData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Review card session on a phone (B4), as a clickable prototype for the
 * Super Admin. It uses the sample cards and keeps the decisions in the session
 * only, so undo and the end-of-session summary work. Nothing is stored.
 * The real session (S4) keeps these routes and the same form fields.
 */
class ReviewSessionController extends Controller
{
    private const KEY = 'review_prototype';

    private const SECONDS_PER_CARD = 45;

    public const ACTIONS = ['approve', 'correct', 'skip', 'forward', 'internal'];

    public function show(Request $request): View
    {
        $this->superAdminOnly($request);

        $cards = SampleData::cards();
        $decisions = $request->session()->get(self::KEY, []);
        $undecided = array_values(array_diff(array_keys($cards), array_keys($decisions)));
        $number = (int) $request->query('card', 0);

        if ($undecided === []) {
            return view('review.summary', $this->tally($decisions) + ['count' => count($cards)]);
        }

        if (! isset($cards[$number]) || isset($decisions[$number])) {
            $number = $undecided[0];
        }

        $step = in_array($request->query('step'), ['correct', 'forward', 'internal'], true) ? $request->query('step') : null;
        $left = count($undecided);

        return view('review.session', [
            'number' => $number,
            'card' => $cards[$number],
            'count' => count($cards),
            'done' => count($decisions),
            'minutesLeft' => (int) ceil($left * self::SECONDS_PER_CARD / 60),
            'points' => $this->tally($decisions)['points'],
            'step' => $step,
            'last' => $request->session()->get('review_last'),
            'forwardTargets' => SampleData::forwardTargets(),
            'internalReasons' => SampleData::internalReasons(),
        ]);
    }

    public function decide(Request $request, int $card): RedirectResponse
    {
        $this->superAdminOnly($request);
        abort_unless(isset(SampleData::cards()[$card]), 404);

        $data = $request->validate([
            'action' => ['required', Rule::in(self::ACTIONS)],
            'statement' => ['exclude_unless:action,correct', 'required', 'string', 'max:2000'],
            'why' => ['exclude_unless:action,correct', 'nullable', 'string', 'max:2000'],
            'to' => ['exclude_unless:action,forward', 'required', Rule::in(array_keys(SampleData::forwardTargets()))],
            'reason' => ['exclude_unless:action,internal', 'required', Rule::in(array_keys(SampleData::internalReasons()))],
        ]);

        $request->session()->put(self::KEY.'.'.$card, $data['action']);

        return redirect()->route('review', ['card' => $card + 1])->with('review_last', [
            'card' => $card,
            'action' => $data['action'],
            'to' => isset($data['to']) ? SampleData::forwardTargets()[$data['to']] : null,
        ]);
    }

    public function undo(Request $request, int $card): RedirectResponse
    {
        $this->superAdminOnly($request);
        $request->session()->forget(self::KEY.'.'.$card);

        return redirect()->route('review', ['card' => $card]);
    }

    public function restart(Request $request): RedirectResponse
    {
        $this->superAdminOnly($request);
        $request->session()->forget(self::KEY);

        return redirect()->route('review');
    }

    /** Counts per action. Points follow section 15 of the plan: 1 per approval now, 10 per correction once accepted. */
    private function tally(array $decisions): array
    {
        $counts = array_fill_keys(self::ACTIONS, 0);
        foreach ($decisions as $action) {
            $counts[$action]++;
        }

        return ['counts' => $counts, 'points' => $counts['approve'], 'pending' => $counts['correct'] * 10];
    }

    private function superAdminOnly(Request $request): void
    {
        abort_unless($request->user()->is_super_admin, 404);
    }
}
