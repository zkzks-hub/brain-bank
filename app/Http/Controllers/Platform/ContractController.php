<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Pricing;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Closure;
use Illuminate\View\View;

/**
 * Contracts (subscriptions) of a company. Offline only: the Super Admin enters
 * plan, dates, status, reference and notes by hand; source is always offline.
 * Suspending or ending is a status change on the contract, and every change is
 * written to the company's activity log with the fields before and after.
 */
class ContractController extends Controller
{
    public function create(Tenant $company): View
    {
        return view('platform.contracts.form', [
            'active' => 'companies',
            'company' => $company,
            'contract' => new Subscription(['starts_on' => $this->nextStart($company), 'status' => 'active']),
            'plans' => self::planSuggestions(),
        ]);
    }

    public function store(Request $request, Tenant $company): RedirectResponse
    {
        $data = $request->validate(self::rules());
        $contract = $company->subscriptions()->make(self::fields($data) + ['status' => $data['status'], 'source' => 'offline']);
        $this->refuseOverlap($company, $contract);

        DB::transaction(function () use ($company, $contract) {
            $contract->save();
            ActivityEntry::record('contract.created', $company, $contract, after: self::summary($contract));
            self::recordMargin($company, $contract, null);
        });

        return redirect()->route('platform.companies.show', $company)->with('status', 'Contract added.');
    }

    public function edit(Tenant $company, Subscription $contract): View
    {
        abort_unless($contract->tenant_id === $company->id, 404);

        return view('platform.contracts.form', [
            'active' => 'companies',
            'company' => $company,
            'contract' => $contract,
            'plans' => self::planSuggestions(),
        ]);
    }

    public function update(Request $request, Tenant $company, Subscription $contract): RedirectResponse
    {
        abort_unless($contract->tenant_id === $company->id, 404);
        $data = $request->validate(self::rules());
        $contract->fill(self::fields($data) + ['status' => $data['status']]);
        $this->refuseOverlap($company, $contract);

        $marginBefore = $contract->isDirty('margin_percent') ? $contract->getOriginal('margin_percent') : false;
        [$before, $after] = ActivityEntry::changes($contract, redact: ['notes']);
        // The margin is the platform's business: its change goes to the platform log, never the company's.
        unset($before['margin_percent'], $after['margin_percent']);
        if ($after || $marginBefore !== false) {
            DB::transaction(function () use ($company, $contract, $before, $after, $marginBefore) {
                $contract->save();
                if ($after) {
                    ActivityEntry::record('contract.updated', $company, $contract, $before, $after);
                }
                if ($marginBefore !== false) {
                    self::recordMargin($company, $contract, $marginBefore);
                }
            });
        }
        $after = $after || $marginBefore !== false;

        return redirect()->route('platform.companies.show', $company)->with('status', $after ? 'Contract saved.' : 'Nothing changed.');
    }

    /** Validation for the contract fields, shared with the "new company" form. */
    public static function rules(bool $withStatus = true): array
    {
        return [
            'plan' => ['required', 'string', 'max:64'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            // Compared as Y-m-d strings, not with after_or_equal:starts_on, which first tries
            // to parse "starts_on" as a date (an exception that Xdebug turns into an error).
            'ends_on' => ['nullable', 'date_format:Y-m-d', function (string $attribute, mixed $value, Closure $fail) {
                $start = request()->input('starts_on');
                if (is_string($value) && is_string($start) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) && $value < $start) {
                    $fail('The end date must be on or after the start date.');
                }
            }],
            'contract_ref' => ['nullable', 'string', 'max:120'],
            'margin_percent' => ['nullable', 'numeric', 'min:'.Pricing::MIN_MARGIN, 'max:'.Pricing::MAX_MARGIN, 'decimal:0,2'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ] + ($withStatus ? ['status' => ['required', Rule::in(Subscription::STATUSES)]] : []);
    }

    /** @return array<string, mixed> the contract columns from validated input */
    public static function fields(array $data): array
    {
        return [
            'plan' => trim($data['plan']),
            'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'] ?? null,
            'contract_ref' => filled($data['contract_ref'] ?? null) ? trim($data['contract_ref']) : null,
            'margin_percent' => is_numeric($data['margin_percent'] ?? null) ? round((float) $data['margin_percent'], 2) : null,
            'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
        ];
    }

    /** What the log keeps about a new contract. Notes stay out: they can hold anything. */
    public static function summary(Subscription $contract): array
    {
        return [
            'plan' => $contract->plan,
            'starts_on' => $contract->starts_on->format('Y-m-d'),
            'ends_on' => $contract->ends_on?->format('Y-m-d'),
            'status' => $contract->status,
            'source' => $contract->source,
            'contract_ref' => $contract->contract_ref,
        ];
    }

    /**
     * A contract's own margin, set or changed: written to the platform log (no company), so the
     * company's CEOs, who read its log, never see it. $before false: nothing to record.
     */
    public static function recordMargin(Tenant $company, Subscription $contract, mixed $before): void
    {
        if ($before === null && $contract->margin_percent === null) {
            return;
        }
        $label = fn ($value) => $value === null ? 'platform default' : Pricing::label((float) $value);
        ActivityEntry::record('billing.contract_margin_changed', null, $contract,
            ['company' => $company->name, 'margin' => $label($before)], ['company' => $company->name, 'margin' => $label($contract->margin_percent)]);
    }

    /** Plans already used, then two common names, for the plan field's suggestions. */
    public static function planSuggestions(): array
    {
        return Subscription::query()->distinct()->orderBy('plan')->limit(20)->pluck('plan')
            ->merge(['Pilot', 'Standard'])->unique()->values()->all();
    }

    /**
     * Two contracts that are not ended may not cover the same day, so "the
     * current contract" is never ambiguous. A renewal starts after the last one ends.
     */
    private function refuseOverlap(Tenant $company, Subscription $contract): void
    {
        if ($contract->status === 'ended') {
            return;
        }

        $clash = $company->subscriptions()
            ->where('status', '!=', 'ended')
            ->when($contract->exists, fn ($query) => $query->whereKeyNot($contract->getKey()))
            ->get()
            ->first(fn (Subscription $other) => $contract->overlaps($other));

        if ($clash) {
            throw ValidationException::withMessages([
                'starts_on' => 'These dates overlap the '.$clash->plan.' contract from '.$clash->starts_on->format('j M Y')
                    .($clash->ends_on ? ' to '.$clash->ends_on->format('j M Y') : ' with no end date')
                    .'. End that contract first, or pick dates after it.',
            ]);
        }
    }

    /** A new contract starts the day after the last one ends, or today. */
    private function nextStart(Tenant $company): string
    {
        $lastEnd = $company->subscriptions()->where('status', '!=', 'ended')->max('ends_on');

        return $lastEnd && today()->lte($lastEnd) ? Carbon::parse($lastEnd)->addDay()->format('Y-m-d') : today()->format('Y-m-d');
    }
}
