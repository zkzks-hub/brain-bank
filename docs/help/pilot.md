---
title: Running a pilot
summary: Try the review work on one family with one or two people for about two weeks, check that everything is in place before the first day, follow the results against the targets, read what its people said, decide go, extend or no-go, and print the report.
audience: [ceo, super-admin]
section: company
order: 60
screens: [pilot, pilot.create, pilot.store, pilot.show, pilot.edit, pilot.update, pilot.end, pilot.cancel, pilot.decide, pilot.report]
---

# Running a pilot

Before every family goes through Brain Bank, try it on **one family** with
**one or two people** for about **two weeks**. The pilot answers one question
with numbers rather than impressions: is the review work worth doing for the
next families?

Open **Pilot** in the side menu. You see it as the CEO, and as the Super Admin
inside the company. Other people do not see this screen; for them a pilot is
their usual review work on the family.

## Planning a pilot

Press **Plan a pilot** and choose:

- **Family**: the family whose cards are reviewed. It keeps that family; for
  another family, plan a new pilot after this one.
- **First day** and **length**: today or a day in the next 90 days, for 7 to
  42 days. Two weeks (14 days) gives two full weeks to judge.
- **People**: one to five active members who may review cards (switch R1).
  Only their decisions on this family's cards count.
- **Targets**: what the pilot must show. The starting values come from the
  plan; change them to what the company agrees on before the first day.
- **What the company wants to learn**: a short note, optional.

A company has one pilot at a time. Days are the company's calendar days.

The people you choose are told on the bell (and by email, as each of them
chose) that they are in a pilot, with its family and days. People you add
later are told when you add them. What they see is in
[Taking part in a pilot](taking-part-in-a-pilot.md).

## Before the first day

The pilot page lists what must be in place for the people to do real work:

| Check | When it is missing |
|---|---|
| The family's products are in Brain Bank | Send the family from the site's Brain Bank connector. |
| Facts are built from the sources | Check the family and read its sources on **Families**. |
| Cards are waiting for review | Cards are made once the facts are built and the answers drafted. |
| Everyone may review cards | Give the switch "Review cards in my topics" on **People**. |
| Everyone has signed in | An invitation may still be waiting to be accepted. |
| The pilot's people hold the family's topics | Add the topic on **People**, or give the cards to someone in the **Queue**. |
| A model takes the tasks reviewers start | The Super Admin routes "Restate a correction", "Split added text" and "Answer a test question" under **AI > Task routing**. |

Nothing here stops the pilot; each line says what to fix and where.

## Targets

| Target | Plan's value | What it tells you |
|---|---|---|
| Minutes each person gives a week | At least 10 | Whether people find the time. Judged on each full week; the lowest week of any person counts, since a missed week cannot be made up. |
| Time on a card, the middle value | At most 60 seconds | Whether a family fits in a few short sessions. |
| Approvals in under 3 seconds | At most 10% | A card approved that fast was most likely not read. |
| Cards right as the pipeline gave them | At least 80% | Approved as shown, out of every card approved, corrected or marked not true: whether the facts and drafts are worth a person's time. |
| Facts of the family checked | At least 80% | How much of the family a person stands behind now. |
| Conflicts settled | At least 90% | Whether the facts where sources disagree got a decision. |
| Test answers rated right | At least 80% | Whether the checked knowledge answers real questions. |

Each target shows **Met**, **Missed**, **Not reached yet** (the pilot is still
running and can still get there), **Too few to judge** (fewer than 20
decisions, or 5 rated test answers) or **After the first week**.

## Following the results

While the pilot runs, the page counts live:

- **By person**: sessions, minutes in all and in each pilot week, cards
  decided, the middle time on a card, approvals, approvals in under 3 seconds,
  corrections, cards marked not true and skips. Undone decisions do not count;
  their time does, since it was given.
- **The family now**: facts checked, conflicts settled, cards still waiting,
  and what reading the family's sources and drafting its answers has cost so
  far, per product and per checked fact.
- **Test questions** about the family that the pilot's people asked and rated.

## Changing, ending or cancelling

- **Change**: people, length, targets and the note, while the pilot is planned
  or running. The first day changes only before it comes. Every change is in
  the activity log under **Pilot**.
- **End the pilot now**: a running pilot stops counting at that moment.
- **Cancel the pilot**: only before its first day. It stays in the list as
  cancelled.

## What its people said

In the pilot's last 3 days, its people are told on the bell to answer three
short questions: whether they finished a review session on a phone without
anyone's help (the plan's test of the review app), how the work was, and
whether it is worth doing for the next families, with an optional note. The
pilot page shows how many gave each answer and each person's answers with
their name, and who has not answered yet. They can change their answers until
the decision is taken.

## The decision

Once the pilot has ended, the pilot page asks for the decision, for a CEO of
the company or the Super Admin:

- **Go**: the next families follow, the same way.
- **Extend**: not decided yet; run another pilot first, longer or with other
  people. The page then offers **Plan the next pilot** with the same family,
  people and targets.
- **No-go**: stop here; the next families do not go through the review work
  as it is.

Write why, in 10 to 1,000 characters, with the numbers that decided it. The
decision goes into the activity log under **Pilot** with the reason and how
many people answered, and the pilot's people are told. Deciding closes the
feedback, so the page says who has not answered yet. **Change the decision**
takes a new decision with a new reason; the log keeps both.

## The report

**Final report** (or **Report so far** while the pilot runs) opens the
report on a page made for paper: the decision and its reason, the plan, the
targets, each person's work, the family and what its people said. It is
always light, also when you chose dark. Use the browser's **Print** (Ctrl+P,
or Cmd+P on a Mac) to print it or save it as a PDF.
