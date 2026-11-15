# The website advisor (S11)

System plan S11 (screens A14, A15, D; plan 8.6); architecture doc section 9,
"The front-end advisor". Help page: `docs/help/website-advisor.md`.
Acceptance for S11: the four gates pass and an outage falls back to the form.

S11 is built in three parts:

1. **This part:** the advisor engine, its API through the connector, limits,
   retention, and the back office screen (A14).
2. The widget on the client site (connector plugin 0.5.0): chat panel in the
   site's look, consent line, relay, enquiry brief through the site's own form
   flow (handoff), GTM events, fallback to the contact form.
3. Test sets and gates (A15) and the switch gate (8.6): the test questions of
   Review > Test and hostile prompts run against the advisor, the four gates,
   and switching on or changing the model only when they pass.

## Where it runs, and why through the site

The architecture doc drew the visitor's browser calling a small public
endpoint. In this build **the company's site relays every visitor request**
through its connector, signed like its other requests
(`/api/connector/advisor/*`, docs/CONNECTOR.md):

- Brain Bank keeps no endpoint open to the internet: the development copy keeps
  its site password, and there is no CORS or allowed-origins list to keep right.
- "The site always starts the call" stays true (architecture doc section 4).
- A site's contract, its connector switch and its secret decide whether its
  advisor answers, exactly as for its exports.
- The widget is served by the site itself, so the client's own pages never load
  a script from another host, and the handoff goes through the site's own form.

The cost: each visitor question holds one PHP process on the site for the length
of the answer (up to about 20 s). The plan's estimate is a few hundred to 1,000
conversations a month, well within that.

## One turn (`App\Advisor\Advisor::reply`)

1. **Limits**: the advisor is on (`advisor_settings.enabled`); the conversation
   is not idle (`AdvisorConversation::IDLE_MINUTES`, 120); 2 to 500
   characters; the first question at least 2 s after the start; the visitor's
   rate (6 a minute, 40 an hour; 6 new conversations an hour), in the cache;
   then, under row locks in the public database, one question at a time per
   conversation, the conversation's turns, the company's questions and spend
   for the day (`advisor_days`). A limited turn is not stored.
2. **A person** asked for (`Advisor::told`, in code): handoff, no model call.
3. **Retrieval in code** (`App\Advisor\Retrieval`), from the public database
   only: the families the question names (product codes, family name words;
   else the conversation's last families; else all), their products' public
   facts scored by the question's words, product codes and the previous
   question; at most 30 facts on 12 products. Nothing matches: "not covered",
   no model call.
4. **One model call**, task `advisor_answer` (public data, system routing, not
   a person's settings; `AI_BUDGET` 20 s). Inputs: company, families, the last
   3 questions with their answers (context only), the question, products
   `p1..`, facts `f1..`. Output: sentences with fact ids, product ids, a
   question back, what is missing, a handoff reason, the visitor's need.
5. **Checks in code**: `Testing::check` (a sentence must cite a given fact,
   its figures must be in its facts or the question, no repeats); at most 6
   sentences; a product is shown only when it was given **and** a kept
   sentence cites one of its facts (at most 5); the question back must ask
   and hold no new figure. Nothing left of a claimed answer: `unchecked`, the
   visitor is offered the team.
6. **Handoff reason**, first that applies: price, quote or stock told from the
   question in code; the model's reason (price, quote, stock, design,
   integration, settings, compliance, person); `unanswered` after 2 turns in a
   row without an answer; `unchecked`; `unavailable` (the model failed, no
   route, a cap).

A failure of the model is never an error for the site: the turn is `failed`
with `unavailable`. An exception inside a turn marks it failed and is reported.

## Never internal knowledge

Retrieval and the conversation records use `PublicCopy::db()` only. The core
database is touched for the site's signature and contract, the AI routing,
caps and ledger, the cache and the log; `AdvisorTest::test_a_turn_reads_no_internal_knowledge`
checks every core table a turn reads against that list.

## Tables (public database, migration `2026_11_15_002100_create_advisor_tables`)

| Table | Holds |
|---|---|
| `advisor_settings` | per company: `enabled` (off by default), `conversation_turns`, `daily_turns`, `daily_spend`, `retention_days`, who changed them |
| `advisor_conversations` | `public_id` (the only handle the site sees), `visitor` (HMAC of the site's id with APP_KEY), `page` (no query), turns, unanswered streak, families, need, products, handoff reason and time, `lead_at` (set by part 2), cost |
| `advisor_messages` | one turn: question, status, answer, cited facts, products, removed, question back, missing, handoff reason, error, rating, cost, time, AI run |
| `advisor_days` | per company and day: conversations, turns, spend, `capped` (the limit logged that day) |

## Settings and logs

`App\Advisor\Settings::LIMITS` (default, min, max): questions in one
conversation 12 (3 to 30), questions a day 300 (10 to 5,000), spend a day
$5 (0.50 to 500), retention 90 days (7 to 365). CEOs and the Super Admin change
them (`advisor.settings_changed`). A daily limit reached: `advisor.cap_reached`
once a day (system). Activity area "Website advisor".

## Retention

`Records::prune` (hourly, in `Cleanup`): conversations without an enquiry
after the company's retention days, enquiries after `Advisor::LEAD_DAYS`
(730), both from the last question; their messages with them. Day rows after
400 days.

## Back office (`/advisor`, A14)

`AdvisorController`, views `resources/views/advisor/*`. Who: the Super Admin,
CEOs, M3 (`Records::canSee`). Today against the limits, the last 30 days,
conversations (all, handed to a colleague, rated not helpful; keyset 20), a
conversation (facts link to the fact page for people who open the knowledge
desk; costs for CEOs and the Super Admin), not answered (keyset 20), settings.
Each page says so when the public database is out of reach.

## After deploy

Route **Answer on the website** under AI > Task routing. Until then every turn
is `failed` / `unavailable`. Any provider may take it (public data).

## Tests

`tests/Feature/AdvisorTest.php`.
