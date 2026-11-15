# Site sync: change batches for the company's site

S9 part 2 (system plan A13, W1, W2; architecture doc section 4, "pull approved
changes, a person applies them, with undo"). Help page: `docs/help/site-sync.md`.
Protocol: `docs/CONNECTOR.md`, "Change batches". Plugin side:
`connector/wordpress/README.md`, "Change batches (0.4.0)".
Acceptance: apply and undo work on the local site.

## The rule

The site shows, for each product, the facts of the **public copy** (the
public database, docs/PUBLISHING.md) and nothing else. Brain Bank never calls
the site: the connector plugin pulls change batches, and a person with
administrator rights there applies each one.

- A fact reaches the site only through a batch a person applied, and only
  when the public copy holds it, as it is, at the moment the site fetches the
  page with that product. A fact withdrawn after the batch was made is never
  sent.
- Undo puts back what each product showed before, **minus** every fact that
  is no longer in the public copy as it was. It can never bring back
  something internal.
- `site_products` is Brain Bank's record of what the site shows. Only the
  site's own reports (finish) change it, from what the site was sent.

## Tables (core, migration `2026_11_15_001700_create_site_sync_tables`)

- `site_products`: tenant + site id, `facts` (`[{id, kind, attribute, value,
  unit}]` by fact id), `hash` (sha256 of that JSON), `facts_count`,
  `missing` (the site said it does not have the product: facts empty, hash of
  what was sent, so it is not sent again until that changes), `batch_number`.
- `site_batches` (`SiteBatch::STATUSES`): number per company, `full`,
  counts (`products_set`, `products_cleared`, `facts`, `facts_removed`: facts
  the site shows that leave or change value, `more`), `public_batch`,
  `digest`, `prepared_by` (null: Brain Bank itself), `site_user`,
  `started_at`, `applied_at`, `written`, `missing`, `undo_user`,
  `undo_started_at`, `undone_at`, `restored`, `left_out`, `plugin_version`.
- `site_batch_items`: one product of a batch, `set` or `clear`, `facts` (as
  prepared), `before` (the record when prepared), `sent` / `sent_at` (apply),
  `restore` / `restore_at` (undo).

## Code (`App\Publishing\SiteSync`)

- `diff()`: reads the public copy in pages of 2,000 rows (keyset on site id
  and row id), one hash per product, against `site_products`: products to
  clear (in the record, not in the public copy) first, then products to set
  (hash differs; every product for a full batch), each by site id, at most
  `MAX_PRODUCTS` (2,000; the rest is `more`).
- `prepare()`: under the company row lock. Nothing while a batch is applying
  or undoing. A waiting batch with the same digest stays; otherwise it is
  `replaced` by a new one (a full waiting batch keeps the next one full). When
  nothing differs, the waiting batch is replaced by nothing. W1 prepares a
  full batch from the screen (`/site-sync/full`).
- `start()`, `page()`, `finish()`: the connector's side (below).
- `undoable()`: the batch being applied, else the latest finished batch when
  it is `applied`. One undo only: an undone batch, or an older one, cannot be
  undone.
- `sweep()`: every five minutes (`site-sync-sweep`), a `PrepareSiteBatch`
  job (unique per company until it runs) for each switched-on connector.
- `changed()`: `PublicCopy::apply` calls it after every write that changed
  rows (publish, roll back, withdrawals), so a batch waits within seconds.

## The site's steps

1. `start` (apply: `ready` to `applying`; undo: to `undoing`, and the waiting
   batch is replaced, since it was made against what the site showed).
   Starting again resumes.
2. `items` pages (`PAGE` 50 at most; the plugin asks 25): each product's list
   filtered by `stillPublic()` against the public copy now; stored in `sent`
   or `restore`.
3. Full batches only: the plugin clears every product it did not write in
   this batch.
4. `finish`: refused while a product was never fetched. The record follows
   what was sent (missing products are remembered as missing). Then the next
   batch is prepared.

## Screens (inside the current company)

- `/site-sync` (`site-sync`): what the site shows, the public copy numbers
  (the page opens when the public database is down), the waiting or working
  batch (with a warning when facts leave the site, and when the site has been
  silent for `STOPPED_HOURS` 24), the latest exports, the batches (keyset 20;
  replaced ones counted, not listed). **Prepare a full batch** for W1.
- `/site-sync/batches/{batch}`: details, products (keyset 100, filter
  updated / cleared) with the facts after and those leaving, the state on the
  site.
- Shell: **Site sync** (icon `sync`) for `SiteSync::canSee`: the Super Admin,
  CEOs, W1, W2.

## Activity log and bell

Area **Site sync** (`sync.`): `batch_ready` (system or the W1 person),
`batch_applying`, `batch_applied`, `batch_undoing`, `batch_undone` (actor
`connector`, with the site user's name under "On the site by"). Notice kind
`site_batch`: the company's W2 members, when a batch starts waiting (a newer
one replacing it is not news again).

## Never read back

The plugin's block carries `data-brain-bank-details`. `Knowledge\Text::html`
drops it when a product page is read as a source, the plugin does not show it
to its own page reads, and `bbc_stable_page` strips it from a cached page. So
the site never becomes a source of Brain Bank's own published facts.

## Tests

`tests/Feature/SiteSyncTest.php` (12): preparing and replacing, the sweep,
applying with a withdrawal during the apply, corrections and clears, missing
products, refusals and resume, tenant isolation, both undo cases, full
batches, the screens and who sees them, the never-read-back rule, and the
real publishing path end to end. The plugin: `connector/wordpress/tests/
checks.php` (faked answers) and `ci.sh` (a real Brain Bank and WordPress:
publish, apply, withdraw and correct, undo, apply again, on a block theme and
a classic theme, with the product pages read as a visitor).
