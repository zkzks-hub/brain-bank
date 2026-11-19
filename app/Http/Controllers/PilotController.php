<?php

namespace App\Http\Controllers;

use App\Models\CatalogFamily;
use App\Models\Pilot;
use App\Models\Tenant;
use App\Pilot\Decisions;
use App\Pilot\Feedback;
use App\Pilot\Pilots;
use App\Pilot\Readiness;
use App\Pilot\Results;
use App\Pilot\Targets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The pilot (S12, system plan section 17; docs/PILOT.md): plan a trial of the
 * review work on one family with a few people, check it is ready, and follow
 * its results against the targets.
 *
 * Who: the company's CEOs and the Super Admin inside the company; everyone
 * else gets "not found".
 */
class PilotController extends Controller
{
    public const PER_PAGE = 20;

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $pilots = Pilot::query()->where('tenant_id', $company->id)->with('family:id,name')->withCount('people')
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return view('pilot.index', ['active' => 'pilot', 'company' => $company, 'pilots' => $pilots, 'open' => Pilots::open($company)]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $company = $this->desk($request);
        if ($open = Pilots::open($company)) {
            return redirect()->route('pilot.show', $open->id)->with('warning', 'This company already has a planned or running pilot. End or cancel it before planning another.');
        }

        $data = $this->formData($company, null);
        // "Plan the next pilot" after an extend decision: the same family, people and targets.
        $from = $request->integer('from') > 0 ? Pilot::query()->where('tenant_id', $company->id)->find($request->integer('from')) : null;
        if ($from) {
            $data['chosen'] = array_values(array_intersect($from->people()->pluck('users.id')->map(fn ($id) => (int) $id)->all(), $data['candidates']->keys()->all()));
            $data['targets'] = Targets::clean($from->targets);
            $data['fromFamily'] = (int) $from->catalog_family_id;
        }

        return view('pilot.form', $data);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        $data = $this->validated($request, true);
        $pilot = Pilots::plan($company, $request->user(), $data);

        return redirect()->route('pilot.show', $pilot->id)->with('status', 'Pilot planned. Check the list below so it is ready on its first day.');
    }

    public function show(Request $request, int $pilot): View
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        $results = Results::for($record);

        return view('pilot.show', [
            'active' => 'pilot', 'company' => $company, 'pilot' => $record, 'results' => $results,
            'readiness' => in_array($results['state'], Pilot::OPEN, true) ? Readiness::for($record, $company) : null,
            'feedback' => Feedback::summary($record), 'feedbackStatus' => Feedback::status($record),
            'canPlanNext' => Pilots::open($company) === null,
        ]);
    }

    /** The report, for paper: the plan, the decision, the results and the feedback. */
    public function report(Request $request, int $pilot): View|RedirectResponse
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        $record->loadMissing('creator:id,name', 'decider:id,name', 'people:id,name');
        $results = Results::for($record);
        if (! in_array($results['state'], ['running', 'ended'], true)) {
            return redirect()->route('pilot.show', $record->id)->with('warning', 'A report is made once the pilot has started.');
        }

        return view('pilot.report', [
            'company' => $company, 'pilot' => $record, 'results' => $results, 'forceTheme' => 'light',
            'feedback' => Feedback::summary($record), 'feedbackStatus' => Feedback::status($record),
            'printedAt' => CarbonImmutable::now($record->timezone),
        ]);
    }

    /** Go, extend or no-go, with the reason (App\Pilot\Decisions). */
    public function decide(Request $request, int $pilot): RedirectResponse
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(array_keys(Decisions::DECISIONS))],
            'reason' => ['required', 'string', 'min:'.Decisions::REASON_MIN, 'max:'.Decisions::REASON_MAX],
        ], [
            'decision.*' => 'Choose go, extend or no-go.',
            'reason.*' => 'Write the reason in '.Decisions::REASON_MIN.' to '.number_format(Decisions::REASON_MAX).' characters.',
        ]);
        $changed = Decisions::decide($record, $company, $request->user(), $data['decision'], $data['reason']);

        return redirect()->route('pilot.show', $record->id)->with('status', $changed ? 'Decision saved. It is in the activity log, and the pilot\'s people are told.' : 'Nothing changed.');
    }

    /** The pilot as one of its people sees it, with the feedback form at the end. */
    public function feedback(Request $request, int $pilot): View
    {
        [$company, $record] = $this->mine($request, $pilot);

        return view('pilot.feedback', [
            'active' => 'review', 'company' => $company, 'pilot' => $record, 'state' => $record->state(),
            'status' => Feedback::status($record), 'opensOn' => Feedback::opensOn($record), 'mine' => Feedback::of($record, $request->user()),
        ]);
    }

    public function saveFeedback(Request $request, int $pilot): RedirectResponse
    {
        [$company, $record] = $this->mine($request, $pilot);
        $rules = ['note' => ['nullable', 'string', 'max:'.Feedback::NOTE_MAX]];
        $messages = ['note.*' => 'Keep the note to '.number_format(Feedback::NOTE_MAX).' characters.'];
        foreach (Feedback::QUESTIONS as $key => [$question, $answers]) {
            $rules[$key] = ['required', 'string', Rule::in(array_keys($answers))];
            $messages[$key.'.*'] = 'Choose one answer.';
        }
        $data = $request->validate($rules, $messages);
        $changed = Feedback::give($record, $company, $request->user(), $data);

        return redirect()->route('pilot.feedback', $record->id)->with('status', $changed ? 'Thank you. Your answers are saved.' : 'Nothing changed.');
    }

    public function edit(Request $request, int $pilot): View|RedirectResponse
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        if (! $record->isOpen()) {
            return redirect()->route('pilot.show', $record->id)->with('warning', 'This pilot has ended, so it can no longer be changed.');
        }

        return view('pilot.form', $this->formData($company, $record));
    }

    public function update(Request $request, int $pilot): RedirectResponse
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        $data = $this->validated($request, false);
        $changed = Pilots::change($record, $company, $request->user(), $data);

        return redirect()->route('pilot.show', $record->id)->with('status', $changed ? 'Pilot changed.' : 'Nothing changed.');
    }

    public function end(Request $request, int $pilot): RedirectResponse
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        Pilots::end($record, $company, $request->user());

        return redirect()->route('pilot.show', $record->id)->with('status', 'Pilot ended. The results below count up to now.');
    }

    public function cancel(Request $request, int $pilot): RedirectResponse
    {
        $company = $this->desk($request);
        $record = $this->find($company, $pilot);
        Pilots::cancel($record, $company, $request->user());

        return redirect()->route('pilot')->with('status', 'Pilot cancelled.');
    }

    /** @return array<string, mixed> */
    private function formData(Tenant $company, ?Pilot $pilot): array
    {
        $chosen = $pilot ? $pilot->people()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : [];
        $today = CarbonImmutable::now($pilot?->timezone ?? Pilots::timezone())->startOfDay();

        return [
            'active' => 'pilot', 'company' => $company, 'pilot' => $pilot,
            'families' => CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->limit(500)->get(['id', 'name', 'current_export_id']),
            'candidates' => Pilots::candidates($company), 'chosen' => $chosen, 'today' => $today,
            'targets' => $pilot ? Targets::clean($pilot->targets) : Targets::defaults(),
            'startLocked' => $pilot !== null && $pilot->state() !== 'planned',
            'zone' => $pilot?->timezone ?? Pilots::timezone(),
            'fromFamily' => null,
        ];
    }

    /** @return array{family: int, people: list<int>, starts_on: ?string, days: int, targets: array<string, int>, note: ?string} */
    private function validated(Request $request, bool $planning): array
    {
        $rules = [
            'people' => ['required', 'array', 'min:1', 'max:'.Pilots::MAX_PEOPLE],
            'people.*' => ['integer', 'min:1'],
            'starts_on' => [$planning ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'days' => ['required', 'integer', 'min:'.Pilots::MIN_DAYS, 'max:'.Pilots::MAX_DAYS],
            'note' => ['nullable', 'string', 'max:500'],
        ];
        $messages = [
            'people.required' => 'Choose one to '.Pilots::MAX_PEOPLE.' people.', 'people.min' => 'Choose one to '.Pilots::MAX_PEOPLE.' people.',
            'people.max' => 'Choose one to '.Pilots::MAX_PEOPLE.' people.', 'people.*' => 'Choose people from the list.',
            'starts_on.*' => 'Enter the first day as a date.',
            'days.*' => 'Enter a length of '.Pilots::MIN_DAYS.' to '.Pilots::MAX_DAYS.' days.',
            'note.*' => 'Keep the note to 500 characters.',
        ];
        if ($planning) {
            $rules['family'] = ['required', 'integer', 'min:1'];
            $messages['family.*'] = 'Choose the family the pilot reviews.';
        }
        foreach (Targets::DEFAULTS as $key => [$default, $min, $max, $label, $unit]) {
            $rules['targets.'.$key] = ['required', 'integer', 'min:'.$min, 'max:'.$max];
            $messages['targets.'.$key.'.*'] = "{$label}: enter a whole number from {$min} to {$max}.";
        }
        $data = $request->validate($rules, $messages);

        return [
            'family' => (int) ($data['family'] ?? 0),
            'people' => array_map('intval', $data['people']),
            'starts_on' => $data['starts_on'] ?? null,
            'days' => (int) $data['days'],
            'targets' => array_map('intval', $data['targets']),
            'note' => $data['note'] ?? null,
        ];
    }

    private function find(Tenant $company, int $id): Pilot
    {
        $pilot = Pilot::query()->where('tenant_id', $company->id)->with('family:id,tenant_id,name,current_export_id')->find($id);
        abort_unless($pilot, 404);

        return $pilot;
    }

    /**
     * A pilot the signed-in person takes part in, in the company they work in now; anyone else gets "not found".
     *
     * @return array{0: Tenant, 1: Pilot}
     */
    private function mine(Request $request, int $id): array
    {
        $company = $this->company();
        abort_unless($company !== null, 404);
        $pilot = $this->find($company, $id);
        abort_unless(Feedback::takesPart($pilot, $request->user()), 404);

        return [$company, $pilot];
    }

    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Pilots::canSee($request->user(), $company), 404);

        return $company;
    }
}
