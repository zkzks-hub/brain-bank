---
name: brain-bank-change-to-deploy
description: Use for any Brain Bank code change (stage part, quality fix, bug) from branch to merged, deployed and verified on the Hostinger server.
---

# Brain Bank change: branch -> PR -> CI -> merge -> deploy

Laravel 13, PHP 8.3, MariaDB (two DBs: core + public). Server:
`honeydew-louse-397902.hostingersite.com`. Secrets live on the server in
`brain-bank-private/.env` (never in the repo); see `docs/SETUP.md`.

## Steps

1. **Context.** Read the area doc in `docs/` (e.g. `docs/BILLING.md`) and the
   last handover `/mnt/project-files/handover/brain-bank-<stage>-handover-<date>.md`
   plus memory `brain-bank-<stage>.md`. One stage part per short thread.
2. **Branch** from latest `origin/main` (`claude/...`). Never commit to `deploy`.
3. **Local DB in the cloud container:**
   ```sh
   sudo apt-get install -y mariadb-server && sudo service mariadb start
   sudo mysql -e "CREATE DATABASE bb_core_test; CREATE DATABASE bb_public_test;
     CREATE USER 'bb_test'@'%' IDENTIFIED BY 'bb_test';
     GRANT ALL ON bb_core_test.* TO 'bb_test'@'%'; GRANT ALL ON bb_public_test.* TO 'bb_test'@'%';"
   composer install --no-interaction --prefer-dist
   ```
   Dist zips may fail behind the proxy; Composer then falls back to git
   source (slow, works).
4. **Run what CI runs** (`.github/workflows/build.yml`):
   ```sh
   vendor/bin/phpunit
   php artisan route:cache && vendor/bin/phpunit; php artisan route:clear
   composer audit --no-interaction --locked
   ```
   Touching `connector/`? Also skill `wp-plugin-zip-release` checks.
5. **Docs:** update the area doc and the user manual in `docs/help/*.md`
   (checked by `tests/Feature/HelpDocsTest.php`). No wording that says the
   product or text is AI-made.
6. **Push, draft PR**, wait for Build (`test`, `Connector plugin`) green,
   mark ready. Saad merges (Claude merges only on his explicit ask).
7. **After merge:** Build on `main` runs again, then job `deploy` publishes a
   commit "Deploy <sha7>" on branch `deploy`; Hostinger auto-pulls it.
   Check:
   ```sh
   gh api "repos/zkzks-hub/brain-bank/actions/runs?branch=main&per_page=1" --jq '.workflow_runs[0]|.conclusion,.head_sha'
   gh api repos/zkzks-hub/brain-bank/commits/deploy --jq .commit.message
   ```
   Migrations run by cron within a minute (site answers 503 "updating"
   meanwhile). Saad confirms with `php artisan brainbank:check` over SSH
   (`ssh -p 65002 u980201709@<host>`): every line OK, "Database matches the code".
8. **Handover + memory:** write the handover file (what was built,
   decisions Saad can change, "For Saad"), a memory file, and a MEMORY.md line.

## Rollback

Actions > Build > Run workflow on `main`, `redeploy` = earlier main sha
(from "Deploy abc1234"), or:
`gh api -X POST repos/zkzks-hub/brain-bank/actions/workflows/build.yml/dispatches -f ref=main -f "inputs[redeploy]=<sha>"`.
Migrations are not reversed, which is why they must only add.

## Known pitfalls

- **Migrations additive only** (add now, drop in a later release); a failed
  migration is not retried: fix, then `php artisan migrate --force --isolated`.
- **New route** -> add it to `tests/Feature/GuestAccessTest.php`.
- **Test clocks:** never mix real `now()` with a fixed test clock (main went
  red when the real date passed 16 Nov, PR #57). Travel days ahead ->
  `$this->flushSession()`.
- No view variable named `message` in a view using `@error` (Blade eats it).
  `$sample` collides with `shell.blade.php`.
- `Collection::only()` re-indexes models: use `filter()` when ids are keys.
- Jobs touching tables respect `Deploy::isCurrent`; mail that must arrive
  when the queue is dead is not `ShouldQueue`.
- Do not test two `brainbank:work` runs in one process.
- Alerts "include/class not found" within 120 s of a deploy are Hostinger's
  re-clone (logged as warning); after 2 min it is a real missing file.
- Never run `config:cache`, `route:cache` or `optimize` on the server.
- **Actions minutes** ran out 2026-11-30 (repo made public to keep CI
  running). If runs stay queued, check billing before debugging.
