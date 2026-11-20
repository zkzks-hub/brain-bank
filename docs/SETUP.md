# Setup on the hosting (S0)

Site: `honeydew-louse-397902.hostingersite.com` (Hostinger web hosting, PHP 8.3).
Folder layout on the server:

```
domains/honeydew-louse-397902.hostingersite.com/
  public_html/          the repository (deploy branch). Only public/ is served.
  brain-bank-private/   secrets, outside the web root
    .env                settings and database passwords (from docs/env.example)
    .htpasswd           site password (basic auth)
    tenants/<id>/       original files per tenant (from S3)
```

## How code reaches the server

1. Work happens on branches; pull requests go to `main`.
2. The **Build** workflow runs the tests on every push. After a merge to
   `main` it runs `composer install --no-dev` and publishes main plus
   `vendor/` to the **`deploy`** branch.
3. Hostinger auto-deploys the `deploy` branch into `public_html` (hard reset
   and pull: edits made on the server to tracked files are lost; untracked
   files stay). `deploy` has no `composer.json`, so the server never runs
   Composer and gets exactly what was tested.
4. Within a minute, cron runs the new migrations by itself. Until they have
   run, every page answers "Brain Bank is being updated" (HTTP 503) and the
   worker takes no job, so new code never runs on old tables. See
   [After each deploy](#after-each-deploy).

Never commit to `deploy` by hand. CI also refuses dependencies with a known
security advisory (`composer audit`): update the package, then merge.

## First-time setup

One time, in this order.

**1. Point auto-deploy at `deploy`.** hPanel, the site, Advanced, GIT,
auto-deployment: branch `deploy` (was `main`). Repository `zkzks-hub/brain-bank`,
directory empty (document root).

**2. SSH.** hPanel, Advanced, SSH Access: enable it and note host and port
(65002). From Windows: `ssh -p 65002 u980201709@<host>`.

**3. Settings file.**

```sh
cd ~/domains/honeydew-louse-397902.hostingersite.com
mkdir -p brain-bank-private && chmod 711 brain-bank-private
cp public_html/docs/env.example brain-bank-private/.env
chmod 600 brain-bank-private/.env
cd public_html && php artisan key:generate --show
```

Put the printed key in `APP_KEY`, and the two database users and passwords
(they are in the old `brain-bank-private/config.php`) in the `DB_CORE_*` and
`DB_PUBLIC_*` lines. Edit with `nano ../brain-bank-private/.env` or in File
Manager. Put passwords in single quotes (`DB_CORE_PASSWORD='...'`): a `#` or
`$` in an unquoted value is read as a comment or a variable.

Never change `APP_KEY` once the application is in use: two-step secrets and
the AI provider keys are encrypted with it. After a change, every two-step
account must be reset and every provider key typed in again. Keep a copy of
`.env` somewhere safe outside the server.

The folder is 711, not 700: the web server must reach `.htpasswd` inside it,
and 711 lets it open that file without listing the folder.

**4. Site password.** The password is typed, never put on the command line:

```sh
read -rs -p 'Site password: ' P; echo
printf 'brainbank:%s\n' "$(printf '%s' "$P" | openssl passwd -apr1 -stdin)" > ../brain-bank-private/.htpasswd
unset P; chmod 644 ../brain-bank-private/.htpasswd
```

Use the apr1 (MD5) format: it works on the hosting (LiteSpeed); a bcrypt line
together with a 700 folder did not. If `.htpasswd` is missing nobody gets in.

**5. Tables and the Super Admin.**

```sh
php artisan migrate --force
php artisan brainbank:create-admin
```

Databases live under this site in hPanel (`u980201709_thcore`,
`u980201709_ccpublic`), so they go if the site is deleted, not with another
site.

The command asks for email, name and password (hidden). Running it again with
the same email resets that password. Everyone else joins by invitation from
the company page and uses "Forgot your password?" on the sign-in screen.

**Account recovery over SSH** (when email is not set up or a phone is lost):

```sh
php artisan brainbank:password-link someone@example.com   # prints a 60-minute, single-use link
php artisan brainbank:reset-two-step someone@example.com  # turns two-step off, ends sessions
```

The Super Admin must turn on two-step verification at the first sign-in after
S2 part 2 is deployed; the app asks for it before anything else.

**6. Cron.** hPanel, Advanced, Cron Jobs, Custom. Two jobs, each every
minute (`* * * * *`):

```
/usr/bin/php /home/u980201709/domains/honeydew-louse-397902.hostingersite.com/public_html/artisan schedule:run
/usr/bin/php /home/u980201709/domains/honeydew-louse-397902.hostingersite.com/public_html/artisan brainbank:work
```

Line 1, the scheduler, writes a heartbeat and runs the short hourly tasks
(clean-up, connector housekeeping, the source retry). Tasks run inside that
process, so they do not need `proc_open`.

Line 2, the worker (`app/Console/Commands/Work.php`), works the database
queue for up to 50 seconds and stops when it is empty: emails, defect checks,
source listing and fetching. It must be its own line. When a job passes its
time limit, Laravel ends the process that runs it; on its own line that is
only the worker, and the next minute's run carries on. Limits: 45 s for a
job that names none (mail), at most 50 s for any job, `retry_after` 90 s, so
at most two workers run at once and a job is never handed out twice.

The worker can enforce time limits only when the cron PHP has the `pcntl`
and `posix` extensions. `brainbank:check` shows whether it has them (from the
worker's last run). Without them a hung job holds the queue until it ends;
choose a PHP build that has them (hPanel, Advanced, PHP Configuration).

**7. Check.**

```sh
php artisan brainbank:check
```

Every line should say OK, including the two cron lines (scheduler and queue
worker in the last 5 minutes), the job time limits, no job waiting longer
than 10 minutes, and "Database matches the code". NOTE lines are advice:
alert emails need step 8, and the outside check is in [Alerts](#alerts). Then open the site: the browser asks for the site
password, then the sign-in screen appears. Any other address sends you back
to it.

**8. Email (for alerts, invitations and password links).** With
`MAIL_MAILER=log` nothing is sent: the company page shows each invitation
link once so you can send it yourself, password links go to the log, and
the Super Admin is not told when background work stops (see [Alerts](#alerts)).
To send real email, create a mailbox in hPanel (Emails) and set in `.env`:

```
MAIL_MAILER=smtp
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=the mailbox address
MAIL_PASSWORD='the mailbox password'
MAIL_FROM_ADDRESS=the mailbox address
MAIL_FROM_NAME="Brain Bank"
```

**9. Session length.** `SESSION_LIFETIME` is how long an idle session lasts,
in minutes. The app ends sessions 12 hours after sign-in for the Super Admin
and CEOs and 14 days after sign-in for members, so members stay signed in on
their phones only if this is long enough: set `SESSION_LIFETIME=20160`
(14 days). With 120 everyone is signed out after 2 idle hours, which is safe
but stricter. A conversation in Messages that is only open and checking for
new messages counts as idle (docs/MESSAGES.md).

**10. Visitor addresses (before the site password comes off).** Sign-in
limits count attempts per visitor address, so the app must see real
addresses. Sign in, open **My profile > Security** and compare the address of
"This device" with your own (search "what is my IP"). If they match, leave
`TRUSTED_PROXIES` empty. If the page shows another address for everyone (a
proxy or CDN in front of the site), set `TRUSTED_PROXIES` in `.env` to that
proxy's addresses or ranges, comma separated, never `*` (it is ignored: it
would let any visitor pick their own address). `php artisan brainbank:check`
also says when a sign-in arrived with a forwarded address.

## After each deploy

Nothing to do. When a deploy brings migrations (`App\Support\Deploy`):

1. Hostinger pulls the code. From that moment every page, the API and the site
   connector answer "updating" (503, `Retry-After: 30`), with a **Try again**
   button (no automatic reload, for screen reader users). The check is one folder listing and one small file
   (`bootstrap/cache/schema-current`), no database.
2. The next cron minute (the scheduler or the worker, whichever runs first)
   runs `php artisan migrate --force --isolated`. The site opens again, and
   `brainbank:check` shows "Database matches the code".
3. If a migration fails, it is not tried again by itself (it may have done half
   its work, and MySQL cannot undo table changes). The site keeps answering
   "updating" and the Super Admins get an email with the error. Read the
   error, fix the cause (often a new PR), then run by hand:

   ```sh
   php artisan migrate --force --isolated
   ```

Every deploy, with or without migrations: Hostinger clones the branch
afresh and writes the whole tree over a few seconds, so a cron run that started
in that minute can find a code file missing or half written (`include(...):
Failed to open stream`, a parse error, class not found). For 120 seconds after
a deploy landed (`.git/HEAD` or `bootstrap/cache/release`, a stamp the Build
workflow ships) such errors are logged as a warning, not emailed, and
`brainbank:check` lists the last one (`App\Support\Release`). The worker also
ends its run after the current job when a deploy lands, so the next minute
starts on the new code.

To migrate only by hand, set `BRAINBANK_AUTO_MIGRATE=false` in `.env`: the
site then shows "updating" after such a deploy until you run the command, and
you get an email saying so.

**Rules for new migrations**, so a roll back stays possible: add tables and
columns first and remove old ones in a later release; never rename or drop
in the same release that stops using them; keep data changes repeatable.

**Roll back.** GitHub, Actions, **Build**, **Run workflow** on `main`, with
**redeploy** set to the earlier `main` commit (its short id is in the deploy
commit message, "Deploy abc1234"). The workflow tests that commit and
publishes it as a new deploy commit ("Roll back to abc1234"); Hostinger pulls
it as usual. Migrations are not reversed: the older code runs on the newer
tables, which is why migrations only add. Undo one by hand only when you
know it is safe (`php artisan migrate:rollback --step=1 --force`).

**Caches.** The deploy brings its own route cache
(`bootstrap/cache/routes-v7.php`). Do not run `config:cache`, `route:cache`
or `optimize` on the server: a cached config would hide changes to `.env`,
and a route cache made there would be overwritten by the next deploy.

## Alerts

The Super Admins get an email (`App\Support\Health`), sent at once, never
queued:

| When | Email |
|---|---|
| The worker (cron line 2) has not run for 5 minutes | "The background worker stopped" (the scheduler notices) |
| The scheduler (cron line 1) has not run for 5 minutes | "The scheduler stopped" (the worker notices) |
| A job has waited 10 minutes although the worker runs | "Background jobs are waiting" |
| A deploy's migrations failed, or wait for a manual migrate | "An update could not finish" |
| Errors were reported, or jobs failed after all tries | One email with counts, class and place (never the page address or message), at most once an hour; details in `storage/logs` |
| Both cron lines stopped together and run again | "Background work was stopped" with the times |

Each problem gives one email when it starts, a reminder a day while it lasts,
and one when it ends. While a cron line has stopped, the Super Admin also sees
a red "Background work needs attention" line on every page. The emails need
real email (step 8); `brainbank:check` shows where they go and the last one
sent.

**Outside check (recommended).** If both cron lines stop, or the whole server
is down, Brain Bank cannot send anything. A free cron monitor closes that gap:
create a check with a 1-minute period and a few minutes' grace at a service
such as healthchecks.io, and put its ping address in `.env`:

```
BRAINBANK_PING_URL=https://hc-ping.com/your-check-id
```

The scheduler opens it every minute (https only, 5-second limit, nothing
sent but the request). When the pings stop, the service emails you.

## What is protected, and where

| Rule | Where |
|---|---|
| Only `public/` is served; `.env`, `.git`, `vendor/`, `storage/`, `bootstrap/`, `config/`, `database/`, `routes/`, `tests/`, `composer.*`, `artisan` unreachable | root `.htaccess` |
| Site password, fails closed | root `.htaccess` + `brain-bank-private/.htpasswd` |
| HTTPS only, no indexing (`X-Robots-Tag`, `robots.txt`) | root `.htaccess`, `SecurityHeaders` |
| CSP without inline code, frame and referrer rules, HSTS, `no-store` | `app/Http/Middleware/SecurityHeaders.php` |
| Sign-in only, generic error, CSRF, constant time for failures; locks per known browser, per network and for new browsers, never for the owner's own browsers; code-step lock | `SignInController`, `App\Auth\SignIn`, `App\Auth\KnownBrowsers`, `config/auth.php` |
| Visitor address from the connection unless the proxy is listed (`TRUSTED_PROXIES`) | `config/trustedproxy.php` |
| Cookies Secure, HttpOnly, SameSite=Lax | `config/session.php` |
| Guests: `/` only, other addresses redirect to `/`, API answers 401 | `routes/web.php`, `routes/api.php` |
| AI provider keys encrypted with `APP_KEY`, never rendered, kept out of errors and the log | `App\Models\AiProvider`, `App\Ai\Adapters\HttpAdapter` |

## Moving to another host or address

Change `AuthUserFile` in `.htaccess`, `APP_URL` in `.env`, and the cron
path. If the private folder is not next to the web root, set the environment
variable `BRAIN_BANK_PRIVATE` to its path.

## Local development

PHP 8.3 with pdo_mysql, Composer, MariaDB. `composer install`, then create
`bb_core_test` and `bb_public_test` for user `bb_test` (password `bb_test`,
see `phpunit.xml`) and run `vendor/bin/phpunit`.
