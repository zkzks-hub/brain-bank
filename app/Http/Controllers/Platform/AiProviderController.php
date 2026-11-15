<?php

namespace App\Http\Controllers\Platform;

use App\Ai\ProviderError;
use App\Ai\Providers;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Support\PublicHost;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * AI providers (system plan 8.5): add, edit, switch off, test the connection.
 * Super Admin only (route middleware). Keys are write-only: a page never
 * holds one, and the log records that a key changed, never the key. A saved
 * key stays with its host: moving the address to another host needs the key
 * typed again, and only public addresses are accepted (quality review M4).
 */
class AiProviderController extends Controller
{
    public function index(): View
    {
        return view('platform.ai.index', [
            'active' => 'ai',
            'providers' => AiProvider::query()->withCount(['models', 'models as active_models_count' => fn ($q) => $q->where('active', true)])
                ->orderByDesc('active')->orderBy('name')->get(),
        ]);
    }

    public function create(Request $request): View
    {
        $key = array_key_exists((string) $request->query('preset'), Providers::PRESETS) ? $request->query('preset') : null;

        return view('platform.ai.create', ['active' => 'ai', 'preset' => $key, 'provider' => $key ? $this->fromPreset($key) : null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $provider = new AiProvider($data['fields']);
        $provider->setKey($data['api_key']);
        $provider->save();
        ActivityEntry::record('ai.provider_created', subject: $provider, after: $this->summary($provider));

        return redirect()->route('platform.ai.show', $provider)->with('status', 'Provider added. Test the connection, then add its models.');
    }

    public function show(AiProvider $provider): View
    {
        return view('platform.ai.show', [
            'active' => 'ai',
            'provider' => $provider,
            'models' => $provider->models()->orderByDesc('active')->orderBy('label')->get(),
        ]);
    }

    public function edit(AiProvider $provider): View
    {
        return view('platform.ai.edit', ['active' => 'ai', 'provider' => $provider]);
    }

    public function update(Request $request, AiProvider $provider): RedirectResponse
    {
        $data = $this->validated($request, $provider);

        $provider->fill($data['fields']);
        if ($data['api_key'] !== null) {
            $provider->forgetUnreadableKey();
            $provider->setKey($data['api_key']);
        }
        // A changed address or key makes the last test result stale.
        if ($provider->isDirty(['base_url', 'api_key', 'kind'])) {
            $provider->forceFill(['tested_at' => null, 'test_ok' => null, 'test_note' => null]);
        }
        [$before, $after] = ActivityEntry::changes($provider, redact: ['api_key', 'key_hint']);
        foreach (['key_hint', 'tested_at', 'test_ok', 'test_note'] as $field) {
            unset($before[$field], $after[$field]);
        }
        if ($provider->isDirty()) {
            $provider->save();
        }
        if ($after) {
            ActivityEntry::record('ai.provider_updated', subject: $provider, before: $before, after: $after);
        }

        return redirect()->route('platform.ai.show', $provider)->with('status', $after ? 'Provider saved.' : 'Nothing changed.');
    }

    /** Lists the models the key can use. Spends no tokens. */
    public function test(AiProvider $provider): RedirectResponse
    {
        try {
            $available = $provider->adapter()->models();
            $saved = $provider->models()->where('active', true)->pluck('model')->all();
            $missing = array_values(array_diff($saved, $available));
            $ok = true;
            $complete = $missing === [];
            $note = 'Connected. '.count($available).' '.(count($available) === 1 ? 'model' : 'models').' available to this key.'
                .($saved === [] ? '' : ($missing === [] ? ' Every model in use was found.' : ' Not found: '.implode(', ', $missing).'.'));
        } catch (ProviderError $e) {
            $ok = $complete = false;
            $note = 'Failed. '.$e->getMessage();
        }
        $note = mb_substr($note, 0, 255);

        $provider->forceFill(['tested_at' => now(), 'test_ok' => $ok, 'test_note' => $note])->save();
        ActivityEntry::record('ai.provider_tested', subject: $provider, after: ['ok' => $ok, 'note' => $note]);

        return redirect()->route('platform.ai.show', $provider)->with($ok && $complete ? 'status' : 'warning', $note);
    }

    /** @return array{fields: array<string, mixed>, api_key: ?string} */
    private function validated(Request $request, ?AiProvider $provider = null): array
    {
        $openAi = $request->input('kind') === 'openai_compatible';
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64', Rule::unique('ai_providers', 'name')->ignore($provider)],
            'kind' => ['required', Rule::in(array_keys(Providers::KINDS))],
            'base_url' => ['required', 'string', 'max:255', 'url:https'],
            'api_key' => [$provider ? 'nullable' : 'required', 'string', 'min:8', 'max:500', 'regex:/^\S+$/'],
            'limit_field' => [Rule::requiredIf($openAi), 'nullable', Rule::in(Providers::LIMIT_FIELDS)],
            'effort_field' => ['nullable', Rule::in(Providers::EFFORT_FIELDS)],
            'json_mode' => ['nullable', Rule::in(array_keys(Providers::JSON_MODES))],
            'timeout' => ['required', 'integer', 'min:5', 'max:300'],
            'internal_knowledge' => ['boolean'],
            'active' => ['boolean'],
        ], [
            'api_key.regex' => 'The key cannot contain spaces.',
            'base_url.url' => 'Enter the full https:// address.',
        ]);
        $baseUrl = rtrim($data['base_url'], '/');
        $host = self::host($baseUrl);
        if (($refused = PublicHost::check(parse_url($baseUrl, PHP_URL_HOST) ?: '')['refused'] ?? null) !== null) {
            throw ValidationException::withMessages(['base_url' => $refused === 'none'
                ? "No address found for {$host}. Check the spelling."
                : "{$host} points to a private or local address. Only public provider addresses are allowed."]);
        }
        $newKey = isset($data['api_key']) && $data['api_key'] !== '';
        if ($provider && ! $newKey && $host !== self::host((string) $provider->base_url)) {
            throw ValidationException::withMessages(['api_key' => 'The address moved to another host. Enter the key again: a saved key is only sent to the host it was saved for.']);
        }

        $options = ['timeout' => (int) $data['timeout']];
        if ($openAi) {
            $options += [
                'limit_field' => $data['limit_field'],
                'effort_field' => (string) ($data['effort_field'] ?? ''),
                'json_mode' => (string) ($data['json_mode'] ?? ''),
            ];
        }

        return [
            'fields' => [
                'name' => $data['name'],
                'kind' => $data['kind'],
                'base_url' => $baseUrl,
                'options' => $options,
                'internal_knowledge' => $request->boolean('internal_knowledge'),
                'active' => $provider ? $request->boolean('active') : true,
            ],
            'api_key' => $newKey ? $data['api_key'] : null,
        ];
    }

    /** Host and port of an address, the unit a saved key belongs to. */
    private static function host(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return isset($parts['port']) && (int) $parts['port'] !== 443 ? $host.':'.$parts['port'] : $host;
    }

    private function fromPreset(string $key): AiProvider
    {
        $preset = Providers::PRESETS[$key];

        return new AiProvider([
            'name' => $preset['name'], 'kind' => $preset['kind'], 'base_url' => $preset['base_url'],
            'options' => $preset['options'] + ['timeout' => Providers::DEFAULT_TIMEOUT], 'internal_knowledge' => false, 'active' => true,
        ]);
    }

    private function summary(AiProvider $provider): array
    {
        return [
            'name' => $provider->name, 'kind' => $provider->kind, 'base_url' => $provider->base_url, 'api_key' => '(saved)',
            'options' => $provider->options, 'internal_knowledge' => $provider->internal_knowledge,
        ];
    }
}
