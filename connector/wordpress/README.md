# Brain Bank Connector (WordPress)

The plugin on the client's site that sends its WooCommerce catalog to Brain
Bank, one family at a time, over the signed protocol in `docs/CONNECTOR.md`.
Sending only reads products. From 0.4.0 it also pulls **change batches**
(docs/SITE-SYNC.md): the public facts Brain Bank prepares for the products,
written in the plugin's own product meta when a person presses Apply, shown in
a "Technical details" product tab, and the latest batch can be undone.
From 0.5.0 it adds the **website chat box** (docs/ADVISOR.md): visitors ask
about the products, the site relays each question to Brain Bank, and hands
visitors to the site's own enquiry form.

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
  includes/sync.php          change batches: check, start, pages, full-batch clean-up, finish; product meta
  includes/display.php       the Technical details tab and the [brain_bank_details] shortcode
  includes/admin.php         Tools > Brain Bank
  includes/sync-admin.php    Tools > Brain Bank, Change batches: the waiting batch, its list, Apply, Undo, Resume
  includes/advisor.php       website chat box: REST relay, status (WP-Cron), form hooks, the script and style on pages
  includes/advisor-admin.php Tools > Brain Bank, Website chat box: settings, state, Check now
  assets/admin.js            drives a send one part per request, and a change batch one page per request
  assets/advisor.js          the chat box (plain JavaScript): panel, consent, questions, handoff, form fill, GTM events
  assets/advisor.css         the chat box's look, scoped to .bbc-advisor
  uninstall.php              removes the plugin's options and the facts it wrote on products
tests/
  ci.sh                      the whole plugin test: scratch WordPress + WooCommerce + local Brain Bank (CI job "plugin")
  seed.php                   fills an EMPTY scratch WordPress + WooCommerce with test products
  checks.php                 checks inside WordPress with Brain Bank's answers faked (updating, refusals, screen)
  send-family.php            the Send button from the command line
  sync.php                   the Apply and Undo buttons from the command line, then the product pages as a visitor
  advisor.php                the chat box over HTTP as a browser: consent, cookie, questions, brief, sent form, switched off
  brain-bank.php             Brain Bank side of ci.sh (test company, "updating" on and off, what arrived, public facts, the record, the advisor)
  mu-scratch-site.php        scratch sites only: the family taxonomy the RFID site has, and a plain enquiry form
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

## Upgrade to 0.5.1

Fixes **Send** and **Start again** on the family rows, which did nothing in
0.5.0 (the browser console showed "run is not a function"). Nothing else
changes. Plugins, Add New, Upload Plugin, the 0.5.1 zip, then **Replace
current with uploaded**: the saved connection and settings stay.

## Upgrade to 0.5.0

Plugins, Add New, Upload Plugin, the 0.5.0 zip, then **Replace current with
uploaded** (never delete the old version first: that removes the saved
connection). Nothing changes on the site until someone switches the chat box
on.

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

## Change batches (0.4.0)

Brain Bank prepares a change batch whenever the company's public copy
changes (docs/SITE-SYNC.md). On **Tools, Brain Bank, Change batches**:

- **Check for changes** asks Brain Bank (the screen also asks by itself when
  its last check is older than 5 minutes, waiting at most 8 seconds).
- **See the list**: each product of the batch, with what it shows now and
  after. Nothing is written.
- **Apply**: start, then one page of 25 products per browser request; each
  product's whole list is written to the meta `_brain_bank_facts` (JSON) and
  `_brain_bank_batch` (the batch number), or both are removed when it is
  cleared. A full batch then clears every product whose `_brain_bank_batch`
  is another number. Finally Brain Bank is told, with the WordPress user's
  display name and the products that are not on the site. Busy, out of reach
  and updating answers wait and try again, as for a send; a stop keeps the
  place (option `bbc_sync_job`) and **Resume** goes on.
- **Undo**: the latest applied batch, or the one being applied ("Undo
  instead"). Brain Bank sends each product's earlier list without the facts
  that are no longer public; the same steps write it.
- One step runs at a time on a site (option `bbc_sync_lock`, one minute).
- Nothing else of a product is touched: not its content, attributes, price,
  terms or other meta. Facts are plain text, escaped where they are shown.

**Product pages.** Setting **Public facts on product pages**: a product tab
(title "Technical details" unless changed), or not shown, with the
`[brain_bank_details]` shortcode (`product="123"`, `heading="no"`) for page
builders either way. Hooks: `bbc_product_details` (the list),
`bbc_product_details_groups` (headings), `bbc_product_details_title`, and
the action `bbc_product_details_changed` (a product's facts changed; page
caches can purge it). The block is marked `data-brain-bank-details`: the
plugin's own page reads never show it and strip it from a cached page, and
Brain Bank leaves it out when it reads a page, so the site never becomes a
source of Brain Bank's own facts.

**Who.** The same capability as the rest of the screen (`BBC_CAPABILITY`,
`manage_options` unless wp-config.php sets it).

## Website chat box (0.5.0)

Off until a site administrator switches it on (Tools, Brain Bank, Website
chat box) **and** the advisor is on in Brain Bank. Needs an **enquiry form
page**. Developer notes: docs/ADVISOR.md, "The chat box on the site".

- **Relay**: `POST /wp-json/brain-bank/v1/advisor/{start|message|feedback|brief}`
  (or `?rest_route=` with plain permalinks), public, JSON only, same origin
  only, per-address limits (filter `bbc_advisor_limits`; `bbc_advisor_client_ip`
  when a proxy hides the visitor's address in `REMOTE_ADDR`). The visitor id
  is the cookie `bbc_advisor_visitor` (HttpOnly, SameSite=Lax, one day), set at
  consent. Brain Bank's answer is passed on field by field; product links
  only to this site's host.
- **Status**: option `bbc_advisor_status` (autoloaded, small), refreshed by
  the WP-Cron event `bbc_advisor_cron` every five minutes while the box is on.
  Pages read it only. On a host where WP-Cron runs from visits only, a full
  page cache can slow those runs; WP Engine runs WP-Cron on its own.
- **Enquiry**: the script fills the form's message box (selectors in the
  settings, else the first Elementor, Contact Form 7, WPForms, Gravity Forms
  or `form[data-bbc-enquiry]` form, its `textarea[name*=message]`, else its
  first textarea) and adds the hidden field `bbc_advisor_conversation`. After
  a sent form (`elementor_pro/forms/new_record`, `wpcf7_mail_sent`,
  `wpforms_process_complete`, `gform_after_submission`, or
  `do_action( 'bbc_advisor_enquiry_sent' )` from any other form code) the
  plugin calls Brain Bank's `/lead`; a failure waits in option
  `bbc_advisor_leads` and is retried for an hour.
- **Pages left out**: cart, checkout, account; filter `bbc_advisor_show`.
  Texts: filter `bbc_advisor_texts`.
- **Analytics**: `window.dataLayer` events, listed in docs/ADVISOR.md.
