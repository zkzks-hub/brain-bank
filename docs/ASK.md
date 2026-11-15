# Ask (S10 part 3)

System plan 14.2 and screen B11, switch **C1** ("Use the AI chat"). A person's
own conversation with the company's knowledge. Help page: `docs/help/ask.md`.

## Pieces

| Piece | Where |
|---|---|
| Logic | `App\Knowledge\Ask` |
| Background answers | `App\Jobs\AnswerAsk` (one waiting job per company, unique 60 s) and the schedule `ask-resume` (every minute) |
| Screens | `App\Http\Controllers\AskController`, `resources/views/ask/*` |
| AI tasks | `chat_answer` v1 and `chat_general` v1 in `resources/ai/tasks`, both internal and personal |
| Tables | `ai_chats`, `ai_chat_messages`, `asked_questions`; `additions.asked_question_id`, `gaps.asked_question_id` (migration `2026_11_15_002000_create_ask_tables`) |

## One answer

Answered the way Test answers (`App\Knowledge\Testing`), so the two never
disagree about what the knowledge says:

1. **The family, in code.** The family the person chose; else
   `Ask::detect()`: product codes in the question (`catalog_items.sku` of the
   families' current exports, 10 points per product) and words of family names
   (2 per word), keeping the best family and the next one when it scores at
   least half as well (`MAX_FAMILIES` = 2); else the family of the
   conversation's last answer; else the company's only family. None: the
   message is done with `needs_family`, no AI call, and the screen asks.
2. **Retrieval in code.** `Testing::sources()` per family (checked specs and
   answers found true), renumbered `s1..` across families, scored on the
   question plus the previous question of the conversation (follow-ups). No
   sources: done, not answered, no AI call.
3. **One call**, `TaskRunner::personal($membership, 'chat_answer', ...)`: the
   person's model, effort and budget (plan 8.7). Inputs: family names, the
   last `CONTEXT_TURNS` (3) questions with their checked answers (context
   only, never a source), the question, the sources.
4. **The check in code**, `Testing::check()`: a sentence that cites no given
   source, or has a figure neither its sources nor the question have, is
   removed and shown under "Left out by the check".

Statuses as Test: queued, running, done, waiting (no model may take it, a cap
or budget is used), failed (after 3 attempts, 1 minute apart). The page
refreshes every 4 s for 3 minutes while a question is answered.

## General answers

A company switch, `Setting` key `ask.general.{tenant_id}`, off by default, set
on `/ask` by the company's CEOs and the Super Admin (`ask.general_changed` in
the log). When on, a person may ask for a general answer to a knowledge answer
that was not answered: a new message of kind `general`, task `chat_general`,
whose inputs are the question and the earlier **questions** only, never the
knowledge's answers or sources. It is shown as "Not from the knowledge base",
with no sources. Switched off while one waits: it fails with that reason.

`chat_general` is internal although it reads no knowledge: the question is
staff input (plan 8.4).

## The open board

`Ask::sendToBoard()` turns a not-answered knowledge message into an
`AskedQuestion` (family required: chosen, else the answer's family; 10 a day
per person). From there it is ordinary work routing (docs/WORK.md):

- `Gaps::wanted()` makes an open asked question a gap of kind `asked`
  (detail: the question, 300 characters), until it is withdrawn or a card of an
  addition with that `asked_question_id` is done as approved, corrected or kept
  internal (`Gaps::ANSWERED`).
- `Tasks::syncQuestions()` puts it on the open board as a question task in
  `Tasks::ASKED_TOPIC` (T5). Closed by an answer: done, credited to the card's
  author (so the `answered` points and the Helper badge follow). Withdrawn:
  cancelled with reason `withdrawn`, no credit.
- The task page shows the whole question and who asked it; **Answer it in your
  words** opens Add with `asked=<id>`, which stores `additions.asked_question_id`
  and tells the split what the text answers.
- `Review::regap()` runs `Gaps::family()` after a decision on an added card of
  such an addition, so the answer closes the question at once.
- `Notices` writes the bell notice `asked` to the asker when the task ends as
  done.

Logged: `ask.sent_to_board` and `ask.withdrawn` (with the question, since the
board shows it), `ask.general_changed`. Area "Ask" in the activity log.

## Privacy

A conversation is read only by its person: every query is scoped by
`tenant_id` and `user_id`, and anyone else gets "not found", the CEO and the
Super Admin included (the plan's suggested rule; the written-request access for
the Super Admin is not built). Questions and answers are never copied into the
activity log; the AI call ledger keeps cost and tokens, not text. Deleting a
conversation deletes its messages for good; asked questions stay (their
`ai_chat_message_id` becomes empty) because colleagues work on them.

## Limits

`OPEN_MAX` 2 questions being answered per person, `DAY_MAX` 60 a day,
`BOARD_DAY_MAX` 10 sent to the board a day, `QUESTION_MAX` 500 characters,
`TURNS_SHOWN` 40, `CHATS_SHOWN` 30 per page (keyset by `last_at`, `id`).
Pages run in a fixed number of queries (tested).

## Not built here

Streaming answers (the plan keeps them out), product choice in Ask (a product
code in the question does it), points for asking (asking costs nothing to game
otherwise), retention rules for conversations.
