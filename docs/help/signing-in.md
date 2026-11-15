---
title: Signing in and out
summary: Sign in, the code step, the link in your weekly email, failed attempts and lockout, how long a session lasts, and signing out.
audience: [everyone]
section: account
order: 20
screens: [login, sign-in, two-step.challenge, two-step.verify, sign-out, weekly-link.show, weekly-link.use, weekly-email.stop, weekly-email.stop.confirm, notices.stop, notices.stop.confirm]
---

# Signing in and out

## Sign in

1. Go to your Brain Bank address. Guests see only the sign-in page.
2. Enter the **Email** your invitation was sent to and your **Password**.
3. Press **Sign in**.
4. If your account uses two-step verification, the next page asks for your
   code. Open your authenticator app, enter the 6-digit code for Brain Bank and
   press **Continue**. You can enter one of your recovery codes instead. You
   have 5 minutes for this step; after that, sign in again.
5. On your own computer or phone you can tick **Trust this browser** before
   **Continue**. That browser then signs you in by itself, without the
   password or the code. See [Trusted browsers](trusted-browsers.md).

## Sign in with the link in your weekly email

If you review cards, your weekly email has a link that signs you in once:

1. Open the link from the email. A page shows your name and email.
2. Press **Sign in and review**. You are signed in and **Review** opens, in
   the company of the email.
3. If your account uses two-step verification, the next page still asks for
   your code.

The link works once and for 72 hours, and stops working when a newer weekly
email arrives, when you set a new password, or when your account or your
access to the company is disabled. Then the page says "This link no longer
works": sign in with your email and password as above. CEO accounts get no
sign-in link. See [The weekly email](weekly-email.md).

### Stop the weekly email

The link **Stop these emails** at the end of the email opens a page with one
button, **Stop weekly emails**. No sign-in is needed. To get the email again,
sign in and turn it on under **Weekly email** on your profile.

### Stop notification emails

Notification emails (see [Notifications](notifications.md)) end with the same
kind of link, **Stop these emails**. Its page has one button, **Stop
notification emails**, and needs no sign-in. You keep every notification
under the bell; choose emails again under **Notifications** on your profile.

## When sign-in fails

| Message | What it means | What to do |
|---|---|---|
| Sign-in failed. Check the email and password and try again. | The email or the password is wrong. For safety Brain Bank does not say which. | Check for typing errors and caps lock. Use **Forgot your password?** if needed. |
| Too many failed attempts. Sign-in for this account is locked on this browser for N more minutes. | 5 wrong passwords on this browser, which you signed in with before. Only this browser waits. | Wait, use another device you signed in with before, or set a new password from **Forgot your password?** |
| Too many failed attempts. Sign-in for this account is locked on this network for N more minutes. | 5 wrong passwords came from your network on browsers this account was not used on. Only that network waits. | Wait, use a browser you signed in with before, or set a new password from **Forgot your password?** |
| Too many failed attempts on this account. Sign-in from browsers it was not used on before is locked for N more minutes. … | 10 wrong passwords for this account came from new browsers, from any networks. Someone else may be guessing. | Sign in on a browser you used before; it still works. Or set a new password from **Forgot your password?** on this browser: you can then sign in here at once. |
| Too many wrong codes. Sign-in for this account is locked for N more minutes. … | 5 wrong two-step or recovery codes in a row, from anywhere. Only someone with the right password gets to the code step. | If it was not you, someone knows your password: set a new one from **Forgot your password?** now. That also opens the lock. |
| Too many attempts from this network. Wait N seconds and try again. | More than 20 attempts in a minute came from your network address, for any accounts. | Wait the time shown. |
| That code did not work. Check the app and try again. | The two-step code was wrong or too old. | Use the newest code shown in the app. Check that your phone's time is set automatically. |
| The sign-in took too long. Sign in again. | More than 5 minutes passed between the password and the code. | Start again from the sign-in page. |

### Why a stranger cannot lock you out

Wrong passwords lock sign-in only where they come from: a browser, a network,
or browsers the account was never used on. A browser you signed in with before
(Brain Bank remembers it for a year, see below) keeps working however many wrong
passwords others type for your email. A new password from **Forgot your
password?** opens the locks and makes that browser one you used before.

To remember those browsers Brain Bank keeps a small cookie, `brain_bank_known`.
It lets nobody in by itself, holds no email in readable form, and only decides
where failed attempts are counted. Clearing your cookies forgets it.

Every failed attempt and every lockout is recorded, with what the lock stops.
If an account is locked three times in 24 hours, or its code step is locked,
the Super Admin gets an email (at most one a day per account).

## How long you stay signed in

A session ends on its own, even if you keep working:

- **12 hours** after sign-in for the Super Admin, CEOs and the Platform team
  (the accounts that must use two-step verification);
- **14 days** after sign-in for everyone else.

You then see "Your session has ended. Sign in again." The **Security** page
shows when your current session started.

A [trusted browser](trusted-browsers.md) is the exception: it stays signed in
while it is trusted, and when its session ends (for example after a long time
without use) it signs you in again by itself.

Your session also ends at once when:

- you change your password on another device, or reset it;
- you press **Sign out everywhere else** on another device;
- the browser was trusted and its trust ended (see
  [When trust ends](trusted-browsers.md#when-trust-ends));
- your account is disabled, or your access to your only company is disabled.

## Sign out

Open the account menu (your initials, top right) and choose **Sign out**. On a
shared computer, always sign out when you finish.

Signing out on a trusted browser also stops trusting it: the next sign-in on
that browser asks for your password and code. If you want it to keep signing
you in, close the tab instead of signing out.
