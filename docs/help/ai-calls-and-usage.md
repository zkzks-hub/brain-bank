---
title: Calls, usage and cost
summary: The list of every AI request, what each outcome means, and the monthly usage and cost report.
audience: [super-admin]
section: ai
order: 30
screens: [platform.ai.calls, platform.ai.usage]
---

# Calls, usage and cost

## Calls

**AI**, tab **Calls** lists every request sent to a provider. Retries, repair
requests and fallbacks each have their own line. Cost comes from the model's
prices at the time of the call.

Filter by **Task**, **Company** (All, Platform only, or one company) and
**Outcome**, then press **Show**. The tiles above the list total the calls,
tokens in and out, and cost for the filter.

### Outcomes

| Outcome | Meaning |
|---|---|
| Valid | The answer passed the check. |
| Not valid | The answer did not match the task's format. A repair request usually follows. |
| Cut off | The answer stopped at the output limit. The next model is tried. |
| Refused | The model declined to answer. The next model is tried. |
| Provider error | The provider returned an error or did not answer in time. |
| Blocked | Brain Bank did not send it: a spending cap or a person's budget stopped it, or no allowed model was available. The reason is shown. |

## Usage and cost

**AI**, tab **Usage and cost** shows one month at a time, read from Calls.
Every request counts, retries and repair requests included. Months follow
UTC.

- Choose the **Month** and, optionally, a **Company**, then **Show**. The
  arrows go to the previous and next month.
- Tiles: calls, valid answers, tokens in and out, and cost.
- **By day**: calls, tokens and cost, with a bar compared to the busiest day.
- **By task**, **By provider** and **By company**.

Use it to see which task or company drives cost before setting caps.
