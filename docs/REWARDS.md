# Points (S10 part 1)

System plan section 15. Points follow checked results, not clicks. Badges, the
CEO view by person and department and the ranking switch come in part 2; the
AI chat in part 3.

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

## Tests

`tests/Feature/PointsTest.php` (11) and one in `ReviewTestingTest`.
