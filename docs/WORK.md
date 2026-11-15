# Work routing, notifications and discussion (S8)

System plan section 13 (work routing and notifications) and 14.1 (discussion on
an object). Built in three parts, one pull request each:

1. **Tasks, forward, open board, assignment** (this document, built).
2. Notifications: the bell, email digests (instant, daily, weekly), the weekly
   summary to the Super Admin and the CEO (plan 7). Not built yet.
3. Discussion threads on cards, facts and questions, with mentions. Not built yet.

Help pages: `docs/help/open-board.md` (people who review or add),
`docs/help/tasks.md` (CEO, Super Admin, C4).

## Part 1: tasks

### Table (migration `2026_11_15_001200_create_task_tables`)

`tasks`: one unit of work with an owner.

- `kind`: `card` (a review card) or `question` (an open question: a gap of kind
  `question` or `test`). Sign-offs and change batches come with S9.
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
  answer someone found true, else who held it); dismissed: cancelled.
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
