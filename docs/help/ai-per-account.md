---
title: AI per account
summary: The rule when a budget is used, department defaults, a person's own model, effort, ceiling and budget, and trying as a person.
audience: [super-admin]
section: ai
order: 50
screens: [platform.ai.accounts, platform.ai.accounts.mode, platform.ai.accounts.show, platform.ai.accounts.update, platform.ai.accounts.try, platform.ai.departments.show, platform.ai.departments.update]
---

# AI per account

These settings apply to the AI features **people use themselves**: the AI
chat, testing the advisor, restating a correction and splitting added text.
Background work (the pipeline) and the public advisor keep the
[task routing](ai-task-routing.md).

Open **AI**, tab **Per account**.

## When a person's monthly budget is used

Choose one rule for the whole platform and press **Save**:

- **Pause their AI features until next month** (default). They are told why. A
  boost or a higher budget starts them again.
- **Keep going at Light effort.** Cheaper, and they are told why. It still
  costs: the company cap is the hard stop.

## Pick a company

Choose the **Company** and press **Show**. If boost requests are waiting
there, a note says how many; answer them on that company's
[Boosts](boosts.md) screen.

## Department defaults

Everyone in a department **without their own settings** uses its defaults,
**live**: changing a department's defaults changes everyone who follows them.
Press **Edit** on a department:

| Field | Notes |
|---|---|
| Model (optional) | Tried first for their own AI features; the task's routing stays behind it. Empty: task routing. |
| Default effort (optional) | Used when the person does not pick one. Empty: each task's own step. |
| Effort ceiling (optional) | The most they can pick. Only a boost goes above it. |
| Monthly budget $ | For their own AI features, each calendar month (UTC). **Per person**, not shared by the department. Empty: no budget; the company cap still applies. |

Press **Save defaults**. The page says how many people follow these defaults.

## A person's settings

The **People** table shows where each person's settings come from (**Own**,
**Department** or **None set**), their model, effort and ceiling, and their
budget use this month. A **Boost** chip means a boost is running. Press
**Open** on a person.

Under **Settings come from**, choose:

- **(Department) defaults**: follows the department, live.
- **Own settings**: the fields below. Changing the department's defaults no
  longer changes this person.

The fields are the same as for a department. The default effort cannot be
above the ceiling. Press **Save AI settings**.

The page also shows this month's spend against the budget (boosts are not
counted there), the person's boosts with **End early**, and a form to **Grant a
boost**.

## Which models can be chosen

A model can be given to a person or a department only if its provider **may
receive internal knowledge** and the company **allowed** that provider on its
company page. If no model is listed, a note says so. See
[Internal knowledge consent](ai-internal-knowledge.md).

## Try as a person

**Try** sends the "Answer a question" sample with this person's model, effort,
budget and boosts. It costs what a real request costs and counts toward the
company's cap, but **not** toward their monthly budget or a boost: Calls marks
it "Try by (you) as (person)", and the company log records that you tried.
It stops after 45 seconds, and only one try per person runs at a time. The
sample holds no company data. The result
shows whether it returned valid data, the model and effort used, the cost and
number of requests, and what the person would see (for example a budget
notice).

Settings are per person **per company**: someone in two companies has separate
settings, budgets and spend in each.
