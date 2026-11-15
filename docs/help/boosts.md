---
title: Boosts
summary: Extra AI effort for one person for a while, up to a cost limit. Asking, granting, declining and ending boosts.
audience: [ceo, super-admin, member]
section: company
order: 50
screens: [boosts, boosts.store, boosts.grant, boosts.decline, boosts.revoke, boosts.ask]
---

# Boosts

A **boost** gives one person more AI effort than their ceiling allows, for a
limited time and up to a cost limit. It lets them go on when their monthly
budget is used. Boost spending:

- does **not** count toward the person's own budget;
- counts toward the boost's own **cost limit**;
- counts toward the company's monthly **spending cap**.

Every request, grant, decline and early end is recorded in the activity log.

## For members: asking

Ask from [My profile](my-profile.md#ask-for-more-effort-a-boost), **Ask for
more effort**. You can have one request waiting at a time.

## For CEOs and the Super Admin: the Boosts screen

Open **Boosts** from the rail, or from the account menu (your initials, top
right). On a phone it is in the tab bar when there is room, and always in the
account menu. It has:

- **Waiting for an answer**: requests, with what they are for.
- **Running now**: live boosts, with time left and spend against the limit.
  **End early** stops one at once.
- **Earlier**: past boosts.
- **Boost someone**: grant a boost without a request.

The Super Admin also sees a count of waiting requests on **AI**, **Per account**.

### Answer a request

Open **Answer (name)**, then either:

- fill in the grant form and press **Grant**; or
- optionally type **Why not**, and press **Decline**.

### Grant a boost

| Field | Meaning |
|---|---|
| Person | Who gets it (only on Boost someone). |
| For | One AI feature, or all their AI features. |
| Effort | Light, Standard, Deep or Maximum. Can be above their ceiling. |
| Ends in | 2 hours, 8 hours, 1 day, 3 days or 1 week. |
| Cost limit $ | The most this boost may spend, from $0.01 to $1,000. Default $2.00. |
| Model (optional, Super Admin only) | Run the boost on another model. Empty keeps their own. |
| Reason | Why it was granted (required). |

Press **Grant a boost** (or **Grant** when answering). The confirmation says
until when it runs, in UTC.

### Rules

- A CEO cannot boost themselves, another CEO or people in the Platform team,
  and cannot choose a model. The Super Admin can boost anyone.
- A disabled person cannot be boosted.
- A boost ends when its time is up or when someone presses **End early**.
- When its cost limit is used, the boost stops applying even if time is left:
  the person's next requests use their own settings and budget again, and they
  are told so.
- The company's spending cap still applies to every boost.
