---
title: Two-step verification
summary: Set up an authenticator app, sign in with a code, keep and replace recovery codes, move to a new phone, and what to do if you lose your phone.
audience: [everyone]
section: account
order: 40
screens: [account.two-step, account.two-step.store, account.two-step.destroy, account.two-step.move, account.two-step.move.start, account.two-step.move.finish, account.two-step.move.cancel, account.recovery-codes, account.recovery-codes.replace, two-step.challenge]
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
verification off, moving it to a new phone, or a reset by the Super Admin,
forgets every trusted browser.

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

## Move to a new phone

Everyone with two-step verification can move it to a new phone or another
authenticator app, the Super Admin and CEOs too. You need your password and
either the old phone or one of your recovery codes.

1. Open **Security** from the account menu. Under **Move to a new phone**,
   enter **Your password** and a **Code from the old phone, or a recovery
   code**. Press **Continue to the new phone**.
2. On the new phone, add an account in the authenticator app and scan the
   square code (or type the setup key).
3. Enter the 6-digit code the new phone shows and press **Move to this
   phone**.

Until you press **Move to this phone**, the old phone keeps working. You have
10 minutes for steps 2 and 3; after that, start again. **Cancel and keep the
old phone** stops the move and changes nothing.

After the move:

- Codes from the old phone no longer work. Delete Brain Bank from the old
  phone's app.
- Your recovery codes stay the same. A recovery code you used for the move is
  used up; make new codes if few are left.
- Every browser you trusted is forgotten. Tick **Trust this browser** again at
  your next sign-in.
- Brain Bank emails you that two-step verification moved, and the move is in
  the activity log. If you get that email and did not move it, set a new
  password at once and ask for a reset.

Five wrong passwords or codes in this form make it wait 15 minutes. This does
not lock your sign-in.

## Lost your phone

You can sign in with your password and one of your **recovery codes** until
you have a new phone. Then, while signed in, use **Move to a new phone** on
**Security** with another recovery code. Members who do not need two-step
verification can also turn it off and set it up again.

No recovery codes left? Ask the **Super Admin** to reset your two-step
verification (Accounts, your account, **Reset two-step verification**). At
your next sign-in you set it up again with the new phone. The Super Admin's
own two-step verification is reset from the server, not from the Accounts
screen.

## Turn it off

Only accounts that do not need it can turn it off. On **Security**, under
**Turn off**, enter your password and press **Turn off two-step
verification**. Accounts that must use it do not see this button.
