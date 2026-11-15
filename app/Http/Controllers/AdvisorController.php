<?php

namespace App\Http\Controllers;

use App\Advisor\Advisor;
use App\Advisor\Gates;
use App\Advisor\Records;
use App\Advisor\Settings;
use App\Knowledge\FactDesk;
use App\Models\AdvisorConversation;
use App\Models\AdvisorMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\PublicCopy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * The website advisor in the back office (system plan A14, docs/ADVISOR.md):
 * today's use against the limits, the last 30 days, conversations, the
 * questions the public copy could not answer, and the settings.
 *
 * Who: the Super Admin, the company's CEOs and people with M3. Settings:
 * CEOs and the Super Admin. Everyone else gets "not found". Every page still
 * opens, and says so, when the public database cannot be reached.
 */
class AdvisorController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $company = $this->desk($request);
        $ref = $request->query('ref');
        $refMissing = null;
        if (is_string($ref) && trim($ref) !== '') {
            // "Find a reference": the W-number in an enquiry brief.
            $id = Advisor::fromRef(mb_substr($ref, 0, 30));
            $found = $id !== null && rescue(fn () => AdvisorConversation::query()->where('tenant_id', $company->id)->whereKey($id)->exists(), false, false);
            if ($found) {
                return redirect()->route('advisor.show', $id);
            }
            $refMissing = mb_substr(trim($ref), 0, 30);
        }
        $filter = $request->query('show');
        $filter = is_string($filter) && array_key_exists($filter, Records::FILTERS) ? $filter : 'all';

        $numbers = $settings = $conversations = null;
        $first = [];
        try {
            $settings = Settings::for($company->id);
            $numbers = Records::numbers($company->id);
            $conversations = Records::conversations($company->id, $filter)->cursorPaginate(Records::PER_PAGE)->withQueryString();
            $first = Records::firstQuestions($company->id, collect($conversations->items())->pluck('id')->all());
        } catch (Throwable $e) {
            report($e);
            $conversations = null;
        }

        return view('advisor.index', [
            'active' => 'advisor', 'company' => $company, 'filter' => $filter, 'settings' => $settings, 'numbers' => $numbers,
            'conversations' => $conversations, 'first' => $first, 'refMissing' => $refMissing, 'canChange' => Settings::canChange($request->user(), $company),
            'stats' => rescue(fn () => PublicCopy::stats($company->id), null, false),
        ]);
    }

    public function questions(Request $request): View
    {
        $company = $this->desk($request);
        try {
            $messages = Records::unanswered($company->id)->cursorPaginate(Records::PER_PAGE);
        } catch (Throwable $e) {
            report($e);
            $messages = null;
        }

        return view('advisor.questions', ['active' => 'advisor', 'company' => $company, 'messages' => $messages]);
    }

    public function show(Request $request, int $conversation): View
    {
        $company = $this->desk($request);
        try {
            $record = AdvisorConversation::query()->where('tenant_id', $company->id)->find($conversation);
            $messages = $record ? AdvisorMessage::query()->where('tenant_id', $company->id)->where('conversation_id', $record->id)->orderBy('turn')->get() : collect();
        } catch (Throwable $e) {
            report($e);

            return view('advisor.show', ['active' => 'advisor', 'company' => $company, 'conversation' => null, 'messages' => collect(),
                'unreachable' => true, 'factLinks' => false, 'showCost' => false]);
        }
        abort_unless($record, 404);

        return view('advisor.show', [
            'active' => 'advisor', 'company' => $company, 'conversation' => $record, 'messages' => $messages, 'unreachable' => false,
            'factLinks' => FactDesk::canSee($request->user(), $company), 'showCost' => $request->user()->managesPeopleIn($company),
        ]);
    }

    public function settings(Request $request): View
    {
        $company = $this->manager($request);
        $settings = rescue(fn () => Settings::for($company->id), null);
        $updatedBy = $settings && $settings['updated_by'] ? User::query()->find($settings['updated_by'], ['id', 'name']) : null;

        return view('advisor.settings', [
            'active' => 'advisor', 'company' => $company, 'settings' => $settings, 'updatedBy' => $updatedBy,
            'ready' => $settings && ! $settings['enabled'] ? Gates::ready($company) : null,
            'stats' => rescue(fn () => PublicCopy::stats($company->id), null, false),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $company = $this->manager($request);
        $rules = ['enabled' => ['required', 'in:0,1']];
        $messages = ['enabled.*' => 'Choose whether the advisor is on or off.'];
        foreach (Settings::LIMITS as $field => [$default, $min, $max, $label]) {
            $rules[$field] = ['required', is_float($default) ? 'numeric' : 'integer', 'min:'.$min, 'max:'.$max];
            $range = is_float($default) ? '$'.number_format($min, 2).' to $'.number_format($max, 2) : number_format($min).' to '.number_format($max);
            $messages[$field.'.*'] = "{$label}: enter ".(is_float($default) ? 'an amount' : 'a whole number')." from {$range}.";
        }
        $rules['override_reason'] = ['nullable', 'string', 'max:500'];
        $data = $request->validate($rules, $messages);
        $user = $request->user();

        try {
            // The switch gate (plan 8.6): switched on only on a setup whose latest test run passed; the Super Admin may override with a reason.
            $note = [];
            if ($data['enabled'] === '1' && ! Settings::for($company->id)['enabled']) {
                $ready = Gates::ready($company);
                if ($ready['ok']) {
                    $note['test runs'] = collect($ready['runs'])->map(fn ($run) => '#'.$run->id.' ('.$run->setup().') passed')->implode('; ');
                } else {
                    $reason = trim((string) ($data['override_reason'] ?? ''));
                    if (! $user->is_super_admin || mb_strlen($reason) < Gates::OVERRIDE_MIN) {
                        return back()->withInput()->withErrors(['enabled' => 'The advisor can be switched on only when the setup visitors get passed its test run. '.implode(' ', $ready['problems'])]
                            + ($user->is_super_admin && $reason !== '' ? ['override_reason' => 'Give a reason of at least '.Gates::OVERRIDE_MIN.' characters.'] : []))
                            ->with('gate_problems', $ready['problems']);
                    }
                    $note['without a passing run'] = implode(' ', $ready['problems']);
                    $note['override'] = $reason;
                }
            }
            $changed = Settings::save($company, $user, [
                'enabled' => $data['enabled'] === '1', 'conversation_turns' => (int) $data['conversation_turns'], 'daily_turns' => (int) $data['daily_turns'],
                'daily_spend' => (float) $data['daily_spend'], 'retention_days' => (int) $data['retention_days'],
            ], $note);
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->withErrors(['enabled' => 'The public database cannot be reached right now, so nothing was saved. Try again in a moment.']);
        }

        return redirect()->route('advisor.settings')->with('status', $changed ? 'Saved. The website advisor uses the new settings from its next question.' : 'Nothing changed.');
    }

    /** The company, for someone who may open the Advisor screen. */
    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Records::canSee($request->user(), $company), 404);

        return $company;
    }

    private function manager(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Settings::canChange($request->user(), $company), 404);

        return $company;
    }
}
