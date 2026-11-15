---
title: Accounts
summary: Every account on the platform; disable or enable an account everywhere; reset two-step verification.
audience: [super-admin]
section: platform
order: 30
screens: [platform.accounts, platform.accounts.show, platform.accounts.disable, platform.accounts.enable, platform.accounts.reset-two-step]
---

# Accounts

One account per person, across companies. Open **Accounts** from the Platform
group of the rail.

## The list

Filter by **Name or email** and **Status**. Each row shows the companies the
account belongs to with its level in each (a red chip means disabled in that
company), whether the account is active, whether two-step verification is on,
and the last sign-in.

## An account's page

- **About**: account since, last sign-in, two-step verification ("Required, not
  set up yet" when the person's role needs it and they have not done it).
- **Companies**: each company with level and department, an **AI** button
  (their AI settings there, see [AI per account](ai-per-account.md)) and
  **Manage** (opens their person page inside the company).
- **Recent activity** across the platform, with **All** for the full history.

## Disable or enable an account

**Disable the account** stops sign-in everywhere and ends open sessions,
password links and [trusted browsers](trusted-browsers.md) at once. Nothing is deleted: history and approvals keep the
name. **Enable the account** lets the person sign in again.

To stop someone in **one company only**, use their person page in that company
instead. See [People](people.md#disable-or-enable-access).

## Reset two-step verification

For a person who lost their phone and has no recovery codes left: press
**Reset two-step verification**. Their two-step verification is turned off,
their sessions end and their trusted browsers are forgotten. If
their role needs it, they set it up again at their next sign-in. Confirm who is
asking before you do this, for example by phone.

Your own two-step verification is changed on your own Security page.

## Trusted browsers

The **Trusted browsers** box at the top of Accounts sets how many days a
browser can stay trusted (0 to 90, 30 by default; 0 turns it off). See
[Trusted browsers](trusted-browsers.md#for-the-super-admin-how-many-days).
