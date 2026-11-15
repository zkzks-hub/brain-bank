---
title: WordPress connector
summary: Install or update the Brain Bank Connector plugin, enter the connection, test it, see what is sent, send families, apply and undo change batches, set up the website chat box, and fix errors.
audience: [site-admin, super-admin]
section: catalog
order: 20
screens: []
---

# WordPress connector

The **Brain Bank Connector** plugin runs on the company's WordPress site. It
sends the product catalog to Brain Bank, one family at a time, and then each
product's page and the site's own PDFs; sending only reads products. From
version 0.4.0 it also shows your public facts on the product pages, when
someone applies a change batch (see [Change batches](wordpress-connector.md#change-batches)).
From 0.5.0 it adds a chat box where visitors ask about your products (see
[Website chat box](wordpress-connector.md#website-chat-box)).

## Requirements

- WordPress 6.4 or newer, PHP 7.4 or newer (with the standard sodium extension).
- WooCommerce for the product details (prices, stock, attributes). Without it
  the rest of the product is still sent.
- A WordPress **administrator** account (the plugin needs the "manage
  options" capability).
- The Brain Bank address must start with https:// (a local address such as
  localhost is the only exception).
- The site's clock must be right to within 5 minutes.

## Install

1. In WordPress, go to **Plugins, Add New, Upload Plugin**.
2. Choose the connector zip you were given and press **Install Now**.
3. Press **Activate**.

The plugin appears under **Tools, Brain Bank**.

## Update to a new version

Upload the new zip the same way. WordPress says the plugin is already
installed: choose **Replace current with uploaded**.

> **Do not delete the old version first.** Deleting the plugin removes its
> saved connection, and you would need a new secret from Brain Bank.

After updating, press **Send** again on each family:

- from 0.1.0: so its pages and PDFs are sent too;
- to 0.3.0: so Brain Bank keeps the new, smaller copy (0.3.0 no longer sends
  other plugins' settings, see [What is sent](wordpress-connector.md#what-is-sent)). Let a send that
  is under way finish before you update, or press **Start again** after.

From 0.4.0 the plugin also applies change batches (below). Nothing changes on
the site until someone presses **Apply**.

The saved connection is kept by every update.

## Connect

You need the three values the Super Admin got from Brain Bank (Companies, the
company, Site connection, **Make the secret**).

1. Open **Tools, Brain Bank**.
2. Under **Connection**, enter:
   - **Brain Bank address**: the address only, without `?` or `#`.
   - **Connector id**: starts with `bbc_`.
   - **Secret**: the long value shown once in Brain Bank. Once saved, only its
     last characters are shown; leave the field empty to keep it.
   - **Site password: user** and **password**: only while Brain Bank's address
     has a site password (your browser asks for one before the Brain Bank
     sign-in page). Leave empty to keep the saved one. **Remove** clears it.
   - **Families are**: the product taxonomy whose terms are your families
     (for example product categories).
   - **Products sent**: tick **Also send products visitors cannot see** only
     if Brain Bank should also check drafts, products pending review and
     private products. Off by default: only published and scheduled products
     are sent.
3. Press **Save**, then **Test connection**.

A good test says **Connected to Brain Bank as (company)**. If the site's clock
differs from Brain Bank by more than a minute, the test also warns you; above 5
minutes requests fail.

Instead of the screen, the values can be set in `wp-config.php` with the
constants `BRAIN_BANK_URL`, `BRAIN_BANK_CONNECTOR_ID`, `BRAIN_BANK_SECRET`,
`BRAIN_BANK_SITE_USER` and `BRAIN_BANK_SITE_PASSWORD`. Fields set there show
"Set in wp-config.php" and cannot be changed on the screen.

The secret and the site password are stored encrypted with the site's own
security keys. If those keys change, the screen asks you to paste the secret
again.

## Send a family

The **Families** table lists every family with the number of **Products to
send** and the **Last send**. The numbers are counted again every 5 minutes; a
send always takes the products as they are when it starts.

1. Press **Send** on a family. Start with a small one.
2. Keep the page open. The row shows each step: "Sending part N of M",
   "Finishing", then "Sending pages and PDFs: N of M products".
3. It ends with "Received: N products" and "Files: N sent, N already in Brain
   Bank, N not sent".

## What is sent

- Every published and scheduled product of the family, including its
  sub-families, in parts of up to 100 products. Drafts, products pending
  review and private products only when **Also send products visitors cannot
  see** is ticked.
- Each product's content, short description, terms, WooCommerce details
  (SKU, prices, stock, sizes, attributes, variations), attachments and PDF
  links, and the product's own fields (custom fields and ACF fields, and the
  SEO title and description).
- Then, for published products, the product page as a visitor sees it, and
  every PDF on the site's own address that the product names. PDFs on other
  websites are fetched by Brain Bank itself from its allowed list.

What is **never** sent: the settings other plugins keep on products (fields
whose name starts with `_`, other than the WooCommerce and SEO ones above),
and any field whose name looks like a password, token, secret, key, nonce or
session, whatever plugin made it.

To check before the first send, press **See what is sent** on a family. The
screen shows exactly what Brain Bank receives for the first product of that
family, and the names of the fields left out. Nothing is sent when you look.

A file Brain Bank already has is not sent again.

## Resume and Start again

- If Brain Bank is busy or cannot be reached, the screen waits and tries again
  (5 times). Then it says "Stopped. Press Resume to go on from where it
  stopped." Press **Resume**: it goes on from the same part or product.
- Right after Brain Bank is updated, it answers "updating" for under a
  minute. The row shows "Brain Bank is being updated; trying again in N
  seconds" and goes on by itself. Nothing is lost.
- If the connection is refused (wrong secret, switched off, no running
  contract, clock), the send stops and keeps its place. Fix the connection,
  then press **Resume**.
- **Start again** drops the send under way and starts the family from the
  beginning.
- If products change during a send, the send stops with "Products changed
  while the family was being sent. Start the family again."

## Files not sent

Files that could not be sent are listed under **Files not sent** on the row
(the last 50), with the reason:

| Reason | What to do |
|---|---|
| over 6 MB, not sent | Brain Bank takes files up to 6 MB. Make the PDF smaller or link a smaller version. |
| the file is not a PDF / the address does not give a PDF | The link ends in .pdf but is not a PDF. Fix the link. |
| the site answered HTTP N / did not answer | The page or file does not open. Check the link and that the site is up. |
| the site answered with nothing | The page is empty. Check the product page. |
| the file could not be read | Check the file in the uploads folder. |

Brain Bank shows these files as "Waiting for the site" until they arrive.

## Error messages

| Message | What to do |
|---|---|
| Enter the Brain Bank address, connector id and secret first. | Fill in the connection and Save. |
| Brain Bank could not be reached. | Check the address and the site's internet access, then Resume. |
| Brain Bank refused the site password (user or password wrong). | Enter the site password again. |
| Brain Bank answered with a redirect. Check the address (https, with or without www). | Use the exact address from Brain Bank. |
| Brain Bank does not know this connector id. | Copy the connector id again. |
| This computer's clock is more than 5 minutes off. | Correct the server's or computer's date and time. |
| The secret does not match. | Paste the secret shown on Brain Bank's Site connection screen. If it was lost, ask for a new one. |
| The connection is switched off in Brain Bank (Accept requests from the site). | Ask the Super Admin to switch it on. |
| Brain Bank has no readable secret for this connector. | Ask the Super Admin to make a new secret. |
| The company has no running contract in Brain Bank. | Ask the Super Admin. |
| Brain Bank got too many requests this minute. | Nothing: the send waits and goes on. If the row says Stopped, wait a minute and press **Resume**. |
| Brain Bank is being updated, which usually takes under a minute. | Nothing: the send waits and goes on. If the row says Stopped, press **Resume**. If it lasts more than a few minutes, tell the Super Admin. |
| Brain Bank marked this export failed (a newer send of the family, or no chunk for 24 hours). Start the family again. | Press **Start again**. |
| Products changed while the family was being sent. Start the family again. | Press **Start again** when nobody is editing products. |
| This family has more products than Brain Bank accepts in one export. | A family can hold up to 20,000 products. Split it into smaller families. |
| A product's data is over 512 KB. | Very long values are cut automatically; if this still shows, shorten that product's content. |
| Brain Bank takes files only for a complete export. Send the family again. | Press **Send** again. |
| A newer change batch replaced this one. Check for changes again. | Press **Check for changes**, then apply the newer batch. |
| Only the latest applied change batch, or the one being applied, can be undone. | Nothing to do: an earlier batch can no longer be undone. |
| Some products of this change batch were not fetched yet. Press Resume. | Press **Resume**. |

## Change batches

From version 0.4.0, the plugin shows your company's public facts on the
product pages. Brain Bank prepares a **change batch** whenever they change
(see [Site sync](site-sync.md)); the site never changes until you apply it.

Under **Tools, Brain Bank, Change batches**:

1. Press **Check for changes**. A waiting batch shows its numbers. When it
   says facts leave the site or have a new value, apply it soon.
2. Press **See the list** to read each product with what it shows now and
   what it shows after. Nothing is written.
3. Press **Apply** and keep the page open. It writes 25 products per step and
   says when it is done. If it stops, press **Resume**.

**Undo** takes back the latest applied batch (or the one being applied, with
**Undo instead**): each product shows what it showed before, without facts
that are no longer public.

The facts show in a **Technical details** tab on each product page that has
some. Under **Connection, Public facts on product pages** you can change the
tab title, or not show the tab and place the `[brain_bank_details]` shortcode
yourself. Only the plugin's own data changes: product text, attributes,
prices and pictures stay as they are.

If a page cache plugin keeps showing old facts, clear its cache after
applying a batch.

## Website chat box

From version 0.5.0. A chat box on your pages where visitors ask about your
products; answers come from your published public facts (see
[The website advisor](website-advisor.md)). It is **off** until you switch it
on, and shows only while the advisor is also on in Brain Bank.

On **Tools, Brain Bank, Website chat box**:

1. **Show the chat box on this site.**
2. **Enquiry form page**: the page with your contact or quote form
   (Elementor, Contact Form 7, WPForms or Gravity Forms). Required: visitors go
   there when your team should answer and whenever the chat is not available.
3. **Form and message field** (optional): CSS selectors, only when that page
   has more than one form. Empty: the first form on the page and its message
   box.
4. **Button and title**, **Colour** (or the theme's main colour) and the
   corner.
5. **Consent line**: empty for the standard text, which names the retention
   days set in Brain Bank. Your privacy policy page (Settings, Privacy) is
   linked under it.
6. **Save**. The screen then says whether visitors see the box; **Check now**
   asks Brain Bank again.

**How it works.** Visitors' questions go to your own site, which passes them
to Brain Bank over the signed connection. Whether the box shows is checked
every five minutes in the background, so your pages never wait for Brain
Bank. When the visitor presses **Send my questions to our team**, they go to
your enquiry page, where their questions are put in the message box; they
send the form as usual. When it was sent, the plugin tells Brain Bank that the
conversation became an enquiry (if Brain Bank cannot be reached, it tries
again for an hour).

**Analytics.** The box sends events to Google Tag Manager's data layer:
`advisor_open`, `advisor_start`, `advisor_message`, `advisor_handoff_offered`,
`advisor_product_click`, `advisor_handoff_click`, `advisor_enquiry_sent` and
`advisor_fallback`. Each carries `advisor_ref`, the conversation's reference;
none carries the visitor's words. Add triggers for them in your GTM
container to see them in Google Analytics.

**Page caches.** Pages with the box stay cacheable (no per-visitor data in
them). After switching the box on or off, purge the page cache (Cloudflare,
WP Engine) so every page shows the change.

## Industry auto-assignment

This section shows only on sites that have the **RFID Knowledge Review**
plugin, which stops the site from assigning every industry to every product.
Other sites never see it. "Switched off by the RFID Knowledge Review plugin,
as it should be" is the good state. If it says the plugin is installed but not
active, activate it in **Plugins**; if it says the switch is not running, keep
that plugin active and up to date.

## Remove the plugin

Deactivate and delete it in Plugins. Deleting removes its saved settings and
the facts it wrote on products, so the Technical details tabs go away. Data
already sent stays in Brain Bank. If you install it again later, ask for a
full batch on Brain Bank's Site sync screen.
