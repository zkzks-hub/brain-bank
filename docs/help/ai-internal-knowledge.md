---
title: Internal knowledge consent
summary: Which AI providers may receive a company's internal facts and staff input, and the two switches that must both be on.
audience: [super-admin]
section: ai
order: 60
screens: [platform.companies.ai-consent]
---

# Internal knowledge consent

A company's **internal knowledge** is what its staff know and write that is
not public: internal facts, corrections, added text, test questions. The
company decides which AI providers may receive it. Public material, such as a
manufacturer datasheet, is not covered by this rule.

## Two switches, both needed

An internal task runs on a provider only when **both** are on:

1. **The provider's switch**: AI, Providers, the provider, Edit, **May receive
   internal knowledge**. This says the provider's terms are acceptable for
   internal data at all.
2. **The company's choice**: Companies, the company, **AI and internal
   knowledge**. Tick the providers the company allowed and press **Save
   choices**. Each provider shows whether its own switch is on ("Its own switch
   is off, so it gets none until that is on too").

Brain Bank checks this on every request. If no allowed provider is available,
the request is not sent and is listed in Calls as **Blocked**.

## Record what the client decided

Tick a provider for a company only after the client has agreed to it, ideally
in writing in their data policy. Every change is recorded in the company's
activity log, so the client's CEO can see it.

## What depends on it

- **Internal tasks** (Draft selection knowledge, Restate a correction, Split
  added text) need an allowed provider in their routing.
- **Per-person models** can only be chosen from allowed providers. See
  [AI per account](ai-per-account.md#which-models-can-be-chosen).
