---
title: The website advisor
summary: What the advisor on your website answers, from the public copy only, when it hands a visitor to your team, its conversations, the questions it could not answer, and its settings and daily limits.
audience: [ceo, super-admin, member]
section: knowledge
order: 66
screens: [advisor, advisor.questions, advisor.show, advisor.settings, advisor.save]
---

# The website advisor

The **website advisor** answers visitors on your company's website about your
products. It answers from the **public copy** only: the facts your company
approved, made public and published in a signed batch (see
[Publishing](publishing.md)). It cannot read anything else, so internal
knowledge can never reach a visitor.

Open **Advisor** in the side menu (on phones, in the tab bar or the account
menu). You see it as the CEO, as the Super Admin inside the company, and with
the switch "See advisor conversations and leads" (M3).

## What a visitor gets

- **An answer from published facts.** Every sentence rests on one or more
  published facts, numbered, with the same figures. Products are shown with a
  link to their page on your site. Under each answer: "Check the details with
  our team before you order."
- **A question back** when the need is unclear, for example the surface, the
  environment or the reading distance.
- **"The published product information does not cover that yet"** when no
  published fact answers it. The question is listed under **Not answered**.
- **Your team instead** when a colleague should answer: a price, a quote,
  stock or delivery times, a system design, integration, settings or tuning,
  compliance or certification, a request for a person, two questions in a row
  without an answer, an answer that did not pass the check, or when answers
  are not available. Prices, quotes and stock are told from the question
  itself, whatever the answer says.

## The check

Before a visitor sees an answer, Brain Bank checks it:

1. A sentence that names no published fact it was given is removed.
2. A sentence with a figure its facts and the question do not have is removed.
3. A product is shown only when it was one of the products found and a kept
   sentence cites one of its facts.

When nothing is left, the visitor is offered your team, never a guess. What
was removed is under **Left out by the check** on the conversation's page.

## Conversations

**Conversations** lists them newest first, with the first question, the time,
the number of questions, the product families and the page. **Handed to a
colleague** shows those where the visitor was offered your team, and **Rated
not helpful** those with an answer the visitor marked so.

A conversation's page shows each question, the answer with its published
facts (people who open the knowledge desk can open each fact's page), the
products shown, what the check left out, what is missing, the reason your
team was offered, and the visitor's rating. CEOs and the Super Admin also see
what each answer cost. **What the visitor needs** sums up what they said about
their industry, application, surface, environment and reading range, in their
own words.

## Not answered

The questions the public copy did not answer, or answered only in part. Each
one is knowledge visitors want: check it, make it public and publish it, and
the advisor can answer it. To see what your own knowledge says, ask it in
[Testing the advisor](testing-the-advisor.md).

## Settings

CEOs and the Super Admin open **Settings**:

- **The advisor on the website**: off until you switch it on. When it is off,
  or a daily limit is reached, the site shows its contact form instead.
- **Questions in one conversation**: 3 to 30, default 12. Then the visitor is
  offered your team.
- **Questions a day, for the whole site**: 10 to 5,000, default 300.
- **Spend a day, in US dollars**: $0.50 to $500, default $5. Each answer's
  cost counts. The platform's monthly AI caps apply on top.
- **Days a conversation is kept when it did not become an enquiry**: 7 to
  365, default 90, counted from its last question.

When a daily limit stops the advisor, the activity log says so once that day.
Every change of the settings is in the [activity log](activity-log.md) too.

## Privacy

The advisor does not ask visitors who they are. It keeps their questions, the
answers, the page address without its query, and a coded form of the browser
id your site sends, which cannot be turned back into that id. Visitors accept
a line about this before their first question. Conversations are deleted
after the days set above; the [Privacy](privacy.md) page has the rest.

## Limits against abuse

Each visitor may ask 6 questions a minute and 40 an hour, and start 6
conversations an hour. The first question must come at least 2 seconds after
the advisor opens. One question is answered at a time per conversation.

<!-- only: super-admin -->
## For the Super Admin: the AI task and the site

Answers run the task **Answer on the website** on the task's routing (not on
any person's settings). It reads public facts and the visitor's words only, so
any provider may take it. Route it under [Task routing](ai-task-routing.md);
until then every question is offered your team with "Answers are not
available right now". An answer may take up to 20 seconds.

The company's site relays its visitors' questions through the Brain Bank
connector, signed like its other requests; visitors never reach Brain Bank
directly. The widget on the site comes with the next connector version.
<!-- /only -->
