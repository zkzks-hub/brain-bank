<?php

namespace App\Http\Controllers\Platform;

use App\Ai\Caps;
use App\Ai\Tasks;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiCap;
use App\Models\AiProvider;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Monthly spending caps (system plan 8.5): overall, per provider, per task
 * and per company, with this month's spend against each. Empty means no cap;
 * 0 stops every request in that scope. Super Admin only (route middleware).
 */
class AiCapController extends Controller
{
    public function index(): View
    {
        return view('platform.ai.caps', ['active' => 'ai', 'sections' => $this->sections(), 'month' => now()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'caps' => ['array'],
            'caps.*' => ['nullable'],
            'caps.*.*' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
        ], [
            'caps.*.*.numeric' => 'Type an amount in dollars, like 25 or 25.50.',
            'caps.*.*.min' => 'A cap cannot be below 0.',
            'caps.*.*.max' => 'A cap cannot be above $1,000,000.',
        ]);

        $existing = AiCap::query()->get()->keyBy(fn (AiCap $cap) => $cap->scope.':'.$cap->ref);
        $before = $after = [];
        $changes = [];
        foreach ($this->sections() as $scope => $section) {
            foreach ($section['rows'] as $row) {
                $raw = $request->input("caps.{$scope}.".($row['ref'] === '' ? 'all' : $row['ref']));
                $wanted = $raw === null || trim((string) $raw) === '' ? null : round((float) $raw, 2);
                $cap = $existing[$scope.':'.$row['ref']] ?? null;
                $current = $cap ? (float) $cap->monthly_usd : null;
                if ($wanted === $current) {
                    continue;
                }
                $label = $scope === 'overall' ? $row['name'] : Caps::SCOPES[$scope].': '.$row['name'];
                $before[$label] = $current === null ? 'No cap' : '$'.number_format($current, 2);
                $after[$label] = $wanted === null ? 'No cap' : '$'.number_format($wanted, 2);
                $changes[] = [$scope, $row['ref'], $wanted];
            }
        }
        if ($changes === []) {
            return redirect()->route('platform.ai.caps')->with('status', 'Nothing changed.');
        }

        DB::transaction(function () use ($changes) {
            foreach ($changes as [$scope, $ref, $wanted]) {
                $wanted === null
                    ? AiCap::query()->where('scope', $scope)->where('ref', $ref)->delete()
                    : AiCap::query()->updateOrCreate(['scope' => $scope, 'ref' => $ref], ['monthly_usd' => $wanted]);
            }
        });
        ActivityEntry::record('ai.caps_updated', before: $before, after: $after);

        return redirect()->route('platform.ai.caps')->with('status', 'Caps saved.');
    }

    /**
     * The screen's rows by scope: what can carry a cap, its cap and this month's spend.
     *
     * @return array<string, array{title: string, about: string, rows: list<array>}>
     */
    private function sections(): array
    {
        $caps = AiCap::query()->get()->keyBy(fn (AiCap $cap) => $cap->scope.':'.$cap->ref);
        $spent = DB::table('ai_spend')->where('month', Caps::month())->get()
            ->mapWithKeys(fn ($row) => [$row->scope.':'.$row->ref => (float) $row->cost]);
        $row = function (string $scope, string $ref, string $name, ?string $note = null) use ($caps, $spent) {
            $cap = $caps[$scope.':'.$ref] ?? null;
            $used = $spent[$scope.':'.$ref] ?? 0.0;

            return ['ref' => $ref, 'name' => $name, 'note' => $note, 'cap' => $cap ? (float) $cap->monthly_usd : null, 'spent' => $used]
                + ($cap ? Caps::measure($used, (float) $cap->monthly_usd) : ['percent' => null, 'state' => 'none']);
        };

        return [
            'overall' => ['title' => 'All AI work', 'about' => 'Every request on the platform, platform tries included.',
                'rows' => [$row('overall', '', 'All AI work')]],
            'provider' => ['title' => 'Providers', 'about' => 'When a provider\'s cap is reached, its tasks move to their fallback model.',
                'rows' => AiProvider::query()->orderBy('name')->get()
                    ->map(fn (AiProvider $p) => $row('provider', (string) $p->id, $p->name, $p->active ? null : 'Not in use'))->all()],
            'task' => ['title' => 'Tasks', 'about' => 'For all companies together.',
                'rows' => collect(Tasks::ALL)->map(fn (array $task, string $name) => $row('task', $name, $task['label']))->values()->all()],
            'company' => ['title' => 'Companies', 'about' => 'The work done for one company, whatever the task or provider.',
                'rows' => Tenant::query()->orderBy('name')->get()->map(fn (Tenant $t) => $row('company', (string) $t->id, $t->name))->all()],
        ];
    }
}
