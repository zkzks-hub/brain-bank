# Catalog: families and the defect report

S4 part 3 (system plan A5, A6; architecture doc section 6, step 1 "Reconcile").
The site sends a family through the connector (docs/CONNECTOR.md). When the
export is complete, the family points at it and a queued job makes its defect
report with plain rules. No AI is used, nothing on the site changes.

## Tables

- `catalog_families`: one per company and family slug. `current_export_id` is
  the latest complete export (what the pipeline reads); `latest_export_id` is
  the latest export in any state. `check_status` (queued, running, done,
  failed), `checked_export_id`, `checked_at` and the totals (`defects`,
  `products_with_defects`, `defect_counts`) describe the report. A report
  counts only while `checked_export_id = current_export_id`.
- `catalog_defects`: one row per problem and product of one export, written
  again from scratch on every check. Indexes start with `tenant_id`.

## Flow

1. Start of an export: `CatalogFamily::started()` makes or renames the family.
2. Finish: `CatalogFamily::completed()` points the family at the export and
   queues `App\Jobs\CheckFamily` (after the commit).
3. The job runs `App\Catalog\Reconcile::run()`: 50 products at a time through
   `App\Catalog\Checks::item()`, then duplicate codes across the company.
4. Family screen: "Check again" queues the job again. A check or a listing
   still queued or running after `CatalogFamily::STUCK_MINUTES` (10) is shown
   as stuck and can be started again (`checkIsStuck()`, `sourcesAreStuck()`;
   the screens and the controllers use the same methods). The report
   downloads as CSV.

## Checks (`App\Catalog\Checks`, `App\Catalog\Html`)

| Kind | What |
|---|---|
| Duplicate code | Same code (case and outer spaces ignored) on more than one product, across the current export of every checked family. A product sent in two families counts once. Refreshed for every family on each check. |
| Missing field | No name, no code, no description (content and short description empty), no image, no datasheet (no PDF link or PDF attachment), empty ACF spec fields (layout fields skipped). |
| Broken HTML | Tag never closed, closing tag with no opening, tags closed in the wrong order, tag cut before its ">". End tags HTML allows to leave out (p, li, td...) are not reported. Comments, scripts and styles are skipped. |
| Leftover markup | Word formatting, page-builder shortcodes, inline font or colour styles, `<font>`, script/style in text, HTML shown as text, doubled entities, escaped line breaks, runs of empty paragraphs, non-block comments, Markdown, placeholder text. |
| Contradictory values | The same spec name (ACF label, WooCommerce attribute, two-cell table row, "Name: value" list line) with different values. Values are compared without case, spaces, degree signs or dash styles, and by their numbers. Also a sale price not below the regular price, and "out of stock" with stock on hand. |
| Too many terms | A product linked to 15 or more terms of one taxonomy (`Checks::TERMS_LIMIT`): the "every industry on every product" problem. |
| Cut by the connector | Values the connector cut to fit 512 KB (`fields.truncated`). |

Checked text: content, short description and every text meta value whose key
does not start with `_` and that is not JSON. Underscore meta is the site's own
bookkeeping (builder data, ACF keys, WooCommerce internals).

## Screens

- `/platform/companies/{id}/families` (A5): each family, products, export,
  report state, next step.
- `/platform/companies/{id}/families/{family}` (A6): pipeline, filters by
  kind, products with their defects, Check again, Download the report.
- Super Admin only. Inside a company's workspace the rail's Families item
  opens the company's families.

## Sources and snapshots

S4 part 4 (system plan A9; architecture doc section 6, step 2 "Snapshot").
After the defect check, each product of the family's current export gets its
sources listed, and a copy of each one is kept with its date and sha256. No AI
is used. Extraction (step 3) reads these copies, so a fact can always point at
the exact file it came from.

### Which sources

`App\Catalog\Sources::candidates()` reads the export, per product:

| Kind | From | Origin |
|---|---|---|
| Product page | the product's address, published products only (the site cannot show a draft) | site |
| Datasheet | attachments with a PDF type, `pdf_links`, and `.pdf` links in the text | site, or outside when on another host |
| Manufacturer page | other links in the content, short description and the site's text meta (not `_` keys), up to 20 per product; images, scripts and archives skipped; links to the site's own pages skipped | outside |

**Site** files are sent by the connector after the export (docs/CONNECTOR.md
"Source files"): Brain Bank never calls the site, and rfid.local is not
reachable from the server anyway. **Outside** sources are fetched by Brain
Bank, only from the company's **allowed source list** (manufacturer sites,
standards bodies, the regulator). A host also allows its subdomains; "www." is
dropped. A link to any other host is listed as "not on the allowed list", and
the Sources screen groups those by host with an **Allow** button.

### Tables

- `source_hosts`: the allowed list, per company.
- `catalog_sources`: one address per product (by the product's id on the
  site), kept across exports. `status`: waiting, stored, failed (gave up after
  3 tries, 10 minutes apart), blocked (host not allowed). `checked_at` is when
  the content was last confirmed.
- `catalog_snapshots`: one row per different content of a source: sha256,
  size, type, path, HTTP status and final address after redirects. Same
  content again only moves `checked_at`; a changed one adds a row (the "stale
  fact" check of S6 reads this history).
- Files on the `tenant_files` disk at `<tenant>/sources/<aa>/<sha256>.<ext>`,
  outside the web root. Named by content, so a datasheet linked from 80
  products is stored once.
- `catalog_families.sources_*`: state of the family's last listing.

### Flow

1. Export finished: `FindSources` is queued after `CheckFamily`.
2. `Sources::find()` lists candidates 100 products a round and writes new
   sources (existing ones keep their history). An outside source stored more
   than 30 days ago is due again.
3. `FetchSources` (one per company at a time) starts fetches of waiting
   outside sources for `Sources::FETCH_WINDOW` (15 s), then queues itself
   again while more are due. Its limit is 50 s: the last fetch may take the
   fetch deadline (15 s) plus one slow address lookup (10 s) plus storing
   (5 s); `tests/Feature/QueueWorkerTest.php` keeps the sum under the limit. The same
   address fetched for another product within the hour is copied, not fetched
   again. An hourly schedule picks up anything left waiting.
4. The site sends its page and PDFs (connector 0.2.0, `connector/wordpress/README.md`
   "Pages and PDFs"): after the last part, a few products per request, only
   the files `files/check` says are missing.

### Fetch rules (`App\Catalog\Fetcher`)

http(s) only, on ports 80 and 443 only; the host and every redirect (at most
3) must be on the allowed list; every address of the host must be public
(`App\Support\PublicHost`: no private, local, link-local, carrier-grade
100.64.0.0/10, reserved or multicast ranges) and the connection is pinned to
the address checked; 5 s to connect,
15 s for the whole fetch, every redirect included (`Fetcher::DEADLINE`); at
most 8 MB; only web pages, PDFs (also when sent as
`octet-stream`) and plain text are kept. User agent `BrainBankSnapshot/1.0`.

### Screens

- `/platform/companies/{id}/sources` (A9): allowed list (add, remove, allow a
  linked host), filters by family, type and state, every source with its last
  copy.
- `/platform/companies/{id}/sources/{source}`: address, origin, every stored
  copy with its fingerprint, **Download** (always as a file, never shown inside
  Brain Bank), **Fetch again** for outside sources.
- Family screen, step 3: counts and **List again**.
- Log actions: `catalog.sources_requested`, `catalog.source_refetch_requested`,
  `catalog.snapshot_downloaded`, `catalog.source_host_added`,
  `catalog.source_host_removed`.
