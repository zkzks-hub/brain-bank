# Setup (S0)

How the engine is laid out, what lives only on the server, and how to check it.

## Layout

```
/                    web root of the application (the deploy folder)
├── .htaccess        folder password, HTTPS, blocked paths, front controller
├── index.php        front controller
├── wp-config.php    engine settings; no secrets
├── wp/              WordPress core, no wp-content. Never edited by hand.
├── app/             the WordPress content folder
│   ├── install.php  install drop-in: no sample content, closed sign-up, no indexing
│   ├── mu-plugins/  xd-hardening.php (security baseline), xd-access.php (access gate)
│   └── themes/brain-bank/   screens/, assets/app.css (design tokens)
├── bin/cron.php     scheduled work, run by the server's cron
├── docs/            this file, TENANCY.md, config.sample.php
└── .github/workflows/wp-core.yml   keeps wp/ at the latest WordPress release
```

The web server refuses `bin/`, `docs/`, dot files, `wp-config.php`, documents
(`.md`, `.txt`, ...), WordPress entry points the application does not use
(`xmlrpc.php`, `wp-cron.php`, sign-up, trackbacks) and direct calls to PHP files
in `app/`.

## Server only (never in the repository)

One folder next to `public_html`:

```
/home/u980201709/domains/lime-marten-921534.hostingersite.com/brain-bank-private/
├── config.php   database credentials and the base address (docs/config.sample.php)
├── .htpasswd    folder password
├── cron.lock    created by bin/cron.php
└── logs/        debug.log, only when 'debug' => true
```

`wp-config.php` finds `brain-bank-private/config.php` in the folders above the
application and refuses a copy inside the web root. Without it every page
answers 503. Without `.htpasswd`, nobody gets past the folder password.

Databases (Hostinger, both on `localhost`, each with its own user):

| Database | Holds |
|---|---|
| `u980201709_xdcore` | WordPress tables (`xd_` prefix), later every tenant's internal knowledge |
| `u980201709_xdpublic` | Later: approved public facts per tenant |

Cron (Hostinger, every five minutes):

```
/usr/bin/php /home/u980201709/domains/lime-marten-921534.hostingersite.com/public_html/rfid/rfid-canada-expert-desk/bin/cron.php
```

## Deploy

Hostinger pulls `main` into `public_html/rfid/rfid-canada-expert-desk` on every
push. Work happens on branches with draft pull requests; merging deploys.

WordPress cannot change its own files (`DISALLOW_FILE_MODS`): no plugin or
theme installs, no self-updates, no editor. Core updates come from the
`WordPress core` workflow, which checks every Monday and opens a pull request
when a new release is out. Run it by hand from the Actions tab when needed.
After merging a core update, open the WordPress admin once in case the
database needs an upgrade.

WordPress never rewrites `.htaccess` (the hardening plugin turns that off), so
the server copy always matches the repository.

## First install

1. Create `brain-bank-private/` with `config.php` and `.htpasswd`.
2. Open the base address, enter the folder password, and fill in the WordPress
   installer. The account it creates is the platform Super Admin.
3. Add the cron entry above.

## Checks

| Request | Expected |
|---|---|
| Base address, no folder password | 401 |
| Base address with the folder password, signed out | Sign-in screen |
| Any other address, signed out (`/wp/wp-login.php`, `/wp/wp-admin/`, `/?author=1`, `/feed/`) | Back to the sign-in screen |
| `/wp-json/` signed out | 401 `xd_sign_in_required` |
| `/.git/config`, `/wp-config.php`, `/bin/cron.php`, `/wp/xmlrpc.php` | 403 |
| Signed in as Super Admin | Start page with setup checks, all OK after the first cron run |
| Signed in as any other account | Start page without setup checks; `/wp/wp-admin/` sends back |
| `bin/cron.php` output (hPanel, cron job output) | `... ok: WordPress 7.1.4, PHP ...` |

## Moving to another address

Change `base_url` in `config.php` and the `AuthUserFile` path in `.htaccess` if
the account or folder changes. Nothing else stores the address.

## Known limits of S0

- No lockout, second factor or emailed sign-in links yet (S2). The folder
  password is the outer lock until then.
- No password reset screen yet. A lost Super Admin password is reset from
  hPanel (phpMyAdmin) or by a build thread.
- The interface uses neutral interim tokens. The product's own identity comes
  in S1.
