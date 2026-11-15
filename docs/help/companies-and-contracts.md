---
title: Companies and contracts
summary: Add a company, read its page, manage its offline contracts, and open its workspace.
audience: [super-admin]
section: platform
order: 10
screens: [platform.companies, platform.companies.create, platform.companies.store, platform.companies.show, platform.companies.edit, platform.companies.update, platform.contracts.create, platform.contracts.store, platform.contracts.edit, platform.contracts.update]
---

# Companies and contracts

Each client company works in its own workspace. Its people can use Brain Bank
only while a contract covers the day. Contracts are **offline**: you agree them
with the client outside Brain Bank and enter them by hand.

Open **Companies** from the Platform group of the rail.

## The companies list

The tiles count **Companies**, those **With access** (a contract covers
today), those **Ending soon** (within 30 days) and those with **No access**
(expired, suspended or not started). The table shows each company's plan,
contract state, period and number of people.

Contract states:

| State | Meaning |
|---|---|
| Active | Covers today. |
| Ends in N days / Ends today | Covers today and ends within 30 days. |
| Starts later | Its start date is in the future. |
| Expired | Its end date has passed. |
| Suspended | Paused on purpose, for example an unpaid invoice. |
| Ended | Closed for good. |
| No contract | The company has none. |

## Add a company

1. Press **New company**.
2. Enter the **Company name** and, if you like, a **Short name** (lowercase
   letters, digits and dashes; made from the name when empty).
3. Fill in the **First contract** (see the fields below).
4. Press **Add company**.

The company gets the five starting departments at once. See
[Departments](departments.md).

## The company page

- **Current contract** (or latest): plan, dates, days left, reference,
  source (Offline) and your notes.
- **All contracts**, each with **Edit**.
- **AI and internal knowledge**: which providers may receive this company's
  internal knowledge. See [Internal knowledge consent](ai-internal-knowledge.md).
- **Site connection**: whether the website is connected and its latest export.
  See [Site connection](site-connection.md).
- **Product families**: how many families arrived and how many defects their
  reports found. See [Product families](product-families.md).
- **People**: everyone in the company, with **Manage** (opens People inside the
  company) and **Invite**.
- **Invitations waiting**, with **Send again** and **Cancel**.
- **Recent activity** in the company.

Buttons at the top: **Edit** (name and short name), **Open workspace** (work
inside the company as the Super Admin) and **New contract**.

If no contract covers today, a warning says "No access today": the company's
people see a paused page until a contract is active again. Their data is kept.

## Contracts

### Fields

| Field | Notes |
|---|---|
| Plan | Pick a plan name used before or type a new one. |
| Contract reference | Your number for the signed contract or invoice. |
| Starts on | First day of access. |
| Ends on | **Last day of access.** Leave empty for no end date. |
| Status | Active, Suspended or Ended (when editing or adding a later contract). |
| Notes | Seen by the Super Admin only. Never copied into the activity log. |

### Rules

- A contract gives access while its status is **Active** and its dates cover
  today (UTC).
- Contracts that are not Ended may not overlap. Brain Bank names the contract
  that clashes.
- The end date must be on or after the start date.
- Every change is written to the company's activity log (except the notes).

### Renew a contract

Press **New contract** and start it the day after the current one ends. Both
can exist side by side; access moves to the new one on its start date.

### Pause or end access

Edit the contract and choose **Suspended** to pause access now (data is kept),
or **Ended** to close it for good, for example to end a contract early.

## Working inside a company

**Open workspace** switches you into the company. You then see its Dashboard,
People, Activity and Families as its people do, with every permission. Your
actions there appear in the company's log, and the CEO can see them. Use the
workspace menu in the top bar to go **Back to the platform**.
