---
title: Task routing
summary: Choose the main model, fallback, effort and output limit for each task, and try a task on its sample.
audience: [super-admin]
section: ai
order: 20
screens: [platform.ai.tasks, platform.ai.tasks.show, platform.ai.tasks.update, platform.ai.tasks.try]
---

# Task routing

Open **AI**, tab **Task routing**. The list shows each task, whether it uses
**Internal** or **Public** knowledge, its main model, fallback, effort and the
outcome of its last call. The tasks are described in
[How the AI layer works](ai-overview.md#the-building-blocks).

## Route a task

Click a task to open it. The top shows its spend this month and its cap, if
any, with a link to **Caps**.

Under **Routing**:

| Field | Notes |
|---|---|
| Main model | Every request goes here first. |
| Fallback | Used when the main model fails, refuses or cannot give valid data. Best on **another provider**, so one provider's outage does not stop the task. |
| Effort | Light, Standard, Deep or Maximum. Each model turns it into its own setting. |
| Output limit (tokens) | Empty uses the task's own limit. Never more than the model's own limit. |

Press **Save routing**. The change is recorded in the platform log.

Only models that are in use are offered. For an **internal** task, only models
of providers that may receive internal knowledge can be chosen.

**Answer on the website** has a switch gate: a new main model, fallback or
effort is saved only when every company whose website advisor is on has a
passing test run on it, unless you write a reason. Its page shows the latest
test runs of every company side by side. See
[The advisor test set and its gates](advisor-test-set.md).

## Try it on the sample

**Try on the sample** sends the task's built-in sample input to one model you
choose, through the whole process: answer check, one repair request, retries.
It spends tokens and is recorded in Calls. **No company data is sent.** Open
**Sample input** to see what is sent. A try stops after 45 seconds, so a slow
model on a long task may end with "The time for this run ran out"; real work
in the background has more time. Only one try per task runs at a time.

The result shows the outcome, tokens, cost and time, and the data the model
returned, or the reason it failed. If it took more than one request, each one
is listed.

Use it after adding a model, to confirm it returns valid data before you route
real work to it. An internal task cannot be tried on a provider whose internal
knowledge switch is off.

## Latest calls

The bottom of the page lists the task's latest calls. **All calls for this
task** opens Calls filtered to it.
