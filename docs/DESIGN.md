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
| `resources/views/design.blade.php` | The live reference at `/design`, Super Admin only. |

## Rules

- **No inline styles and no scripts.** The Content-Security-Policy allows stylesheets and fonts from this site only, so `style="…"` is blocked. Dynamic widths (bars, charts) are drawn in SVG with attributes, as in `.meter`.
- **Themes.** Light by default, dark when the device asks for it. `data-theme="light"` or `data-theme="dark"` on `<html>` forces one (for a later per-user setting). Components use tokens, so they need no dark rules of their own.
- **Contrast.** Text 4.5:1 or more, input borders and focus rings 3:1 or more, in both themes. Brass `#C9973F` is a fill and icon colour on light surfaces; brass words use `--color-accent-text`.
- **Status** is always icon + word + colour (`.chip-*`, `.alert-*`), never colour alone. Success green is a yellower green than the brand green on purpose.
- **Serif with restraint.** Fraunces only on `h1`, `.display`, big numbers (`.stat-value`) and the brand name. Everything else is Source Sans 3.
- **Spacing** on an 8 px grid (`--space-*`). Main actions are 44 px tall (`--control-height`).
- **Logical properties** (`inline`, `block`, `start`, `end`) so an Arabic interface can be added later. Source Sans 3 has no Arabic letters: an Arabic face (for example IBM Plex Sans Arabic) is added then.
- **Motion** is short and turns off when the device asks for reduced motion.

## Components so far

Buttons (`.btn`, `.btn-secondary`, `.btn-ghost`, `.btn-danger`, `.btn-sm`, `.btn-block`), form fields (`.field`, `.label`, `.input`, `.hint`, `.field-error`), alerts, status chips, cards, big numbers (`.stat`), the meter and legend, tables, the brand lockup and the sign-in layout.

Next (S1 part 2): the application shell (navigation for desktop and phone), the dashboard, and the review card on a phone, for approval before S2.
