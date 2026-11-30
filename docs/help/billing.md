---
title: Billing
summary: Your margin, each company's month at cost and at its price, issuing invoices, marking them paid or cancelling them.
audience: [super-admin]
section: platform
order: 25
screens: [platform.billing, platform.billing.settings, platform.billing.show, platform.billing.issue, platform.billing.invoices.show, platform.billing.invoices.csv, platform.billing.invoices.paid, platform.billing.invoices.void]
---

# Billing

Each company pays what its work cost plus your **margin**. Its CEOs see the
price on their [Usage page](usage-and-invoices.md), never the cost, the
provider or the model. Payment stays offline: you send the invoice and mark it
paid when the money arrives.

## What is counted

Every request made for a company's work, retries and repair requests
included, because the money is spent. Not counted: your tries on the task
routing and account pages, and platform work with no company. It is the same
ledger as [Calls, usage and cost](ai-calls-and-usage.md), so the costs match.

## The margin

- **Default margin (%)** under **Billing settings** applies to every company.
  It starts at 20 %.
- A contract can set its own **Margin (%)** (company page, **Edit** on the
  contract). It wins for the days that contract covers. Leave it empty for the
  default.
- The margin of each day comes from the contract covering that day, so a
  month can mix two margins. Margin changes are written to the platform
  activity log, never to the company's log.

## Billing settings

| Field | Meaning |
|---|---|
| Default margin (%) | Added on top of the cost, from 0 to 500. |
| Days to pay | The due date is the issue date plus these days. |
| Invoice number prefix | Numbers look like BB-2026-0001: prefix, year of issue, then a counter that never repeats. |
| Issuer details | Your business name, address, email and tax number, at the top of each invoice. |
| How to pay | Bank details or other payment instructions, under the lines. |

Invoices already issued keep the settings of their day.

## The billing page

**Billing** lists every company with usage in the month: **Cost**, **Margin**,
**Price**, **Profit** and its invoice. The default month is the last one that
ended. Open a company for its statement.

## A company's statement

The statement shows the month's cost, price, profit and tasks, and each kind
of work at cost and at its price.

- **Issue invoice** appears once the month has ended and it has paid usage.
  It copies the lines, the company name and today's billing settings into a
  new invoice. A company has at most one invoice per month that is not
  cancelled.
- **All invoices** lists the company's invoices with their profit.

## An invoice

The invoice prints on its own (browser Print, or save as PDF). **CSV**
downloads its lines. Under **For you only**, never printed and never shown to
the company: the cost, the margin, the profit and who issued it.

- **Mark paid**: the day the payment arrived and, optionally, a reference such
  as the transfer number.
- **Cancel the invoice**: write why; the company's CEOs see the reason. The
  number is kept and never reused, and you can issue a new invoice for the
  month. A paid invoice cannot be cancelled.

Issuing, marking paid and cancelling are written to the company's activity
log.
