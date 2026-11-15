# docs/help: the Brain Bank user manual

This folder is the user manual. It is written to be shown inside Brain Bank as
**Help**, one page per topic, and reads fine on GitHub too. This README is for
the people who maintain it; it is not a help page.

## Layout

- `index.md` is the help home. It links every other page, grouped by role and
  area.
- One Markdown file per topic. The file name is the page's address
  (`people.md` becomes `/help/people`).
- Each page starts with a header block, then `# Title`.

```
---
title: People
summary: One sentence, shown in lists and search results.
audience: [ceo, super-admin]
section: company
order: 10
screens: [people, people.show]
---

# People
```

| Field | Values | Used for |
|---|---|---|
| `title` | Text | Page title and lists. |
| `summary` | One sentence | Lists, search results, link previews. |
| `audience` | `everyone`, `member`, `ceo`, `super-admin`, `site-admin` | Which pages a person sees in Help. |
| `section` | `start`, `account`, `company`, `platform`, `ai`, `catalog`, `reference` | Grouping in the Help menu. |
| `order` | Number | Order inside its section. |
| `screens` | Route names | Which app screens this page explains: the "Help for this screen" link. |

## Rules for writing

- **Product voice.** Speak to the reader ("you"), in plain English, short
  sentences. Name Brain Bank only. No other brand, no names of the people who
  built it, and nothing about how the text was written.
- **Use the exact labels** of the screen, in bold: **Make the secret**,
  **Accept requests from the site**. If a label changes in the app, change it
  here in the same pull request.
- **Say what happens**, including limits and times (72 hours, 12 characters,
  6 MB) and what is recorded in the activity log.
- **No internals.** No table names, class names or code paths. Route names
  appear only in the `screens` field.
- **Times are UTC**, as in the app.
- No em dashes; use a colon, a comma or two sentences.
- Links between pages are relative: `[People](people.md)` or
  `[Lost phone](two-step-verification.md#lost-your-phone)`. Anchors are the
  heading in lower case, punctuation removed, spaces as dashes.

## Keeping it true

`tests/Feature/HelpDocsTest.php` runs with the rest of the suite and fails
when:

- a page has no header block or an unknown audience or section;
- a link or an anchor does not resolve;
- `index.md` does not link a page;
- a page names a screen that is not a route;
- **a named route has no help page.** A pull request that adds a screen must
  add its route name to the `screens` of the page that explains it, or a new
  page.

A pull request that changes what a screen does should update its page in the
same pull request.

## Wiring it into the app (proposal, not built)

The smallest version that fits the rest of Brain Bank (server-rendered, no
JavaScript, strict CSP):

1. **Routes.** `GET /help` (index) and `GET /help/{page}` for signed-in users,
   in `routes/web.php`. The page name must match `^[a-z0-9-]+$` and an existing
   file, or 404.
2. **Controller** `HelpController` reads `docs/help/{page}.md`, splits the
   header from the body and renders the body with Laravel's own Markdown
   (`Str::markdown()`, GitHub-flavoured, already installed), with raw HTML
   stripped (`html_input: strip`, `allow_unsafe_links: false`) and the heading
   permalink extension so anchors work. Links ending in `.md` are rewritten to
   `/help/...`. Tables are wrapped in `.table-wrap` so phones do not scroll
   sideways. The parsed pages are cached and the cache is keyed by the deployed
   version, so a deploy refreshes it.
3. **Who sees what.** A page is listed when its audience has `everyone` or the
   viewer's role in the current workspace (`member` or `ceo`), and always for
   the Super Admin. A page outside your audience answers 404, like the rest of
   the app. `site-admin` pages are listed for the Super Admin and can be sent
   to a site administrator as a file.
4. **Guests.** The account pages a person needs before signing in
   (`signing-in`, `forgotten-password`, `two-step-verification`,
   `joining-by-invitation`) are also open to guests at `/help/{page}`, with a
   **Help** link under the sign-in form. Nothing else is public.
5. **Help for this screen.** The app shell builds a map from each page's
   `screens` to the page (first by section, then order). Every page head gets a
   small **Help** link (icon `info`) to the page for the current route name,
   when there is one. When a route appears on two pages (for example the
   home route, which is the sign-in page for guests and the dashboard when
   signed in), the guest case picks the `account` page.
6. **Navigation.** A **Help** item in the account menu, and on the help pages
   a list of the viewer's pages by section (a side list on wide screens, a
   `<details>` menu on phones), with `aria-current` on the open page.
7. **Search.** `GET /help?q=` matches titles, summaries and headings on the
   server; no script needed.
8. **Look.** One `.prose` block in `app.css` for headings, lists, tables, code
   and the arrow diagrams, using the existing tokens (light and dark).
9. **Tests.** Feature tests for the routes (signed in, guest, audience 404,
   unknown page 404, `.md` link rewriting, no raw HTML passes through, the
   contextual link appears on a screen with a page).

Later, if wanted: screenshots in `docs/help/images/` served by the same
controller (always with alt text), and a translated set in `docs/help/ar/` when
the Arabic interface comes.

Estimated size: one short build thread (controller, views, CSS, tests).
