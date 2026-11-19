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

## Part 2: feedback, decision, report, telling the people

| Piece | Where |
|---|---|
| Columns `pilots.decision`, `decision_reason`, `decided_by`, `decided_at`; table `pilot_feedback` (core) | `database/migrations/2026_11_17_000200_add_pilot_feedback_and_decision.php` |
| Feedback | `App\Pilot\Feedback` (questions, window, who, save, summary, `askDue`), model `App\Models\PilotFeedback` |
| Decision | `App\Pilot\Decisions` (go, extend, no_go; reason 10 to 1,000 characters) |
| Screens | `pilot.feedback` / `pilot.feedback.save` (the pilot's people), `pilot.decide`, `pilot.report` (CEOs, Super Admin) |
| Bell | notice kind `pilot` (`App\Work\Notices`): put in a pilot, feedback opens, cancelled, decided |
| Schedule | `pilot-feedback`, hourly (`routes/console.php`) |
| Log | `pilot.feedback_given`, `pilot.feedback_changed` (no answers in the log), `pilot.decided`, `pilot.decision_changed` (before and after) |
| Help | `docs/help/pilot.md`, `docs/help/taking-part-in-a-pilot.md` |

### Rules

- **Feedback** opens on `Feedback::opensOn` (the last `OPEN_DAYS` = 3 days,
  never before the first day) and stays open after the pilot ended until the
  decision. Only the pilot's people with an active membership give it (404
  for anyone else, the CEO and the Super Admin included: they read it on the
  pilot page). One row per person; saving is locked on the pilot row, so a
  decision taken at the same moment closes it cleanly. Three questions
  (`Feedback::QUESTIONS`), the first being the plan's S7 acceptance (a review
  session on a phone without help), and an optional note.
- **Asking**: hourly, `Feedback::askDue` tells each person of an open,
  undecided pilot whose last day is at most `ASK_DAYS` (30) ago and who has
  not answered, once (`pilot:{id}:feedback`).
- **Telling the people**: `pilot.planned` and `pilot.changed` tell everyone
  in the pilot with one key per pilot (`pilot:{id}:in`), so a person is told
  once, when put in it; `pilot.cancelled`, `pilot.decided` and
  `pilot.decision_changed` tell them too. Never the person who acted; the
  kind can be switched off on My profile.
- **Decision**: only once the pilot has ended (not cancelled), by a CEO or
  the Super Admin inside the company. A change is a new decision with its
  reason; the log entry keeps the one it replaced. Extend offers
  `pilot.create?from={id}` (same family, people still eligible, targets).
- **Report**: running or ended pilots; a page of its own (`layout` with the
  `body` section), always light (`$forceTheme`), with print rules in
  `app.css` (`@media print`). Pages load no scripts, so printing is the
  browser's own Print.
