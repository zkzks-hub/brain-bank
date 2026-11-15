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
- **Where a key may go** (quality review M4). A saved key belongs to the host
  (and port) of its address: an edit that moves the address to another host
  must type the key again. Only public addresses are accepted, on save and on
  every request (`App\Support\PublicHost`: no private, local, link-local,
  carrier-grade or reserved ranges), and each request is pinned to the
  address checked. Redirects are never followed: a 3xx answer fails with
  "answered with a redirect", because the key header would go along.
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

## Request contract, routing and the ledger (S3 part 2, built)

- **One call for all AI work** (plan 8.1): `app(App\Ai\TaskRunner::class)->run($task, $inputs, $company)`
  returns `App\Ai\TaskRun`: `ok`, `data` (the checked answer), `error` (words fit
  for a screen), `calls` (ledger rows), `cost()`. A provider failure never throws.
  Options: `model:` (one model, no routing: the "Try" button), `effort:` (our step
  for this run), `internal: true` (a public task given internal inputs, such as
  internal test questions; it can never make an internal task public),
  `budget:` (seconds for the whole run; default `config('ai.run_budget')` = 120),
  `user:`. Pass `$company` as null only for platform work on sample input.
- **Tasks** (`App\Ai\Tasks`): extract statements and answer (public); draft
  selection knowledge (prompt v2: one family question per run, docs/KNOWLEDGE.md
  part 3), restate a correction, split added text (internal). Each
  has versioned files in `resources/ai/tasks/<task>/<version>/`: `system.md`,
  `prompt.md` (inputs as `{{name}}`, filled in one pass), `schema.json`,
  `sample.json`. The prompt always ends with the schema, so providers without
  a schema mode still get it. A new prompt version is a new folder plus the
  `version` value; the ledger records which version answered.
- **Router** (`App\Ai\Router`): the task's main model, then its fallback, each
  skipped when the model or provider is off or has no key. **Data rule (8.4):**
  internal work goes only to a provider whose switch is on AND, for a company's
  work, that the company allowed (`ai_consents`, set on the company page). The
  router enforces it whatever the routing table says.
- **Check** (`App\Ai\Schema`): reads the JSON object out of the answer (code fences
  and text around it are dropped) and checks it against the task schema (type,
  properties, required, additionalProperties false, items, enum, lengths,
  item counts, minimum, maximum). Providers get the schema without the length,
  count and range words, which some JSON modes refuse; our check covers them.
- **Order of attempts for each model:** send; on an error that can pass (429,
  5xx, time-out) retry twice after 2 s and 6 s (`config/ai.php`); a final error
  (401, 404, 400) moves on at once. A valid answer ends the run. An answer that
  is not valid gets one repair request on the same model, with the problems
  and the previous answer. A refusal or an answer cut at the output limit gets
  no repair. Then the fallback gets the same chances. No time is left: stop.
- **Ledger** `ai_calls`, one row per request (retries, repairs and fallbacks
  each get one), grouped by `run`: company (null = platform), task, prompt
  version, route (main, fallback, chosen), step (first, retry, repair),
  provider, model, the model id that answered, effort, tokens (input including
  cached, cached, output), cost in US dollars from the model's prices at the
  time, milliseconds, stop, outcome (ok, invalid, limit, refused, error,
  blocked), a short error. Append only. A run blocked before any request also
  leaves one row (outcome blocked) so it shows up.
- **Routing** `ai_routes`, one row per task: main model, fallback (a different
  model; best on another provider), effort step, output limit (empty = the
  task's own; never above the model's own limit). An internal task cannot be
  routed to a provider whose switch is off.
- **Screens** (Super Admin): `/platform/ai/tasks` (every task, its routes and
  last outcome), `/platform/ai/tasks/{task}` (routing form, "Try on the sample"
  through the whole contract, latest calls), `/platform/ai/calls` (the ledger
  with task, company and outcome filters, and totals for the filter). The
  company page has "AI and internal knowledge". Log entries:
  `ai.route_updated` (platform), `ai.consent_updated` (company log).
- **Time.** The queue worker (`brainbank:work`, its own cron line) gives a job
  45 s unless the job names its own limit (at most 50 s). A queued AI job must
  call `run(..., budget: 40)` so the run ends inside it; each request's time
  limit is cut to what is left of the budget.
- **Try buttons** (quality review M9, L9) run inside the page request, so they
  get `ai.try_budget` (45 s), under common web server and proxy limits, and
  one try per task or person at a time (`App\Ai\TryGuard`; a second press
  says a try is running). Every call of a try has `ai_calls.tried_by` = the
  Super Admin. A try on a person runs with their settings and is listed under
  their name ("Try by … as …" in Calls), counts toward the company and
  provider caps, but not toward their monthly budget or a boost's cost limit.
  The company log gets `ai.account_tried` with the Super Admin as actor.

## Caps and usage (S3 part 3, built)

- **Caps** (`ai_caps`, screen `/platform/ai/caps`): a monthly limit in US
  dollars per scope: overall, per provider, per task, per company. Empty means
  no cap; 0 stops every request in that scope. Months are calendar months, UTC.
- **Check** (`App\Ai\Caps::blocking`): `TaskRunner` asks before every request
  it sends (first try, retry, repair). A stop writes a ledger row with outcome
  `blocked` and the reason. A provider's cap moves the task to its fallback;
  an overall, task or company cap ends the run. The request that crosses the
  line still finishes, so a month can end slightly above a cap.
- **`TaskRun->capped`** is true when a run failed and a cap stopped a request:
  the advisor (S11) shows the contact form then.
- **Spend** (`ai_spend`): this month's cost per scope, added in the same
  transaction as each ledger row that cost something. The upsert locks the row
  until the commit, so the check reads a few small rows, never the ledger.
  The migration fills it from calls made before it.
- **Alert** at 80 % (`config/ai.php` `cap_alert`): a banner on every AI screen;
  crossing 80 % and 100 % is logged once each (`ai.cap_alert`,
  `ai.cap_reached`, platform log, actor System). Email and the bell come in S8.
- **Usage** (`/platform/ai/usage`): one month of the ledger by day, task,
  provider and company, filter by company, read straight from `ai_calls`.

## Per account: model, effort, budget and boosts (S3 part 4, built)

Applies to the AI features a person uses directly (plan 8.7): tasks marked
`personal` in `App\Ai\Tasks` (answer, restate a correction, split added text).
Pipeline work and the public advisor keep calling `run()` and the task routing.

```php
$run = app(TaskRunner::class)->personal($membership, 'answer', $inputs, effort: 'deep');
// $run->ok, $run->data, $run->error, $run->paused (budget or boost limit), $run->notice (tell the person)
```

- **Settings** live on the membership (`ai_custom`, `ai_model_id`, `ai_effort`,
  `ai_effort_ceiling`, `ai_monthly_usd`). Without `ai_custom` the department's
  `ai_*` columns apply, live: changing a department changes everyone following it.
  `App\Ai\AccountAi::settings()` resolves them.
- **Model**: tried first (ledger route `account`), then the task's main and fallback.
  Only models whose provider may receive internal knowledge and that the company
  allowed can be chosen (`AccountAi::refusal()`); the router checks again at run time.
- **Effort**: asked step, else the person's default, else the route's, else the
  task's; held to the ceiling with a notice.
- **Budget**: monthly, per person per company, in `ai_spend` scope `account`
  (ref `tenant_id:user_id`), only from `ai_calls.personal` rows outside a boost.
  When used: Settings key `ai.budget_spent` = `pause` (default: blocked before every
  request, the crossing request finishes) or `light` (runs at Light, with a notice).
  `ai.budget_reached` is logged once in the company log.
- **Boosts** (`ai_boosts`): effort for one task or all, expiry, cost limit, reason.
  A member asks from My profile (one open request); the company's CEOs and the
  Super Admin grant, decline or end them at `/boosts`. A CEO cannot boost
  themselves or another CEO and cannot set a model; the Super Admin can. Calls
  under a boost carry `ai_boost_id`, count toward the company cap and the boost's
  limit, not the person's budget.
- **Screens**: `/platform/ai/accounts` (tab "Per account": the budget rule,
  department defaults, people), `/platform/ai/accounts/{membership}` (settings,
  this month, try as the person, boosts), `/platform/ai/departments/{department}`,
  `/boosts`, and "My AI" on My profile.
- `settings` table + `App\Models\Setting::get()/put()` is the platform settings store.
