---
name: wp-plugin-zip-release
description: Use when shipping a WordPress plugin zip to rfidcanada.com, either the Brain Bank Connector (this repo) or an RFID custom plugin built on rfid.local.
---

# Plugin zip release (Saad uploads it)

Our live wp-admin login gets 403 on plugin upload, and Plugin File Editor is
off (`DISALLOW_FILE_EDIT`). So every plugin change reaches live as a zip that
Saad uploads himself.

## A. Brain Bank Connector (`connector/wordpress/brain-bank-connector/`)

1. Bump the version in ALL places (a miss fails CI):
   ```sh
   grep -rn "0\.5\.1" connector/wordpress   # current version, replace each hit
   ```
   Header `Version:`, `BBC_VERSION`, `tests/checks.php`, `tests/brain-bank.php`,
   `tests/advisor.php`, `tests/sync.php`. Add `## Upgrade to X.Y.Z` to
   `connector/wordpress/README.md`.
2. Checks (same as CI job "Connector plugin"):
   ```sh
   docker run --rm -v "$PWD/connector/wordpress:/src:ro" php:7.4-cli \
     sh -c 'find /src/brain-bank-connector -name "*.php" -print0 | xargs -0 -n1 php -l'
   node connector/wordpress/tests/admin-js.mjs
   ```
   (no docker: `php -l` each file and read for 7.4-only syntax), then CI
   runs `connector/wordpress/tests/ci.sh` end to end. Ship only from a green
   commit; the app side goes through skill `brain-bank-change-to-deploy`.
3. Zip with the folder at the top:
   `cd connector/wordpress && zip -rq /mnt/project-files/connector/brain-bank-connector-X.Y.Z.zip brain-bank-connector`
   and copy to `/mnt/project-files/live-transfer/brain-bank/`.

## B. RFID custom plugins (Site Kit, Lab Hero, Demo Finder, SEO Fixes, ...)

1. Source of truth = `C:\xampp\htdocs\rfid\wp-content\plugins\<slug>\` on
   Saad's PC (folder access). Test on http://rfid.local/ first.
2. Bump the header `Version:` (Lab Hero 0.4.3 went live with header 0.4.2).
3. `php -l` every PHP file; read for anything mentioning AI generation.
4. Zip as `<slug>/...` into `/mnt/project-files/live-transfer/<slug>-X.Y.Z.zip`
   + Arabic `install-ar.md` (install, check, rollback) next to it.
5. Never ship `rfid-catalog-filters` to live (its activation turns off
   Filter Everything free and Code Snippets 16, 17, 18, 20, 28).

## Both: install, check, rollback

- **Install (Saad):** Plugins > Add New > Upload Plugin > zip > **Replace
  current with uploaded**. NEVER delete the old plugin first: delete runs
  `uninstall.php` and wipes saved settings/connection.
- **Copy to his PC** under a NEW file name each version (a re-copy to the
  same name once kept the old bytes); check the size on the device after.
- **Check:** Plugins list shows the new version; the plugin screen works;
  then the verify set and log row from skill `rfid-live-site-fix`.
- **Rollback:** upload the previous zip with Replace (kept as
  `live-transfer/<slug>-<old>.zip` or Saad's Downloads `*-old-backup.zip`).

## Known pitfalls

- Images written to `/mnt/project-files/` get a C2PA provenance chunk
  (~5.8 KB). Ship images only inside the zip/GLB/CSS, and tell Saad about
  any hidden marker in a delivery (his standing rule).
- One step per message when Saad installs (he asked for that on 2026-11-30).
- Connector setup: Brain Bank address = bare origin
  `https://honeydew-louse-397902.hostingersite.com` (a path gives http_405);
  site-password user is in Saad's Chrome password manager.
