---
name: rfid-local-to-live-move
description: Use when moving Elementor pages, templates, footers, popups or CSS built on rfid.local to live rfidcanada.com.
---

# Move design work from rfid.local to live

Local: http://rfid.local/ = `C:\xampp\htdocs\rfid` on Saad's PC (DB
`rfidtestdatabase`, prefix `wp_`). Live: https://rfidcanada.com (apex is
primary). Done this way for /home-demo/ (2026-11-21), homepage 87 + footer
(2026-12-07), tweaks (2026-12-08), full sync (2026-12-11).

## Steps

1. **Inventory** what moves and where each piece lives on local: Elementor
   template id, page custom CSS, Code Snippet #, plugin + version, media ids.
   Check the matching ids on LIVE (they differ: local 8580/8601 were other
   posts on live). Write the list to `/mnt/project-files/live-transfer/<topic>/`.
2. **Choose the carrier** (Saad's rule): plugin only when PHP is needed;
   CSS-only changes go to Elementor page custom CSS or a PHP front-end Code
   Snippet that prints `<style>` (CSS-type snippets print nothing on live).
3. **Export** Elementor templates as JSON from local; replace
   `http://rfid.local` with `https://rfidcanada.com`; clear template ids
   inside widgets so they are re-picked on live.
4. **CSS by class, never by element id:** Elementor import regenerates
   element ids. Add classes (e.g. `rc-fys`, `rc-trusted`) before export.
5. **Media:** upload any image/video missing on live (live media ids differ).
6. Post the plan to Saad (what, where, rollback) and wait for his go; then
   import, set display conditions by hand (e.g. Include > Singular > Pages >
   <id>), wire shortcodes/settings, clear Elementor Files & Data and WP
   Engine cache. Plugins go as zips (skill `wp-plugin-zip-release`).
7. **Verify + log** with skill `rfid-live-site-fix` (steps 6-8): also check
   pages that must NOT change (another page still uses the old footer, etc.).
8. **Record diffs that stay on purpose** (e.g. hero = plugin on local but
   page CSS on live) in memory, so later edits are made on both sides.

## Rollback

Keep the old template with NO condition (footer 45 pattern) or save the old
sections as an Elementor library template before replacing (8880 pattern,
live 87 has no revisions). Rollback = switch the condition back / re-insert
the saved template, clear caches.

## Known pitfalls

- **NEVER push the local DB to live** (live has products local lacks). A
  live -> local pull is allowed; delete the dump after.
- Elementor element cache shows header/footer render-filter output on every
  page; run Clear Files & Data after the move and re-check another page.
- Local scripted edits via `$e.run('document/elements/create')`: give every
  nested element an explicit id (`elementorCommon.helpers.getUniqueId()`),
  or widgets vanish on the next editor load. Containers are not registered
  (sections/columns only).
- Loop-item template CSS is HTML-escaped on output: put it in the loop-grid
  widget's custom CSS on the page.
- Other threads may save the same page: check the latest revision before
  saving.
- Local work: no screenshots for Saad (he watches rfid.local himself).
