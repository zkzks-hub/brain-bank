# Billing: usage at a margin, and monthly invoices

Payment stays offline (decision of 15 Nov 2026). Brain Bank works out what each
company owes for its usage, shows it to the company's CEOs at the company's
price, and lets the Super Admin issue a monthly invoice to print, send and mark
paid by hand.

## Price = cost + margin

- Source: the AI ledger (`ai_calls`). The same rows as **Usage and cost** under
  AI, so the two never disagree.
- Counted: rows with the company's `tenant_id`, `tried_by` null and a cost
  above zero. Retries, repairs and fallbacks count, because the money is spent.
- Not counted: platform work (`tenant_id` null) and the Super Admin's tries
  (`tried_by` set).
- Margin of a day (`App\Billing\Pricing::marginOn`): the contract whose dates
  cover the day (`subscriptions.margin_percent`), else the platform default
  (setting `billing.margin_percent`, 20 %). A contract ended early still sets
  the price of the days it covered; the status only breaks ties.
- `App\Billing\Usage::month` sums each day, kind of work and person at the
  day's margin, then rounds each line to the cent. An invoice total is the sum
  of its lines, so it always adds up. "Tasks" are distinct runs.
- Months follow UTC, like the ledger screens.

## What a company sees

`/usage`, for the company's CEOs and the Super Admin inside it (anyone else:
"not found"): the month by kind of work and by person, and the invoices, each
printable and as CSV. Never the cost, the margin, the provider or the model.
Kinds of work have their own names (`Usage::LABELS`), not the task names.

Other company screens that used to show raw cost now show the company's price
(today's margin): the pilot page and report, and the advisor's conversations
and test runs. Still in raw cost, to decide later: a boost's cost limit and the
advisor's daily spend limit, which CEOs type in.

The margin is never written to the company's activity log: a contract's margin
change goes to the platform log (`billing.contract_margin_changed`).

## Invoices

- Tables `invoices` and `invoice_lines`. Issued only for a month that has
  ended, with paid usage, at most one that is not cancelled per company and
  month (checked under a lock on the company row).
- Frozen when issued: lines, totals, company name, issuer details, payment note
  and due date are copied in. Only the status changes: `issued` to `paid`
  (date and reference) or `void` (reason, shown to the company). A paid
  invoice cannot be cancelled.
- Numbers: `PREFIX-YYYY-0001`, per year of issue, across the platform. The
  counter is the settings row `billing.invoice_seq.YYYY`, read under a lock, so
  numbers never repeat. A cancelled invoice keeps its number.
- CSV: the lines and total at the price; cells that a spreadsheet would read as
  a formula are quoted.
- Activity: `invoice.issued`, `invoice.paid`, `invoice.voided` (company log),
  `billing.settings_changed` and `billing.contract_margin_changed` (platform log).

## Screens

| Route | Who | What |
|---|---|---|
| `usage` | CEOs, Super Admin in the company | The month at the price, the invoices |
| `usage.invoices.show`, `.csv` | same | One invoice, printable; its CSV |
| `platform.billing` | Super Admin | Every company's month: cost, margin, price, profit, invoice; billing settings |
| `platform.billing.show` | Super Admin | One company's statement; **Issue invoice** |
| `platform.billing.invoices.show` | Super Admin | The invoice, plus cost, margin, profit, **Mark paid**, **Cancel** |

Not built (on purpose): taxes, credit notes, a fixed monthly fee, online
payment, emailing invoices. Each is a small addition when needed.
