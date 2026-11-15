# The CEO desk

S9 part 3 (system plan 6.2, screens C). Help pages: `docs/help/ceo-overview.md`,
`docs/help/public-preview.md`, `docs/help/tasks.md`.

The CEO desk is not a separate area: its screens are the existing company
screens plus the three built here.

| Plan 6.2 screen | Where |
|---|---|
| Overview | `/` (Dashboard) for the company's CEOs and the Super Admin inside a company: `App\Desk\Overview`, view `desk/overview` |
| People | `/people` (S2) |
| Activity | `/activity`, `/activity/summary` (S2, S8) |
| Public preview | `/publish/preview`: `App\Publishing\Preview`, `PreviewController`, view `publish/preview` |
| Sign-off | `/publish`, `/publish/policy`, `/publish/batches/{id}` (S9 part 1) |
| Tasks | `/tasks` (S8), now with "Who has what" by person and by department |
| Boosts | `/boosts` (S3 part 4) |
| Points | S10 |

Advisor conversations and handoffs join the overview with S11.

## Overview (`App\Desk\Overview`)

`Overview::canSee` = `User::managesPeopleIn` (CEOs, Super Admin inside the
company). `DashboardController` shows `desk.overview` to them, with the
review app's "waiting for you" block first when they review cards (partial
`desk/_for-me`, shared with the members' dashboard). Everyone else keeps the
existing dashboard; the Super Admin on the platform keeps the prototype.

`Overview::for($company)` works out, live, in a fixed number of queries:

- `coverage()`: families with a current export (first `FAMILIES` = 30 by
  name, `more` counts the rest): products per export, facts per export joined
  through `catalog_items` (not rejected; checked = approved or corrected;
  conflicts = agreement conflict not settled), cards waiting and open gaps per
  family. Totals count each fact once over the whole company.
- `activity($from, $to)`: the last `DAYS` = 7 days. Review sessions with at
  least one decision (count, minutes) and decisions not undone and not skips,
  per person; grouped by the person's department ("No department", or
  "Outside the company" for the Super Admin reviewing on behalf). First
  `PEOPLE` = 20 people, the rest added up.
- `waiting()`: `Queue::reviewers` + `Queue::workload` on waiting cards:
  given to each person, and unheld cards of their topics (shared, so they do
  not add up).
- `published($from, $to)`: batches published in the period (published,
  rolling back or rolled back), sums of added / changed / removed, roll backs,
  withdrawals, and `PublicCopy::stats` (`null` when the public database cannot
  be reached: the page still opens and says so).
- `Tasks::counts`.

Nothing is stored. Every link points to a screen the CEO can open.

## Public preview (`App\Publishing\Preview`)

Who: `Batches::canSee` (Super Admin, CEOs, K3, K4, K5), as Publish. It is the
second tab of Publish (partial `publish/_subnav`: Batches, Public preview,
Policy table).

- `Preview::products($tenant, $q, $kind, $familyName)`: `public_entities` of
  the company with at least one fact, matching the search (`like`, escaped) in
  title or code, or with a public fact whose attribute or value matches; with
  a fact of the kind; whose `families` JSON holds the family name. Ordered by
  title, id; keyset pages of `PER_PAGE` = 15. Unqualified order columns so
  the cursor reads them back.
- `Preview::facts($tenant, $siteIds, $kind)`: the public facts of the page's
  products, at most `FACTS_MAX` = 200 per product (`row_number()` window),
  by kind and attribute.
- `Preview::mark()`: escapes the text and marks each place the search
  appears (split on the raw text, every part escaped: never HTML from data).
- Both read the **public** connection only. On an error the page opens with a
  warning (the error is reported).

**Keep internal** (`POST /publish/preview/internal`, throttled 30 a minute,
CSRF): the fact id must be a row of this company's public copy. A public,
unheld fact goes through `FactDesk::visibility(..., 'internal',
PreviewController::REASON)`: history line, activity entry
`knowledge.fact_made_internal`, and `PublicCopy::recheck` withdraws it after
the commit. A fact already internal, held or gone only triggers the recheck.
The redirect keeps the search, kind, family and cursor (each validated). The
message says whether the row left the public copy already (it may wait for a
running publish's lock: the job takes it out). Making a fact public again is
unchanged: K3 on the fact page, then the next signed batch.

## Tasks: who has what

`TaskController::whoHasWhat` (four queries): held tasks per person (count,
past due, flagged, oldest) with the person's department; per department the
unclaimed tasks with it plus the tasks its people hold.

## Tests

`tests/Feature/CeoDeskTest.php`.
