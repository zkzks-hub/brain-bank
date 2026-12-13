---
name: rfid-live-site-fix
description: Use before and during ANY change on live rfidcanada.com (Code Snippets, Elementor, settings, menus, WP Engine rules, plugin updates).
---

# Live fix on rfidcanada.com

Live = WP Engine install `rfidcanada` (Prd only), behind Cloudflare. Saad's
portal role is Partial (full install control, no account pages).

## Steps

1. **Read first.** Project memory `MEMORY.md` + the topic file, and the
   section for that area in `/mnt/project-files/reviews/live-fixes-log-2026-11-24.md`.
   Find the exact owner of the thing (snippet #, Elementor template id,
   page id, WPE rule #). Read-only checks on live need no approval.
2. **Ask before writing.** Post exactly what changes (old -> new), how it is
   verified, and the rollback. Wait for Saad's go on THAT change. An earlier
   general "go" does not cover it. Only exception: Rank Math field batches
   (memory `rank-math-batches-no-approval.md`).
3. **Keep a rollback copy** before the write: old code in
   `/mnt/project-files/live-transfer/<topic>/<name>-<date>.php`, or an
   INACTIVE duplicate snippet (pattern: #58 backup of #25, #57 kept off).
   A full WP Engine backup only when Saad asks (his rule); he takes it in
   my.wpengine.com > rfidcanada > Backups.
4. **Apply through Saad's Chrome** (Claude in Chrome, logged in to
   `https://rfidcanada.com/wp-admin/`). Scripted curl/PowerShell gets 403.
5. **Clear caches:** wp-admin > WP Engine > Caching > Clear all caches.
   After an Elementor header/footer/template change also Elementor > Tools >
   Clear Files & Data.
6. **Verify logged out**, one request at a time, with a cache-busting query
   (`?cb<unix time>`; Cloudflare keeps HTML up to 600 s). Standard set:
   `/`, `/products/`, one product, one filter page, one two-filter page,
   `/contact/`, WP admin, WooCommerce admin. Each: 200, no PHP warning in
   the HTML, Elementor popups present, `GTM-WW8CWVGH` exactly once,
   google-site-verification present. Then WP Engine > Logs > Error log.
7. **Log it** in `live-fixes-log-2026-11-24.md`: heading
   `## YYYY-MM-DD: <title> (thread "<name>", approved by Saad HH:MM UTC)`
   and a row `| Time (UTC) | Change | Old -> new | Reason | Verification | Rollback |`.
   Saad wants EVERY live fix logged (it feeds the client report).
8. **Memory:** one line in the topic file (+ MEMORY.md pointer if new).

## Rollback

Re-activate the backup snippet / paste the saved file / delete the WPE web
rule (takes seconds) / Elementor revision history (live page 87 has NO WP
revisions: old sections are in Elementor library template 8880). Clear
caches and re-run step 6.

## Known pitfalls (each happened at least once)

- **Forms:** test Elementor forms with REAL clicks and typing. With reCAPTCHA
  v3 loaded, Elementor submits via jQuery `trigger('submit')`, no native
  submit event. Scripted tests "passed" twice while real visitors were
  broken (snippet #36, 2026-12-02). Safe test without a lead: stub
  `jQuery.ajax` for action `elementor_pro_forms_send_form`, wrap
  `dataLayer.push`, skip `/thank-you` timeouts (memory
  `form-user-data-fix-2026-12-02.md`).
- **Code Snippets:** CSS-type snippets print NOTHING on live. Use a PHP
  front-end snippet that echoes a `<style id="...">` (pattern #63).
- **Elementor element cache:** markup added through
  `elementor/widget/render_content` in header/footer shows on every page.
  Inject page-only markup with JS in `wp_footer`.
- **Bursts:** ~40 parallel requests give 504 (bot history, WPE rules #0-#2
  on `-or-` filter URLs). Never crawl live; one request at a time.
- **403 for one person** = WPE Access rule #7 country allowlist (e.g. a VPN
  exit in Moscow), not the site.
- **wp-config:** `DISALLOW_FILE_EDIT` was set true 2026-11-24 and found false
  again 2026-12-04 (WPE rewrites it). Re-check via SFTP after WPE work;
  keep `DISALLOW_FILE_MODS` false.
- **Plugin upload from wp-admin is 403 for our login:** Saad uploads zips
  (skill `wp-plugin-zip-release`).
- **Chrome tool output filter** blocks results containing `?`, `&`, `=` or
  cookie-like text: strip those before returning page data.
- **Odoo leads:** Code Snippets #25 hooks every Elementor form. Any live
  form test can create a real Odoo lead; tell the client which test lead to
  delete.
- **Never push the local database to live** (37+ live products are not on
  local). Move content as Elementor template exports or snippet code.
