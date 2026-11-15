---
title: Publishing: the policy table and publish batches
summary: What customers may see, the policy table your company signs, preparing, signing and rolling back publish batches, and facts that leave the public copy at once.
audience: [ceo, super-admin, member]
section: knowledge
order: 60
screens: [publish, publish.policy, publish.policy.propose, publish.policy.sign, publish.policy.discard, publish.prepare, publish.batch, publish.sign, publish.discard, publish.retry, publish.roll-back]
---

# Publishing: the policy table and publish batches

Brain Bank keeps two copies of your knowledge apart:

- the **knowledge** your team works on, with every fact, internal or not;
- the **public copy**, which holds only what customers may see. It lives in a
  separate database. The public advisor (coming later) can read the public
  copy and nothing else, so it can never show internal knowledge.

Open **Publish** in the side menu (on a phone: in the account menu). It is
there for CEOs and for people with the switches "Make a fact public" (K3),
"Prepare publish batches" (K4) or "Sign publish batches" (K5).

Publish has three parts: **Batches**, the [public preview](public-preview.md)
(what customers can be told now, with one tap to keep a fact internal) and the
**Policy table**.

## When a fact reaches the public copy

All of these must be true:

1. A person **approved or corrected** the fact (see
   [Facts on the knowledge desk](knowledge-facts.md)).
2. A person with K3 **made it public**, and no reviewer asked to keep it
   internal.
3. The signed **policy table** lets facts of its kind be public.
4. The product is still in one of your product families.
5. It is in a **publish batch** that a person of your company **signed**.

Approving a fact says it is true. It never makes it public by itself.

## The policy table

**Publish**, then **See or change the policy table**. The table says, for each
kind of fact (specifications, applications, compatibility, limits, other),
whether it **May be public** or is **Internal only**. Some knowledge is always
internal, whatever the table says: drafted answers to the family questions,
statements your people add, test questions, discussions and tasks. System
designs, bills of materials, configuration values, integration details and
project pricing are never collected at all.

Until the table is signed, no fact can be made public and nothing can be
published.

**Changing it.** People with K4 or K5 choose a rule for each kind and press
**Propose**. The proposal becomes the policy when a person of your company
with K5 (your CEO by default) types their password and presses **Sign the
policy**. Each signed change is a new version; earlier versions stay listed.
**Discard the proposal** leaves the signed policy as it is.

When a new version turns a kind internal, its facts leave the public copy as
soon as it is signed. A batch prepared under the old version is marked
**Out of date** and must be prepared again.

<!-- only: super-admin -->
## For the Super Admin

You can propose a version and prepare batches inside a company, but you
cannot sign the policy or a batch: what customers see is the company's own
decision. A company with nobody holding K5 cannot publish.
<!-- /only -->

## Publish batches

A batch is the list of what the public copy would **add**, **change** and
**remove**, worked out from the knowledge as it is now.

1. **Prepare.** A person with K4 presses **Prepare a batch**. Brain Bank lists
   every difference, removals first. A batch holds at most 5,000; the rest
   waits for the next batch. Only one batch is open at a time.
2. **Read and sign.** A person of your company with K5 opens the batch, reads
   the list (filter it with **Added**, **Changed** and **Removed**), types their
   password and presses **Sign and publish**. The person who prepared a batch
   cannot sign it: two people always see what goes out. The people who sign are
   told on the bell when a batch waits for them.
3. **Published.** Brain Bank writes the batch to the public copy in the
   background, usually within a few minutes, all in one go: either all of it
   is written or none of it. Each fact is checked once more just before: a fact
   that was made internal, or whose value changed, after the batch was
   prepared is left out, and the batch page says how many.

If the knowledge or the policy changed between preparing and signing,
**Sign and publish** says the batch is **Out of date**: prepare a new one.

**Discard this batch** throws away a batch that waits for a signature, or one
that failed. Nothing of it was published.

**Publishing failed.** The batch page shows why. Nothing of the batch was
written. Press **Try again** when the cause is fixed, or discard it.

## Rolling back

People with K4 or K5 can roll back the **latest** published batch. Open it,
say why, and press **Roll back batch**. The roll back:

- takes out what the batch added;
- takes out what it changed, or puts the earlier row back when that is still
  your company's value;
- puts back what it removed, when it is still allowed and still your
  company's value.

It never puts back a fact that may no longer be shown. To go back further,
roll back the batches one by one, newest first.

## Facts that leave at once

Taking something out of the public copy never waits for a batch. A fact leaves
the public copy within a minute when:

- someone presses **Keep internal** on it (anyone who can see it can);
- a reviewer says "true, keep internal";
- it is sent back for review, rejected, or its sources change;
- its kind turns internal in a newly signed policy;
- someone corrects its value. The new value goes public with the next batch.

**Withdrawn this week** on the Publish screen lists them, with the reason.

## The numbers on Publish

- **In the public copy**: facts and products customers can be shown now.
- **Approved and public**: facts that meet every rule above except the batch;
  the next batch adds those not in the public copy yet.
- **Approved, still internal**: approved facts of allowed kinds nobody made
  public yet.
- **Withdrawn this week**: facts taken out at once in the last 7 days.

Every proposal, signature, batch, roll back and withdrawal is in the
[activity log](activity-log.md) under **Publishing**.
