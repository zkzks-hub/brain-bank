<?php

namespace App\Http\Controllers;

use App\Models\CatalogFamily;
use App\Models\Pilot;
use App\Models\Tenant;
use App\Pilot\Pilots;
use App\Pilot\Readiness;
use App\Pilot\Results;
use App\Pilot\Targets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return view('pilot.form', $this->formData($company, null));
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
        ]);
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
        $today = \Carbon\CarbonImmutable::now($pilot?->timezone ?? Pilots::timezone())->startOfDay();

        return [
            'active' => 'pilot', 'company' => $company, 'pilot' => $pilot,
            'families' => CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->limit(500)->get(['id', 'name', 'current_export_id']),
            'candidates' => Pilots::candidates($company), 'chosen' => $chosen, 'today' => $today,
            'targets' => $pilot ? Targets::clean($pilot->targets) : Targets::defaults(),
            'startLocked' => $pilot !== null && $pilot->state() !== 'planned',
            'zone' => $pilot?->timezone ?? Pilots::timezone(),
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

    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Pilots::canSee($request->user(), $company), 404);

        return $company;
    }
}
