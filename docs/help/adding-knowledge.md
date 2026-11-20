---
title: Adding what you know
summary: Write what you know about a product family in your own words; Brain Bank splits it into statements, you check them, and a colleague reviews each one.
audience: [member, ceo, super-admin]
section: review
order: 30
screens: [review.add, review.add.store, review.added, review.added.show, review.added.send, review.added.discard, review.added.again]
---

# Adding what you know

The sources say what the products are. What your team learned in the field,
what customers ask and where a product should not be offered is often written
nowhere. **Add** lets you write it down in your own words, in a minute, on
your phone.

You can add when your company gives you the switch **R2 Add statements** (see
[Permissions reference](permissions-reference.md)). The Sales, Site Engineer
and Tech Support departments have it by default.

## Write it

Open a family (**Review**, **All families**, then the family) and press
**Add what you know**, or **Answer** next to one of the family questions.
You can also start from something you already wrote: **Add to the knowledge**
under your comment in a [discussion](discussions.md), or on your message in
[Messages](messages.md). The form then opens with that text.

- **Which question does it answer**: one of the eight family questions, or
  **Anything about the family**. A question sets the topic of your statements.
- **Which product**: one product of the family, or the whole family.
- **What you know**: up to 4,000 characters, as you would tell a colleague.

Leave out prices, a customer's settings and system designs: the company does
not collect them, and they are left out if you write them.

Your text stays with your company's staff. It is read by the AI model your
company allows for internal knowledge, it carries your name, and nothing of it
becomes public from here. It counts toward your own AI budget, like other AI
features you use.

## Check the statements

**Split into statements** sends the text to be read. It usually takes under a
minute; the page checks again by itself every 5 seconds for 3 minutes, or
press **Check now**. **Stop checking by itself** turns that off. You can leave:
the result waits on the family page and in **Your texts**.

Brain Bank then shows the short statements it found. Each one shows **your own
words it comes from**, its topic and, when it is about one product, the
product. Brain Bank keeps a statement only when:

- the words it quotes are in your text;
- every figure in it is in those words (or the product's name);
- most of its words are yours, so nothing is added;
- it is not about prices, a customer's settings or a system design.

Statements that fail are listed under **Not taken**, each with the reason.
Write them again more plainly in a new text if they matter.

## Send for review

All statements are ticked. Untick any that does not say what you meant, then
press **Send for review**. Each one becomes a card, marked **Added by** you,
that reaches the colleagues who hold its topic. The page says where each topic
goes:

- **Never back to you.** Someone else checks what you add. When you are the
  only one who holds a topic, every other reviewer gets it.
- When nobody else in the company reviews cards, it waits until someone does.

**Discard** puts the text aside: nothing of it goes for review.

Once a colleague approves or corrects an answer to a family question, it
counts under **Questions answered** on the family summary, and the question's
gap closes.

## When it cannot be read

- **It waits for AI**: no model may read internal knowledge for your company
  right now, or a budget or cap is used. Your text is kept. Ask the Super
  Admin, then press **Try again**.
- **It could not be read**: the model failed three times, a minute apart.
  Press **Try again**; if it fails again, tell the Super Admin.

## Limits

- At most 5 texts that are not sent or discarded yet, and 30 texts a day.
- At most 12 statements are kept from one text.
- If you lose the switch R2, texts still being read stop, and Add is no
  longer shown.

## Your texts

**Your texts** (from **Review**) lists your latest texts across families, with
their state: **Being read**, **Ready for you to check**, **Sent for review**,
**Discarded**, **Waiting for AI** or **Could not be read**. Only you see your
texts until you send them.

## What is recorded

The activity log records each text added (family, length, question), each
text sent (how many cards) and each discarded, and every decision a colleague
makes on an added statement. The AI request is in the AI ledger like any
other.

<!-- only: super-admin -->
## For the Super Admin: the AI task

Splitting runs the internal task **Split added text** with the person's own
AI settings: their model, effort and budget, else the task's routing. The
provider must be allowed internal knowledge and the company must have given
its consent (see [Internal knowledge and AI](ai-internal-knowledge.md)).
Until then texts wait for AI.
<!-- /only -->
