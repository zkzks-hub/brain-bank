---
title: People
summary: Find people, set their department and permissions, disable or enable their access, and change levels.
audience: [ceo, super-admin]
section: company
order: 10
screens: [people, people.show, people.department, people.permissions, people.level, people.disable, people.enable]
---

# People

**People** lists everyone in the current company. It is open to the company's
CEOs and to the Super Admin. Open it from the rail (or the phone tab bar), or as
the Super Admin from a company page, **Manage**.

## The list

At the top: how many people are **Active** and **Disabled**, and, if any
members have no department, a **No department** tile. Members without a
department get no review cards, so place them.

Filter by **Name or email**, **Department** (including "No department") and
**Status**, then press **Show**. **Clear** removes the filters.

Each row shows the person, their level or department, their status and their
last sign-in:

- **Active**: works normally.
- **Disabled**: disabled in this company.
- **Account disabled**: the Super Admin disabled the whole account.

The Super Admin also sees **Invite** here. CEOs cannot invite; ask the Super
Admin. See [Inviting people](inviting-people.md).

## A person's page

Click a name to open it. It shows **About** (level, department, member since,
last sign-in, two-step verification), the person's **Numbers** here (sessions,
minutes and cards decided this week, this month and all time, the same as
[My numbers](my-profile.md#my-numbers) on their profile, in their time zone),
their **Points and badges** (for CEOs and the Super Admin: points this month
and in all, the badges earned and the next one within reach; **Every line**
opens their points list) and their recent **Activity here**.

### What you can change

| You are | You can change |
|---|---|
| CEO | Members of your company, except people in the Platform team. Not yourself and not another CEO. |
| Super Admin | Everyone, including CEOs and the Platform team, and their level. |

When you cannot change a person, a note at the top says why, and their
permissions are shown read-only.

### Move to another department

Under **Department**, choose the department and press **Move**. The person's
permissions are **replaced** by the new department's starting permissions.
Adjust them afterwards if needed. A CEO cannot place anyone in the Platform
team; only the Super Admin can.

### Change permissions

Tick or untick the switches under **Permissions** and press **Save
permissions**. The change applies at once. Many switches prepare screens that
are not open yet; they are kept so the person is ready when those screens
arrive. See the [Permissions reference](permissions-reference.md).

### Disable or enable access

Under **Access to (company)**:

- **Disable (name)** ends their access to this company at once. If this was
  their only company, their open sessions end too. Their history and their name
  on approvals stay.
- **Enable (name)** gives access back.

Disabling here affects one company only. To stop an account everywhere, the
Super Admin uses [Accounts](platform-accounts.md).

### Change level (Super Admin)

Choose **Level** (CEO or Member) and press **Change level**. Changing the level
**resets** the department and permissions to that level's start: a CEO gets the
CEO permissions and no department; a new member starts with no department.

Making someone a CEO also means they must set up two-step verification at
their next request and are signed out 12 hours after each sign-in.

## Everything is recorded

Moves, permission changes, level changes and disabling are written to the
company's [activity log](activity-log.md), with who did it and what changed.
