# Tenancy

**Decided 14 Nov 2026 (Saad).** Brain Bank is one platform that serves several
client companies (tenants). Saad is the platform owner. RFID Canada is the
first tenant. This replaces "one installation per client" in section 3 of the
system plan.

## Model

| Level | Who | What they manage |
|---|---|---|
| Platform | Super Admin (Saad) | Tenants, subscriptions, platform settings, AI providers |
| Tenant | Company CEO and the levels below | Their own accounts, departments, permissions, knowledge |

- **Subscriptions are offline contracts.** Saad creates each tenant and its
  subscription by hand in the platform dashboard: plan, start date, end date,
  status, contract reference, notes. There is no online payment.
- **Seam for online payment later.** A `subscriptions` table is the only place
  the application reads access from (status and dates). Each row has
  `source = offline` and an empty external reference. A payment extension
  would write rows with `source = online`; nothing else changes.
- **Accounts are platform-wide.** A user is one identity. A
  `memberships` row links a user to a tenant with a level, a department and a
  status. One person can belong to more than one tenant (the platform team).
  Permissions belong to the membership, not the user.
- **Every application table carries `tenant_id`**, in both databases. Indexes
  and unique keys start with it. All reads and writes go through one data
  layer that requires a tenant; a query without one is refused. Platform
  tables (tenants, subscriptions) are the only exception.
- **Two databases stay.** Core holds internal knowledge for all tenants. Public
  holds approved public facts for all tenants. The advisor knows the public
  database only, finds the tenant from its public key and reads that tenant's
  rows only.
- **Tenant context per request** comes from the signed-in user's active
  membership, with a switcher when there is more than one. When the Super
  Admin opens a tenant, it is written to that tenant's activity log.
- **Per tenant:** connector secret, widget key and allowed origins, stored
  source files under `brain-bank-private/tenants/<tenant_id>/`.
- **An ended or suspended subscription** blocks the tenant's members. Data is
  kept and can be exported on request.

## How it works (S2 part 1, built)

- **Access rule.** A company's members can work on a day when one of its
  contracts has status `active` and its dates cover that day (the end date is
  the last day). Otherwise they get a "paused" page (403; the API answers 403
  JSON) and can only sign out or switch to another company. The Super Admin is
  never stopped, and sees a warning inside a company without a running contract.
  Code: `Subscription::covers()`, `Tenant::hasAccess()`,
  `App\Http\Middleware\ResolveWorkspace`.
- **Suspend, end early, renew** are contract changes: status `suspended` or
  `ended`, or a new contract that starts the day after the last one ends.
  Contracts that are not ended may not overlap, so the current one is never
  ambiguous. `tenants.status` is not read for access.
- **Workspace per request.** `App\Tenancy\Workspace::current()` gives the
  company the request works in: the member's choice (kept in the session) among
  their active memberships, else the first with access. The Super Admin works on
  the platform and opens a company from its page; that is logged as
  `workspace.opened` in the company's log.
- **Platform screens** at `/platform/companies` (Super Admin only, 404 for
  everyone else): list with totals, new company with its first contract, company
  page (current contract, all contracts, people, recent activity), edit company,
  new and edit contract.
- **Activity log** (`activity_log`, append only): company and contract changes
  with the changed fields before and after (contract notes are logged as
  changed, never their text), workspace opened, sign-in and sign-out (platform
  entries, no company). IP, device and a hash of the session are kept with each;
  IP and device are blanked after 12 months by the hourly clean-up
  (`App\Support\Retention`, privacy), the only change ever made to a row.

## Accounts and sign-in (S2 part 2, built)

- **Invitations.** The Super Admin invites a person into a company with a
  level (`ceo` or `member`, `Membership::LEVELS`) from the company page. The
  email carries a single-use link valid for 72 hours; only its sha256 is
  stored. The link is also shown once on the company page, for when mail is
  not set up. Sending again makes a new link (the old one dies); cancel
  closes it. Opening the link sets the name and password, creates the account
  and its membership in one transaction, and signs the person in. An email
  that already has an account gets the membership at once instead.
- **Passwords.** 12 characters or more, paste allowed. "Forgot your
  password?" emails a 60-minute single-use link (Laravel's broker); the reply
  and its timing are the same for any email. A new or changed password ends
  the account's other sessions.
- **Lockout** (quality review H3). Wrong passwords lock sign-in for 15
  minutes where they come from, so a stranger cannot lock the owner out:
  5 on a browser the account signed in with before (`App\Auth\KnownBrowsers`,
  a device cookie: encrypted, httpOnly, a random id plus email hashes, up to 5
  accounts, a year since the last sign-in; it lets nobody in); otherwise 5 from
  one network (IPv4 address or IPv6 /64), and 10 from all networks together,
  which locks only browsers the account was never used on. 5 wrong codes lock
  the code step of the account everywhere (only the password gets there) and
  email the Super Admin at once. A code is checked and used up with the user
  row locked (`SELECT ... FOR UPDATE`), so one code cannot serve two requests.
  A new password from an emailed link opens the account's locks and makes that
  browser known. Locks work the same whether or not the email has an account.
  Each failure and each lockout is logged with what it stops (the typed email
  is kept only when it belongs to an account; passwords never). Three lockouts
  of one account in 24 hours email the Super Admin, at most once a day. 20
  attempts a minute from one network slow it down for all emails. Visitor
  addresses come from the connection unless `TRUSTED_PROXIES` lists the proxy
  (`config/trustedproxy.php`; `*` is ignored). Code: `App\Auth\SignIn`.
- **Two-step verification.** Authenticator app codes (RFC 6238, own
  implementation in `App\Auth\Totp`; QR code by bacon/bacon-qr-code). Required
  for the Super Admin and anyone with an active CEO membership: they are sent
  to set it up before anything else. Optional for members. Each code works
  once. Eight recovery codes, shown once, stored as keyed hashes. Lost phone:
  `php artisan brainbank:reset-two-step`.
- **Sessions.** Kept in the `sessions` table. They end 12 hours after sign-in
  for two-step accounts and 14 days for members (`App\Http\Middleware\AccountGuard`).
  The Security page lists them and signs out everywhere else. Disabling an
  account deletes its sessions and password links, and the guard signs it out
  on its next request.
- **Trusted browsers** (`App\Auth\TrustedBrowsers`, table `trusted_browsers`).
  After the code, "Trust this browser" stores a row and an httpOnly cookie
  `brain_bank_trusted` (encrypted with APP_KEY like every cookie, Secure as the
  session cookie, SameSite=Lax) holding `selector|key`; only sha256(key) is kept.
  A guest page load (GET/HEAD, not invitation or password links) with a valid
  cookie is signed in (`TrustedBrowserSignIn` middleware, logged as
  `access.signed_in` with "trusted browser") and the key is replaced
  (compare-and-swap; the old key works 60 s for parallel tabs). An older key
  means a copied cookie: the row is deleted and `access.trusted_browser_reused`
  logged. The session keeps the row id; `AccountGuard` skips the 12 h / 14 d
  limit for it but signs it out as soon as the row is gone or expired. Trust
  is absolute from creation (not sliding), at most 10 per account. Forgotten
  on: sign-out on that browser, Forget / Forget all, "Sign out everywhere
  else" (all but this browser), last company access disabled, any change of password or
  two-step secret and account disabled (`User::booted`), platform days set to 0
  or lowered (`Setting` `sign_in.trusted_browser_days`, default 30, 0..90),
  company switch `tenants.trusted_browsers` off. Needs two-step on; a person in
  several companies needs all of them to allow it. Sign-in locks
  do not apply to trusted browsers (they guard passwords, and anyone can set
  them off), so a lockout cannot sign the owner out of their own browser.

## People, departments and permissions (S2 part 3, built)

- **Departments** belong to one company (`departments`, retired, never
  deleted). A new company starts with Sales, Site Engineer, Tech Support,
  Website Admin and the platform team (system plan 5.5; the list is in
  `App\Access\Permissions`). A department gives new people their starting
  switches; changing it later does not change the people already in it. A
  department with people cannot be retired. A person's department is keyed
  on `(tenant_id, department_id)`, so it can only be one of their company's.
- **Permission switches** are the fixed list of plan 5.4 (R, T, K, W, M, C),
  stored per membership in `memberships.permissions`. CEOs start with the CEO
  set and belong to no department. `User::holds($switch, $tenant)` reads
  them; the Super Admin holds every switch. Families come with the catalog.
- **Who changes whom.** The Super Admin changes anyone and is the only one who
  changes a level, places people in the platform team or edits it. A CEO
  manages departments and the members of their company, never themselves,
  another CEO or the platform team (they see them and their activity).
  The platform team needs two-step verification and 12-hour sessions.
- **Disable.** A CEO disables a person's access to their company (the
  membership); when it was the person's last company, their sessions end. The
  Super Admin disables the whole account at `/platform/accounts` (sessions and
  password links end), and can reset someone's two-step verification there.
- **Activity log screens.** `/activity` inside a company shows everything to
  the Super Admin, CEOs and M2 (including what the Super Admin did there), the
  department's entries to M1, and one's own entries to everyone else. Filters:
  person, area, dates; pages by id, newest first. CSV export needs M4 and is
  logged; opening a log beyond your own is logged once per session.
  `/platform/activity` (Super Admin) covers every company and the platform
  entries, with a company filter. Sign-in and security entries belong to no
  company, so they show on the platform log and on each person's own profile.
- **Screens.** People (`/people`), a person (`/people/{id}`), Departments
  (`/departments`), Activity (`/activity`), My profile (`/profile`), and on the
  platform Accounts and Activity log.

## Not now

Online payment, self sign-up, custom domains per tenant, a dedicated database
per tenant. The data layer keeps a tenant-to-connection map with one default
entry, so a tenant that demands its own database later is a config change.

## Where it lands in the build order

| Step | Adds |
|---|---|
| S0 | No client name in the server config. Tables `tenants`, `subscriptions`, `memberships` and platform-wide `users` (with `is_super_admin`) created; nothing reads them yet. |
| S2 part 1 | Platform screens for companies and contracts, access rule, workspace switcher, activity log table (built) |
| S2 part 2 | Invitations (people join a company with a level), password set and reset, lockout, second factor, sessions (built) |
| S2 part 3 | Departments, permission editor, profile shell, people screens, activity log screens (built) |
| S3 | `tenant_id` on every table, the scoped data layer, cross-tenant isolation tests |
| S9, S11 | Publishing and the advisor per tenant |

Estimated extra work: 5 to 8 days over the plan.

## Risks

- One unscoped query can show one company's data to another. Mitigation: the
  scoped data layer, and isolation tests that must pass before any release.
- Several companies' internal knowledge on shared hosting raises the stakes.
  Move to hosting we fully control before the second tenant goes live.
