---
title: Two-step verification
summary: Set up an authenticator app, sign in with a code, keep and replace recovery codes, and what to do if you lose your phone.
audience: [everyone]
section: account
order: 40
screens: [account.two-step, account.two-step.store, account.two-step.destroy, account.recovery-codes, account.recovery-codes.replace, two-step.challenge]
---

# Two-step verification

With two-step verification, each sign-in asks for your password **and** a
6-digit code from an app on your phone. Someone who learns your password still
cannot get in.

## Who must use it

- The **Super Admin**.
- Every **CEO**.
- Everyone in a company's **Platform team** department.

These accounts are sent to the setup page right after sign-in and cannot use
Brain Bank until it is on. Everyone else can turn it on from the Security page,
and we recommend it.

## Set it up

You need an authenticator app on your phone, for example Google Authenticator,
Microsoft Authenticator or 1Password.

1. Open **Security** from the account menu and press **Set up two-step
   verification** (or follow the page you are sent to after sign-in).
2. **Step 1:** in your authenticator app, add an account and scan the square
   code on the screen.
   - Cannot scan? Choose "enter a setup key" in the app and type the key shown
     under the code (time-based).
   - Setting up on the same phone? Use **open the app directly**.
3. **Step 2:** enter the 6-digit code the app shows and press **Turn on**.
4. Brain Bank shows your **8 recovery codes**. They are shown only this once.
   Save them in your password manager or print them, and keep them away from
   your phone. Then press **I have saved them**.

## Sign in with a code

After your password, enter the 6-digit code the app shows for Brain Bank and
press **Continue**. Codes change every 30 seconds; use the newest one. Each
code works only once, even if two windows send it at the same moment.

Five wrong codes in a row lock the code step of your account for 15 minutes,
on every device. Only someone who typed your right password gets to this step,
so if the wrong codes were not yours, set a new password from **Forgot your
password?** at once; that also opens the lock. The Super Admin is told by email.

On your own computer or phone, tick **Trust this browser** before
**Continue** and that browser stops asking for the password and code for a
while. See [Trusted browsers](trusted-browsers.md). Turning two-step
verification off, or a reset by the Super Admin, forgets every trusted browser.

If codes keep failing, check that your phone sets its date and time
automatically. Brain Bank accepts a code from 30 seconds before or after, so a
phone clock that is off by more than that gives wrong codes.

## Recovery codes

A recovery code looks like `ab12c-3de4f`. Each one works **once**, in place of
the app code, on the same code page.

The Security page shows how many you have left. When 2 or fewer are left the
note turns orange: make new ones.

To make new codes: on **Security**, under **New recovery codes**, enter your
password and press **Make new codes**. You get eight new codes and the old ones
stop working at once.

## Lost your phone

You can sign in with your password and one of your **recovery codes** until
you have a new phone. To move Brain Bank to the new phone:

- **Members who do not need two-step verification:** sign in with a recovery
  code, open **Security**, turn two-step verification off, then set it up
  again with the new phone. You get new recovery codes at the end.
- **The Super Admin, CEOs and the Platform team** cannot turn it off
  themselves. Sign in with a recovery code if you need to keep working, and
  ask the **Super Admin** to reset your two-step verification (Accounts, your
  account, **Reset two-step verification**). At your next sign-in you set it
  up again with the new phone.

No recovery codes left? Ask the Super Admin to reset it in the same way. The
Super Admin's own two-step verification is reset from the server, not from
the Accounts screen.

## Turn it off

Only accounts that do not need it can turn it off. On **Security**, under
**Turn off**, enter your password and press **Turn off two-step
verification**. Accounts that must use it do not see this button.
