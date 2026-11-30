# Brain Bank design system

Direction **Vault**, chosen on 14 Nov 2026: deep green for actions, brass for what has value (points, badges, highlights), a serif for titles and big numbers, a plain sans for everything else.

## Files

| File | Holds |
|---|---|
| `public/css/tokens.css` | Every colour, font, size, space, radius, shadow and motion value, light and dark. A change to the look is a change here. |
| `public/css/app.css` | Base styles and components. Reads tokens only, never a literal colour. |
| `public/fonts/` | Fraunces and Source Sans 3 (latin and latin-ext, variable WOFF2) with their OFL licences. Served from this site. |
| `public/img/favicon.svg`, `public/favicon.ico`, `public/img/apple-touch-icon.png` | The mark at tab and home-screen sizes. |
| `resources/views/components/brand.blade.php` | `<x-brand />`: the mark plus `config('app.name')`. `variant="panel"` for the green panel, `size="lg"` for larger. |
| `resources/views/components/icon.blade.php` | `<x-icon name="…" />`: interface icons on a 24 px grid. |
| `resources/views/components/meter.blade.php` | `<x-meter :parts="[…]" />`: a segmented bar in SVG (coverage, budget, session progress). |
| `resources/views/shell.blade.php` | The application shell for signed-in pages. Pages pass `$active` (navigation key) and may pass `$workspace` and `$sample`. |
| `resources/views/design.blade.php` | The live reference at `/design`, Super Admin only. |

## Rules

- **No inline styles.** The Content-Security-Policy allows stylesheets and fonts from this site only, so `style="…"` is blocked. Dynamic widths (bars, charts) are drawn in SVG with attributes, as in `.meter`.
- **Scripts only add to a page that works without them.** A script is a file of this site in `public/js`, loaded with `<x-script src="js/…" />`, which carries the response's nonce: the policy runs no other script (`script-src 'nonce-…'`, no inline code, no `eval`), and `connect-src 'self'` lets it ask this site only. Today there is one: `public/js/live.js`, the live parts of a page (step 4 of the family page asks for news every 10 seconds while AI reads; without scripts that page reloads itself every 30 seconds). Menus, the theme and forms stay script-free.
- **Motion is calm and optional.** Animations are slow and soft (the "brain at work", `components/thinking`) and stop under `prefers-reduced-motion: reduce`; the words next to them always say what is happening.
- **Themes.** Light by default, dark when the device asks for it. `data-theme="light"` or `data-theme="dark"` on `<html>` forces one. Each person picks Light, Dark or System (`components/theme-switch`, `App\Support\Theme`): kept on the account, and in the `bb_theme` cookie for the sign-in screens. The server writes `data-theme` into the page, so there is no script and no flash. Components use tokens, so they need no dark rules of their own.
- **Contrast.** Text 4.5:1 or more, input borders and focus rings 3:1 or more, in both themes. Brass `#C9973F` is a fill and icon colour on light surfaces; brass words use `--color-accent-text`.
- **Status** is always icon + word + colour (`.chip-*`, `.alert-*`), never colour alone. Success green is a yellower green than the brand green on purpose.
- **Serif with restraint.** Fraunces only on `h1`, `.display`, big numbers (`.stat-value`) and the brand name. Everything else is Source Sans 3.
- **Spacing** on an 8 px grid (`--space-*`). Main actions are 44 px tall (`--control-height`).
- **Logical properties** (`inline`, `block`, `start`, `end`) so an Arabic interface can be added later. Source Sans 3 has no Arabic letters: an Arabic face (for example IBM Plex Sans Arabic) is added then.
- **Motion** is short and turns off when the device asks for reduced motion.

## Components so far

Buttons (`.btn`, `.btn-secondary`, `.btn-ghost`, `.btn-danger`, `.btn-sm`, `.btn-block`, `.btn-icon`), form fields (`.field`, `.label`, `.input`, `.hint`, `.field-error`), choice lists (`.choice-list`, `.choice`), alerts, status chips, cards, big numbers (`.stat`) and number tiles (`.tile`), the meter and legend, lists (`.list`, `.row`, `.event`), tables, menus (`.menu`, `.menu-panel`, `.menu-item`), the account badge (`.avatar`), the notice with undo (`.toast`), the empty state (`.empty`), the brand lockup and the sign-in layout.

## Shell and screens (S1 part 2)

- **Shell.** Wide screens (60rem and up): green side rail with the brand and navigation, top bar with the workspace (company) and the account menu. Phones: top bar with the mark, the workspace and the account menu, and a tab bar fixed at the bottom with four destinations. Planned screens show as "Soon" and are not links.
- **Menus** are `<details>` elements, so they work without scripts.
- **Focus screens** (the review session) leave the shell: an exit button, progress and points at the top, the decision bar fixed at the bottom on phones (Approve on the lowest row, in thumb reach), under the card from 48rem.
- **Prototype content.** The dashboard and the review session show sample content from `app/Prototype/SampleData.php` to the Super Admin only, labelled as sample. Other accounts see the empty state. The review decisions live in the session only. Both are replaced by the real tables in S3 to S5; the routes and form fields of the review session stay.

## Platform screens (S2 part 1)

- `<x-field name label type value hint required list maxlength />`: a labelled input, date or textarea with its hint and error, wired with `aria-describedby` and `aria-invalid`. Old input wins after a failed submit.
- `<x-contract-state :state :days />`: a contract or company standing as a chip (Active, Ends in N days, Starts later, Expired, Suspended, Ended, No contract).
- `<x-activity-entry :entry />`: one log entry as a sentence, with changed fields as `before → after`.
- Forms: `.form-card`, `.form-section` (fieldset with a floated legend, so the divider is not cut), `.form-row` (two columns from 40rem), `.form-actions`. Plan names use a `<datalist>`, so suggestions need no script.
- `.details` for label and value pairs, `.back-link` above a page title, `.page-head-actions` for up to three actions, `.tiles-4` for four number tiles.
- The rail has a "Platform" group for the Super Admin (`.rail-heading`). The workspace in the top bar becomes a menu (`.workspace-menu`) for the Super Admin and for members of several companies.


## People and activity screens (S2 part 3)

- `<x-switches :selected :readonly />`: the permission switches as checklists, one fieldset per group (two columns from 60rem), or as a read-only list. Posts `permissions[]`.
- `.filters`: a card of filter fields that wrap; `.inline-form` for one field and its button; `.pager` for Previous/Next or Newest/Older links (`pagination` view, no page numbers).
- `.person-grid`: main column and side column on wide screens (person, account and profile pages); `.avatar-lg` for the profile header.
- `<x-activity-entry :entry :company :details />`: `company` adds the company name (platform log), `details` the network address and device. Permission changes read as "added … removed …".

## AI provider screens (S3 part 1)

- `/platform/ai`: table of providers (models in use, internal-knowledge chip,
  last test chip, status). Provider page: details list, "Test connection"
  (secondary), "Add model" (primary), models table with prices and the effort
  map. A failed test shows a warning banner with the cleaned provider message.
- Forms reuse `form-section`, `x-field`, `choice` checkboxes. The key input is
  `type=password`, `autocomplete=new-password`, never pre-filled.
- New icon `plug` (connections). A `warning` flash joins `status` in the shell.

