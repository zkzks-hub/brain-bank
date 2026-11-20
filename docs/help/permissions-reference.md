---
title: Permissions reference
summary: Every permission switch, what it is for, and which roles and departments start with it.
audience: [ceo, super-admin, member]
section: company
order: 30
screens: []
---

# Permissions reference

Permissions are a fixed list of switches. Each person holds a set of them in
each company. CEOs and the Super Admin set them on the person's page. The
Super Admin holds every switch in every company.

Some switches prepare screens that are still being built (website changes,
chat). Setting them now means people are ready when those screens open. Today,
the switches that already change what you can do are **R1** and the topics
(see [Reviewing cards](reviewing-cards.md)), **R2** (see
[Adding what you know](adding-knowledge.md)), **R3** (see
[Testing the advisor](testing-the-advisor.md)), the knowledge desk switches **K1**
to **K3**, **C4**, and **M1**, **M2** and **M4** (the activity log).

## Review

| Code | Permission |
|---|---|
| R1 | Review cards in my topics (approve, correct, skip) |
| R2 | Add statements |
| R3 | Test the advisor |

## Card topics

Which review cards reach this person.

| Code | Topic |
|---|---|
| T1 | Spec conflicts and specs that must be true |
| T2 | Applications the product family really serves |
| T3 | Limits and field notes |
| T4 | Typical buyer and industries that buy |
| T5 | Questions customers ask and what they misunderstand |
| T6 | Competitor claims |
| T7 | FAQ and compatibility |

## Knowledge desk

| Code | Permission |
|---|---|
| K1 | Edit facts and sources |
| K2 | Bulk-approve manufacturer specs |
| K3 | Make a fact public, inside the signed policy |
| K4 | Prepare publish batches |
| K5 | Sign publish batches |

## Website

| Code | Permission |
|---|---|
| W1 | Prepare change batches |
| W2 | Apply and undo change batches on the site |
| W3 | Work on content drafts |

## Monitoring

| Code | Permission | Works today |
|---|---|:-:|
| M1 | See my department's activity | ✓ |
| M2 | See all activity | ✓ |
| M3 | See advisor conversations and leads (the [website advisor](website-advisor.md)) | ✓ |
| M4 | Export data (today: the activity log as CSV) | ✓ |

## Collaboration

| Code | Permission |
|---|---|
| C1 | Use the AI chat: [Ask](ask.md) |
| C2 | Public room: the company's room in [Messages](messages.md), once a CEO switched Messages on |
| C3 | Private messages with colleagues who have them too, in [Messages](messages.md) |
| C4 | Assign tasks to other people |

C4 gives review cards to one person on the [review queue](knowledge-queue.md), and opens [Tasks](tasks.md) to give any task to a person or a department with a due date.
The CEO can do that too, without the switch.

## Who starts with what

| Role or department | Starting switches |
|---|---|
| CEO | R3, K5, M2, M3, M4, C1, C4 (plus managing people and departments, which comes with the level) |
| Sales | R1, R2, R3, T4, T5, T6, M3, C1 |
| Site Engineer | R1, R2, R3, T1, T2, T3, C1 |
| Tech Support | R1, R2, R3, T3, T5, T7, C1 |
| Website Admin | W2, W3 |
| Platform team | K1, K2, K3, K4, W1, M3, C1, C4 |
| Member with no department | None |

A company can change these starting sets on its [Departments](departments.md)
screen.
