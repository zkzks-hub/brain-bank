# Points and badges (S10 parts 1 and 2)

System plan sections 6.2 and 15. Points follow checked results, not clicks.
Part 1 built the points ledger; part 2 the badges, the points by department
and by person, and the ranking switch. The AI chat follows in part 3.

## Tables (migration `2026_11_15_001800_create_points_tables`)

- `points_rules`: a company's own value for a rule or a limit. A row only once
  someone changed it; the defaults are `App\Rewards\Points::RULES` and
  `::LIMITS`. Unique per company and rule.
- `points_ledger` (`App\Models\PointsLine`, append only): one row per person
  and earned result. `activity_id` is the logged action; `fact_id`, `card_id`,
  `task_id` say what it was for; `ref` ties one review decision together
  (`session:S:card:C`) or one test question (`test:ID`). A reversal is a row of
  its own with the opposite points, `reverses_id` and `reason` (`undone`,
  `found_wrong`, `removed`, `manual`). Unique `(tenant_id, reverses_id)`: a row
  is taken back once at most, also under concurrency. Totals are always sums
  of this table.

## Writing (`App\Rewards\Points::fromEntry`)

Called from `ActivityEntry::created`, after `Notices::fromEntry`, in the same
transaction as the action. Errors are reported and never stop the action.
Only active accounts with an active membership in the company earn; never the
Super Admin; nothing when the entry's `after` has `on_behalf`.

| Entry | Points |
|---|---|
| `knowledge.fact_approved` / `_corrected` | `conflict` when the fact's agreement is `conflict`, else `correction` or `approval`. One live decision line per person and fact. No approval line when `after.fast` (set by `Review::decide` for an approval in under `Review::FAST_SECONDS`). |
| `knowledge.fact_corrected` / `_rejected`, or `_approved` with `before.status = corrected` | First: every live positive line on the fact is taken back (`found_wrong`), with the decision's `ref`. |
| `knowledge.card_*` / `knowledge.added_*` (cards without a fact) | Reviewer: `correction` for corrected, `approval` for approved or internal (not fast). Added cards approved or internal: the adder gets `added` (never for their own decision). |
| `knowledge.card_decision_undone` | Every live line with the decision's `ref` is taken back (`undone`), so points it took from others come back too. |
| `task.done` with `answered` or `gap_closed` | `answered` to `done_by`, once per task, with the card's fact. Not for `decided_elsewhere`, fast approvals or the company's behalf. |
| `review.test_rated` wrong or incomplete | `test` to the person who rated (they asked it), once per test question ever. |
| `review.test_removed` | The question's live lines are taken back (`removed`). |

Daily limits (`approval_daily`, `test_daily`) count the person's award lines of
that rule since midnight in their time zone, taken back or not, so undo and
decide again does not reset them. Bulk approval logs one entry
(`knowledge.facts_bulk_approved`) and earns nothing.

`FactDesk::decide` and `FactDesk::visibility` now pass the actor to the log
entry explicitly (it was the request's user, the same person on every screen).

## Screens

- `/points` (`PointsController`): people of the company see their totals (this
  month in their time zone, in all) and their lines, newest first, 30 a page
  by id (keyset `before`). CEOs and the Super Admin inside the company see every
  line or one person's (`person`), **Take back** with a reason (logged as
  `rewards.points_taken_back`, subject the person, reason in `after`), and
  **Point values** (PUT `/points/values`, whole numbers 0 to 100, limits 0 to
  500, logged as `rewards.values_updated` with only what changed). Outside a
  company or without a membership: 404.
- My profile: **My points** (members, not the Super Admin).
- Navigation: **Points** for CEOs and the Super Admin inside a company.
- Activity log: area **Points** (`rewards.`).

## Badges (part 2, `App\Rewards\Badges`)

Table `user_badges` (migration `2026_11_15_001900_create_user_badges_table`,
`App\Models\UserBadge`): one row per company, person and badge, unique, so a
badge is earned once even when two results reach it together. Kept once
earned; there is no take back for badges (a decision Saad can change).

| Badge | Earned when | Counts |
|---|---|---|
| `first_session` First session | `review.session_ended` with `decided > 0`, not on the company's behalf | the session |
| `family_complete` Family complete (10) | `knowledge.fact_approved` / `_corrected` / `_rejected` on a fact of the family, or `knowledge.facts_bulk_approved` (every family, up to `Badges::FAMILIES`) | the family's current export has facts and none outside approved, corrected or rejected; each person whose name (`facts.reviewed_by`) is on at least `min(threshold, ceil(checked / 4))` of them |
| `conflict_solver` Conflict solver (25) | an entry that wrote `conflict` points | `Points::standing`: award lines of the rule nobody took back |
| `gap_hunter` Gap hunter (10) | an entry that wrote `test` points | same, rule `test` |
| `helper` Helper (20) | an entry that wrote `answered` points | same, rule `answered` |
| `published` Published 100 | `publish.batch_published`, for the people whose facts the batch published | the person's approved or corrected public facts present in `public_facts` (public database, chunked, stops at the threshold) |

- `Badges::fromEntry` runs from `ActivityEntry::created` after `Points::fromEntry`
  (three badges count the lines that entry just wrote), in the same
  transaction. Errors are reported and never stop the action. Only
  `Points::eligible` people (never the Super Admin).
- Earning: `insertOrIgnore` the row; only when it was written, the log entry
  `rewards.badge_earned` (actor `system`, subject the person, `after.badge`
  and `after.person`), whose id goes into `user_badges.activity_id`. The bell
  kind `badge` ("I earn a badge", emailed per the person's choice) comes from
  that entry in `Notices`, link `/points#badges`.
- A rule set to 0 writes no lines, so its badge cannot be earned; the daily
  limits slow `gap_hunter` the same way.
- Settings: thresholds 1 to `Badges::THRESHOLD_MAX` (1,000) and the ranking
  switch are rows of `points_rules` (`badge_<key>`, `ranking` 0 or 1); PUT
  `/points/badges` (CEOs and the Super Admin), logged as
  `rewards.badges_updated` with only what changed. A lower threshold is
  applied at the next qualifying result (checks use `>=`).
- `Badges::forPerson`: every badge, earned date or progress (`have`/`need`
  where it has a count; Published only while not earned, because it reads
  the public database; `null` when that database is out of reach), and the
  next within reach (closest to done).

## Team points (part 2, `App\Rewards\Team`)

`Team::for($company, $monthFrom)`: ledger sums per person (this month from
the viewer's 1st, and in all), memberships active now or with points (people
who left keep their points in their department), departments (CEOs in the
group `CEO`), badges per person. Five queries whatever the company's size.
`Team::ranking` lists active people with points this month, most first,
equal points share a place, at most `Team::RANKED`.

- `/points`: everyone sees **Points by department**; CEOs and the Super
  Admin also **By person** (department, then name: not a ranking). The
  **Ranking this month** only when `ranking` is on, for everyone.
  **My badges** / **Badges of (person)** when one person is shown.
- My profile: **My points and badges** with the badges earned and the next
  within reach. People > person: **Points and badges** for CEOs and the
  Super Admin. CEO overview (Dashboard): **Points this month** by department
  (`Overview::for(..., zone:)` takes the viewer's time zone).

## Tests

`tests/Feature/PointsTest.php` (11), `tests/Feature/BadgesTest.php` (9), and
one each in `ReviewTestingTest` (points and Gap hunter).
