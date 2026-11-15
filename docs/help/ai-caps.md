---
title: Spending caps
summary: Monthly limits in US dollars, overall, per provider, per task and per company; the 80 % warning and the hard stop.
audience: [super-admin]
section: ai
order: 40
screens: [platform.ai.caps, platform.ai.caps.update]
---

# Spending caps

A spending cap is a **monthly** limit in US dollars. Open **AI**, tab
**Caps**. One form holds every cap, each with this month's spend, the
percentage used and its state.

## The four kinds

| Section | Covers | When it is reached |
|---|---|---|
| All AI work | Every request on the platform, platform tries included. | New requests stop. |
| Providers | All requests to one provider. | That provider's tasks move to their **fallback** model. |
| Tasks | One task, for all companies together. | New requests for that task stop. |
| Companies | The work done for one company, whatever the task or provider. Boosts count here too. | New requests for that company stop. |

## How the limits work

- **Empty** means no cap. **0** stops every request in that scope.
- At **80 %** the AI screens show a warning banner, and the activity log
  records it.
- At **100 %** new requests in that scope stop until the month ends or you
  raise the cap. The request that crosses the line still finishes, so a month
  can end slightly above a cap.
- Months are calendar months in UTC.
- A stopped request is listed in Calls with outcome **Blocked** and the reason.

## Set caps

Type the amounts (in dollars, for example 20 or 12.50) and press **Save
caps**. The change is recorded in the platform log.

A good start: set an overall cap first, for example a small amount while you
are testing, then add per-company caps when companies start using AI. Check
[Usage and cost](ai-calls-and-usage.md) to choose sensible amounts.

## States

| State | Meaning |
|---|---|
| No cap | Nothing set. |
| N % used (green) | Below 80 %. |
| N % used (orange) | 80 % or more. |
| Stopped · N % | Reached. New requests in this scope stop. |
