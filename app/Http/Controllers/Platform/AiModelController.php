<?php

namespace App\Http\Controllers\Platform;

use App\Ai\Providers;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiModel;
use App\Models\AiProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The models of one provider, with prices and the effort map (plan 8.5, 8.7).
 * Super Admin only. Switched off, never deleted.
 */
class AiModelController extends Controller
{
    public function create(AiProvider $provider): View
    {
        $preset = Providers::presetFor($provider->kind, $provider->base_url);

        return view('platform.ai.model', [
            'active' => 'ai', 'provider' => $provider,
            'model' => new AiModel(['effort' => $preset['effort'], 'max_output_tokens' => 8000, 'active' => true]),
        ]);
    }

    public function store(Request $request, AiProvider $provider): RedirectResponse
    {
        $model = $provider->models()->create($this->validated($request, $provider) + ['active' => true]);
        ActivityEntry::record('ai.model_created', subject: $model, after: ['model' => $model->model] + $model->only(['label', 'input_price', 'output_price', 'effort']));

        return redirect()->route('platform.ai.show', $provider)->with('status', "Model {$model->label} added.");
    }

    public function edit(AiProvider $provider, AiModel $model): View
    {
        abort_unless($model->ai_provider_id === $provider->id, 404);

        return view('platform.ai.model', ['active' => 'ai', 'provider' => $provider, 'model' => $model]);
    }

    public function update(Request $request, AiProvider $provider, AiModel $model): RedirectResponse
    {
        abort_unless($model->ai_provider_id === $provider->id, 404);

        $model->fill($this->validated($request, $provider, $model) + ['active' => $request->boolean('active')]);
        [$before, $after] = ActivityEntry::changes($model);
        if ($after) {
            $model->save();
            ActivityEntry::record('ai.model_updated', subject: $model, before: $before, after: $after);
        }

        return redirect()->route('platform.ai.show', $provider)->with('status', $after ? "Model {$model->label} saved." : 'Nothing changed.');
    }

    private function validated(Request $request, AiProvider $provider, ?AiModel $model = null): array
    {
        $price = ['nullable', 'numeric', 'min:0', 'max:100000', 'decimal:0,4'];
        $data = $request->validate([
            'model' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9._:\/@-]+$/',
                Rule::unique('ai_models', 'model')->where('ai_provider_id', $provider->id)->ignore($model)],
            'label' => ['required', 'string', 'max:64'],
            'input_price' => ['required', ...array_slice($price, 1)],
            'cached_input_price' => $price,
            'output_price' => ['required', ...array_slice($price, 1)],
            'max_output_tokens' => ['required', 'integer', 'min:1', 'max:1000000'],
            'effort' => ['array'],
            'effort.*' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
        ], [
            'model.regex' => 'Use the model id exactly as the provider writes it, without spaces.',
            'effort.*.regex' => 'Lowercase letters, digits, dashes and underscores only.',
        ]);

        $effort = [];
        foreach (array_keys(Providers::EFFORT) as $step) {
            $effort[$step] = (string) ($data['effort'][$step] ?? '');
        }

        return [
            'model' => $data['model'],
            'label' => $data['label'],
            'input_price' => $data['input_price'],
            'cached_input_price' => $data['cached_input_price'] ?? null,
            'output_price' => $data['output_price'],
            'max_output_tokens' => (int) $data['max_output_tokens'],
            'effort' => $effort,
        ];
    }
}
