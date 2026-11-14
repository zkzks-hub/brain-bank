<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiConsent;
use App\Models\AiProvider;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which providers a company allows to receive its internal knowledge
 * (system plan 8.4: the client's decision). The Super Admin records it on
 * the company page; the change goes to the company's log.
 */
class AiConsentController extends Controller
{
    public function update(Request $request, Tenant $company): RedirectResponse
    {
        $request->validate(['providers' => ['array'], 'providers.*' => ['integer']]);
        $wanted = AiProvider::query()->whereIn('id', (array) $request->input('providers', []))->pluck('name', 'id');
        $current = AiConsent::query()->where('tenant_id', $company->id)->with('provider')->get()->keyBy('ai_provider_id');

        $before = $current->map(fn (AiConsent $consent) => $consent->provider->name)->sort()->values()->all();
        $after = $wanted->sort()->values()->all();
        if ($before === $after) {
            return redirect()->route('platform.companies.show', $company)->with('status', 'Nothing changed.');
        }

        DB::transaction(function () use ($company, $current, $wanted, $request) {
            AiConsent::query()->where('tenant_id', $company->id)->whereNotIn('ai_provider_id', $wanted->keys())->delete();
            foreach ($wanted->keys()->diff($current->keys()) as $providerId) {
                AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $providerId, 'recorded_by' => $request->user()->id]);
            }
        });
        ActivityEntry::record('ai.consent_updated', $company, $company,
            before: ['internal_providers' => $before ? implode(', ', $before) : 'None'],
            after: ['internal_providers' => $after ? implode(', ', $after) : 'None']);

        return redirect()->route('platform.companies.show', $company)->with('status', 'Internal knowledge choices saved.');
    }
}
