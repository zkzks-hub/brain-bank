# Pilot (S12)

System plan section 17, line S12: "One or two staff members, measured results.
Go or no-go for the next families." Architecture doc M7 and experiments E1 and E3.

## Part 1: plan, readiness, live results

Screen `/pilot` (route names `pilot*`), for the company's CEOs and the Super
Admin inside the company (`App\Pilot\Pilots::canSee`); everyone else gets 404.

| Piece | Where |
|---|---|
| Tables `pilots`, `pilot_people` (core) | `database/migrations/2026_11_17_000100_create_pilot_tables.php` |
| Model | `App\Models\Pilot`: state from the dates (`planned`, `running`, `ended`, `cancelled`), `window()` in UTC |
| Plan, change, end, cancel | `App\Pilot\Pilots` (one open pilot per company, locked on the tenant row; 1 to 5 people with R1; 7 to 42 days; first day today to +90 days) |
| Targets | `App\Pilot\Targets` (defaults, ranges, verdicts); values saved on the pilot |
| Results | `App\Pilot\Results` (fixed number of queries; medians in PHP over at most `MAX_DECISIONS` rows) |
| Readiness | `App\Pilot\Readiness` (export, facts, cards, R1, signed in, topics held, AI routes for the tasks reviewers start) |
| Log | `pilot.planned`, `pilot.changed`, `pilot.ended`, `pilot.cancelled`; area "Pilot" |
| Help | `docs/help/pilot.md` |

### Rules

- Days are the company's calendar (`BRAINBANK_TIMEZONE`), saved on the pilot as
  `timezone`, so a later change of the setting does not move a running pilot.
- Review work counts decisions of the pilot's people on cards of the pilot's
  family, created in `[from, to)`. Undone decisions are left out of every count
  but their seconds count in minutes. Skips are counted apart.
- "Under 3 seconds" is the `fast` flag `Review::decide` writes.
- Minutes a week: per person, per pilot week (weeks from the first day). The
  verdict uses the lowest full week of any person, and a full week below the
  target is `missed` at once (it cannot be made up).
- Rates need `FEW_DECISIONS` (20) decisions, the test rate `FEW_RATED` (5).
  Below that the verdict is `few`. While running, an unreached target is `open`;
  once ended, `missed`.
- The family part (facts checked, conflicts settled, cards waiting, AI cost of
  extractions and drafts) is where the family stands now, whoever did the work.

## Part 2 (next)

Short feedback from the pilot's people at the end (did a session on a phone go
without help, plan S7 acceptance), the go / no-go / extend decision with its
reason by a CEO or the Super Admin, logged, and a printable final report.
