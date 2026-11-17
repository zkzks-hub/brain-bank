---
title: Running the server
summary: What runs by itself, how updates arrive, the two cron lines, alert emails, the server check, rolling back and the account commands.
audience: [super-admin]
section: platform
order: 5
screens: []
---

# Running the server

As the Super Admin you also look after the server Brain Bank runs on. Most of
it runs by itself. This page explains what happens on its own, what to watch,
and what to type when something needs you. The commands are typed on the
server over SSH, in the site's folder (the one that holds `artisan`).

## What runs by itself

| What | How often | What it does |
|---|---|---|
| **Updates** | After each merge | The new version is tested, published and pulled by the server. See "How an update arrives" below. |
| **Scheduler** (cron line 1) | Every minute | Records that it ran, cleans up old records each hour, looks after site connections, retries sources that failed, and pings the outside check. Every 15 minutes it queues the [weekly emails](weekly-email.md) and the [notification digests](notifications.md) that are due (with the [weekly summary](weekly-summary.md) on each person's weekly day), and sweeps the tasks. |
| **Worker** (cron line 2) | Every minute, up to 50 seconds | Does the queued work: emails (the weekly ones and notifications too), defect checks, finding and fetching sources. Each job has a time limit, so a stuck job cannot hold the rest. |
| **Alert emails** | When something stops | Tell every active Super Admin, see "Alert emails" below. |

The two cron lines are set once in the hosting control panel (Cron Jobs),
both every minute (`* * * * *`):

```
php /path/to/the/site/artisan schedule:run
php /path/to/the/site/artisan brainbank:work
```

They must be two separate lines. If one of them stops, the other one notices
within 5 minutes and you get an email.

## How an update arrives

1. A change is merged on GitHub. The tests run again on the merged code.
2. When they pass, the tested version is published to the branch the server
   pulls, and the server pulls it.
3. If the update brings database changes, every page shows **Brain Bank is
   being updated** with a **Try again** button, and the worker waits. Within a
   minute the next cron run applies the changes and the site opens again.

You do nothing. Nothing is lost while the "updating" page shows: forms
already sent are kept, and the site connector simply tries again later.

While the server writes the new files (a few seconds), a background run that
started in the same minute can find a file missing and stop. That is expected:
the next minute runs the new code, and a job that stopped is tried again. It
does not send an error email; `php artisan brainbank:check` shows it as a
NOTE ("Deploys interrupted ... runs"). Only the same error with no update in
the two minutes before it is a real problem, and that one is emailed.

### When an update does not finish

If a database change fails, the site keeps showing "updating" and you get the
email **An update could not finish** with the error. It is not tried again by
itself, because it may have done half its work. Fix the cause (usually a new
change merged on GitHub), then type:

```
php artisan migrate --force --isolated
```

### Rolling back

To go back to an earlier version: GitHub, **Actions**, **Build**, **Run
workflow** on `main`, and put the earlier version's short id in
**redeploy** (each published version says "Deploy abc1234"). That version is
tested and published again, and the server pulls it as usual.

Database changes are not undone by a roll back. The older version keeps
working on the newer tables, because changes only ever add tables and
columns.

## Alert emails

Brain Bank emails every active Super Admin, at once:

| Email | Means |
|---|---|
| The background worker stopped | Cron line 2 has not run for 5 minutes. |
| The scheduler stopped | Cron line 1 has not run for 5 minutes. |
| Background jobs are waiting | A job has waited 10 minutes although the worker runs. |
| An update could not finish | See "When an update does not finish" above. |
| Errors, with counts | Errors happened or jobs failed after all their tries. At most one email an hour. |
| Background work was stopped | Both cron lines stopped together and now run again, with the times. |

Each problem sends one email when it starts, a reminder each day while it
lasts, and one when it ends. While a cron line has stopped you also see a red
**Background work needs attention** line at the top of every page.

Alert emails need real email on the server (the mail settings in the settings
file). Without it they only go to the server log, invitations show their link
once on the company page for you to send yourself, and password links go to
the log.

### The outside check

If the whole server stops, Brain Bank cannot email anyone. A free outside
check closes that gap: create a check with a one-minute period at a cron
monitoring service, and put its ping address in the settings file as
`BRAINBANK_PING_URL` (it must start with `https://`). The scheduler pings it
every minute; when the pings stop, the service emails you.

## Checking the server

Type:

```
php artisan brainbank:check
```

Each line starts with **OK**, **NOTE** or **FAIL**:

- **OK**: as it should be.
- **NOTE**: advice, nothing is broken. For example, no outside check is set,
  or email only goes to the log.
- **FAIL**: needs you. The line says what is wrong, often with the command
  that fixes it.

It checks the settings file, the databases and folders, that the database
matches the code, that both cron lines ran in the last 5 minutes, that job
time limits work, that no job has waited more than 10 minutes, where alert
emails go and the last one sent, the outside check, and whether visitor
addresses look right.

| FAIL line | What to do |
|---|---|
| Scheduler ran in the last 5 minutes | Check cron line 1 in the hosting control panel. |
| Queue worker ran in the last 5 minutes | Check cron line 2. |
| Job time limits enforced | The PHP that cron uses lacks two extensions (pcntl and posix). Choose a PHP version that has them in the hosting control panel. |
| No job waiting longer than 10 minutes | The worker runs but a job is stuck. Wait one run; if it stays, read the server log. |
| Database matches the code | An update did not finish: see "When an update does not finish". |
| Super Admin exists | Create one: see "Account commands" below. |

## Account commands

For when email is not working, or a person cannot get in:

| Command | What it does |
|---|---|
| `php artisan brainbank:create-admin` | Creates the Super Admin. It asks for email, name and password (the password is hidden). With an existing email it sets a new password. |
| `php artisan brainbank:password-link someone@example.com` | Prints a link to set a new password. It works once, for 60 minutes. Send it to the person yourself. |
| `php artisan brainbank:reset-two-step someone@example.com` | Turns two-step verification off for that account (a lost phone) and signs it out everywhere. They set it up again at their next sign-in. |

Members and CEOs can also be helped from the app: see
[Accounts](platform-accounts.md).

## The settings file

The settings file holds the database passwords, the mail settings and the
application key. It is kept outside the web folder, so no visitor can open
it.

- **Never change the application key** (`APP_KEY`) once Brain Bank is in use.
  Two-step secrets and AI provider keys are locked with it. After a change,
  every two-step account must be reset and every provider key typed in again.
- **Keep a copy of the settings file** somewhere safe, away from the server.
  Without it, a new server cannot read the saved secrets.
- After editing it, nothing needs restarting: the next page and the next cron
  run read it.
- `BRAINBANK_TIMEZONE` is the time zone of people who did not choose their
  own on My profile: when their weekly email goes out, and where their week
  and month start in My numbers. It starts as `America/Toronto`. An unknown
  name means UTC.
- `SESSION_LIFETIME` is how long an idle session lasts, in minutes. 20160
  (14 days) lets members stay signed in on their phones; the Super Admin and
  CEOs are still signed out 12 hours after signing in.

## Moving to another server

Copy the settings file and the private folder next to the site, set the new
address in `APP_URL`, set the two cron lines on the new server, and run
`php artisan brainbank:check` there. Keep the same application key.
