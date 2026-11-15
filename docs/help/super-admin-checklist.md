---
title: Super Admin checklist
summary: The order to set up the platform and a new client company, from first sign-in to the first catalog report.
audience: [super-admin]
section: platform
order: 0
screens: []
---

# Super Admin checklist

Follow these steps in order the first time, and steps 4 to 10 for every new
client company.

## Once, for the platform

1. **Sign in and turn on two-step verification.** You are sent to the setup
   page at your first sign-in. Save your recovery codes somewhere safe, away
   from your phone. See [Two-step verification](two-step-verification.md).
2. **Add the AI providers** you will use (AI, Providers, **Add provider**),
   press **Test connection**, and add their models with prices. Then route each
   task (AI, Task routing) and set at least an overall spending cap (AI, Caps).
   See [Providers and models](ai-providers-and-models.md),
   [Task routing](ai-task-routing.md) and [Spending caps](ai-caps.md).
3. **Make sure alerts reach you.** Brain Bank emails the Super Admins when
   background work stops and when it works again, and about errors at most
   once an hour. This needs real email on the server, and an outside check
   tells you when the whole server stops. A red "Background work needs
   attention" line at the top of your pages means the same. See
   [Running the server](running-the-server.md#alert-emails), and run
   `php artisan brainbank:check` once: every line should say OK.

## For each company

4. **Add the company** with its first contract (Companies, **New company**).
   See [Companies and contracts](companies-and-contracts.md).
5. **Record its internal knowledge choice** on the company page (AI and
   internal knowledge), as the client decided it. See
   [Internal knowledge consent](ai-internal-knowledge.md).
6. **Invite the CEO** (company page, **Invite**, level CEO). See
   [Inviting people](inviting-people.md).
7. **Invite the members**, with their department, or let the CEO place them
   afterwards on People.
8. Optionally set **AI defaults per department** and budgets (AI, Per
   account). See [AI per account](ai-per-account.md).
9. **Connect the website**: company page, Site connection, **Make the secret**,
   tick **Accept requests from the site**, Save; then install the WordPress
   connector on the site and send one small family first. See
   [Site connection](site-connection.md) and
   [WordPress connector](wordpress-connector.md).
10. **Read the defect report** of each family and allow the manufacturer hosts
   on **Sources**. See [Product families](product-families.md) and
   [Sources and allowed hosts](sources.md).
11. **Read the sources**, check the facts, then **Draft the answers** to the
   family questions on the family's Review cards page, and check that every
   topic has a department in "Where cards go". See
   [Review cards and the family questions](review-cards.md).

## Regularly

- Watch **Companies** for contracts that end soon (the list shows "Ends in N
  days" during the last 30 days) and add the renewal in time.
- Watch the spending banner on the AI screens and **Usage and cost**.
- Answer boost requests (AI, Per account shows how many are waiting).
- Check the platform **Activity log** for repeated lockouts. "Locked: the code
  step" means someone typed the right password and then wrong codes: ask the
  person to set a new password.
