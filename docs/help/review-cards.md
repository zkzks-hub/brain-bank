---
title: Review cards and the family questions
summary: How Brain Bank turns facts into review cards, drafts answers to the family questions with AI and keeps only answers backed by checked quotes, orders the queue, and sends each card to the department that holds its topic.
audience: [super-admin]
section: catalog
order: 80
screens: [platform.companies.families.cards, platform.companies.families.cards.draft, platform.companies.families.cards.build]
---

# Review cards and the family questions

A **review card** is one thing a person of the company looks at and decides:
approve, correct or skip, in short sessions (see [Reviewing cards](reviewing-cards.md));
the Super Admin sees every card here. Each card has a
**topic** (T1 to T7), and the topic decides who gets it.

Open **Companies**, the company, **Product families**, the family. Step **6.
Review cards** shows how many cards wait, and **Open the cards** lists them.

## Where cards come from

| Card | Made from | Topic | AI |
|---|---|---|---|
| **Sources disagree** | A fact whose sources give different values (see [Facts and the cross-check](facts.md)) | T1 | No |
| **Drafted answer** | An answer to one of the family questions below | The question's topic | Yes |
| **Only the product page says it** | A fact that only the company's own product page gives: no datasheet or manufacturer page backs it | T1 for specifications, T2 applications, T3 limits, T7 compatibility and other | No |

Facts where two sources agree, or that the datasheet or the manufacturer
gives, do not become cards: they need no engineer. They are approved in bulk
on the knowledge desk (see [Facts on the knowledge desk](knowledge-facts.md)).
A card whose fact is decided on the desk is done.

Cards from facts are built **without AI** after every cross-check, so they
always follow the facts. **Build the cards again** builds them now.

## The family questions

These are the selection knowledge only the company has (the architecture's
"tier B"). For each family, AI drafts two to four short answers to each
question, from the family's facts.

| Question | Topic |
|---|---|
| Which applications does this family really serve? | T2 |
| Where should this family not be offered? | T2 |
| What limits show up in the field? | T3 |
| Who typically buys this family, and in which industries? | T4 |
| What do customers ask before they buy this family? | T5 |
| What do customers misunderstand about this family? | T5 |
| How does this family compare with what competitors claim? | T6 |
| What works with this family? | T7 |

Press **Draft the answers** in the "Family questions" section. It runs only
when you press it, because it uses AI: one request per question, eight per
family. The answers appear as each question is done, within a few minutes.

### No answer without a checked quote

Brain Bank does not trust what the AI writes. Every answer is checked in plain
code before it becomes a card, and dropped if:

- it names **no fact** it rests on;
- it names a fact it **was not given** (an invented reference);
- it has a **figure that is not in its facts** (a number, a range, a code);
- it **says the same** as another answer to the question;
- it is one more than the **four answers** a question takes.

Only facts that have a statement whose exact quote was found in the source
(see [Statements and the quote check](statements.md)) are sent to the AI, and
facts whose sources disagree are never sent: they are cards of their own. So
every kept answer has at least one checked quote behind it, and the card shows
those quotes.

Open **The 8 questions and who reviews their answers** to see, per question,
the answers that were dropped and why, and what the AI said is missing to
answer it (what a person should add).

**Draft the answers again** replaces the answers nobody has reviewed yet,
question by question. Answers a person already reviewed stay.

### When drafting waits or stops

- **Waiting for AI**: the task "Draft selection knowledge" has no model, or a
  spending cap is reached, or no provider may receive this company's internal
  knowledge. The answers are the company's own knowledge, so the task is
  **internal**: route it to a model whose provider may receive internal
  knowledge, and record the company's consent (see
  [Internal knowledge consent](ai-internal-knowledge.md) and
  [Task routing](ai-task-routing.md)). Then press **Go on drafting**.
- **A request failed**: it is tried again 10 minutes later, three times in
  all. Then drafting stops; **Go on drafting** goes on from that question.
- **Nothing to draft from yet**: the family has no facts that sources agree on
  or that one source gives. Read the sources first (step 4).

Cost: each question sends up to 120 facts with their quotes, about 6,000 to
9,000 tokens in and a few hundred out. The cost so far shows on the page and
in [Calls, usage and cost](ai-calls-and-usage.md).

## The queue order

Cards are listed in the order people get them:

1. Facts where sources **of the same rank** disagree (two datasheets, for
   example): no source outranks the other, so only a person can decide.
2. Other facts where sources disagree.
3. Drafted answers to the family questions, and statements colleagues added
   (see [Adding what you know](adding-knowledge.md)).
4. Claims only the product page makes.

## Where cards go

A card reaches the people of the company who have the switch **R1 Review
cards in my topics** and hold the card's topic. The departments give their
people these topics by default:

| Department | Topics |
|---|---|
| Site Engineer | T1, T2, T3 |
| Sales | T4, T5, T6 |
| Tech Support | T3, T5, T7 |

The CEO can change a person's topics on [People](people.md). The table
**Where cards go** on the cards page shows, for each topic, the departments
and how many people get its cards.

**Outside department**: when nobody holds a topic (for example, the company
has nobody in Sales yet), its cards go to **every reviewer** of the company
and are marked "outside department". A small team never blocks the queue.
When nobody at all has R1, the page says so and the cards wait.

**Added by a colleague**: a statement someone added never reaches its author.
When the author is the only one who holds its topic, every other reviewer gets
it.

**Given to one person**: on the [review queue](knowledge-queue.md) the CEO, or
anyone with C4, can give a card to one reviewer. It then reaches only them,
whatever its topic, until it is given back, or until they can no longer review
cards.

## When a fact changes

- A card about a fact that is settled (the sources now agree, or a datasheet
  now backs the claim) leaves the queue on the next build.
- A drafted answer whose fact changed after it was drafted is marked
  **Changed** and stays in the queue with a note; one whose facts are all gone
  is removed, because no answer stays without its evidence.
- A card a person already reviewed comes back as **Changed** when what the
  sources say changes.

## In the activity log

- "asked AI to draft the family questions of a product family"
- "built the review cards of a product family again"
