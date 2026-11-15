---
title: Testing the advisor
summary: Ask a real customer question about a product family, see the answer Brain Bank gives from what your colleagues checked, with its sources, and rate it right, incomplete or wrong.
audience: [member, ceo, super-admin]
section: review
order: 40
screens: [review.test, review.test.store, review.tests, review.tests.show, review.tests.again, review.tests.remove, review.answers.rate, review.answers.retry]
---

# Testing the advisor

Before an advisor answers your customers, your team should know what it would
say. **Test** lets you ask a question a customer really asked you, see the
answer Brain Bank gives from what your colleagues checked, and rate it. Every
question stays in the **test set**: the advisor must answer them well before
it goes live, and again after any change of AI model.

You can test when your company gives you the switch **R3 Test the advisor**
(see [Permissions reference](permissions-reference.md)). The CEO, Sales, Site
Engineer and Tech Support have it by default.

## Ask a question

Open a family (**Review**, **All families**, then the family) and press
**Test**.

- **The customer's question**: in the customer's words, one question at a
  time, up to 500 characters.
- **About which product**: one product of the family, or the whole family.

Press **Ask**. The answer usually takes under half a minute; the page checks
again by itself every 4 seconds for 3 minutes, or press **Check now**. You can
leave: the answer waits in **Test questions**.

## How the answer is made

1. Brain Bank picks what fits the question best from what your colleagues
   checked: specifications a person **approved** or **corrected**, and answers
   to the family questions a colleague **found true** (drafted and added).
   Nothing unchecked is used.
2. The AI writes the answer from those sources only, sentence by sentence, and
   names the sources of each sentence.
3. Brain Bank checks every sentence. A sentence that names no source it was
   given, or has a figure its sources and the question do not have, is
   removed. Removed sentences are listed under **Removed by the check**, so you
   can see what a customer would never be shown.

## Read the answer

- Each sentence ends with the numbers of its sources. The **Sources** below
  the answer show what each one says, whether it is a **Specification** or an
  **Answer found true**, and whether it is **Public** or **Staff only**.
- **Staff only** on a sentence: it rests on knowledge that is not public. The
  public advisor will only say what rests on public facts.
- **The advisor would hand this to an engineer**: the customer asks for a
  price, a quote, a system design, settings or a person. The advisor passes
  those to your team.
- When the checked knowledge does not answer the question, the page says so,
  with **What would be needed**.
- **Also given, not used** lists what else was given to the AI. If the right
  answer is there, rate the answer incomplete.

## Rate it

Under **Your rating**, choose:

- **Right**: you would say the same.
- **Incomplete**: true, but something important is missing.
- **Wrong**: it says something that is not true.

For incomplete and wrong, say what is wrong or missing: what a right answer
would say. Press **Save the rating**. You can change it later.

Only the person who asked for an answer rates it. An answer rated incomplete
or wrong shows as a **gap** of the family (see
[Family summaries](family-summary.md)), so a colleague can add what is
missing. It closes when a later answer to the same question is rated right.

## Ask again

**Ask again** answers the question again from what is known now, for example
after your colleagues approved more specifications or added an answer.
Anyone with R3 can ask again; the earlier answers stay under **All answers to
this question**.

Your questions can also join the website advisor's own test set, which every
model must pass before it answers visitors: see
[The advisor test set and its gates](advisor-test-set.md).

**Take it out of the test set** is for a question asked by mistake. Only the
person who asked it can. It is no longer answered, rated or counted; its
answers stay for the record.

## Test questions

**Test questions** (from **Review**) lists **Yours** and **Everyone's** in the
company, newest first, with their state: **Being answered**, **Not rated yet**,
**Right**, **Incomplete**, **Wrong**, **Waiting for AI** or **Could not be
answered**. Each family's **Test** page lists its own questions with a count
of each verdict.

## When it cannot be answered

- **It waits for AI**: no model may read internal knowledge for your company
  right now, or a budget or cap is used. The question is kept. Ask the Super
  Admin, then press **Try again**.
- **It could not be answered**: the model failed three times, a minute apart.
  Press **Try again**; if it fails again, tell the Super Admin.

## Limits

- At most 3 questions being answered at once, and 40 answers a day.
- At most 30 specifications and 10 answers are given for one question, and at
  most 8 sentences are kept.
- If you lose the switch R3, answers still waiting stop, and Test is no longer
  shown.

## Privacy and cost

The answer may use staff-only knowledge, so it is read by the AI model your
company allows for internal knowledge. Nothing becomes public from here. It
counts toward your own AI budget, like other AI features you use. A family
with nothing checked yet is answered without asking the AI, at no cost.

## What is recorded

The activity log records each question asked (and each time it is asked
again), each rating with what is wrong or missing, and each question taken
out. The AI request is in the AI ledger like any other.

<!-- only: super-admin -->
## For the Super Admin: the AI task

Answers run the internal task **Answer a test question** with the person's own
AI settings: their model, effort and budget, else the task's routing. The
provider must be allowed internal knowledge and the company must have given
its consent (see [Internal knowledge and AI](ai-internal-knowledge.md)).
Until then questions wait for AI.

You can read every test question and answer inside a company, but not ask or
rate: the questions come from the company's own people.

This task is separate from **Answer on the website**, which the
[website advisor](website-advisor.md) uses with public facts only. The test
set made here is what the advisor's model must pass.
<!-- /only -->
