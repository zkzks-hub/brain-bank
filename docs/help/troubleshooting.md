---
title: Troubleshooting
summary: Common problems and their fixes, grouped by where they happen.
audience: [everyone]
section: reference
order: 10
screens: []
---

# Troubleshooting

## Signing in

| Problem | Fix |
|---|---|
| "Sign-in failed" | Check the email and password. Use **Forgot your password?** See [Signing in](signing-in.md). |
| "Locked on this browser / on this network for N more minutes" | Wait for the lock to end, use a browser you signed in with before, or reset your password. |
| "Sign-in from browsers it was not used on before is locked" | Someone may be guessing your password elsewhere. Sign in on a browser you used before, or reset your password on this one. |
| "Too many wrong codes" | If you did not type them, someone has your password: reset it now. |
| The code is always wrong | Set your phone's date and time to automatic. Use the newest code. |
| Lost phone | Sign in with a recovery code, then see [Two-step verification](two-step-verification.md#lost-your-phone). |
| No recovery codes left | Ask the Super Admin to reset your two-step verification. |
| "Your session has ended" | Sessions last 12 hours or 14 days, or the browser's trust ended. Sign in again. |
| Brain Bank asks for the code again on a trusted browser | Its trust ended: the days ran out, you signed out on it, you changed your password, or trust was turned off. See [When trust ends](trusted-browsers.md#when-trust-ends). Tick **Trust this browser** again. |
| "Trust this browser" is not on the code page | Trusting is off for the platform or for one of your companies. Ask the Super Admin. |
| The browser asks for a user name and password before the sign-in page | This is the site password of the installation. Use the one you were given. |
| Invitation link "no longer works" | Ask for the invitation to be sent again. See [Joining by invitation](joining-by-invitation.md). |

## Updates and background work

| Problem | Fix |
|---|---|
| "Brain Bank is being updated" | A new version is being installed. It usually takes about a minute. Nothing you saved is lost: press **Try again**. Still there after 10 minutes: tell the Super Admin. |

<!-- only: super-admin -->
| Problem (Super Admin) | Fix |
|---|---|
| "Background work needs attention" | A cron line has stopped: emails, checks and fetches wait. Run `php artisan brainbank:check` on the server. See [Running the server](running-the-server.md#checking-the-server). |
| An email says "An update could not finish" | The new version's database changes failed. Everyone sees "updating" until it is fixed. The email names the error. See [Running the server](running-the-server.md#when-an-update-does-not-finish). |
<!-- /only -->

## Access

| Problem | Fix |
|---|---|
| "Access to (company) is paused" | The company's contract is not active today. Ask whoever manages your company's account. |
| "Your account has no workspace" | You are not in an active company yet. Ask the person who invited you. |
| A screen says "Soon" | It is planned and not open yet. |
| I cannot see People or Boosts | They are for CEOs and the Super Admin. |
| I see only my own activity | Seeing more needs the M1 or M2 permission. Ask your CEO. |
| A person's page is read-only for me | CEOs cannot change themselves, other CEOs or the Platform team. Ask the Super Admin. |
| Boosts is missing on my phone | When the tab bar is full, Boosts is in the account menu (your initials, top right). |
| I changed phone and the codes do not work | Use **Move to a new phone** on Security, with a recovery code. See [Two-step verification](two-step-verification.md#move-to-a-new-phone). |

## AI

| Problem | Fix |
|---|---|
| "My AI features are paused" | Your monthly budget is used. Ask for a [boost](boosts.md), or wait for next month. |

<!-- only: super-admin -->
| Problem (Super Admin) | Fix |
|---|---|
| A provider's test failed | Check the key and the address, then test again. See [Providers and models](ai-providers-and-models.md#test-connection). |
| A model is "Not found" after a test | The model id is wrong or the key cannot use it. Copy the id from the test result. |
| Calls show **Blocked** | A spending cap or a person's budget is reached, or no allowed provider is routed. Read the reason in Calls. See [Spending caps](ai-caps.md). |
| An internal task never runs | Its provider needs **May receive internal knowledge** on, and the company must allow it. See [Internal knowledge consent](ai-internal-knowledge.md). |
| No model to choose for a person | Same rule: allow a provider for internal knowledge and for the company first. |
| A red banner on the AI screens | A spending cap is reached. Raise it on Caps, or wait for next month. |
<!-- /only -->

<!-- only: super-admin -->
## Website and catalog

| Problem | Fix |
|---|---|
| Test connection fails on the site | Read the message; most are explained in [WordPress connector](wordpress-connector.md#error-messages). |
| "The secret does not match" | Paste the current secret again. If it was lost, the Super Admin makes a new one. |
| "This computer's clock is more than 5 minutes off" | Correct the date and time on the site's server or computer. |
| A send stopped | Press **Resume**. If the message says to start again, press **Start again**. |
| An export shows **Failed** | Send the family again from the site. |
| No defect report yet | It is made within a minute or two of an export finishing. If it says **Check failed** or **Check seems stuck**, press **Check again**. |
| Nothing happens in the background (no reports, no snapshots, invitation emails do not arrive) | The server runs two scheduled tasks every minute: the scheduler and the queue worker. Ask the person who looks after the server to run `php artisan brainbank:check`; it says which one has not run. |
| Site files stay "Waiting for the site" | The connector version must be 0.2.0 or newer, and the family must be sent again. Look at **Files not sent** on the site. |
| Drafts or private products are missing from a family | Connector 0.3.0 sends them only when **Also send products visitors cannot see** is ticked on the site (Tools, Brain Bank). Tick it, Save, and send the family again. |
| The site's row says "Brain Bank is being updated" | Normal for under a minute after a deploy; the send goes on by itself. Longer: see [Running the server](running-the-server.md#when-an-update-does-not-finish). |
| Outside sources are "Not allowed" | Allow the manufacturer's host on [Sources](sources.md#allowed-sources). |
| A source "Failed" | Open it to see why, then **Fetch again** once the cause is fixed. |
| A product page gets a new copy on every send | The page changes on every visit (for example a date or a security token in it). Tell support. |
<!-- /only -->

## Still stuck?

Note what you did, the exact message, and the time (UTC), and send them to
your Brain Bank administrator. The activity log usually shows what happened.
