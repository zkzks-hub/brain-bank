---
title: Activity log
summary: What is recorded, who sees which part of the log, filters, pages, CSV export, and the platform log.
audience: [everyone]
section: company
order: 40
screens: [activity, activity.export, platform.activity, platform.activity.export]
---

# Activity log

Brain Bank records every important action: who did it, when, in which company,
and what changed. Entries are **never changed or deleted**; only their network
address and browser are removed after 12 months. Open **Activity**
from the rail or the phone tab bar.

## What you see

The log shows what your role allows:

| You are | You see |
|---|---|
| Member | **My activity**: your own actions in this company. |
| Member with **M1** | What the people in your department did. |
| Member with **M2**, CEO, Super Admin | Everything recorded in the company, including what the Super Admin did there. |

Opening a log wider than your own is itself recorded, once per session.

Sign-ins and security changes (password, two-step) are kept as **platform
entries**. They appear on the platform log and on the person's own profile,
not in the company log.

## Filters

- **Person**: one person, or Everyone (only when you can see more than yourself).
- **Area**: Sign-in and security; People and departments; Company and
  contracts; Log opened and exported; AI providers, routing and caps; Site
  connection and catalog; Knowledge desk (facts, cards and gaps, including
  review decisions); Review sessions (when sessions start and end).
- **From** and **To**: dates, inclusive.

Press **Show**. **Clear** removes the filters.

## Pages

The newest entries come first. Use **Older** to go back in time and **Newest**
to return to the top.

## Export as CSV

People with **M4** (CEOs have it) and the Super Admin see **Export CSV**. It
exports the entries that match the current filters. Every export is recorded in
the log.

## Weekly summary

CEOs and the Super Admin see **Weekly summary** at the top: last week in
numbers (sign-ins, review sessions, cards decided by person, lockouts, fast
approvals). See [The weekly summary](weekly-summary.md).

## Personal data

The log keeps the network address and browser of each entry for security.
They are personal data: they are shown only to people who can see more than
their own actions, and they are removed after **12 months**. The entry itself
stays. See [Privacy](privacy.md).

Times are in UTC.

<!-- only: super-admin -->
## The platform activity log

The Super Admin's **Activity log** (Platform group of the rail) shows
everything on the platform and in every company. It has one more filter,
**Company**: All, **Platform only** (sign-ins, security, AI settings and other
platform actions) or one company. A person's account page links to their whole
platform history.
<!-- /only -->

## Who is "System" or "Connector"?

Some entries are made by Brain Bank itself, such as a defect check finishing
or a spending cap being reached (**System**), or by a company's website sending
its catalog (**Connector**).
