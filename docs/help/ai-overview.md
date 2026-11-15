---
title: How the AI layer works
summary: Providers, models, tasks, routing, the data rule for internal knowledge, caps, budgets and boosts, and how they fit together.
audience: [super-admin]
section: ai
order: 0
screens: [platform.ai]
---

# How the AI layer works

All AI work in Brain Bank goes through one layer that the Super Admin
controls from **AI** in the Platform group of the rail. Companies never enter
their own AI keys.

```
Provider (key, address)  ─┐
   └─ Models (prices, effort)  │
                               ▼
Task ──► Routing: main model ──► fallback model
            │
            ├─ Data rule: internal knowledge only to allowed providers
            ├─ Spending caps: overall, provider, task, company
            ├─ Per person: model first, effort ceiling, monthly budget
            └─ Boosts: more effort for a while, own cost limit
            ▼
Calls (one line per request, with tokens and cost)
```

## The building blocks

- **Provider**: an AI service you have an account with, such as OpenAI,
  DeepSeek or Anthropic. It has an address and an API key. See
  [Providers and models](ai-providers-and-models.md).
- **Model**: one model of a provider, with its prices per million tokens and
  what each step of the effort scale means for it.
- **Effort**: Brain Bank's own scale: **Light, Standard, Deep, Maximum**. Each
  model turns a step into its provider's own setting. More effort means more
  careful answers, slower and more costly.
- **Task**: one kind of AI work with a fixed prompt and a fixed answer format.
  There are six today:

  | Task | What it does | Knowledge |
  |---|---|---|
  | Extract statements | Reads one source, such as a datasheet, and lists what it states about the product, each with its exact quote. | Public |
  | Draft selection knowledge | Drafts two to four short answers to one family question (applications, limits, buyers, what customers ask) from the family's facts, each naming the facts it rests on. | Internal |
  | Restate a correction | Rewrites a statement with the correction a reviewer typed, in the same style, without adding anything. | Internal |
  | Split added text | Splits what a person of the company wrote about a product family into separate statements, each with the exact words it comes from, its topic and its product. | Internal |
  | Answer a question | Answers a question from the facts it is given only, naming the facts it used, or says what is missing. | Public |
  | Answer a test question | Answers a customer question a person of the company asks to test what the advisor would say, from the family's checked specifications and answers only, each sentence naming its sources. | Internal |

- **Routing**: for each task, a **main model**, a **fallback** model, an effort
  and an output limit. See [Task routing](ai-task-routing.md).

## What happens on each request

1. The task's main model is tried. If it is off, has no key, or is not allowed
   for the data, it is skipped.
2. Every answer is checked against the task's answer format. An answer that is
   not valid gets **one repair request** on the same model.
3. A temporary provider error (busy, server error, time-out) is retried twice,
   after 2 and 6 seconds. A permanent error (wrong key, unknown model) moves on
   at once.
4. If the main model fails, refuses, or cannot give valid data, the
   **fallback** gets the same chances.
5. Each request (first try, retry, repair, fallback) is written to
   [Calls](ai-calls-and-usage.md) with its tokens and cost.

## The data rule: internal knowledge

Tasks marked **Internal** read a company's internal facts or staff input. They
run only on a provider that:

1. has its own switch **May receive internal knowledge** on, **and**
2. the company allowed on its company page.

Brain Bank enforces this on every request, whatever the routing says. See
[Internal knowledge consent](ai-internal-knowledge.md).

## Costs and limits

- **Spending caps** stop new requests when a monthly limit is reached, overall,
  per provider, per task or per company. See [Spending caps](ai-caps.md).
- **Per person settings** give the AI features people use themselves a model
  first, an effort ceiling and a monthly budget. See
  [AI per account](ai-per-account.md).
- **Boosts** give one person more effort for a while, with their own cost
  limit. See [Boosts](boosts.md).

## The AI screens

The tabs at the top of every AI screen: **Providers**, **Task routing**,
**Calls**, **Usage and cost**, **Caps** and **Per account**. When a spending
cap is at 80 % or more this month, a banner on every AI screen says so; it
turns red when a cap is reached.
