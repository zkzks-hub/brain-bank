---
title: Tasks for managers
summary: Every task of your company, who has it and for how long, what waited too long or was forwarded twice, and giving a task to someone with a due date.
audience: [ceo, super-admin]
section: company
order: 50
screens: [tasks, tasks.assign]
---

# Tasks for managers

The **Tasks** screen shows every task of your company: review cards that
someone forwarded, sent to the open board or was given, and the questions the
knowledge cannot answer yet (see [The open board and your tasks](open-board.md)).

Open **Tasks** in the side menu (on a phone: in the account menu). You see it
as the CEO, as the Super Admin inside the company, and with the switch **C4**
Assign tasks to other people.

## The numbers

| Number | What it counts |
|---|---|
| **On the open board** | Tasks anyone allowed may claim, with how long the oldest has waited. |
| **With a department** | Tasks forwarded to a department that none of its people claimed yet. |
| **With a person** | Tasks someone claimed, or that were forwarded or given to them. |
| **Waiting too long** | Tasks that waited **7 days** with one owner, or passed their due date. |
| **Forwarded twice** | Tasks forwarded twice without an answer, which then went to the open board. |

Each number opens its list. **Who has what** has two tables:

- **By person**: the tasks each person has, their department, how many are
  past their due date or waited too long, and how long the oldest has waited.
- **By department**: the tasks that wait for one of its people to claim, the
  tasks its people have, how many are past due or waited too long, and the
  oldest. People with no department are counted under **No department**.

The [CEO overview](ceo-overview.md) shows the same numbers in short.

The lists can be filtered by owner, kind, product family and what needs a look
(flagged, past due date, forwarded twice). The tabs show open and held tasks,
done tasks (with who answered) and tasks no longer needed.

## Give a task to someone

Open a task and press **Give it to someone**. Pick:

- **a person** who may answer it (review cards for a card, add knowledge for a
  question);
- **a department** with at least one such person: the first of them to claim
  it has it;
- **the open board**;
- for a card, **Back to the topic's people**: the card returns to the review
  queues of everyone who holds its topic, and the task ends.

Add a **Due date** (today up to a year ahead) and a note if you like. Giving a
task is not a forward: it starts the forward count again. Changing only the due
date keeps the task where it is. Past its due date a task shows **Past due**.

Giving cards on the [review queue](knowledge-queue.md) also moves their tasks:
to the person you pick, or back to the topic's people.

## By themselves

Every 15 minutes Brain Bank:

- sends a claimed task with no answer for **3 days** back to the open board;
- sends a task back to the board when its person can no longer answer it
  (their access was paused, or they lost the switch);
- flags, once, a task that waited 7 days or passed its due date;
- ends a card's task when the card was decided on the knowledge desk or is no
  longer needed.

Open questions go on the board by themselves when a [gap](knowledge-gaps.md)
of kind question or test question opens, and leave it when the gap closes or is
marked as not a gap.

Each of these is in the [activity log](activity-log.md), under **Tasks and the
open board**.

The CEOs are told on the bell when a task is forwarded twice without an
answer, passes its due date or waits 7 days, and the person a task is given or
forwarded to is told too. See [Notifications](notifications.md).
