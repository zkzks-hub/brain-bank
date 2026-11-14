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
4. Family screen: "Check again" queues the job again (a stuck check can be
   restarted after 10 minutes). The report downloads as CSV.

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
