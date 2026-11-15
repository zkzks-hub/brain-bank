# Work routing, notifications and discussion (S8)

System plan section 13 (work routing and notifications) and 14.1 (discussion on
an object). Built in three parts, one pull request each:

1. **Tasks, forward, open board, assignment** (built).
2. **Notifications**: the bell, email right away or in daily / weekly digests,
   the weekly summary to the Super Admin and the CEO (plan 7). Built.
3. **Discussion**: threads on cards, facts and gaps (open questions), with mentions. Built.

Help pages: `docs/help/open-board.md` (people who review or add),
`docs/help/tasks.md` (CEO, Super Admin, C4), `docs/help/notifications.md`
(everyone signed in), `docs/help/weekly-summary.md` (CEO, Super Admin),
`docs/help/discussions.md` (everyone who reviews, adds, or works the desk).

## Part 1: tasks

### Table (migration `2026_11_15_001200_create_task_tables`)

`tasks`: one unit of work with an owner.

- `kind`: `card` (a review card) or `question` (an open question: a gap of kind
  `question`, `test` or `asked`, a question sent from Ask, docs/ASK.md). Sign-offs and change batches come with S9.
- `card_id` or `gap_id`, `catalog_family_id`, `topic` (who may claim it).
- `state`: `open` (a department or the board has it), `held` (a person has it),
  `done`, `cancelled`. `owner_type` person / department / board, with
  `owner_user_id` or `owner_department_id`. `held_via` claim / forward / assign.
- `forwards`: forwards since the last claim. `escalated_at`: forwarded twice
  without an answer. `flagged_at`: waited 7 days with one owner or passed its
  due date (set once by the sweep, cleared when the task moves). `due_on`.
- `note` (the last note given with a forward or an assignment) and `note_by`;
  the log only records that there was a note.
- `owned_at`: since when the current owner has it (age, the 3 and 7 days).
- `done_by` (the credit), `end_reason` (`Task::END_REASONS`), `ended_at`.
- `active_key` (`card:12`, `gap:7`) while the task is open or held, unique per
  company: a card or a gap has at most one live task. Emptied when it ends.

Who did what is the activity log (subject `task`), not a second table. The
task page reads its history from there.

### Rules (`App\Work\Tasks`)

- **A card becomes a task** when someone forwards it in a review session (to a
  person, a department, the open board), or a manager gives it from a task page.
  Cards given on the review queue (`Queue::assign`) are not tasks; when one of
  them already is, its task follows (`Tasks::cardsGiven`: held by the person,
  or cancelled when given back to the topic's people).
- **Open questions** go on the board by themselves: `Tasks::syncQuestions($family)`
  runs at the end of every `Gaps::family()` and after dismiss / reopen. An open
  question or test gap without a live task gets one (owner board, topic from
  `Questions::topic`, `T5` for test questions, logged `task.opened` as the
  system). A task whose gap closed is done (credit: the author of the added
  answer someone found true, else who held it); dismissed: cancelled. An
  `asked` gap (topic `T5`) closed because its asker withdrew it is cancelled
  with reason `withdrawn`, no credit.
- **Who may answer** (`Tasks::people`): R1 for a card, R2 for a question; the
  people who hold its topic, or all of them when nobody does; never the author
  of an added statement. A department-owned task: only that department's people
  among them. The board query (`Tasks::board`) uses the same topics as the
  review queue (`Routing::topicsFor`, plus the sole-author rule) and
  `Tasks::questionTopics` for questions.
- **A card held by a department or the board is in nobody's review queue**:
  `Routing::reaching` excludes cards with an `open` task (`Routing::notPooled`,
  a correlated `NOT EXISTS` on `(tenant_id, card_id)`). When someone claims it,
  `cards.assignee_id` is set to them, so it reaches only them, as a given card.
  The Super Admin's review (every waiting card) still sees them.
- **Forward** (`Tasks::forward`): to a person (anyone who may review cards, or
  add knowledge, other than oneself and the author), a department with at least
  one person who may answer it, or the board (`task.sent_to_board`, not counted).
  The forward that reaches `ESCALATE_AT` (2) goes to the board instead, sets
  `escalated_at` and logs `task.escalated` with who was asked for. A claim sets
  the count back to 0; so does an assignment.
- **Claim** (`Tasks::claim`): the task and its card locked; the first one wins,
  later ones are told someone claimed it. **Give back** (`task.returned`).
- **Assign** (`Tasks::assign`, Super Admin, CEO, C4 = `Queue::canAssign`): to a
  person, a department, the board, or for a card `queue` (back to the topic's
  people: the task ends, `given_back`). Due date: today to a year ahead. Same
  owner with a new date only: `task.due_changed`.
- **Decided in the review app**: `Review::decide` ends the card's task as done,
  credit to the decider (`task.done`). The decision's `before`/`after` keep a
  `task` snapshot (`Tasks::snapshot`), so **undo** puts the task back (or ends
  the task the forward made, `undone`), and is refused when the task changed.
- **Locks**: the card first, then the task, everywhere (as the review app).
- **Sweep** (`App\Jobs\SweepTasks`, schedule `task-sweep` every 15 minutes;
  also `settleCards` when the board or the task desk opens): card tasks whose
  card no longer waits end (`decided_elsewhere` with the card's reviewer, or
  `card_gone`); claims older than 3 days go back to the board (`task.expired`);
  tasks whose person lost R1 / R2 or access go back (`task.returned`, "can no
  longer answer it"); tasks waiting 7 days or past due are flagged once
  (`task.flagged`). At most 500 of each per run and company.
- **Review app**: `POST /review/sessions` takes `card`: the session shows that
  card first while it still waits for the person ("Review it now").
  `Tasks::answered` (from `Adding::create`) restarts the 3 days of a claimed
  question when the person adds an answer to it.

### Screens

- `/board` (B8): Yours, then To claim (board and own department, oldest
  first), filters family, topic, where, age; Claim. Nav item **Board** for R1/R2
  (tab bar, except for CEOs where it is spare). The review home shows the counts.
- `/tasks` (A21, CEO desk Tasks): numbers (board with the oldest, departments,
  people, waiting too long and past due, forwarded twice), who has what, list
  with tabs (open and held, done, no longer needed) and filters. Nav **Tasks**
  (spare: in the account menu on phones).
- `/tasks/{id}`: what it is about, owner, age, due, note, chips; Claim, Review it
  now / Answer it in your words, Pass it on, Give back, Give it to someone;
  history from the log. Visible to the task desk, the holder and anyone who may
  claim it; else 404 (also across companies).
- Review session: Forward offers people, departments and the board, and warns
  before the forward that escalates.
- Activity log: area **Tasks and the open board** (`task.`).

### Tests

`tests/Feature/WorkRoutingTest.php` (9): forward to a department and the first
claim, two forwards to the board and the CEO desk, an open question from gap to
board to done with the credit (and reopen, dismiss), the sweep (3 days, lost
holder, 7 day flag once, decided elsewhere, retired), assignment with due
dates and who may, undo of a forward and of a decision that ended a task, the
review queue moving tasks, tenant isolation, and constant query counts on the
board and the task desk. `ReviewAppTest` checks the forward's `task.forwarded`.

## Part 2: notifications

### Tables (migration `2026_11_15_001300_create_notice_tables`)

- `users.notify_email`: `instant`, `daily` (default), `weekly`, `bell` (no
  email). `users.notify_off`: the kinds switched off (`Notices::TYPES` keys).
  Digests use the weekly email's `weekly_day`, `weekly_hour` and `timezone`.
- `notices`: one line of a person's bell. `key` is unique per person
  (`activity:<entry id>`, `summary:<tenant>:<week>`, `summary:platform:<week>`,
  `news:<tenant>:<period>`, `health:...`), so an event is told once.
  `activity_id` is the log entry it came from. `link` is a path inside the
  app. `mail`: `none` (bell only), `waiting`, `sent`, `late` (waited more than
  `MAIL_DAYS`). `mail_batch` claims the rows of one email.
- `notice_digests`: one row per person and period (local date, or ISO week for
  weekly digests), made before the run, so a period runs once. Statuses in
  `NoticeDigest::STATUSES`.

### Written from the activity log (`App\Work\Notices`)

`ActivityEntry::created` calls `Notices::fromEntry` for every new entry, in the
same transaction: the log and the bell can never disagree, and work that is
rolled back tells nobody. Problems are reported (`report()`) and never stop the
work. Never the person who acted; only active accounts with an active
membership in the notice's company (the Super Admin: any).

| Entry | Kind | Who |
|---|---|---|
| `task.forwarded`, `task.assigned` (to a person) | `task_mine` | the person who has the task now |
| `task.escalated`, `task.flagged` | `task_alert` | the company's CEOs |
| `knowledge.added_approved/corrected/rejected/internal`, `knowledge.card_decision_undone` (kind `added`) | `contribution` | the author (`cards.added_by`) |
| `ai.boost_requested` | `boost_request` | the CEOs; for a CEO's request, the Super Admins |
| `ai.boost_granted`, `ai.boost_declined` | `boost_answer` | the person of the boost |
| `access.locked_out` (real accounts only) | `lockout` | the Super Admins (bell only) |
| `ai.cap_reached`, `ai.cap_alert` | `ai_cap` | the Super Admins |
| `Health` new problems and failed jobs (`Notices::backgroundWork`) | `job_failure` | the Super Admins (bell only) |

Kinds with their own alert email (`lockout`, `job_failure`) are never mailed
again. Titles and bodies hold no knowledge text: the family, the owner, the
due date, "With a note".

Part 3 added `mention` and `discussion` (below). Badges (S10) will add their kind here.

### The bell and opening a notice

- Top bar: `Notices::unread` (one indexed count, capped at 99+), not during
  the forced two-step setup. `/notifications`: Unread / All, 30 a page, the
  company on each line; Mark all as read.
- `/notifications/{id}/open`: someone else's notice is 404. Marks it read;
  a company notice switches the workspace (member: active membership only,
  else back to the list with a warning; Super Admin: any company, logged
  `workspace.opened`); a platform notice for the Super Admin leaves the
  company workspace. Then redirects to `Notices::target` (a path inside the
  app, else the bell: no open redirect).
- Kept 90 days once read, 180 days in any case (`Notices::prune`, hourly in
  `App\Support\Cleanup`).

### Email

- **Right away**: `SendNotices` (unique per person until processing, queued
  after commit with a 60 s delay) sends everything waiting in one email.
- **Daily / weekly**: `PlanDigests` (schedule `notice-digests`, every 15
  minutes) queues `SendDigest` for each person whose hour came (weekly: on
  their day) and has no row for the period. A missed hour is caught up the same
  local day; a row still queued after `Digests::LATE_HOURS` is `late`.
  `Digests::run`: weekly summaries (on the weekly day), board news, then the
  digest email of every waiting notice (`Notices::mail`). Also runs daily for
  instant and bell-only people (summary and board news only).
- `Notices::mail` claims the rows with a ULID batch; a failing mail server
  puts them back (`mail_batch` null) and throws, so the job tries again (3
  tries, 60 / 300 s); the digest row is then `failed`, the notices wait.
- `NoticesMail` (text): up to 25 lines (the rest: "on your notifications"),
  each with its `/notifications/{id}/open` address. Headers List-Unsubscribe +
  one-click (RFC 8058) to `/notifications/email/stop/{user}` (signed relative
  URL, CSRF-exempt path): sets `notify_email` to `bell`; waiting notices become
  `none`. Logged `account.notifications_changed`.
- The weekly email about cards waiting (S7 part 4) stays a separate email.

### Board news

`Digests::news`: for each company where the person may use the board, the
tasks of `Tasks::board($membership)` with `owned_at` after the last news notice
(else the period start: 1 day, or 7 for weekly digests). One `task_news`
notice when there are any, never one per task (no fan-out).

### Weekly summary (`App\Work\WeeklySummary`, plan 7)

For one ISO week in the reader's time zone: sign-ins (`access.signed_in` of
the company's people, any membership status), sessions with at least one card
decided (people, minutes), decisions not undone by person (split by action;
skips apart), lockouts of the company's accounts, fast approvals (`reviews.fast`,
under `Review::FAST_SECONDS`). Nothing stored. `platform()`: every company, plus
lockouts of accounts in no company.

- Notice `weekly_summary` on the person's weekly day, for last week: each CEO
  per company they lead (with a running contract), the Super Admin one for the
  platform. Travels in the digest.
- Pages: `/activity/summary?week=` (CEOs and the Super Admin in the company;
  else 404) with Tasks now; `/platform/activity/summary?week=` (Super Admin).
  The last 12 full weeks; an unknown week shows the last one. Linked from the
  activity log head.

### Tests

`tests/Feature/NotificationsTest.php` (14): forward to a person (once, never
the actor, bell count, open, 404 for others), CEO alerts (forwarded twice,
flagged once), contributions and undo, boosts (CEOs; a CEO's request to the
Super Admin; the answer), lockouts and caps (bell only vs instant mail, the
platform workspace), right away / bell only / switched off, daily and weekly
digests (hour, once a day, the weekly day), mail failure and late runs and
pruning, board news, the weekly summary (numbers, notices, digest, pages, who
may see them), settings and the stop link, a company left behind, the open
redirect guard, constant queries on the bell list, and a notice that cannot be
written.

## Part 3: discussion (system plan 14.1, B10)

### Tables (migration `2026_11_15_001400_create_discussion_tables`)

- `comments`: `subject_type` `card` / `fact` / `gap` + `subject_id`, always in
  the comment's company; `user_id`, `body` (plain text, at most
  `Discussions::BODY_MAX` = 2000; null once removed), `removed_at`,
  `removed_by`, `addition_id` (the Add text made from it). Index
  `(tenant_id, subject_type, subject_id, id)`.
- `comment_mentions`: the people a comment tells, unique per comment and person.

### Rules (`App\Work\Discussions`)

- **One thread per thing**: a card about a fact (conflict, claim) shares its
  fact's thread (`Discussions::about`; `/discussions/card/{id}` redirects).
  Drafted and added statements and gaps have their own.
- **Who sees it** (`canSee`, `sees` for a membership without more queries): the
  Super Admin in the company, CEOs, R1, K1 to K5, C4; for a gap also R2; for an
  added statement also its author. Everyone else, another company's object, an
  unknown kind: 404. Writing needs the same.
- **Mentions**: ticked on the form, or `@Full Name` in the text (case does not
  matter, longest names first, so `@Sam Lee` is not also `@Sam`). Only
  `Discussions::people` (active members who see the thread; not the Super
  Admin, not oneself); at most `MENTIONS_MAX` = 10. Anything else: a `mention`
  error, nothing written.
- **Writing** locks the author's user row; the same text from the same person
  on the same thread within `REPEAT_SECONDS` (30) returns the earlier comment
  (double press). Control characters are dropped, line breaks kept (rendered
  escaped with `white-space: pre-wrap`). Route throttle 20 a minute.
- **Log**: `discussion.commented` (subject `comment`, after: `on`, `family`,
  `told`), `discussion.comment_removed` (`written_by`),
  `discussion.comment_added`. Never the text. Area **Discussions**.
- **Bell** (`Notices::write`, case `discussion.commented`): the people
  mentioned get `mention` ("X mentioned you in a discussion"); the others in
  the thread (earlier writers, earlier mentioned, the author of an added
  statement; still able to see it; at most `REPLY_MAX` = 50) get `discussion`
  ("X wrote in a discussion you take part in"). Same key, so one notice per
  person; never the writer. Body: "On a review card · Family: ..." (no text).
  Link `/discussions/{type}/{id}#comment-{id}`. `discussion` uses the new
  audience `any` in `Notices::TYPES` (members and the Super Admin).
- **Remove** (`remove`): the author, the company's CEOs, the Super Admin. The
  row stays (who, when, who removed), the text goes. No editing.
- **Add to the knowledge**: only the author, with R2 (`canAddAsKnowledge`).
  The button opens Add (`/review/families/{family}/add?comment=`) with the
  comment as its text and the gap's or draft's question and product. The Add
  form checks the comment again (`forAdding`: theirs, not removed, not added,
  the object still visible and in that family); after `Adding::create`,
  `addedAsKnowledge` links it once (conditional update). A fact in several
  families offers one button per family.

### Screens

- `/discussions/{card|fact|gap}/{id}` (B10): what it is about, the button to
  where the reader works on it (the live task, the fact, their added text, the
  gaps, the family), the newest `PAGE` (50) comments oldest first with
  "Earlier comments" (`?before=`), the form with the people to tell.
- Links with the count (`work._discussion-link`, `Discussions::linkFor`): the
  task page, the fact page, the review session (under the card), each line of
  Gaps (one grouped count query).

### Tests

`tests/Feature/DiscussionsTest.php` (7): a drafted answer's thread with ticked
and written mentions, the notices (kinds, once, never the writer, no text,
opening), refused mentions and a switched-off kind; a fact card sharing the
fact's thread and every screen's link, who sees what (R2 on gaps only), other
companies, the Super Admin; the author of an added statement; removing; Add
from a comment (prefill, link once, someone else's comment ignored); limits,
control characters, double press, escaping; paging and constant queries.
