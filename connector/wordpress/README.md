# Brain Bank Connector (WordPress)

The plugin on the client's site that sends its WooCommerce catalog to Brain
Bank, one family at a time, over the signed protocol in `docs/CONNECTOR.md`.
It only reads products; nothing on the site is changed.

```
brain-bank-connector/
  brain-bank-connector.php   plugin header, loads the parts
  includes/signature.php     signing rule (plain PHP, also tested by Brain Bank's own tests)
  includes/settings.php      connection settings, secret encrypted with the site's salts
  includes/client.php        signed calls, refusal codes in words, Test connection
  includes/items.php         one item per product: content, meta (ACF too), terms, WooCommerce view, attachments, PDF links
  includes/export.php        start, parts, finish, resume
  includes/site-files.php    which pages and PDFs a product names (plain PHP, same rule as Brain Bank)
  includes/files.php         after the parts: reads and sends each product's page and PDFs
  includes/admin.php         Tools > Brain Bank
  assets/admin.js            drives a send one part per request (no long PHP request)
  uninstall.php              removes the plugin's options
tests/
  ci.sh                      the whole plugin test: scratch WordPress + WooCommerce + local Brain Bank (CI job "plugin")
  seed.php                   fills an EMPTY scratch WordPress + WooCommerce with test products
  checks.php                 checks inside WordPress with Brain Bank's answers faked (updating, refusals, screen)
  send-family.php            the Send button from the command line
  brain-bank.php             Brain Bank side of ci.sh (test company, "updating" on and off, what arrived)
  mu-scratch-site.php        scratch sites only: the family taxonomy the RFID site has
```

## Install on the local site (rfid.local)

1. Copy the folder `brain-bank-connector` to
   `C:\xampp\htdocs\rfid\wp-content\plugins\` (or upload the zip in
   Plugins, Add New, Upload Plugin).
2. Plugins: activate **Brain Bank Connector**.
3. In Brain Bank: Platform, Companies, RFID Canada, **Site connection**: Make
   the secret, tick **Accept requests from the site**, save.
4. On the site: **Tools, Brain Bank**. Paste the address, the connector id and
   the secret. While Brain Bank's site has a site password, enter its user and
   password too. Save.
5. Press **Test connection**. It should say "Connected to Brain Bank as RFID Canada".
6. In **Families**, press **Send** on one family. The row shows each part as
   it goes and ends with "N products received by Brain Bank". The export shows
   on Brain Bank's Site connection screen.

The values can also be set in `wp-config.php` instead of the screen:
`BRAIN_BANK_URL`, `BRAIN_BANK_CONNECTOR_ID`, `BRAIN_BANK_SECRET`,
`BRAIN_BANK_SITE_USER`, `BRAIN_BANK_SITE_PASSWORD`.

## How a send works

- **Start** fixes the plan: the family's products (child terms included;
  published and scheduled, plus draft, pending and private only when **Also
  send products visitors cannot see** is ticked), lowest id first, cut into
  parts of at most 100 products and about 3 MB of text. The plan is kept in the
  option `bbc_job_{term_id}`.
- **Parts** go one per browser request. A part sent again has the same bytes,
  so Brain Bank answers "already received". When Brain Bank is busy, out of
  reach, or being updated (right after a deploy it answers 503 `updating` for
  under a minute, with `Retry-After: 30`) the screen waits and tries again
  (5 times: 5, 10, 20, 40, 60 s, or longer when Brain Bank asks), then offers
  **Resume**. Nothing is lost: the send keeps its place.
- A refusal about the connection (wrong secret, switched off, paused
  contract, clock) stops the send but keeps its place: fix the connection,
  then **Resume**. Other refusals (invalid data, products changed) fail the
  send; **Send** starts it again.
- **Finish**: parts Brain Bank reports missing are sent again.
- If products change during a send, Brain Bank refuses the part
  (`chunk_differs`) and the row says to start the family again.
  **Start again** drops the send under way.
- A product's fields stay under Brain Bank's 512 KB limit: very long meta
  values, then the content, are cut and listed under `fields.truncated`.

## Pages and PDFs (0.2.0)

After Brain Bank has received every part, the same row goes on to send each
product's own files, because Brain Bank never calls the site
(docs/CONNECTOR.md "Source files"):

- the **product page** as a visitor sees it, for published products only. The
  plugin asks the site for it (a normal GET to the permalink, no cookies);
- every **PDF on the site's own host** the product names: PDF attachments, PDF
  links in the content, short description and text meta. A PDF in the uploads
  folder is read from disk; any other is asked from the site. PDFs on other
  hosts are not sent: Brain Bank fetches those itself from its allowed list.

Before hashing, a page loses what changes on every request and that no
visitor reads: per-request element ids (`uniqid()`, such as WooCommerce's
`quantity_…` field) in `id`, `for` and `aria-*`, and WordPress nonces in
hidden fields and inline scripts. So an unchanged page is "already in Brain
Bank" on the next send instead of a new copy (filter `bbc_stable_page` for a
theme's own tokens). For the plugin's own read (its user agent), WooCommerce
keeps the related products in order instead of shuffling them; visitors are
not affected.

Each request handles up to 5 products (or about 15 seconds): it reads their
files, computes sha256, asks `files/check` once and sends only the files Brain
Bank does not have yet (`files`, base64, one file per request). A file Brain
Bank already has costs nothing. Files over **6 MB**, a `.pdf` that is not a
PDF, a missing file, or a page that does not answer 200 are skipped and listed
under **Files not sent** on the row (the last 50). Busy or out of reach: the
screen waits and tries again, then **Resume** goes on from the same product.

Families sent with 0.1.0: press **Send** again; the new export is followed by
the files. Filter `bbc_send_files` (return false) turns the files off;
`bbc_own_request_args` changes the request used to read the site's own pages
(for example a site behind a password).

## What is sent, and what is not (0.3.0)

Each product's item holds its content, short description, terms,
WooCommerce view, attachments and PDF links, and its **own** meta:

- meta keys without a leading `_` (custom fields, ACF values), and the `_`
  keys that describe the product: WooCommerce's fields (`_sku`, prices,
  stock, sizes, images, attributes, ...) and the SEO title and description
  (`_yoast_wpseo_*`). Filter `bbc_allowed_hidden_meta_keys` adds keys;
- **never**: other plugins' `_` bookkeeping, and any key whose name looks
  like a credential or session (`password`, `token`, `secret`, `api_key`,
  `nonce`, `session`, `_transient`, ...; filter `bbc_secret_meta_pattern`),
  not even when allowed above. PDF addresses in `_` meta still reach
  `pdf_links` (only the addresses).

Products visitors cannot see (draft, pending review, private) are sent only
when **Also send products visitors cannot see** is ticked (off by default,
also after an upgrade). **See what is sent** on a family row shows the exact
item for its first product, and the meta keys left out (names only), without
sending anything. Product counts on the screen are refreshed every 5 minutes.

## Upgrade from 0.1.0 or 0.2.0

Plugins, Add New, Upload Plugin, the 0.3.0 zip, then **Replace current with
uploaded**. The saved connection stays. Do not delete the old version first:
deleting runs `uninstall.php`, which removes the saved connection. Let a send
that is under way finish first (or press **Start again** after the upgrade),
because 0.3.0 sends less meta, so its parts differ from 0.2.0's. Then press
**Send** on each family once: Brain Bank keeps the new, smaller copy.

## Requirements

WordPress 6.4+, PHP 7.4+ with sodium (standard), WooCommerce for the
`woocommerce` part of the fields (without it that part is null). The address
must be https, except localhost.

Capability: `manage_options` (constant `BBC_CAPABILITY` to change).

## Industry auto-assignment (RFID Canada site only)

Brain Bank's plan keeps the switch that stops the RFID Canada site assigning
every industry to products (`rfid_kb_disable_auto_industry_assignment()` in
the RFID Knowledge Review plugin). The screen shows whether that switch is
running **only on a site that has that plugin** (installed, active or not) or
the switch; every other client sees nothing about it. Filter
`bbc_show_industry_switch` forces it either way. The plugin does not carry a
copy of the switch, because the original code is on the site and not in this
repository.

## Test harness

The whole test, as CI runs it on every push (job **Connector plugin**):
a scratch WordPress + WooCommerce from GitHub, this plugin, a local Brain Bank
on scratch databases, 231 seeded products, `checks.php`, a send of every
family with pages, a second send (every file already there), a real
"updating" answer then Resume, and a check of what Brain Bank stored.

```
DB_ROOT_PASSWORD=root connector/wordpress/tests/ci.sh
```

By hand, on a scratch WordPress with WooCommerce (never a real site):

```
php connector/wordpress/tests/seed.php /path/to/wordpress
BB_URL=http://127.0.0.1:8099 BB_CONNECTOR_ID=bbc_… BB_SECRET=bbs_… \
  php connector/wordpress/tests/send-family.php /path/to/wordpress --all
php connector/wordpress/tests/send-family.php /path/to/wordpress mount-on-metal-tags --restart --stop-after=1
php connector/wordpress/tests/send-family.php /path/to/wordpress mount-on-metal-tags   # resumes
```

`tests/Feature/ConnectorPluginTest.php` (Brain Bank's own suite) checks that
the plugin signs exactly like the server, and names the same site files.
