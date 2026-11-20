---
title: Privacy
summary: What Brain Bank keeps about you, why, who sees it, how long, and how to ask about it.
audience: [everyone]
section: reference
order: 30
screens: []
---

# Privacy

Brain Bank keeps a company's knowledge for the people that company invites.
This page says what it keeps about **you**, the person signing in.

## What is kept

| What | Why | How long |
|---|---|---|
| Your name, email and password | To sign you in. The password is stored only as a one-way hash, never as text. | While you have an account. |
| Your two-step verification key and recovery codes | To check your codes. The key is encrypted; recovery codes are stored only as hashes. | Until you turn it off, move it to a new phone or it is reset. |
| Your companies, level, department and permissions | To show you what your role allows. | While you have access. |
| The activity log: what you did, when, in which company | So a company can see who changed what, and to find misuse. | Kept, so the history stays complete. |
| The network address and browser of each log entry | To spot sign-ins and changes that were not you. | **12 months**, then removed. The entry stays without them. |
| Your open sessions and trusted browsers, with the browser name | So you can see on **Security** where you are signed in, and sign out there. | Until the session ends or the trust runs out. |
| Your choice of light or dark | To show the screens the way you like. | While you have an account. |

A failed sign-in is logged too, with the email that was typed, the network
address and the browser, so the account owner and the Super Admin can see
attempts that were not theirs.

## Cookies

Brain Bank sets only the cookies it needs to work. There are no advertising,
tracking or analytics cookies, and the screens load no outside scripts.

| Cookie | What it does | How long |
|---|---|---|
| Session | Keeps you signed in. | Until you sign out or the session ends. |
| Form check | Proves that a form was sent from Brain Bank and not from another site. | Like the session. |
| Known browser | Remembers that you signed in on this browser before, so failed attempts from other places do not lock you out here. | 1 year. |
| Trusted browser | Only when you tick **Trust this browser**: signs you in without the password and code. | Up to the number of days on the sign-in page. |
| Theme | Light, dark or system, before you sign in. | 1 year. |

## Who sees it

- **You** see your own activity under **Activity**, and your sessions and
  trusted browsers on **Security**.
- In your company, the **CEO** and people with the permission to see the whole
  log see what was done in the company, with network addresses and browsers.
  See [Activity log](activity-log.md).
- The **Super Admin**, who runs Brain Bank, sees every account and the whole
  log, to keep the platform safe and to help when something goes wrong.

Your conversations in [Ask](ask.md) are the exception: only you see them, not
the CEO and not the Super Admin, and they are not copied into the log. A
question you send from Ask to the open board is shown there with your name.

Private messages in [Messages](messages.md) are the same: only the two people
of a conversation read it. What you write in the company's room is read by
everyone in the room. The log never holds the text of a message. Messages are
deleted after the days your company chose (365 unless a CEO changed it).

Nobody at Brain Bank sells your data or shares it for advertising.

## AI features

When you use an AI feature, only the text the task needs is sent to the AI
service your company's setup chose. Your name, email and network address are
not sent. A company decides which AI services may receive its internal
knowledge.

## Visitors of your company's website

The [website advisor](website-advisor.md) keeps a visitor's questions, its
answers, the page address without its query, and a coded form of the browser
id the site sends, never the visitor's name, email or network address.
Conversations are deleted after the days your company sets (90 by default),
counted from the last question; those that became an enquiry after two years.

## Emails

Brain Bank emails you only about your account: invitations, password links,
and security notices, such as when two-step verification moved to a new phone.

## Questions, corrections and removal

To see what is kept about you, to correct it, or to ask for it to be removed
when you leave, ask your company's **CEO**. They can change your details and
access, and they contact the Super Admin for anything else. When a company
stops using Brain Bank, its data is handled as its contract says.

<!-- only: super-admin -->
## For the Super Admin: what to promise clients

- The 12 months are fixed in the app and removed by the hourly clean-up. A
  change needs a new release, so this page stays true.
- Put the same promises in each client contract, next to the export a client
  gets when it leaves: the notice on the sign-in page, 12 months for addresses
  and browsers, who sees the log, and which AI providers may receive the
  client's internal knowledge (Companies, the company, **AI and internal
  knowledge**). See [Internal knowledge consent](ai-internal-knowledge.md).
- Canadian clients will ask about PIPEDA, and Quebec clients about Law 25:
  notice, purpose and limited keeping are what this page and the sign-in
  notice cover. Name a privacy contact in the contract.
<!-- /only -->
