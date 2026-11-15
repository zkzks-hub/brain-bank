---
title: Trusted browsers
summary: Trust your own browser after the two-step code so it signs you in by itself; forget one or all; the platform and company settings.
audience: [everyone, super-admin]
section: account
order: 45
screens: [account.trusted-browsers.forget, account.trusted-browsers.forget-all, platform.trusted-browsers, platform.companies.trusted-browsers]
---

# Trusted browsers

If you use two-step verification, you can trust the browser on your own
computer or phone. A trusted browser signs you in by itself: no password and
no code, until the trust ends. Brain Bank keeps a trusted browser signed in
even past the usual 12-hour limit, for as long as it stays trusted.

Trust a browser only on a device that is yours. Anyone who can open that
browser can use your account.

## Trust this browser

1. Sign in with your email and password.
2. On the code page, enter your code (or a recovery code).
3. Tick **Trust this browser for 30 days** (the number of days is set by the
   Super Admin).
4. Press **Continue**.

The box is not shown when trusting browsers is turned off for the platform or
for one of your companies, or when your account has no two-step verification.
Each trust is recorded in the activity log, with the browser and the number of
days.

Trust belongs to one browser on one device. Another browser on the same
computer, or a private window, asks for the password and code as usual.

## When trust ends

A browser stops being trusted, and is signed out, when:

- the days run out (counted from the day you ticked the box; using the browser
  does not make it longer);
- you press **Forget** next to it, or **Forget all browsers**, on the
  [Security page](security-page.md#trusted-browsers);
- you sign out on that browser;
- you press **Sign out everywhere else** on another browser;
- you change your password, or set a new one from an emailed link (every
  browser is forgotten);
- two-step verification is turned off, moved to a new phone, or reset for your
  account;
- your account is disabled, or your access to your last company is disabled;
- the Super Admin turns trusting off, shortens the days, or a company you
  belong to turns it off.

The next visit then asks for your password and code again, and you can tick the
box again.

A sign-in lock (wrong passwords or codes, see
[Signing in](signing-in.md#when-sign-in-fails)) does not stop a trusted
browser. The lock is there against guessed passwords; a trusted browser does not
use one. So nobody can sign you out of your own browser by typing wrong
passwords for your email. Browsers you signed in with before but did not trust
are not stopped by others' wrong passwords either; they just ask for the
password and code as usual.

## If a copy of the browser's key is used

Each time a trusted browser signs in by itself, Brain Bank gives it a new key.
If an old key is used, someone may have copied it from that browser. Brain
Bank then stops trusting that browser at once and signs it out, and the
activity log shows "used an old copy of a trusted browser key". Sign in again,
check the [Security page](security-page.md) and change your password if you
did not expect this.

## You can have up to 10

Each account keeps up to 10 trusted browsers. Trusting an eleventh forgets the
one trusted longest ago.

<!-- only: super-admin -->
## For the Super Admin: how many days

On **Accounts** (Platform), the **Trusted browsers** box sets **Days a browser
stays trusted**: 0 to 90, 30 by default. It also shows how many browsers are
trusted now.

- **0** turns trusting off for everyone and forgets every trusted browser.
- A **shorter** number applies at once: browsers trusted longer ago than the
  new number are forgotten, the others end earlier.
- A **longer** number applies to browsers trusted from now on.

The change is recorded in the platform activity log.

## For the Super Admin: a company that does not allow it

Some companies do not want their people to skip the code. On the company page,
the **Trusted browsers** box has **People may trust their browsers**. Clear it
and press **Save** to record the company's choice: the trusted browsers of its
people are forgotten at once and the box is no longer offered to them. Someone
who belongs to several companies can trust a browser only if every one of them
allows it. The change goes to the company's activity log.
<!-- /only -->
