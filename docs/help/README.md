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
| `section` | `start`, `account`, `company`, `review`, `knowledge`, `platform`, `ai`, `catalog`, `reference` | Grouping in the Help menu. |
| `order` | Number | Order inside its section. |
| `screens` | Route names | Which app screens this page explains: the "Help for this screen" link. |

### Parts for some readers only

A page for everyone can hold a part only some readers see, such as how the
Super Admin sets something up. Put it between two marker lines (GitHub hides
them):

```
<!-- only: super-admin -->
## For the Super Admin: how many days
...
<!-- /only -->
```

The audience list takes the same values as `audience`. Members and CEOs never
see such a part, not even in search; the Super Admin sees it in a box marked
"Only the Super Admin sees this part". Text outside the part must read well
without it, and must not link into it.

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

## How the app shows it

Help is server-rendered, with no scripts, under the strict CSP.

- **Addresses.** `/help` is the help home: search, and the reader's pages by
  section. `/help/{page}` is one page; the name must match `^[a-z0-9-]+$` and a
  file here. `/help/index` goes to `/help`.
- **Who sees what** (`App\Help\Viewer`). A page is shown when its audience has
  `everyone` or the reader's role in the company they work in now (`member` or
  `ceo`); the Super Admin sees every page, including the `site-admin` ones. A
  page outside your audience answers "not found". Guests see only
  `signing-in`, `forgotten-password`, `two-step-verification` and
  `joining-by-invitation`; any other help address sends them to sign in. A
  member whose company is paused can still read Help.
- **Rendering** (`App\Help\Manual`). CommonMark with GitHub tables, raw HTML
  stripped and unsafe links dropped. The page's own `# Title` is shown by the
  screen, not twice. Links to other pages go to `/help/...`; a link to a page
  the reader cannot open, or to anything outside Help except `https://` and
  `mailto:`, keeps its words and loses the link. Pictures show their
  description. Headings get the anchors described above; one that would take
  an id the screen already uses (`main`) gets `-1`. Tables scroll inside
  their frame on phones.
- **Help for this screen.** The top bar of every signed-in screen has a
  **Help** link to the first page (by section, then order) whose `screens`
  has the current route and that the reader can open; else the help home. The
  sign-in screens have one under the form. So `screens` decides where each
  screen's Help link goes.
- **Two guides for the Super Admin.** Pages no company member can open form
  the **Super Admin guide**, listed first; the rest form **Your users' guide**,
  the pages members and CEOs read. Members and CEOs see one list.
- **Navigation.** **Help** in the rail and in the account menu. On a page: the
  reader's pages in a side list (a menu on phones), "On this page" for pages
  with three or more sections, and Previous and Next to read Help in order.
- **Search.** `/help?q=` on the server. Every word must appear; title, then
  headings, summary and text count in that order. Up to 100 characters.
- **Speed.** The headers are read once and kept in
  `storage/framework/cache/help-index.json`, rebuilt when a page changes.
  Rendering a page takes a few milliseconds and is not cached.
- **Tests.** `tests/Feature/HelpScreensTest.php`: who sees what, the screen
  links, search, unsafe Markdown, the header file.

Later, if wanted: screenshots in `docs/help/images/` (with alt text), and a
translated set in `docs/help/ar/` when the Arabic interface comes.
