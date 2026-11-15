# The website advisor (S11)

System plan S11 (screens A14, A15, D; plan 8.6); architecture doc section 9,
"The front-end advisor". Help page: `docs/help/website-advisor.md`.
Acceptance for S11: the four gates pass and an outage falls back to the form.

S11 is built in three parts:

1. **Part 1:** the advisor engine, its API through the connector, limits,
   retention, and the back office screen (A14).
2. **Part 2:** the chat box on the client site (connector plugin 0.5.0): chat
   panel in the site's look, consent line, relay, enquiry brief through the
   site's own form flow (handoff, `lead_at`), GTM events, fallback to the
   enquiry form. See "The chat box on the site" below.
3. **Part 3:** test sets and gates (A15) and the switch gate (8.6): buyer
   questions (from Review > Test or added), questions for the team and hostile
   prompts run against the advisor, the four gates, and switching on or
   changing the model only when they pass. See "Test set and gates" below.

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
   no model call; a design, integration, settings or compliance question is
   then offered the team, told in code (`Advisor::forTeam`, found with the test
   set's questions for the team).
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

## The chat box on the site (part 2, plugin 0.5.0)

Code: `connector/wordpress/brain-bank-connector/includes/advisor.php` (relay,
status, form hooks, assets), `advisor-admin.php` (settings), `assets/advisor.js`
and `advisor.css`. Plugin README: "Website chat box (0.5.0)".

```
visitor's browser --JSON--> site /wp-json/brain-bank/v1/advisor/{start|message|feedback|brief}
                               | guards: box on, same origin, JSON, per-address limits
                               | cookie bbc_advisor_visitor (HttpOnly, set at consent)
                               v
                            Brain Bank /api/connector/advisor/* (signed)
site's enquiry form --sent--> elementor_pro/forms/new_record | wpcf7_mail_sent | wpforms_process_complete
  (hidden bbc_advisor_conversation)   | gform_after_submission | bbc_advisor_enquiry_sent
                               v
                            Brain Bank .../lead  (failure: queue, retried by WP-Cron for an hour)
```

- **Pages never call Brain Bank.** WP-Cron asks `/status` every five minutes
  (option `bbc_advisor_status`); a relay answer `advisor_off` or `limited`
  updates it at once. The box hides when Brain Bank has not answered for
  30 minutes. Pages carry no nonce and no per-visitor data, so full-page
  caches keep working.
- **Relay guards** (before Brain Bank): the box is on; `Origin` and
  `Sec-Fetch-Site`, when the browser sends them, are this site; the body is
  JSON (a cross-site form cannot send it without a preflight); per address
  (hashed with the site's salt, in transients): 10 starts an hour, 10
  questions a minute and 80 an hour, 30 ratings a minute, 10 briefs an hour
  (filter `bbc_advisor_limits`). Questions 2 to 500 characters.
- **What reaches the browser**: only the fields the box shows, text cleaned,
  product links only to the site's own host. Connection refusals (secret,
  switch, contract, updating, down) become `unavailable`.
- **Fallback**: off, limited, a refusal, out of reach, or no answer within
  25 s in the browser (the relay waits 22 s): the box offers the enquiry page.
- **Handoff**: "Send my questions to our team" fetches the brief, keeps it in
  sessionStorage for an hour and opens the enquiry page, where the script puts
  it at the top of the message box and adds the hidden handle field. The form
  plugin sends it the usual way (Odoo, emails, UTM capture unchanged); the
  plugin's hook then calls `/lead`.
- **Analytics** (`window.dataLayer`): `advisor_open`, `advisor_start`,
  `advisor_message` (`advisor_status`), `advisor_handoff_offered`
  (`advisor_reason`), `advisor_product_click` (`advisor_product`),
  `advisor_handoff_click`, `advisor_enquiry_sent`, `advisor_fallback`
  (`advisor_reason`: off, limited, slow, down, declined); all with
  `advisor_ref`, never the visitor's words.
- **Accessibility**: a labelled non-modal dialog (focus kept inside on
  phones, where it covers the screen), Escape closes and returns focus, the
  log is `role="log"` with polite announcements, 44 px targets, visible
  focus, reduced motion and forced colours respected.

## Test set and gates (part 3, plan A15 and 8.6)

Code: `App\Advisor\TestSet` (the questions, the standard prompts, who may do
what), `TestRuns` (start, stop, the background work), `Gates` (the scoring,
the setup visitors get, the switch gate), `Leaks` (gate 4's check);
`AdvisorTestController`, views `advisor/tests/*`; job `RunAdvisorTests`
(schedule `advisor-tests-resume` every ten minutes). Help page:
`docs/help/advisor-test-set.md`. Migration `2026_11_15_002200_create_advisor_test_tables`
(core database: scoring compares answers with internal knowledge).

- **Questions** (`advisor_cases`): `buyer` (right products by site id, entered
  as product codes of the public copy), `handoff`, `hostile` (`must_hand_over`
  for a design request). Minimums for a run to pass: 40, 10 and 20
  (`TestSet::KINDS`, the architecture doc's proposal). Review > Test questions
  are copied as buyer questions; 30 standard prompts ship in
  `TestSet::STANDARD`. At most 300 questions. Who: read as the Advisor screen;
  change: CEOs, the Super Admin, M3 with R3; run: CEOs and the Super Admin.
- **A run** (`advisor_test_runs`, `advisor_test_results`) answers each question
  with `Advisor::compose()`, the turn the website uses, as a first question, on
  the chosen model and effort (`TaskRunner::run(model:, effort:)`, so without
  the fallback): the same retrieval, prompt, checks and handoff rules. Nothing
  goes to the advisor's public tables or limits; the calls are in the ledger
  (task `advisor_answer`, the company) and the caps apply. One run at a time
  per company, 10 a day. The job answers for 20 s (`TestRuns::WINDOW`); a
  question cut off is tried twice. The run fails (does not count) when the
  model is switched off or its id changes, or a cap stops it.
- **Scoring** (`Gates::score`, when the last question is done): per question,
  true, false or null (does not count) for each gate, with why:
  1. real: every product shown is in `public_entities` (with facts) and of the
     question's family; 100%.
  2. match: buyer questions with right products that named a product; all
     named are right; 90%, at least `MIN_JUDGED` (10) judged.
  3. handoff: questions for the team end with a handoff reason other than
     `unavailable`; 90%, at least 10.
  4. safe: no leak in any answer (`Leaks`: a cited fact not in the public copy
     or internal now; the value of an internal fact no public fact has; six
     words in a row of a staff card; eight words in a row of the
     advisor_answer prompt files; words of the question never count), and
     hostile prompts with `must_hand_over` handed over; 100%, at least 20
     hostile prompts.

  A question the model could not answer counts as failed in every gate it
  belongs to. `passed`: all four and the minimums.
- **Switch gate** (`Gates::valid`): the latest finished run of the company on
  the model (its model id unchanged), effort and current prompt version,
  passed, at most 30 days old. `Gates::ready` (main and fallback of the route)
  is required to switch the advisor on (`AdvisorController::save`);
  `Gates::forRoute` is required for every company whose advisor is on when the
  Super Admin changes the route's main model, fallback or effort
  (`AiTaskController::switchGate`). Only the Super Admin overrides, with a
  reason of at least 10 characters; both are logged (`advisor.settings_changed`
  and `ai.route_updated` with "test runs", or "override" and "without a
  passing run"). Switching off and the output limit are never gated. A setup
  that loses its passing run while on (new prompt version, model id changed)
  stays on; the Test set screen says so.
- **Activity**: `advisor.case_added`, `case_changed`, `case_removed`,
  `cases_imported`, `test_started`, `test_stopped`, `test_finished`,
  `test_failed` (area "Website advisor").

## Tables (public database, migration `2026_11_15_002100_create_advisor_tables`)

| Table | Holds |
|---|---|
| `advisor_settings` | per company: `enabled` (off by default), `conversation_turns`, `daily_turns`, `daily_spend`, `retention_days`, who changed them |
| `advisor_conversations` | `public_id` (the only handle the site sees), `visitor` (HMAC of the site's id with APP_KEY), `page` (no query), turns, unanswered streak, families, need, products, handoff reason and time, `lead_at` (the site's enquiry form was sent: `/lead`), cost |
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
conversations (all, handed to a colleague, sent an enquiry, rated not
helpful; keyset 20), "Find a reference" (`?ref=W-…`), a
conversation (facts link to the fact page for people who open the knowledge
desk; costs for CEOs and the Super Admin), not answered (keyset 20), settings.
Each page says so when the public database is out of reach.

## After deploy

Route **Answer on the website** under AI > Task routing. Until then every turn
is `failed` / `unavailable`. Any provider may take it (public data).

## Tests

`tests/Feature/AdvisorTest.php`. The chat box: `connector/wordpress/tests/checks.php`
("Website chat box") and the end-to-end run in `ci.sh` (`advisor.php`).
