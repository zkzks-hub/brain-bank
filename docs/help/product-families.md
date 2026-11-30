---
title: Product families
summary: The families a site has sent, the pipeline of each family, running the defect check, and downloading the report.
audience: [super-admin]
section: catalog
order: 30
screens: [platform.companies.families, platform.companies.families.show, platform.companies.families.check, platform.companies.families.csv, platform.companies.families.sources]
---

# Product families

A **family** is a group of products as the site organises them, for example
one product category. Open **Companies**, the company, **Product families**
(Open), or **Families** in the rail while you work inside the company.

Inside the company, **Families** opens the same screens on the knowledge desk,
which the company's CEOs and people with a knowledge switch use too (K1 runs
the steps there). What they read is
[Product families on the knowledge desk](knowledge-families.md).

## The families list

Each family the site has sent, with:

- **Products** in its latest complete export;
- **Export**: when that export finished, and the state of a newer one if it is
  still arriving or failed;
- **Defect report**: **No defects**, **N defects** (and on how many products),
  **Waiting to be checked**, **Being checked**, **Check failed**, **Not
  checked**, or **No complete export**;
- **Next step**: what to do now, for example "Run the defect check" or "Fix the
  defects on the site, then send the family again".

The buttons at the top open **Sources** and **Site connection**.

## A family's page

### Pipeline

Three steps, each with its state:

1. **Export from the site**: how many products, when it finished and who sent
   it. If not all products are published, the count per state (for example
   "120 publish, 4 draft"). **Open the export** shows the product list.
2. **Defect report**: when it was made and how many defects on how many
   products. It is made automatically within a minute or two after an export
   finishes.
3. **Snapshots of the sources**: how many sources are stored, waiting, failed
   or not on the allowed list. **Open the sources** goes to the Sources screen
   for this family; **List again** lists the sources of the current export
   again. See [Sources and allowed hosts](sources.md).
4. **Statements from the sources**: how many stored sources are read, how many
   statements passed the quote check, and the AI cost so far (the company's
   people see its price, Usage, instead). **Read the sources** reads the ones
   not read yet; **Open the statements** lists them. While AI reads, the step
   updates by itself, and **Stop reading** and **Resume reading** hold and
   continue it. See [Statements and the quote check](statements.md).
5. **Facts: sources compared**: how many facts the kept statements make, and
   how many of them have sources that disagree, agree, or only one source.
   **Open the facts** lists them, where sources disagree first. See
   [Facts and the cross-check](facts.md).
6. **Review cards**: how many cards wait for review (where sources disagree,
   drafted answers, claims of the product page) and the state of the family
   questions. **Open the cards** lists them in queue order. See
   [Review cards and the family questions](review-cards.md).

If a newer export is arriving, a note says so; the page switches to it when it
is complete. If the latest export failed, the report stays on the last
complete export, and a note says which.

### Products

Every product of the export, with its code, status, site id and an **On the
site** link. When the report found defects, filter with the tabs: **All**,
**With defects**, or one defect kind. Each product lists its defects, with a
short explanation and a sample of the text that caused it. Red defect chips
(duplicate code, contradictory values, broken HTML) are the most urgent.

The kinds are explained in the [Defect report reference](defect-report.md).

### Buttons

- **Check now** / **Check again**: runs the defect check on the current
  export. Use it after the rules change, or if a check stopped. It is greyed
  out while a check is waiting or running.
- **Download the report**: the defects as a CSV file, to share with the person
  who fixes the site.

## Fixing defects

Brain Bank never changes the site. Fix the products on the website, then send
the family again from the connector. The new export gets a new report.

Duplicate codes are compared across **the whole company catalog**, not only
inside one family, so a code fixed in one family can change the report of
another. Each check refreshes duplicates for every family.

## When a check fails

"The last check stopped" shows the reason. Press **Check again**. If it stops
again, look at the activity log (area: Site connection and catalog) for
details.

## When a check seems stuck

A check normally finishes within a minute or two. If a family still shows
**Waiting to be checked** or **Being checked** after 10 minutes, the page says
**The last check seems stuck** (the list shows **Check seems stuck**) and
**Check again** works again: press it to start the check once more. The same
goes for listing the sources: after 10 minutes the step says it seems stuck
and **List again** comes back.

If it gets stuck again, the server's background work is not running. Ask the
person who looks after the server to run `php artisan brainbank:check` and to
check both scheduled tasks (see [Troubleshooting](troubleshooting.md)).
