---
title: Signing in and out
summary: Sign in, the code step, failed attempts and lockout, how long a session lasts, and signing out.
audience: [everyone]
section: account
order: 20
screens: [login, sign-in, two-step.challenge, two-step.verify, sign-out]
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

## When sign-in fails

| Message | What it means | What to do |
|---|---|---|
| Sign-in failed. Check the email and password and try again. | The email or the password is wrong. For safety Brain Bank does not say which. | Check for typing errors and caps lock. Use **Forgot your password?** if needed. |
| Too many failed attempts. Sign-in for this account is locked for N more minutes. | 5 failed attempts (wrong passwords or wrong codes) lock that account for 15 minutes. | Wait, then try again, or set a new password from **Forgot your password?** |
| Too many attempts from this network. Wait N seconds and try again. | More than 20 attempts in a minute came from your network address. | Wait the time shown. |
| That code did not work. Check the app and try again. | The two-step code was wrong or too old. | Use the newest code shown in the app. Check that your phone's time is set automatically. |
| The sign-in took too long. Sign in again. | More than 5 minutes passed between the password and the code. | Start again from the sign-in page. |

Every failed attempt and every lockout is recorded. If an account is locked
three times in 24 hours, the Super Admin gets an email.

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
