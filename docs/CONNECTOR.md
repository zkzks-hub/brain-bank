# Site connector

The client's website sends its catalog to Brain Bank, one family at a time
(system plan 12, build step S4), and pulls its change batches (S9 part 2,
docs/SITE-SYNC.md). The site always starts the call. Brain Bank never calls
the site; the site changes only when a person there applies a batch.

S4 part 1 built the receiving end: this protocol, the tables, and the
connection screen. S4 part 2 built the plugin on the site,
`connector/wordpress/brain-bank-connector` (install and use:
`connector/wordpress/README.md`).

## Setting up a company

Platform, Companies, the company, **Site connection** (`/platform/companies/{id}/site`):

1. **Make the secret.** The screen shows the Brain Bank address, the connector
   id and the secret **once**. The secret is stored encrypted with `APP_KEY`;
   only its last four characters are shown again.
2. Tick **Accept requests from the site** and save.
3. Enter the three values in the connector on the site, and press its test button.

**Make a new secret** replaces the old one at once. Switching the connection
off refuses every request; exports already received are kept. A company
without a running contract is refused too (`paused`). Every change is in the
company's activity log (area "Site connection and catalog").

## Signing

Every request carries four headers:

| Header | Value |
|---|---|
| `X-Brain-Bank-Connector` | the connector id (`bbc_…`) |
| `X-Brain-Bank-Time` | Unix time in seconds |
| `X-Brain-Bank-Nonce` | 16 to 64 characters `[A-Za-z0-9_-]`, new for every request |
| `X-Brain-Bank-Signature` | lowercase hex HMAC-SHA256 with the secret over the text below |

```
v1\n{time}\n{nonce}\n{METHOD}\n{/path}\n{sha256 hex of the raw body}
```

`/path` is the path only, for example `/api/connector/ping` (no host, no query).
An empty body hashes as the empty string. Reference: `App\Connector\Signature`.

A request is refused when the time is more than 300 seconds off the server's
clock, when the signature does not match, or when the nonce was seen before.
Bodies over 8 MB are refused. Each address may make 120 requests a minute.
There is no session and no cookie on these routes.

**The development copy has a site password** (basic auth on the whole site,
docs/SETUP.md). The connector sends that user and password as well, in the
usual `Authorization: Basic` header. No path is left open without it.

Refusals answer JSON `{"error": "<code>"}`:

| Status | Code | Meaning |
|---|---|---|
| 401 | `unknown_connector` | no connector with that id |
| 401 | `bad_headers` | a header is missing or malformed |
| 401 | `clock` | time more than 5 minutes off |
| 401 | `signature` | the signature does not match the secret |
| 401 | `replayed` | the nonce was used before |
| 403 | `connector_off` | the connection is switched off |
| 403 | `no_secret` | no secret, or it cannot be read after an `APP_KEY` change |
| 403 | `paused` | no contract covers today |
| 413 | `too_large` | body over 8 MB (refused on `Content-Length` before the body is read) |
| 429 | `rate_limited` | over 120 requests a minute; `Retry-After` says how many seconds until the next minute starts |
| 503 | `updating` | a deploy is waiting for its migrations (under a minute); `Retry-After: 30` |

How plugin 0.3.0 answers them: `rate_limited`, `replayed`, `updating`, any
5xx and no answer at all are passing, so the step waits (at least
`Retry-After`) and runs again, 5 times, then offers Resume with the send's
place kept. The connection refusals (401 and 403 above) stop the send with its
place kept; Resume goes on once the connection is fixed. Anything else
(invalid data, products changed, export failed) fails the send.

The last refusal and its time show on the connection screen. The same refusal
again within a minute is not written again, so a flood of bad requests costs
no database writes.

## Endpoints

All under `/api/connector`, JSON in and out.

**`POST /ping`**, body `{}`: `{"ok": true, "protocol": 1, "company": "…", "server_time": …, "max_chunk_items": 100, "max_items": 20000}`.

**`POST /exports`** starts an export of one family:

```json
{
  "export_key": "uuid made by the site",
  "family": {"site_id": 57, "slug": "mount-on-metal-tags", "name": "Mount-On-Metal Tags"},
  "items": 230,
  "chunks": 3,
  "site_user": "the site user who pressed Send",
  "site_url": "http://rfid.local",
  "plugin_version": "0.1.0"
}
```

`chunks` is between `ceil(items / 100)` and `items`; 0 only when `items` is 0.
201 with the export state. Sending the same start again answers 200 with the
same export; the same key with other numbers answers 409 `export_key_taken`.
Starting a family while an earlier export of it is still arriving marks the
earlier one failed.

**`PUT /exports/{export_key}/chunks/{n}`**, `n` from 1, in any order:

```json
{"items": [{
  "site_id": 4001,
  "kind": "product",
  "sku": "MOM-1",
  "title": "…",
  "status": "publish",
  "url": "http://rfid.local/product/…/",
  "modified_at": "2026-10-04T12:00:00Z",
  "fields": {"…": "everything the defect report and snapshots need, as the site has it"}
}]}
```

1 to 100 items; `fields` up to 512 KB each and kept exactly as sent (these
routes skip Laravel's string trimming and empty-to-null conversion). A chunk
sent again with the same body answers 200 `"chunk": "already_received"`; with
another body 409 `chunk_differs`. The same `site_id` twice in one export is
422 `duplicate_item`. Invalid items answer 422 `invalid` with `fields`.

**`GET /exports/{export_key}`**: the state, to resume after an interruption.

**`POST /exports/{export_key}/finish`**: 200 `complete` when every chunk and
item arrived, else 422 `missing_chunks` with the `missing` numbers, or
`item_count`. Finishing twice is harmless. A finished export never changes.

### Source files

After `finish`, the site sends its own sources of that export (docs/CATALOG.md
"Sources and snapshots"): the product page as shown to visitors and the PDFs
in its uploads. Brain Bank takes only addresses the export itself names for
that product (its `url` for `page`, a PDF attachment or `pdf_links` entry on
the site's host for `datasheet`). The export must be `complete`.

**`POST /exports/{export_key}/files/check`**, up to 50 files:

```json
{"files": [{"site_id": 4001, "kind": "datasheet", "url": "http://rfid.local/wp-content/uploads/tag.pdf", "sha256": "…"}]}
```

Answers each file in order with `"answer"`: `send`, `have` (the same sha256 is
stored; its date is confirmed) or `refused` (not named by this export).

**`POST /exports/{export_key}/files`**, one file, base64 in the signed body:

```json
{"site_id": 4001, "kind": "page", "url": "http://rfid.local/product/…/", "content": "base64…"}
```

200 `{"stored": "new" | "unchanged", "sha256": "…"}`. Files up to 6 MB (413
`file_too_large`), so the body stays under 8 MB. A datasheet must start with
`%PDF-` (422 `not_a_pdf`), a page must be HTML (422 `not_a_page`); an address
the export does not name is 422 `not_in_export`; an export not complete is 409
`export_not_complete`.

An export with no chunk for 24 hours is marked failed by the hourly clean-up,
which also forgets nonces older than 10 minutes (`App\Connector\Housekeeping`).

### Change batches

The public facts Brain Bank prepares for the site (docs/SITE-SYNC.md). Every
parameter is in the signed body: the query string is not signed, so these
routes read none.

**`GET /site-batches`**: what waits, what the site is working on, and what it
can undo:

```json
{"ready": {…state…} | null, "working": {…} | null, "undoable": {…} | null,
 "recent": [{…}], "shown": {"products": 3, "facts": 4}, "page_max": 50}
```

A state: `number`, `status` (ready, applying, applied, undoing, undone,
replaced), `full`, `products_set`, `products_cleared`, `facts`,
`facts_removed` (facts the site shows that leave or change value), `more`,
`prepared_at`, `applied_by`, `applied_at`, `undone_by`, `undone_at`,
`undoable`. **`GET /site-batches/{number}`** answers one state.

**`POST /site-batches/{number}/start`**, body
`{"mode": "apply" | "undo", "site_user": "…", "plugin_version": "0.4.0"}`:
apply takes a `ready` batch (`applying`); undo takes the latest applied batch
or the one being applied (`undoing`) and replaces the waiting one. Starting
the same again answers 200 (resume). Refusals: 409 `replaced` (a newer batch
replaced it: check again), 409 `not_ready`, 409 `not_undoable`, 404
`unknown_batch`.

**`POST /site-batches/{number}/items`**, body
`{"for": "apply" | "undo" | "preview", "after": 0, "limit": 50}`: one page of
products in site id order after `after`, and `next` (the `after` of the next
page, or null on the last):

```json
{"items": [{"site_id": 4001, "action": "set", "facts": [
  {"id": 77, "kind": "spec", "attribute": "Read range", "value": "6", "unit": "m"}]},
  {"site_id": 4002, "action": "clear", "facts": []}], "next": 4002}
```

`set` is the product's whole list (replace what it shows), `clear` removes
it. Each list is checked against the public copy at that moment: facts no
longer public are left out (a product left with none is `clear`). For apply
and undo, what was sent is stored, so the finish knows what the site shows;
fetching a page again sends it again. `preview` also gives `before` and
stores nothing. 409 `wrong_state` when the batch is not in the step asked for.

**`POST /site-batches/{number}/finish`**, body
`{"mode": "apply" | "undo", "site_user": "…", "missing": [4003]}`:
`applied` or `undone`. `missing`: products the site does not have (at most
2,000); Brain Bank sends them again only when their facts change. 422
`not_finished` while a page was never fetched. Finishing twice is harmless.

### The website advisor

The site relays its visitors' questions (docs/ADVISOR.md). Under
`/api/connector/advisor`, signed the same way, with its own rate limit (600 a
minute per address; the visitor, conversation and company have their own
limits). Refusals are `{"error": code}`, with `Retry-After` on 429.

| Request | Body | Answer |
|---|---|---|
| `GET /status` | `{}` | `{"enabled", "available", "topics", "retention_days", "lead_days"}` |
| `POST /conversations` | `visitor`, `consent: true`, `page` | 201 `{"conversation", "ref", "turns_left", "note", "topics"}` |
| `POST /conversations/{handle}/messages` | `visitor`, `question`, `page` | one turn (below) |
| `POST /conversations/{handle}/feedback` | `visitor`, `turn`, `rating` (`up`, `down` or null) | `{"ok": true}` |
| `POST /conversations/{handle}/brief` | `visitor` | `{"conversation", "ref", "brief"}`: the enquiry brief, plain text (at most 4,000 characters; 10 an hour per visitor) |
| `POST /conversations/{handle}/lead` | `visitor` | `{"ok": true, "ref", "first"}`: the visitor sent the site's enquiry form; `first` is false when it was known |

`visitor`: 16 to 64 of `A-Z a-z 0-9 _ -`, made by the site (a first-party
cookie), the same for every request of the conversation; Brain Bank keeps a
keyed hash of it only. `page`: the visitor's page; Brain Bank keeps it without
query and fragment.

A turn: `{"conversation", "turn", "status", "answer": [{"text", "sources": [n]}],
"sources": [{"n", "product", "attribute", "value"}], "products": [{"title",
"code", "url"}], "clarify", "say", "handoff": {"offered", "reason", "say"},
"note", "turns_left"}`. Statuses: `answered`, `partial`, `not_answered`,
`handoff`, `failed`, `limited` (`limit`: `conversation`, `day_turns`,
`day_spend`; nothing stored). It takes up to about 20 seconds; the site waits
25 and then shows its contact form.

`ref` (`W-` and a number) names the conversation for people: it heads the
brief, the site's analytics events carry it, and the Advisor screen finds it.
The handle stays between the site and Brain Bank. Brief and lead are answered
for an ended conversation too (forms are filled in later).

Codes: `advisor_off` 403, `limited` 429 (no new conversation today),
`not_found` 404 (unknown handle, another visitor or company), `ended` 410
(idle for 2 hours: start a new one), `question` 422 (2 to 500 characters),
`too_fast` 429 (first question within 2 seconds), `rate_limited` 429, `busy`
409 (a question of this conversation is being answered), `invalid` 422.

## Where the data goes

| Table | Holds |
|---|---|
| `site_connectors` | one per company: id, encrypted secret, switch, last contact, last refusal |
| `connector_nonces` | nonces seen in the last minutes |
| `catalog_exports` | one push of one family: counts, state, who sent it |
| `catalog_export_chunks` | which chunks arrived, with the sha256 of each body |
| `catalog_items` | one row per product per export: site id, code, title, status, address, sha256 of its fields |
| `catalog_item_bodies` | the fields JSON (big text in its own table) |
| `site_batches`, `site_batch_items`, `site_products` | change batches and what the site shows (docs/SITE-SYNC.md) |

Every table carries `tenant_id` and its indexes start with it. An export is a
fixed record of what the site said at that time; the defect report (S4 part 3)
and the snapshots (S4 part 4) read the latest complete export of a family.
