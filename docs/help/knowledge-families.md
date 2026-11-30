---
title: Product families on the knowledge desk
summary: Your company's product families, where each one is in the pipeline, its products and defect report, its statements and review cards, and running the next step.
audience: [member, ceo, super-admin]
section: knowledge
order: 20
screens: [knowledge.families, knowledge.families.show, knowledge.families.check, knowledge.families.csv, knowledge.families.sources, knowledge.families.extract, knowledge.families.live, knowledge.families.reading.pause, knowledge.families.reading.resume, knowledge.families.statements, knowledge.families.cards, knowledge.families.cards.draft, knowledge.families.cards.build]
---

# Product families on the knowledge desk

A **family** is a group of products as your website organises them, for
example one product category. Your website sends each family to Brain Bank.
Brain Bank then checks the products, stores their sources, reads the sources
and compares what they say. The knowledge desk shows where each family is in
that pipeline.

Open **Families** in the side menu (on a phone: in the tab bar).

## Who can do what

| You have | You can |
|---|---|
| Any of K1 to K5, or CEO | See every family, its products, statements, cards and sources |
| **K1** Edit facts and sources | Run each step of the pipeline, and change the allowed source list |
| **K1**, or **M4** Export data | Download the defect report |

People without one of these see no **Families** item. The CEO gives the
switches on **People** (see [Permissions reference](permissions-reference.md)).
Without K1 the pages say so, and show no buttons that change anything.

## The families list

Each family your website has sent, with:

- **Products** in its latest complete export;
- **Export**: when that export finished, and the state of a newer one if it is
  still arriving or did not finish;
- **Defect report**: **No defects**, **N defects** (and on how many products),
  **Waiting to be checked**, **Being checked**, **Check failed**, **Not
  checked**, or **No complete export**;
- **Next step**: what to do now, for example "Fix the defects on the site,
  then send the family again".

**Sources** at the top opens the sources of every family (see
[Sources on the knowledge desk](knowledge-sources.md)).

## A family's page

### Pipeline

Six steps, each with its state. A step that is complete has a tick.

1. **Export from the site**: how many products arrived, when, and who sent
   them.
2. **Defect report**: when it was made and how many defects on how many
   products. It is made by rules, without AI, a minute or two after an export
   finishes.
3. **Snapshots of the sources**: how many of the product pages, datasheets and
   manufacturer pages are stored, waiting, failed or not on the allowed list.
   **Open the sources** shows them; **List again** (K1) lists the sources of
   the current export again.
4. **Statements from the sources**: how many sources are read, with a
   progress bar, and how many statements passed the quote check. **Read the
   sources** (K1) reads the ones not read yet. It uses AI, so it runs only when
   someone presses it. **Open the statements** lists them.

   While AI reads, the step shows **Reading now** with a small brain whose
   folds light up, and updates by itself every few seconds; you do not need to
   reload the page. **Stop reading** (K1) holds the reading: the source being
   read is saved first and nothing that was read is lost. **Resume reading**
   goes on from where it stopped. Both are in the activity log.
5. **Facts: sources compared**: how many facts the statements make, and where
   sources disagree. **Open the facts** opens the facts of this family on the
   desk, where you decide on them (see [Facts on the knowledge desk](knowledge-facts.md)).
6. **Review cards**: how many cards wait for review. **Open the cards** shows
   them in the order people get them.

### Products

Every product of the export, with its code, status and an **On the site**
link. When the report found defects, the tabs show **All**, **With defects**,
or one kind of defect. Each product lists its defects with a short
explanation. Red chips (duplicate code, contradictory values, broken HTML) are
the most urgent.

Brain Bank never changes your website. Fix the products on the website, then
send the family again from the site. The new export gets a new report.

### Buttons

- **Check now** / **Check again** (K1): runs the defect check again on the
  current export, for example after a check stopped.
- **Download the report** (K1 or M4): the defects as a spreadsheet (CSV), for
  the person who fixes the website. Each download is in the activity log.

## Statements

A **statement** is one thing a source says about one product, such as "Read
range: 6 m", with its exact quote. Brain Bank keeps a statement only when its
quote is found word for word in the source. **Kept** shows those; **Dropped**
shows the others and why. When a source could not be read, the page says why
at the top.

## Review cards

What people of your company review for this family, in the order they get
them: facts whose sources disagree first, then answers drafted to the family
questions, then claims only the product page makes. **Where cards go** shows
which department gets each topic.

With K1:

- **Draft the answers** asks AI for short answers to the family questions,
  using only facts the sources agree on. It uses AI, so it runs only on this
  press.
- **Build the cards again** makes the cards again from the current facts. It
  happens on its own after each reading too.

## Troubleshooting

| You see | What to do |
|---|---|
| No **Families** item in the menu | You have no knowledge switch. Ask your CEO. |
| No buttons on the family page | You do not have K1. Ask your CEO. |
| "Page not found" on a family | It belongs to another company, or you switched company. Switch back in the workspace menu. |
| **The last check seems stuck** | Press **Check again**. If it gets stuck again, tell the Super Admin: the background work may be stopped. |
| **Reading waits for AI** or **Drafting waits for AI** | The Super Admin must choose which AI may do this work. Tell them, then press the button again. |
| The families list is empty | Your website has not sent a family yet. |
