# Knowledge pipeline

Stage S5 (system plan module 7; architecture doc section 6, steps 3 to 7).
The catalog intake (docs/CATALOG.md) stores a dated copy of every source of
every product. The pipeline turns those copies into checked statements, then
facts with their agreement across sources, then drafts and review cards routed
to the right department.

| Part | Step | AI | State |
|---|---|---|---|
| 1 | Source text, parts, extract statements, quote check | Extract only | Built |
| 2 | Cross-check: units and names normalised, facts with agree / conflict / single source | No | Next |
| 3 | Tier B drafts, cards by topic (T1 to T7) routed to departments, queue order | Drafts only | Later |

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
  progress, pass rate, cost, **Read the sources** (POST
  `/platform/companies/{id}/families/{family}/extract`).
- `/platform/companies/{id}/families/{family}/statements`: totals, sources not
  read (failed / skipped / waiting with the reason), Kept and Dropped tabs with
  one tab per reason, filters by kind and product, keyset pagination (50).
  Only statements of the latest snapshot of each source are shown.
- Log action: `knowledge.extraction_requested` (counts, family).

### Tests

`tests/Feature/StatementsTest.php`: quote check cases, web page cleaning, PDF
text with pages (a real PDF built in the test), parts and choosing, the whole
flow with a faked model, resume after a stopped worker, retries and waiting
for AI, tenant isolation, access, and the job's time limit.
