# AI layer

System plan section 8. Built in parts during S3; this file says what exists.

## Providers and models (S3 part 1, built)

- **Platform level.** `ai_providers` and `ai_models` have no `tenant_id`: the
  Super Admin connects each provider once for every company. Which provider
  may receive a company's internal knowledge is narrowed per company later,
  together with routing (plan 8.4).
- **Screens** at `/platform/ai` (Super Admin only, 404 for everyone else):
  list, add (presets: OpenAI, DeepSeek, Anthropic, other OpenAI-compatible),
  provider page, edit, test connection, add and edit models. Providers and
  models are switched off, never deleted.
- **Keys.** Stored with Laravel's `encrypted` cast (APP_KEY), hidden from
  arrays and JSON, never rendered: pages show the last four characters only.
  The key field is write-only; empty keeps the saved key. The log records
  "Key (changed)", never the key. Error texts from providers are cleaned of
  the key and anything shaped like one. A key that no longer decrypts (APP_KEY
  changed) fails with a clear message instead of an error page.
- **Test connection** lists the models the key can use (no tokens spent),
  and names saved models the key cannot see. The result is kept on the
  provider and logged (`ai.provider_tested`, platform entry).
- **Adapters** (`App\Ai\Adapters`), one contract: `send(AiRequest): AiResult`
  and `models()`.
  - `OpenAiCompatible`: Chat Completions. Per provider: `limit_field`
    (`max_completion_tokens` for OpenAI, `max_tokens` for DeepSeek),
    `effort_field` (`reasoning_effort` or none), `json_mode` (`json_schema`,
    `json_object` for DeepSeek, or none), `timeout`.
  - `Anthropic`: Messages API, `anthropic-version: 2026-10-21`. Effort and JSON
    go in `output_config`. No `temperature`/`top_p`/`top_k` (refused by that
    version). Text blocks are joined; thinking blocks are ignored.
  - `AiResult`: text, input tokens (including cached), cached tokens, output
    tokens, stop (`done`, `limit`, `refused`, `other`) and the provider's own
    stop word, the model that answered, milliseconds.
  - `ProviderError`: `status` and `retryable` (429, 408, 409, 425, 5xx incl.
    Anthropic's 529, and failed connections). 400/401/403/404 are final.
- **Effort scale** Light, Standard, Deep, Maximum. Each model maps each step
  to the provider's own value (Anthropic: low, medium, high, max; DeepSeek:
  none, low, high, max; OpenAI: low, medium, high, high). Empty sends nothing.
- **Prices** are typed per model in US dollars per million tokens (input,
  cached input, output), from each provider's price page.

Facts checked on 14 Nov 2026: DeepSeek's API is OpenAI-compatible at
`https://api.deepseek.com` (models `deepseek-flash`, `deepseek-v4-pro`;
`max_tokens`; `response_format` `json_object` only, and the prompt must ask for
JSON; `reasoning_effort` none/low/high/max). Plan 8.2's assumption holds.

## Still to build (S3 parts 2 to 4)

The `run(task, inputs)` contract with prompt templates and schema checks,
routing per task with fallback, the ledger (`ai_calls`), caps and usage
screens, and model, effort and budget per account with boosts. See the
handover note in the project files.
