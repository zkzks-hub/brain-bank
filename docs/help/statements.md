---
title: Statements and the quote check
summary: Reading a family's sources with AI, how every statement is checked against its exact quote, the cost, and what to do when a source is not read.
audience: [super-admin]
section: catalog
order: 60
screens: [platform.companies.families.extract, platform.companies.families.live, platform.companies.families.reading.pause, platform.companies.families.reading.resume, platform.companies.families.statements]
---

# Statements and the quote check

A **statement** is one thing a source says about one product, such as
"Operating temperature: -40 to 85 °C", with the exact words of the source it
comes from (its **quote**). Statements are the raw material of the company's
facts: later steps compare them across sources and send them to the right
people for review.

Open **Companies**, the company, **Product families**, the family. Step **4.
Statements from the sources** shows how far the reading is, and **Open the
statements** shows every statement.

## Reading the sources

Press **Read the sources** on the family page. Brain Bank reads the latest
stored copy of every source of the family (product page, datasheets,
manufacturer pages) that it has not read yet:

1. **Text.** The text of the file is taken out without AI: a PDF page by page,
   a web page without its menus, header, footer, forms, scripts and hidden
   text. A PDF that is only a scanned image has no text and is marked
   **Nothing to read**.
2. **Parts.** A long text is read in parts of about 12,000 characters (about
   3,000 words), each part overlapping the next a little. A very long source
   (a catalog of many products) is read only in the six parts that name the
   product most, so the reading of a 200-page catalog does not cost 200 pages.
3. **AI.** Each part is one request of the AI task **Extract statements**, with
   the product's name and code. The task's routing, the monthly caps and the
   cost log apply (see [Task routing](ai-task-routing.md) and
   [Caps](ai-caps.md)). The task reads public material only.
4. **Quote check.** Every statement that comes back is checked, without AI,
   against the text of the file. It is **kept** only when both are true:
   - its quote is in the file, word for word; and
   - the quote holds its value: every number of the value is in the quote, and
     a value in words has at least half of its words there.

   Everything else is **dropped**, with the reason. A dropped statement never
   moves on, so a statement the AI made up cannot reach the company's facts.

Reading runs in the background, a few parts a minute. The family page shows
the progress as it happens: a progress bar, **Reading now** with a small brain
at work, and the counts update by themselves. Pressing the button again only
reads what is new: a source is read again when a new copy of it is stored (the
site sends the family again, or a manufacturer page changed).

## Stop and resume

**Stop reading** on the family page holds the family's reading, for example
to look at the first statements before spending more. The part being read
finishes and is saved; nothing that was read is lost, and no AI request is
made while it is stopped. **Resume reading** goes on from where it stopped,
and also queues sources stored since. This is better than setting the cap of
Extract statements to 0, which makes every reading of every family wait for
AI.

## What "word for word" means

The check ignores differences that do not change what the source says:
upper and lower case, runs of spaces and line breaks, dash and quotation mark
styles, a word split over a line end, and ligatures in PDFs. A quote that
only differs in spacing or in marks a table or a PDF moves (for example a
colon where the table had a cell) is still kept, and marked **Found, spacing
differs**. Letters, digits, decimal points and signs are never ignored:
"6.5 m" never matches "65 m".

## The statements page

- **Sources read**, **Statements kept**, **Dropped** and **AI cost** for the
  family. The Super Admin sees the AI cost; the company's people see **Usage**, its price. The family page also shows the share that passed the quote check.
- **Sources not read**: readings that failed, that had nothing to read, or
  that wait for AI, each with the reason and a link to the source.
- **Kept** and **Dropped** tabs. Under Dropped, one tab per reason:

| Reason | What it means |
|---|---|
| The quote is not in the source | The words were not found in the file. Usually invented or reworded. |
| The value is not in the quote | The quote is real, but the value (a number, a name) is not in it. |
| The unit is not in the quote | The unit given is not in the quote. |
| The quote is too short to check | Fewer than four letters or digits. |

- Filter by **Kind** (specification, application, limit, compatibility,
  other), or press a product's name to see only that product.
- Each statement names its source and, for a PDF, its page. **Open the source**
  shows the stored copy, which you can download.

Only the latest copy of each source counts on these screens. Readings of older
copies are kept as history.

## When a source is not read

| Shown | Why | What to do |
|---|---|---|
| Waiting for AI | No model may take the task Extract statements, or a monthly cap is reached. | Route the task under **AI**, **Task routing**, or raise the cap under **AI**, **Caps**. Then press **Read the sources** again. |
| Reading failed | A part failed three times, ten minutes apart, or the file is damaged or protected. | Read the reason. Press **Read the sources** to try again; if the file is damaged, fix it on the site and send the family again. |
| Nothing to read | The file has no text (a scanned image). | Ask for a text PDF from the manufacturer. |

## Cost

Each part is one AI request, logged under **AI**, **Calls and cost**, with the
company and the task. The family's total is on its statements page. A shared
datasheet is read once for each product that links to it, because each
reading looks for one product's statements.

Kept statements then go to the cross-check, which compares them across
sources: see [Facts and the cross-check](facts.md). Nothing on the site
changes, and nothing is shown to company staff yet.
