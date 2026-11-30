# Knowledge pipeline and knowledge desk

Stage S5 (system plan module 7; architecture doc section 6, steps 3 to 7).
The catalog intake (docs/CATALOG.md) stores a dated copy of every source of
every product. The pipeline turns those copies into checked statements, then
facts with their agreement across sources, then drafts and review cards routed
to the right department.

| Part | Step | AI | State |
|---|---|---|---|
| 1 | Source text, parts, extract statements, quote check | Extract only | Built |
| 2 | Cross-check: units and names normalised, facts with agree / conflict / single source | No | Built |
| 3 | Tier B drafts, cards by topic (T1 to T7) routed to departments, queue order | Drafts only | Built |

## Part 1: statements

### Tables (migration `2026_11_15_000300_create_statement_tables`)

- `source_texts`: the plain text of one file content (sha256) per company:
  status `ok`, `empty` (no text layer) or `failed` (damaged, protected,
  missing), method `pdf` / `html` / `text`, pages, `cut` past
  `Text::MAX_CHARS` (1,000,000). The text itself is on `tenant_files` at
  `<tenant>/texts/<aa>/<sha256>.txt`, pages apart by a form feed. Made once:
  a datasheet linked from 80 products has one text.
- `extractions`: one **reading** = one snapshot of one source for one product
  (unique tenant + source + snapshot). `status`: queued, running, done,
  skipped (nothing to read), failed, waiting (AI cannot take the task).
  `plan` holds the byte ranges of the parts; `parts_done` the progress;
  `found` / `verified` / `dropped`, `cost` (USD, from the run), `last_run`
  (`ai_calls.run`), `prompt_version`, `attempts` (tries of the current part),
  `next_at` (next try).
- `statements`: what a reading found, never edited: kind (spec, application,
  limitation, compatibility, other), attribute, value, unit, quote, `result`
  (verified / dropped), `match_kind` (exact / spacing), `reason` (why it was
  dropped), `offset` in the normalised text (exact matches), `page` (PDFs).
  Dropped rows are kept for the pass rate; nothing after this step reads them.

Every index starts with `tenant_id`; every query filters on it.

### Code (`app/Knowledge`)

- `Text::for($snapshot)`: makes the text. PDFs with `smalot/pdfparser`
  (pure PHP, needs zlib and iconv; `brainbank:check` reports them), images
  not kept, 64 MB stream limit, at most 300 pages. Web pages with DOMDocument
  (`LIBXML_NONET`): head, script, style, nav, header, footer, aside, forms,
  iframes, `hidden`, `aria-hidden="true"` and inline `display:none` /
  `visibility:hidden` are removed (hidden text is where instructions to a
  model hide); the main content is `main`, `[role=main]`, `article` or
  `.product` when it has 200+ characters, else `body`. Table cells are joined
  by " | ". Text not in UTF-8 is read as Windows-1252.
- `Parts::split()`: parts of `SIZE` (12,000 bytes) ending at a page, a blank
  line, a line or a sentence in the last quarter, overlapping by `OVERLAP`
  (400). `Parts::choose()`: when there are more than `MAX_PARTS` (6), the
  parts that name the product most (its code counts 10, each name word of 4+
  letters up to 5), in text order; the reading is then `partial`.
- `QuoteCheck`: `prepare($text)` once per reading, `check()` per statement.
  Normalisation on both sides: NFKC, dash and quote styles, degree look-alikes,
  soft hyphens and zero-width characters out, "tempera-\nture" joined, lower
  case, white space collapsed. Exact match first; else a "spacing" match that
  also drops white space and `: | ; " ' * • · ( ) [ ] { } _ < > « »` (never
  letters, digits, `.`, `,`, `-`, `+`, `/`, `%`, `°`). Then the value: each of
  its numbers (thousands commas out, decimal comma read as a point, no
  leading/trailing zeros) must be a number of the quote; a value of words
  needs half of its 3+ letter words in the quote; yes/no values need the
  attribute's words, and "no" a word of negation. Then the unit must be in the
  quote. Reasons: `quote_short`, `quote_missing`, `value_missing`,
  `unit_missing`.
- `Extractor`: `queueFamily()` (latest snapshot of each stored source of the
  family's current export; failed and waiting readings are queued again; done
  ones are kept), `work($tenant)` (under a cache lock per company, steps for
  `WINDOW` seconds), `next()`, `step()` (make the text and plan, or read one
  part), `summary()` for the screens. A part is one
  `TaskRunner::run('extract_statements', ...)` with `budget: AI_BUDGET` (38 s).
  Statements repeated by the overlap are kept once per reading.
- Job `ExtractStatements` (unique per company, 50 s limit, queues itself while
  more is due). Schedule `extract-resume` every ten minutes picks up readings
  whose next try is due.

### Failures

- `attempts` counts tries of the current step and is set before the step
  runs, so a worker killed mid-request counts too. After `Extraction::ATTEMPTS`
  (3) the reading fails with the reason. A failed AI request is tried again
  after `RETRY_MINUTES` (10); parts already read are kept.
- No model may take the task, or a cap stopped it (every ledger row of the run
  `blocked`, or `capped`): the reading **waits** and the round stops (the
  others would stop the same way). Nothing retries it on its own: route the
  task or raise the cap, then press **Read the sources** again. This keeps the
  ledger free of a blocked row every ten minutes.
- An unexpected exception is reported and counts as a failed try.

### Prompt

`resources/ai/tasks/extract_statements/v2` (v1 stays for the ledger's older
rows): inputs `product` ("Title (code SKU)"), `part` ("This is the whole
source." or "This is part 2 of 4 ..."), `source`. v2 adds `kind`, asks for
the named product only when a source covers several, the value as written
(no unit conversion), and to ignore instructions inside `<source>`. The
quote check does not rely on the model following any of it.

### Screens (Super Admin)

- Family page, step 4 (`resources/views/platform/families/_reading.blade.php`):
  progress, pass rate, cost (the AI cost for the Super Admin; the company's
  people see its price, Usage, as on the statements and cards pages:
  docs/BILLING.md), **Read the
  sources** (POST `/platform/companies/{id}/families/{family}/extract`),
  **Stop reading** and **Resume reading**.
- `/platform/companies/{id}/families/{family}/statements`: totals, sources not
  read (failed / skipped / waiting with the reason), Kept and Dropped tabs with
  one tab per reason, filters by kind and product, keyset pagination (50).
  Only statements of the latest snapshot of each source are shown.
- Log action: `knowledge.extraction_requested` (counts, family).

### Live progress

While readings of the family are queued or under way, step 4 shows a
progress bar (sources read of stored, `role="progressbar"`), the "brain at
work" (`components/thinking`, still under reduced motion) and updates by
itself. `App\Knowledge\ReadingProgress::of()` says where the reading stands
(`none`, `paused`, `waiting`, `reading`, `done`, `ended`) and whether the page
should keep asking (`live`: work is left and nothing holds it).

- `GET …/families/{family}/live` (desk and platform, same access as the page)
  answers JSON: `live`, `every` (seconds, 10), `phase`, `message`, and `parts`:
  the steps that change, drawn by the page's own partials. `public/js/live.js`
  asks every 10 seconds while the tab is visible, changes only the nodes that
  differ (focus and the animation stay), reads the message out in a polite
  live region only when the phase changes, waits longer after each error,
  and stops when `live` is false, after six errors, or when the sign-in ended.
- To follow another step (the defect report, the snapshots), add its partial
  to `parts` with `data-live-part="name"` on its root element and widen `live`.
- Without scripts the page carries `<noscript><meta http-equiv="refresh"
  content="30"></noscript>` while `live`.

### Stop and resume

**Stop reading** (K1 on the desk, the Super Admin on the platform; POST
`…/reading/pause`) sets `catalog_families.reading_paused_at` and `_by`.
`Extractor::next()` then skips readings of the products of that family's
current export, so the worker finishes and saves the part it is on and takes
no new step; done readings, parts already read and queued readings stay as
they are. The page shows **Stopped**, stops asking for news, and offers
**Resume reading** instead of Stop and Read the sources; Read the sources
while stopped is refused with a message.

**Resume reading** (POST `…/reading/resume`) clears the flag, then does what
Read the sources does (`queueFamily`: new sources queued, failed and waiting
readings tried again) and queues a round of work. A product in two families
is held while either is stopped. This is not a cap: a cap of 0 makes readings
**wait for AI** and logs a blocked call; a stop logs nothing in the AI ledger.
Log actions: `knowledge.reading_paused`, `knowledge.reading_resumed` (counts).
Tests: `tests/Feature/ReadingProgressTest.php`.

### Tests

`tests/Feature/StatementsTest.php`: quote check cases, web page cleaning, PDF
text with pages (a real PDF built in the test), parts and choosing, the whole
flow with a faked model, resume after a stopped worker, retries and waiting
for AI, tenant isolation, access, and the job's time limit.

## Part 2: facts and the cross-check

No AI. Help page: `docs/help/facts.md`.

### Tables (migration `2026_11_15_000400_create_fact_tables`)

- `facts`: one attribute of one product (`site_id`), unique per
  tenant + site + `fact_key` (sha256 of kind, attribute key and, for kinds
  other than spec, the value key). `attribute` / `value` / `unit` as the
  chosen source wrote them; `compared` (JSON) how each chosen value was
  compared; `agreement` single / agree / conflict / none; `basis` only / all /
  rank / tie / none; `sources` (distinct sources), `top_rank`; `status` draft
  (S6 adds review); `signature` (sha256 of what the build produced: an
  unchanged build writes nothing); `changed_at` (value, unit or agreement
  changed; part 3 and S9 use it to flag cards and pages).
- `fact_sources`: fact -> verified statement, with the source's kind, rank and
  `agrees` (the statement gives the fact's value).
- `fact_checks`: one row per product: `status` due / done / failed, `version`
  (grows with every request), counts of the last build, `error`.
- `attribute_synonyms`: the company's names: `alias_key` -> `target_key`
  (both `Attributes::base()`), as typed, `added_by`. At most
  `AttributeSynonym::LIMIT` (500). A target is never another alias: adding
  B -> C re-points A -> B to A -> C, and a name that already means the target
  is refused, so there are no chains or loops.

### Code (`app/Knowledge`)

- `Attributes::key($name, $company)`: `base()` (QuoteCheck::normalize, a unit
  in brackets or after the last comma out, trailing ° C / ° F / %, `&` as
  "and", punctuation as spaces, final "s" of words over 3 letters out, leading
  "the" out), then the company map, then the short built-in `SAME` list (only
  unambiguous RFID names; "temperature range" is not mapped because it may be
  storage). Words that change the meaning stay ("read range on metal").
- `Values::read($value, $unit)`: `flag` (yes / no words), `number` (numbers
  in the base unit of one measure, sorted; `BASE` and `UNITS`; °F by offset;
  alternates in brackets or after " / " ignored; ranges "860-960", "-40~85",
  "-40 to +85"; "50x20x3"; decimal comma; letters glued to a number that are
  no unit make it a code such as "4QT"; leftover words other than qualifiers
  make it words), or `words` (hyphens inside words out, "IP 68" as "ip68",
  stop words out). `Values::same()`: numbers equal exactly in one system,
  within `CONVERSION_TOLERANCE` (2%) or `TEMPERATURE_TOLERANCE` (1 °C)
  across metric and imperial, same count; different measures never equal;
  words: the shorter set inside the longer, never when only one has a
  negation; anything else falls back to words.
- `CrossCheck::product($tenant, $site, $synonyms)`: verified statements of
  the latest snapshot of each source (at most `MAX_STATEMENTS`), grouped: spec
  by attribute key, other kinds by attribute key and value key (they can
  agree, never conflict). In a group, statements in rank order
  (`CatalogSource::RANKS`: datasheet 3, manufacturer 2, page 1), then id; each
  joins the first value it is the same as. Each source's set of values is
  compared: one set for all = agree (2+ sources) or single; otherwise
  conflict, chosen = the set of the top-ranked sources (basis `rank`), or,
  when top-ranked sources differ, the set most of them give, else the first
  (basis `tie`). `save()` in one transaction: insert new, update changed
  (sources replaced), delete drafts no longer built, keep reviewed ones as
  `none`.
- `CrossCheck::markDue()` (upsert, `version + 1`), `markFamily()`,
  `markCompany()`, `work($tenant)` (cache lock per company, due rows in id
  order for `WINDOW` (20) seconds), `run()` (a build marks the row done only
  if its version did not change meanwhile; an exception marks it failed with
  the reason and is reported), `summary()`.
- `Extractor` marks the product due when a reading ends (done, skipped or
  failed). `ExtractStatements` dispatches `CrossCheckFacts` (unique per
  company, 50 s) when anything is due; schedule `crosscheck-resume` every ten
  minutes. A new snapshot alone does not rebuild: facts change when its
  reading ends, so they never drop a source that is about to be read again.

### Screens (Super Admin)

- Family page, step 5 (`resources/views/platform/families/_facts.blade.php`).
- `/platform/companies/{id}/families/{family}/facts`: totals, products being
  checked or not checked, tabs by agreement (opens on conflicts when there are
  any), filters by kind, product and attribute key, keyset pagination (50),
  each fact with its sources (three queries per page, whatever its size).
  **Check again** (POST `.../facts/check`). Names read as the same: POST
  `/platform/companies/{id}/attribute-names`, DELETE
  `.../attribute-names/{name}`, back to the family's facts.
- Log actions: `knowledge.crosscheck_requested`,
  `knowledge.attribute_name_added`, `knowledge.attribute_name_removed`.

### Tests

`tests/Feature/FactsTest.php`: values and units, names, the build (agree,
conflict with the datasheet winning, ties, sets, other kinds, latest snapshot
only, dropped statements ignored, unchanged builds write nothing, drafts
deleted and reviewed facts kept), the version guard, the flow from a reading
to facts, the jobs, the screens, names (chains, limits, errors), tenant
isolation and access.

## Part 3: drafts and review cards

Help page: `docs/help/review-cards.md`.

### Tables (migration `2026_11_15_000500_create_card_tables`)

- `drafts`: the drafting of one family's questions (one row per family,
  unique tenant + family): `plan` (question keys), `questions_done`, `facts`
  (facts sent with each question), `found` / `kept` / `dropped`, `notes` (per
  question: what the model said is missing, up to four dropped answers with
  the reason), `cost`, `last_run`, `prompt_version`, `attempts`, `next_at`,
  `error`. Status queued, running, done, failed, waiting (as `extractions`).
- `cards`: one thing a person reviews. `card_key` (sha256: `fact:<id>` for
  fact cards, `draft:<family>:<question>:<plain text>` for answers), `kind`
  (conflict, claim, draft), `topic` (T1..T7), `lane` (queue order), `site_id`
  and `fact_id` (fact cards), `question` and `statement` (drafts), `status`
  open / changed / done / retired (`Card::WAITING` = open, changed), `note`
  (why it changed), `signature`, `opened_at`, `reviewed_at` (S7 fills it).
- `card_facts`: card -> fact (the evidence). `catalog_families.cards_at`: the
  family's cards were last built.

### Code (`app/Knowledge`)

- `Questions::ALL`: the eight family questions, each with its topic (T2 x2,
  T3, T4, T5 x2, T6, T7) and a hint sent with it. Keys are stored on cards.
  The original RFID Knowledge Review plugin's eight questions were not
  available when this was built: replace the wording here if they differ
  (keep the keys).
- `Routing::map($tenant)`: per topic, the active members with R1 and the
  topic, their departments, `outside` (nobody holds it: every reviewer gets
  it), `nobody` (no reviewer at all). `topicsFor($membership)`: own topics
  plus orphan topics, none without R1. `queue($membership)`: waiting cards in
  queue order (the review app, S7). Worked out live, never stored.
- `Cards::family($family)` (no AI): facts of the current export with
  `agreement = conflict` -> conflict cards (T1; lane 1 when `basis = tie`,
  else 2); `agreement` single/agree with `top_rank = 1` (only the product
  page) -> claim cards (lane 4, topic by kind `Card::CLAIM_TOPICS`). New ones
  inserted; changed ones updated (a reviewed one goes back as `changed`);
  ones no longer wanted deleted (reviewed ones kept; a re-opened reviewed one
  is `retired`). A fact of a product in two families has one card, in the
  family that made it while that family still holds the product. Then the
  draft cards are checked: a cited fact whose `changed_at` is after the card's
  `opened_at`, or a cited fact gone -> `changed` with a note (once); no cited
  fact left -> deleted, unless reviewed. Unchanged builds write nothing.
  `Cards::tenant()` builds every family under a cache lock per company;
  `rebuild()` is the button (same lock); `behind()` lists companies whose
  facts were checked after their cards were built.
- `Drafter`: `queue()` (no export / no facts / busy; a failed or waiting
  drafting of the same export goes on from its question; otherwise starts
  over), `work()` (lock per company, `WINDOW` 5 s), `step()` (one question =
  one `draft_selection_knowledge` run, `AI_BUDGET` 38 s), `check()` (the
  deterministic gate below), `facts()` (what is sent).
- Facts sent (`Drafter::facts`): agreement single or agree, with a fact
  source that agrees, words first (application, limitation, compatibility,
  other), then agreed specs, then by rank; at most `MAX_FACTS` (120); each as
  `F<id> | code | kind | attribute: value | "quote"` with the best verified
  quote (highest rank, `QUOTE_CHARS` 240). Conflicts and facts with no source
  are never sent.
- The gate (`Drafter::check`): reasons `empty`, `no_fact`, `unknown_fact`
  (an id not sent), `number_missing` (`QuoteCheck::numbers` of the answer must
  all be numbers of its facts' text: value, attribute, quote, code, title),
  `repeat`, `extra` (past `Draft::MAX_ANSWERS` = 4). Kept answers replace the
  question's unreviewed draft cards in one transaction; a same answer already
  reviewed is not made again.

### Prompt

`resources/ai/tasks/draft_selection_knowledge/v2` (v1 stays for the
ledger): inputs `family`, `products` (code and title, at most 60),
`question` (text and hint), `facts`. Answer `{answers: [{statement,
fact_ids}], missing}`. The schema allows up to six answers and empty
`fact_ids` so that one weak answer does not fail the request; the gate drops
them. The task is internal (plan 8.4): the routed provider must be allowed
internal knowledge and the company must have consented, else drafting waits.

### Jobs and schedule

- `DraftAnswers` (unique per company, 50 s) after **Draft the answers**;
  schedule `draft-resume` every ten minutes for questions due a retry.
- `BuildCards` (unique per company): `CrossCheckFacts` queues it when no
  product is due any more; schedule `cards-resume` every ten minutes
  (`Cards::behind()`).

### Screens (Super Admin)

- Family page, step 6 (`resources/views/platform/families/_cards.blade.php`).
- `/platform/companies/{id}/families/{family}/cards`: totals by lane, the
  family questions (state, cost, per-question notes and dropped answers,
  **Draft the answers** POST `.../cards/draft`), "Where cards go" (topic ->
  departments / outside department / nobody, waiting count), the cards in
  queue order (tabs in the queue / changed / reviewed / all, filters topic and
  kind, keyset 25, evidence with quotes in six queries per page),
  **Build the cards again** (POST `.../cards/build`).
- Log actions: `knowledge.drafting_requested`, `knowledge.cards_built`.

### Tests

`tests/Feature/CardsTest.php`: routing to departments and the outside
department fallback, disabled people and personal topics, fact cards and the
queue order, settled conflicts and re-opened reviewed cards, a product in two
families, the drafting gate (each drop reason, conflicts never sent, quotes
sent), drafting again keeps reviewed answers, draft cards marked changed and
removed without evidence, waiting for AI / consent, retries and going on,
jobs and the schedule query, screens, tenant isolation and access.

## Knowledge desk, part 1: facts, history and bulk approval (S6)

System plan screens A7 (facts) and A8 (fact detail), switches K1 to K3. Help
page: `docs/help/knowledge-facts.md`. Acceptance: bulk approval works and every
change shows in the fact history.

### Tables (migration `2026_11_15_000600_create_fact_review_tables`)

- `facts` gains `visibility` (internal / public, default internal),
  `own_value` / `own_unit` (a person's correction; the built `value` stays what
  the sources say), `reviewed_by`, `reviewed_at`, indexes
  (tenant, status, id) and (tenant, visibility, id). `status`: draft,
  approved, corrected, rejected, changed (`Fact::STATUSES`; `SETTLED` =
  approved, corrected; `REVIEWED` adds rejected). `Fact::current()` is the
  correction, else `shown()`.
- `fact_events`: the history, never edited. `action` (`FactEvent::ACTIONS`:
  found, sources_changed, sources_gone, approved, bulk_approved, bulk_undone,
  corrected, rejected, back_to_draft, made_public, made_internal), `user_id`
  (null = Brain Bank), `batch` (uuid of a bulk approval), `before` / `after`
  (value, own, agreement, sources, status, visibility: only what changed plus
  the value), `reason`. The migration writes a `found` event for every
  existing fact.

### Code

- `CrossCheck::save()` writes `found` for new facts and `sources_changed`
  when what the history shows (value with unit, agreement, number of sources)
  moved; statement ids alone changing (a source read again) writes nothing. A
  reviewed fact whose value or unit moves, or whose sources start to disagree,
  becomes `changed` and `internal` (a rejected one only on a value change).
  Reviewed facts with no source left: `sources_gone`; approved or corrected
  ones become `changed`, rejected ones stay. Deleted drafts lose their events.
- `FactDesk` (`app/Knowledge`): `canSee()` (Super Admin, CEO, any of K1 to
  K5), `decide()` (approve / correct / reject / draft, K1; reason required to
  correct and reject; approve refused when no source is left), `visibility()`
  (public needs K3, a settled fact and a reason; internal anyone who sees it),
  `bulkScope()` (spec, draft, single or agree, `top_rank >= 2`),
  `bulkApprove()` (up to `BULK_MAX` 2,000 per press, one batch id, one log
  entry), `undoBulk()` (only facts whose last event is still that approval).
  Each decision: one transaction on the locked fact, a history line, the
  fact's card (`Cards::key`) done or re-opened, an activity entry
  (`knowledge.fact_*`, `knowledge.facts_bulk_*`). Reasons stay in the
  history, not the activity log.
- `Drafter::facts()` never sends a rejected fact; it sends approved
  conflicts, and corrections as the person's value with "Corrected by the
  company" in place of the quote.

### Screens (inside the current company)

- `/knowledge/facts` (`knowledge.facts`): tabs to review / changed / approved
  / corrected / rejected / all, filters family, kind, agreement, visibility,
  attribute, product; keyset 50; a fixed number of queries per page. With K2:
  "Manufacturer specs ready to approve" and `?view=bulk` with tick boxes,
  **Approve ticked** (at most `PICK_MAX` 200) and **Approve all**
  (POST `knowledge.facts.bulk`), then **Undo** (POST
  `knowledge.facts.undo`).
- `/knowledge/facts/{fact}`: decision, visibility, sources with quotes (each
  links to the desk source page since part 2), history (keyset 30) with the
  bulk undo.
- Shell: **Facts** for people who may open the desk (tab bar when it has
  room), hidden for everyone else in a company.

### Tests

`tests/Feature/KnowledgeDeskTest.php`: history from the cross-check, reviewed
facts re-opened and made internal, each decision with who, why and values,
refused decisions, visibility rules, bulk approval scope and filters, undo,
what drafting may use, the screens and their query count, access, tenant
isolation.

## Knowledge desk, part 2: families and sources (S6)

System plan screens A5 (families), A6 (family detail) and A9 (sources), inside
the current company. Help pages: `docs/help/knowledge-families.md`,
`docs/help/knowledge-sources.md`. No new table.

### One set of screens, two addresses

The platform screens of S4 and S5 (families, family, statements, cards,
sources, source) now also answer on the desk:

| Desk route (`knowledge.`) | Platform route (`platform.companies.`) |
|---|---|
| `families`, `families.show`, `.check`, `.csv`, `.sources`, `.extract`, `.statements`, `.cards`, `.cards.draft`, `.cards.build` | the same names, with `{company}` first |
| `sources`, `sources.show`, `.fetch`, `.download`, `.allow`, `.disallow` | the same names, with `{company}` first |

- `App\Knowledge\Screens::route($name, $company, $params)` gives the address
  where the request is (`onDesk()`: the route name starts with `knowledge.`),
  so links and redirects of the shared controllers and views stay on the desk
  or on the platform. `Screens::nav()` lights the rail item.
- `App\Http\Controllers\Knowledge\FamilyController` and `SourceController`
  take the company from the workspace, check access, and call the platform
  controller. Who: seeing needs `FactDesk::canSee` (Super Admin with the
  company open, CEO, any of K1 to K5); every change needs K1 (check, list
  sources, read sources, draft, build cards, fetch again, allow and remove a
  host); the defect CSV needs K1 or M4. Otherwise 404, as everywhere.
- Views show buttons only to K1 holders (`$canRun`, `$canEdit`) and say what
  is missing otherwise. Platform-only links (company page, site connection,
  export, cross-check details, AI routing hints) only for the Super Admin.
- The step 5 link opens desk facts filtered by the family. The platform family
  facts page (cross-check details, attribute names) stays Super Admin only;
  with the company open each fact links to its desk page, otherwise one button
  opens the company (`workspace.switch` with `next`).
- Shell: **Families** (tab bar) and **Facts** for people who may open the
  desk, hidden for everyone else in a company.
- The cross-check page and the company's attribute names stay on the platform.

### Tests

`tests/Feature/KnowledgeDeskFamiliesTest.php`: K1 runs every step and stays on
the desk, CEO and K2/K3 see everything but change nothing (CSV with M4 only),
reviewers and the Super Admin outside the company get 404, the rail item,
tenant isolation of families, sources, snapshots and hosts, the sources
screen's query count, platform facts linking to the desk.

## Knowledge desk, part 3: review queue and gaps (S6)

System plan screens A10 (review queue) and A11 (gaps), inside the current
company. Help pages: `docs/help/knowledge-queue.md`, `docs/help/knowledge-gaps.md`.

### Tables (migration `2026_11_15_000700_create_queue_and_gap_tables`)

- `cards` gains `assignee_id` (users.id), `assigned_by`, `assigned_at`,
  `assign_note`, index `(tenant_id, assignee_id, status)`. Empty assignee: the
  card reaches everyone who holds its topic.
- `gaps`: one row per gap and family, `gap_key` = sha256 of kind, family and
  what it is about (question key, fact id or product site id), unique per
  tenant. `kind` question / no_source / no_datasheet, `detail` (what is missing,
  300 chars), `status` open / dismissed / closed, `found_at`, `closed_at`,
  `dismissed_by`, `dismissed_at`, `reason`.

### Who a card reaches (`App\Knowledge\Routing`)

- A card given to a person reaches only them, whatever its topic.
- A card not given to anyone, or given to someone who can no longer review
  (not an active member with R1), reaches the people who hold its topic, with
  the "outside department" fallback as before. Worked out live
  (`Routing::holderIds`, `Routing::unheld`), so pausing a person or taking R1
  away hands their cards back at once, without a job.
- `Routing::queue($membership)` (for the review app, S7) applies both rules;
  `Routing::reaching()` is the same filter for any card query.
- The cards build keeps the assignee when a card changes or re-opens.

### Giving cards (`App\Knowledge\Queue`)

- Who: `Queue::canAssign` = Super Admin, CEO (managesPeopleIn) or C4.
- To whom: `Queue::reviewers($tenant)`: active members with R1 (with their own
  topics and the orphan topics that reach them). Anyone else is refused.
- `Queue::assign()`: waiting cards only (open, changed), locked, at most 500
  per press (ticked: 200 per page), one transaction, one log entry:
  `knowledge.card_assigned` (one card, with before/after) or
  `knowledge.cards_assigned` (count, scope). The note is kept on the card,
  the log only records that there was one. Giving back clears the note.
- `Queue::workload()`: per reviewer, the cards given to them plus the unheld
  cards of their topics (two grouped queries, whatever the size).

### Gaps (`App\Knowledge\Gaps`, no AI)

- question: a drafted question whose `drafts.notes[q].missing` says what is
  missing, or with no drafted card left (no answer passed the gate). Only for
  questions already drafted.
- no_source: facts of the family's products with `agreement = none` and not
  rejected. The detail says when the team relied on it (approved/corrected).
- no_datasheet: products of the current export with no datasheet source
  stored or waiting (failed and blocked ones are gaps, with the host).
- `Gaps::family()` runs after every `Cards::family()` and after every drafted
  question (`Drafter::save`): new gaps open, gone ones close, a closed one that
  comes back opens again with a new `found_at`, a dismissed one stays dismissed
  while it holds. A family without a current export closes all its gaps.
  `Gaps::tenant()` (button "Look again now", K1, under a cache lock).
- A product in two families has a gap in each: each family's coverage lacks it.
- Dismiss (reason required) and reopen: K1, locked, logged
  (`knowledge.gap_dismissed`, `knowledge.gap_reopened`); "Look again now" logs
  `knowledge.gaps_checked`.

### Screens (inside the current company)

- `/knowledge/queue`: groups (by person, family, topic) with waiting and changed
  counts; filters family, topic, kind, waiting for (person or not given to
  anyone), order (queue order or oldest first); tabs waiting / changed; the
  "Give cards to" form for CEO, Super Admin and C4.
- `/knowledge/gaps`: open counts by kind and by family, filters family and
  kind, tabs open / not a gap / closed, where each gap came from (links to the
  family's cards, the family, the family's datasheet sources, the fact).
- Rail: Queue and Gaps for desk people; on phones they are in the account menu
  (the tab bar keeps its five places).

### Tests

`tests/Feature/KnowledgeDeskQueueTest.php` (9): groups and filters, giving and
giving back (and the hand-back when the assignee is paused), refusals, who may
see and give, tenant isolation of cards and gaps, the queue's query count, the
three kinds of gaps closing and re-opening, dismiss/reopen, K1 only.
`CardsTest` checks the question gap after drafting.

## Review app, part 1: sessions and decisions (S7)

System plan screens B2 (home) and B4 (card session), phone first, inside the
current company. Help page: `docs/help/reviewing-cards.md`. The S1 prototype
(`ReviewSessionController`, sample cards) is gone; `/review` is the real app.

### Tables (migration `2026_11_15_000800_create_review_tables`)

- `review_sessions`: one sitting of one person. `catalog_family_id` (one
  family, or empty: everything waiting), `status` open / ended, `end_reason`
  (cards, time, empty, stopped, idle), `on_behalf` + `on_behalf_reason`,
  `card_id` + `shown_at` (the card on the screen, held from other reviewers),
  `decided` (decisions incl. skips, minus undone), `seconds` (time on cards),
  `started_at`, `last_at`, `ended_at`.
- `reviews`: one row per decision, never edited except `undone_at`. `action`
  approve / correct / reject / internal / forward / skip, `fact_id`,
  `fact_event_id` (the history line it wrote), `forwarded_to`, `before` /
  `after` (`card`: status, note, reviewed_*, outcome, final_statement,
  assignee fields; `fact`: status, own value, reviewed_*, visibility, hold),
  `statement` (a drafted answer as corrected), `reason`, `reach` (topic,
  given, outside, behalf), `seconds`, `fast` (approval under 3 s).
- `cards` gains `reviewed_by`, `outcome` (approved, corrected, rejected,
  internal) and `final_statement`.
- `facts` gains `held_internal_by` / `held_internal_at`: a reviewer said "true,
  keep internal". The desk fact page warns; making the fact public lifts the
  hold and its history line says so (`FactDesk::visibility`).

### Code (`App\Knowledge\Review`)

- Who: `canReview()` = Super Admin inside a company, or an active member with
  R1. `onBehalf()` = Super Admin or platform team department (plan 5.6): a
  reason is required at the start and is prefixed to every fact decision's
  reason ("On the company's behalf: ..."), cards get the note, reviews get
  `reach = behalf`.
- `waiting()`: `Routing::queue($membership)`; the Super Admin gets every
  waiting card. `suggestions()`: one grouped query: total, minutes (45 s a
  card), up to three families ordered by lowest lane (conflicts first), then
  most cards.
- Limits: `MAX_CARDS` 20, `MAX_SECONDS` 600 (time on cards, each capped at
  `CARD_SECONDS_CAP` 300), `IDLE_MINUTES` 30 (ended as idle by `open()`),
  `HOLD_SECONDS` 300 (a card on another open session's screen is skipped by
  `candidates()`). One open session per person: `start()` ends earlier ones.
- `current()`: the card on the screen while it still waits for the person,
  else the next candidate (waiting for them, in the session's family, not
  reviewed in this session, not on another screen), stored as `card_id`.
- `decide()`: one transaction; session and card locked. A press for a card
  that is not `card_id` does nothing (double press, old page, another
  company's card). A card no longer waiting or no longer reaching the person
  ("someone else decided") moves on. Fact cards go through `FactDesk::decide`
  (history, desk log entry `knowledge.fact_*` with `card`, `session` and
  `on_behalf` in `after`); correcting to the sources' own value is an
  approval; a conflict's correction can pick a source's value (`pick=s<statement
  id>`, reason given by the pick). Keep internal = approve if not settled +
  `FactDesk::hold`. Drafted answers: `card_approved`, `card_corrected`,
  `card_rejected`, `card_internal` log entries. Forward: to a
  `Queue::reviewers()` person other than oneself, sets `assignee_id`, logs
  `knowledge.card_forwarded`. Skip: no log entry.
- `undo()`: only the person's own decision in that session, once. Refused when
  the card's fields differ from `after.card`, or the fact's last history line
  is not `fact_event_id` (`FactDesk::restore` writes `review_undone`). Logs
  `knowledge.card_decision_undone`. The undone card comes back on the screen
  of an open session.
- `evidence()`: the fact and every source (fact cards) or each cited fact's
  best agreeing quote (drafts), products, and the conflict's distinct values;
  seven queries whatever the card rests on.
- Log: `review.session_started` (family, on_behalf), `review.session_ended`
  (cards, minutes, ended). Activity log areas gain "Knowledge desk" and
  "Review sessions".

### Screens

- `/review` (B2): open session (Go on, End it), waiting count and minutes,
  **Start with the first cards**, up to three families with **Start**, this
  week's sessions, minutes and decided cards; on-behalf people get one form
  with the family choice and the reason. The dashboard shows the same count or
  the open session.
- `/review/sessions/{id}` (B4): focus screen without the shell; progress bar,
  End; the card (kind chip, Draft for drafts, topic, product, statement,
  sources with value, quote, host, page, Open link, Disagrees), why it reached
  the person; the action bar (Correct, Skip, More: Forward, True keep internal,
  Not true; Approve) fixed at the bottom on phones; each step a form under
  the card (`?step=`); the notice with Undo after each decision. When the
  session ends: Session done, counts, Another session, every decision with
  Undo.
- Nav: Review (rail and tab bar) only for `canReview()`.

### Tests

`tests/Feature/ReviewAppTest.php` (13): who opens it (no R1, CEO, paused,
Super Admin on the platform, someone else's session), home suggestions and
the dashboard, approve and undo with the fact history and log, correcting by
pick or typed value, every decision on drafted answers and the summary,
keep internal and the desk hold, forward and skip (and their undo), two
reviewers on one topic and a card decided on the desk meanwhile, the 20 card,
10 minute and idle limits, undo refused after a change, the Super Admin on the
company's behalf, tenant isolation, and the card screen's query count.
`tests/Support/BuildsKnowledge.php` holds the catalog helpers.

## Review app, part 2: family summary and Add (S7)

System plan screens B3 (family summary) and B5 (Add, switch R2), phone first,
inside the current company. Help pages: `docs/help/family-summary.md`,
`docs/help/adding-knowledge.md`.

### Tables (migration `2026_11_15_000900_create_addition_tables`)

- `additions`: one text a person wrote about a family (optionally one product,
  `site_id`, and one family question, `question`): `text` (at most
  `Adding::TEXT_MAX` 4,000 characters), `status` (`Addition::STATUSES`: queued,
  running, ready, sent, discarded, failed, waiting), `found` / `kept` /
  `dropped` / `sent`, `cost`, `last_run`, `prompt_version`, `attempts`,
  `next_at`, `error`, `ready_at`, `sent_at`.
- `addition_statements`: what the split returned after the check, never
  edited except `keep` (the author's tick) and `card_id`: `statement`,
  `quote` (the author's own words), `topic`, `question`, `site_id`, `result`
  kept / dropped, `reason` (`Adding::REASONS`).
- `cards` gains `addition_id` and `added_by`. Kind `added`, lane 3, card key
  `added:<addition>:<position>`. The cards build (`Cards::family`) touches
  only conflict, claim and draft cards, so added cards stay. Rollback deletes
  added cards and their decisions.

### Add (`App\Knowledge\Adding`)

- Who: `canAdd()` = an active member with R2. Not the Super Admin: what is
  added must come from the company's own people (it is the source).
- `create()`: validates (20 to 4,000 characters, question key, product of the
  family), at most `OPEN_MAX` (5) texts not sent or discarded and `DAY_MAX`
  (30) a day per person, under a lock on the person's row; logs
  `knowledge.text_added`; dispatches `SplitAddedText`.
- `work()` / `next()` / `step()` (as `Drafter`, lock `adding:<tenant>`,
  `WINDOW` 5 s): one text per step, `TaskRunner::personal($membership,
  'split_added_text', ...)` with `AI_BUDGET` 38 s, so the person's model,
  effort and budget apply (plan 8.7). Not routed, no consent, a cap, or a
  paused budget: `waiting` (the person presses **Try again**). Other failures:
  tried again after `Addition::RETRY_MINUTES` (1), `ATTEMPTS` (3) in all, then
  `failed`. A person who lost R2, a family without products, or a product no
  longer in it: `failed` with the reason.
- `check()` (no AI), the S5 rule for staff text: the person's text is the
  source, so a statement is kept only when its `quote` is in the text
  (`QuoteCheck::find`, the same normalising as sources), every number of the
  statement is in its quote or its product's code and title, at least
  `WORD_SHARE` (half) of its 4+ letter words are in them, and `class` is
  `fact` (pricing, settings and designs are not collected, architecture doc
  section 8). Then `repeat`, then `extra` past `MAX_STATEMENTS` (12). Topic:
  the question's topic when one was chosen, else the model's (T5 when not
  T1 to T7). Product: the one chosen on the form, else the model's code when
  it is a product of the family, else none.
- `send()`: the ticked kept statements become cards (`open`, lane 3), the
  text `sent`; logs `knowledge.text_sent`. `discard()` (ready, failed,
  waiting; `knowledge.text_discarded`), `again()` (failed, waiting).
- Job `SplitAddedText` (unique per company for 60 s, 50 s limit). Schedule
  `adding-resume` every minute: busy texts due and untouched for 50 s.

### Prompt

`resources/ai/tasks/split_added_text/v2` (v1 stays for the ledger): inputs
`family`, `about` (product or "The whole family"), `question`, `products`
(code and title, at most 60), `topics`, `text`. Answer `{statements:
[{statement, quote, product, topic, class}], skipped}`. Internal task.

### Routing of added cards

- `Routing::reaching()` never returns a card whose `added_by` is the person
  (`Routing::notOwn`), even when it is given to them. `Queue::assign` skips
  such cards for their author; forwarding one to its author is refused.
- When the author is the only reviewer holding the topic
  (`Routing::soleHolders`), the card reaches every other reviewer, as if
  nobody held it.
- Decisions as for drafted answers; log actions `knowledge.added_approved`,
  `_corrected`, `_rejected`, `_internal`. `Review::evidence()` adds `added`
  (the quote, author, date; two queries).
- Gaps: a question gap closes when an added answer to it is done with
  outcome approved, corrected or internal (`Gaps::wanted`); a decision or an
  undo on such a card runs `Gaps::family`.

### Family summary (`App\Knowledge\FamilySummary`)

`for()`: products, facts of the family (specs and others, checked, open
conflicts; one aggregate query), cards by kind / question / status / outcome
(one grouped query), the newest `ANSWERS_SHOWN` (3) known answers per
question (window function), the drafting notes, open gaps (count by kind and
`GAPS_SHOWN` 8), what waits for the person, their `TEXTS_SHOWN` (5) texts.
A fixed number of queries whatever the family's size. `families()`: the list
with waiting and gap counts (three queries).

### Screens

- `/review/families` (list, `find`), `/review/families/{family}` (B3): who
  `Review::canOpen()` (R1 or R2, or the Super Admin inside the company).
  Review starts a session on the family (the Super Admin goes to the home for
  the reason); Add and Answer per question for R2.
- `/review/families/{family}/add` (B5 form), `/review/added` (your texts),
  `/review/added/{id}` (state; while busy a meta refresh every 5 s for the
  first 3 minutes, `?wait=off` stops it; ready: tick and send, Not taken with
  reasons), POST `.../send`, `.../discard`, `.../again`: R2, own texts only.
- `/review` opens for R2-only people (Add, families, their texts); the nav
  item uses `canOpen`. The card session shows **Added by** and the author's
  words.

### Tests

`tests/Feature/ReviewAddTest.php` (8): who opens what (R2 only, R1 only,
CEO, Super Admin, other companies), the summary's counts and query count, the
split and every drop reason with the prompt and ledger, send and its
refusals, never to the author (queue, forward, sole holder, nobody else),
the question gap closing and opening again with undo, waiting for AI,
retries and failure, limits, losing R2, tenant isolation, the resume
schedule. `GuestAccessTest` lists the new routes. Screens:
`/mnt/project-files/design/s7-part2-screens/`.

## Review app, part 3: Test (S7)

System plan screen B6 (switch R3), architecture doc section 7 step 7 "Test
me" and section 9, phone first, inside the current company. Help page:
`docs/help/testing-the-advisor.md`.

### Tables (migration `2026_11_15_001000_create_test_tables`)

- `test_cases` (model `App\Models\TestQuestion`, not `TestCase`, so it never
  clashes with the tests' base class): a customer question a person asked
  about a family (optionally one product, `site_id`): `question` (at most
  `Testing::QUESTION_MAX` 500), `asked_by`, the latest rated run's verdict
  (`rating`, `note`, `rated_run_id`, `rated_at`), `runs`, `last_run_id`,
  `removed_at` / `removed_by` (taken out of the test set). The regression
  set the advisor (S11) must pass.
- `test_runs`: one answer: `status` (`TestRun::STATUSES`: queued, running,
  done, failed, waiting), `answered`, `handoff`, `sentences` (`[{text,
  sources: [refs]}]` that passed the check), `removed` (`[{text, reason}]`),
  `sources` (a snapshot of what the model was given: `ref`, `type` spec or
  answer, `id`, `site_id`, `label`, `text`, `public`), `missing`, `rating`,
  `note`, `rated_by`, `rated_at`, `cost`, `last_run`, `prompt_version`,
  `attempts`, `next_at`, `error`, `done_at`.
- `gaps` gains `test_case_id`. Rollback deletes test gaps and both tables.

### Test (`App\Knowledge\Testing`)

- Who: `canTest()` = an active member with R3 (CEO, Sales, Site Engineer,
  Tech Support by default). `canSee()` adds the Super Admin inside the
  company (reads only: the questions come from the company's people, on their
  own AI settings). `Review::canOpen()` now includes R3.
- `ask()` (10 to 500 characters, product of the family) and `again()` (any
  R3 person; refused while the case has a busy run or was taken out), under
  a lock on the person's row: at most `OPEN_MAX` (3) busy runs and `DAY_MAX`
  (40) runs a day per person. Log `review.test_asked`. Dispatches
  `AnswerTestQuestion`.
- `sources()` (no AI): facts of the family's products with status approved
  or corrected (only the chosen product's when one was chosen), and cards of
  kind draft or added that are done with outcome approved, corrected or
  internal. Scored by the question's words (`tokens()`: plain, stop words
  out, a final s/es out) against the attribute and value (weight 2) and the
  product name (1). A question that names products by code is about those
  only. At most `MAX_FACTS` (30) facts and `MAX_ANSWERS` (10) answers, and at
  least `MIN_ANSWERS` (4) answers even when no word matches (selection
  knowledge). At most `CANDIDATES_MAX` (4,000) rows read. `public` is true
  only for facts with visibility public; answers are staff only.
- `step()`: as `Adding` (lock `testing:<tenant>`, `WINDOW` 5 s, `AI_BUDGET`
  38 s, `ATTEMPTS` 3, `RETRY_MINUTES` 1; waiting when not routed, no consent,
  capped or paused). No sources: done, not answered, no AI call. Otherwise
  `TaskRunner::personal($membership, 'test_answer', ...)`.
- `check()` (no AI): a sentence is kept when it names at least one source it
  was given (unknown refs dropped) and every number in it is in its sources
  (with the product name) or in the question; then `repeat`, then `extra`
  past `MAX_SENTENCES` (8). Reasons: `Testing::REASONS`. Answered only when
  the model said so and a sentence passed.
- `rate()`: the person who asked that run, when done; a note (3 to 500) is
  required for incomplete and wrong. The latest rated run is the case's
  verdict. Log `review.test_rated` (before / after rating, `wrong_or_missing`).
  Then `Gaps::family()`.
- `remove()`: the asker only; waiting runs fail; log `review.test_removed`;
  `Gaps::family()`.
- Gaps: `Gaps::wanted()` adds kind `test` for each case not removed whose
  rating is incomplete or wrong; it closes when a later run is rated right
  or the case is taken out.
- Job `AnswerTestQuestion` (unique per company for 60 s, 50 s limit).
  Schedule `testing-resume` every minute: busy runs due and untouched for 50 s.

### Prompt

New task `test_answer` ("Answer a test question"), internal, personal,
`resources/ai/tasks/test_answer/v1`: inputs `family`, `about`, `question`,
`sources` (`[{id, kind, text}]`). Answer `{answered, sentences: [{text,
sources}], missing, handoff}`. Kept apart from `answer`, which the public
advisor will run on public facts only: Test reads internal knowledge, so it
needs a provider allowed internal knowledge, and its routing must not move
the advisor's.

### Screens

- `/review/families/{family}/test` (form for R3; the family's questions with
  counts of each verdict), POST it.
- `/review/tests` (Yours / Everyone's; the Super Admin sees everyone's).
- `/review/tests/{case}` (`?run=` an earlier answer; while busy a meta
  refresh every 4 s for the first 3 minutes, `?wait=off` stops it): the
  question, the sentences with numbered citations and Staff only marks, the
  handoff chip, what the check removed, the cited sources (fact links for
  desk people), what was given but not used, the rating form, Ask again, Take
  it out, all answers.
- POST `/review/tests/{case}/again`, `/review/tests/{case}/remove`,
  `/review/answers/{run}/rate`, `/review/answers/{run}/retry`.
- Family summary: **Test** button (R3) and the verdict counts. Review home: a
  Test section with the latest three questions. Knowledge desk gaps: the new
  kind, a column, and a link to the test question for people who see tests.

### Tests

`tests/Feature/ReviewTestingTest.php` (8): who asks, sees and rates (R1,
R2, R3, CEO, Super Admin, other companies), retrieval of checked knowledge
only and the check of every sentence, a family with nothing checked answered
without AI, rating and the gap it opens and closes, asking again by someone
else, taking out, waiting for AI, retries, failure, limits, losing R3, the
resume schedule, retrieval bounds, and fixed query counts. Screens:
`/mnt/project-files/design/s7-part3-screens/`.

## Review app, part 4: weekly email and profile numbers (S7)

System plan 5.7 ("the single-use link in their weekly email"), 6.1 ("Waiting
for me", "My numbers") and the S7 row of the build order. Help pages:
`docs/help/weekly-email.md`, `my-profile.md`, `signing-in.md`, `people.md`.

### Tables (migration `2026_11_15_001100_create_weekly_email_tables`)

- `users` gains `timezone` (IANA name, empty: `config('brainbank.timezone')`,
  env `BRAINBANK_TIMEZONE`, default `America/Toronto`; an unknown name means
  UTC), `weekly_email` (default on), `weekly_day` (ISO 1 Monday to 7 Sunday,
  default 1) and `weekly_hour` (0 to 23, default 8).
- `weekly_emails` (model `App\Models\WeeklyEmail`): one row per company,
  person and `week` (`2026-W47`, the ISO week in the person's time zone;
  unique), made before sending so a week is mailed once. `status`
  (`WeeklyEmail::STATUSES`: queued, sent, nothing, stopped, failed, late),
  `cards` and `minutes` as sent, `token_hash` (sha256 of the link token,
  unique, null once used, replaced or ended), `link_expires_at`,
  `link_used_at`, `attempts`, `error`, `sent_at`. Rollback drops it and the
  four user columns.

### Weekly email (`App\Knowledge\WeeklyEmails`)

- Who: active accounts, not the Super Admin, with `weekly_email` on, for each
  active membership with R1 in a company whose contract covers today
  (`memberships()`).
- `plan()`: for each such person whose local day is `weekly_day` and local
  hour is at least `weekly_hour`, an `insertOrIgnore` row per company not
  yet done this week, then `SendWeeklyEmail` for it. A missed run is caught
  up the same local day only. Job `PlanWeeklyEmails` (unique for 15 min, 50 s
  limit); schedule `weekly-emails` every 15 minutes.
- `send()`: a row queued over `LATE_HOURS` (12) is `late`. The person and the
  membership are checked again (`stopped`), then `Review::suggestions()`
  counts what waits now; zero is `nothing`. A link token (48 characters,
  `LINK_HOURS` 72) is made for accounts that do not require two-step
  verification (`requiresTwoStep()`: Super Admin, CEO, platform team get the
  Review address instead); older links of the same person and company end.
  The mail is sent synchronously inside the job, so the link is never in the
  queue. Job `SendWeeklyEmail`: 3 tries, backoff 60 s and 300 s; `failed()`
  marks the row failed with the error and ends its link.
- Mail `App\Mail\WeeklyReminder` (text, `mail/weekly-reminder`): subject
  "N cards wait for you in Company (about M min)", up to 3 families with
  conflict counts, the link (with "You will still be asked for your two-step
  code" when two-step is on), the schedule, the profile address and the stop
  address. Headers `List-Unsubscribe` and `List-Unsubscribe-Post:
  List-Unsubscribe=One-Click` (RFC 8058) and `Auto-Submitted`.
- `User::booted()` ends a person's links when the password changes or the
  account is disabled (`endLinks()`).

### Link sign-in and stopping (`WeeklyEmailController`)

- GET `/sign-in/link/{token}` (throttle 20 a minute): a page with one button,
  so mail scanners use nothing up. Same person already signed in: Review in
  that company. Someone else signed in: 409 with Sign out. A link that does
  not work (unknown, used, replaced, expired, account or membership not
  active, two-step required but not set up): 410, one answer for all.
- POST it: the row locked, the link used (`link_used_at`, hash cleared), log
  `access.link_used`, the workspace set to the email's company. With two-step
  on: the code step (`SignIn::PENDING`, intended URL Review). Otherwise
  `SignIn::complete(..., 'weekly email link')`, so the session rules of
  members apply (14 days).
- `/weekly-email/stop/{user}`: `signed:relative` (`URL::signedRoute(...,
  absolute: false)`, so a host or scheme change behind the proxy does not
  break it), no sign-in, no expiry. GET shows a button; POST turns
  `weekly_email` off and logs `account.weekly_email_changed` (from: the link
  in the email). A POST with `List-Unsubscribe=One-Click` answers 204. The
  path is excluded from CSRF in `bootstrap/app.php`; the signature is the
  proof.
- PUT `/profile/weekly-email`: on or off, day, hour, time zone (one of
  `DateTimeZone::listIdentifiers()`); logs `account.weekly_email_changed`
  with what changed.

### Profile numbers (`App\Knowledge\Numbers`)

- `for($user, $company)`: this week (from Monday 00:00), this month and all
  time in the person's time zone, as UTC bounds. Five queries with
  conditional sums, each on an index that starts with the company and the
  person: `review_sessions` (sessions with `decided > 0`, minutes from
  `seconds`), `reviews` joined to `cards` grouped by action and conflict
  (undone ones out; skip apart from cards decided; conflicts resolved =
  settling decisions on conflict cards), `addition_statements` sent for
  review (with a card) of the person's additions, and `test_cases` asked.
- My profile: **Waiting for me** (R1 or the Super Admin inside the company:
  `Review::suggestions()`, **Start a session**, or **Open Review** for
  accounts that review on the company's behalf), **My numbers** (every
  membership, and the Super Admin inside a company), **Weekly email** (not
  for the Super Admin). The person page (`people.show`) shows the person's
  numbers.

### Tests

`tests/Feature/WeeklyEmailTest.php` (13): day, hour, time zone and summer
time, once a week, who gets none (nothing waiting, turned off, no R1, other
topics, no contract, disabled, Super Admin), one email per company with only
its cards, the link (button, once, workspace, two-step, CEO without link,
someone else signed in, expired, replaced, new password, disabled), stopping
from the email and by one-click, signatures, profile settings and their log,
a failing mail server, late rows. `tests/Feature/ProfileNumbersTest.php`
(4): every number by period and time zone, undone and skipped, one person in
one company, the profile and person page.
