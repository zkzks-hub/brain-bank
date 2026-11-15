# Publishing: the policy table, publish batches and the public copy

S9 part 1 (system plan A12 and the CEO desk's sign-off; architecture doc
section 8, "The public and internal gate"). Help page: `docs/help/publishing.md`.
Acceptance: only approved public facts reach the public database.

S9 is built in three parts:

1. **This part:** policy table, publish batches, the public database, roll back, withdrawals.
2. Site sync (docs/SITE-SYNC.md): change batches pulled by the connector, apply and undo on the site (A13, W1, W2).
3. CEO desk screens (docs/DESK.md): overview, public preview with one-tap keep internal, tasks view (C).

Boosts (plan 8.7) were built in S3 part 4.

## The rule

A fact is in the public copy only while ALL of these hold:

1. `status` is approved or corrected (`Fact::SETTLED`);
2. `visibility` is public and `held_internal_at` is null;
3. its `kind` is public in the company's **signed** policy (`Policy::publicKinds`);
4. its product is in the current export of one of the company's families (for adding only);
5. a **signed** publish batch put it there, with the value the company holds now
   (`own_value` / `own_unit` when corrected).

Putting a fact in always needs a signed batch. Taking one out never waits:
`PublicCopy::withdraw` removes a row as soon as 1 to 3 stop holding, the fact
is gone, or its value, unit, kind or product no longer match the row
(reasons `PublicCopy::REASONS`).

## Databases

- **Core** (migration `2026_11_15_001500_create_publishing_tables`):
  `publish_policies` (versions: draft, signed, replaced, discarded; `rules`
  kind => public | internal), `publish_batches` (`PublishBatch::STATUSES`,
  counts, `digest` of the prepared list, who prepared / signed / rolled back),
  `publish_items` (add / change / remove, public row `before` and `after`,
  `outcome`), `publish_withdrawals` (fact taken out without a batch, with the row).
- **Public** (migration `2026_11_15_001600_create_public_copy_tables`, runs on
  the `public` connection, its own database user): `public_facts` (unique
  tenant + fact id), `public_entities` (products with at least one public fact:
  title, code, URL, family names, count), `public_meta` (per company: batch
  number, policy version, counts). No foreign keys to core. Written only by
  `App\Publishing\PublicCopy::apply`, in one transaction of the public database,
  under a cache lock per company (`publishing:{tenant}`). Every write that
changes rows asks for the company's next change batch for its site
(`SiteSync::changed`, docs/SITE-SYNC.md).

The public advisor (S11) gets the public credentials only.

## Code (`app/Publishing`)

- `Policy`: `current()`, `proposal()`, `publicKinds()`, `propose()` (K4, or
  a K5 member, or the Super Admin), `sign()` (a company member with K5, never
  the Super Admin; replaces the signed version, makes prepared batches stale,
  then `PublicCopy::recheck`), `discard()`. `DEFAULTS` for the first proposal:
  spec, application, compatibility and limitation public; other internal.
- `Batches`: `canSee` (Super Admin, CEOs, K3, K4, K5), `canPrepare` (K4),
  `canSign` (member with K5), `canRollBack` (K4 or K5). `diff()` compares the
  eligible facts with the public rows: removals, then changes, then additions,
  by fact id, at most `MAX_ITEMS` (5,000; the rest is `more`). `prepare()`
  (one open batch per company; needs a signed policy and a difference).
  `sign()` (password checked by the controller; refuses the preparer; recomputes
  the diff and compares the digest and the policy: on a difference the batch
  becomes `stale`). `work()` is the job (`App\Jobs\PublishBatch`, released for
  30 s when the company's lock is busy): publishing re-checks each added or
  changed fact (`skipped` when no longer allowed or no longer the same row);
  the roll back (latest published batch only, needs a reason) deletes what the
  batch added, and for changes and removals puts the `before` row back only
  while the fact may be shown and still has that value (`restored`), else
  leaves it out (`left_out`). `discard()`, `retry()` (failed only).
  `sweep()` (schedule, every five minutes): withdrawal job for each company
  with a public copy; batches the job stopped on for `STUCK_MINUTES` (15):
  signed or rolling back are sent again, publishing becomes failed (or
  published when `public_meta` already names it: the job stopped after the
  public transaction).
- `PublicCopy`: `row()`, `eligible()`, `exposable()`, `reason()`, `rows()`,
  `recheck()` (after the current transaction: up to `SYNC_MAX` 200 named facts
  are withdrawn at once, waiting at most `LOCK_WAIT` 5 s for the lock;
  otherwise, or on an error, `App\Jobs\WithdrawPublicFacts`), `withdraw()`,
  `apply()`, `stats()`, `tenants()`.

### Hooks

- `FactDesk::history()` (every single decision, visibility change, hold and
  undo of the desk and the review app) calls `PublicCopy::recheck` for the
  fact when it was or is public. `FactDesk::undoBulk()` for its facts.
- `CrossCheck::save()` for facts that were public and whose sources moved.
- `FactDesk::visibility()` refuses "public" outside the signed policy
  (no policy, or the kind internal).

## Screens (inside the current company)

- `/publish` (`publish`): the public copy numbers (`public_meta`; the page
  still opens when the public database is down), the open batch, batches
  (keyset 20), the signed policy, withdrawals of the last 7 days.
- `/publish/policy`: signed version as the policy table (kinds plus the
  always internal and not collected rows), proposal form, signature, earlier versions.
- `/publish/batches/{batch}`: details, items by action (keyset 100) with
  before and after values and the outcome, sign (password), discard, retry,
  roll back (reason).
- Shell: **Publish** (icon `globe`) for `Batches::canSee`, in the tab bar
  only when it has room. The fact page says which batch put a public fact in
  the public copy, and why a fact cannot be made public.

Signing routes are throttled to 6 a minute.

## Activity log and bell

Area **Publishing** (`publish.`): `policy_proposed`, `policy_signed`,
`policy_discarded`, `batch_prepared`, `batch_signed`, `batch_discarded`,
`batch_retried`, `batch_stale`, `batch_published`, `batch_failed`,
`batch_rolling_back`, `batch_rolled_back`, `rollback_failed`, `facts_withdrawn`.
Notice kinds: `signoff` (K5 members: a proposal or a batch waits) and
`publish_news` (whoever prepared, signed or rolled back the batch; the Super
Admin too when it fails).

## Tests

`tests/Feature/PublishingTest.php`. Tests roll back both databases
(`TestCase::$connectionsToTransact`), and the public database is emptied with
`migrate:fresh` (`TestCase::setUpTraits`). `TestCase::signedPolicy()` gives a
company a signed policy.
