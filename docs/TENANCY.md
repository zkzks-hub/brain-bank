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
  entries, no company). IP, device and a hash of the session are kept with each.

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
- **Lockout.** Five failed attempts (password or code) on an email lock it
  for 15 minutes, whatever the network address, and whether or not the email
  has an account. Each failure and each lockout is logged (the typed email is
  kept only when it belongs to an account; passwords never). Three lockouts of
  one account in 24 hours email the Super Admin. Code: `App\Auth\SignIn`.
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
| S2 part 3 | Departments, permission editor, profile shell, people screens, activity log screens |
| S3 | `tenant_id` on every table, the scoped data layer, cross-tenant isolation tests |
| S9, S11 | Publishing and the advisor per tenant |

Estimated extra work: 5 to 8 days over the plan.

## Risks

- One unscoped query can show one company's data to another. Mitigation: the
  scoped data layer, and isolation tests that must pass before any release.
- Several companies' internal knowledge on shared hosting raises the stakes.
  Move to hosting we fully control before the second tenant goes live.
