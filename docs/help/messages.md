---
title: Messages
summary: One room for the company and private messages between two colleagues, for quick questions; what is unread, mentions, links to Brain Bank pages, who reads what, how long messages are kept, and adding a message to the knowledge.
audience: [member, ceo, super-admin]
section: review
order: 47
screens: [messages, messages.setting, messages.room, messages.start, messages.show, messages.store, messages.news, messages.remove, messages.add]
---

# Messages

**Messages** is for quick questions between colleagues: one **room** for the
whole company, and **private messages** between two people. Text only, no
files.

Open **Messages** in the side menu (on phones, in the tab bar or the account
menu). A number next to it says how many messages you have not read; on a
phone where Messages is in the account menu, the number shows on your
picture at the top.

Messages are **off** for a company until one of its CEOs switches them on.
Until then nobody but the CEOs sees Messages.

## Who has what

| | Who |
|---|---|
| The room | CEOs, and people with the permission **Public room** (C2) |
| Private messages | CEOs, and people with the permission **Private messages** (C3) |

Without either, you do not see Messages at all.
<!-- only: super-admin -->

Inside a company's workspace the Super Admin reads and writes in the room and
can remove a message there. The Super Admin has no private messages and
cannot open anyone's.
<!-- /only -->

## The room

Everyone in the room reads everything written there. Write in **Write to the
room** and press **Send** (or Ctrl and Enter).

- **Tell a colleague**: write **@** and their full name, for example
  `@Sam Lee`, as the name is written in Brain Bank. They get the notification
  "mentioned you in the room", which opens the room at your message. Up to 10
  people in one message, and only people who are in the room.
- **Link a Brain Bank page**: paste the address of a fact, a task, a
  discussion or any other Brain Bank page, and it becomes a link. Addresses of
  other sites stay plain text.

## Private messages

Under **Private messages**, choose a colleague in **Write to a colleague** and
press **Open the conversation**. Two people have one conversation, however it
was started. Your conversations are listed latest first, each with what is
unread.

**Only you and that colleague read a private conversation.** Not the CEO, and
not the Super Admin.

When a private message arrives and you had read all the earlier ones of that
conversation, you get the notification "sent you a private message". Further
messages in the same conversation do not ring again until you have read them.

When a colleague leaves the company or loses the permission, you can still
read your conversation with them, and nothing more can be sent in it.

## New messages

While a conversation is open on your screen, Brain Bank checks for new
messages every 12 seconds and adds them under the others, so a message
reaches you within 15 seconds. What you are writing stays as it is. The line
under the messages says what the page is doing.

- The page stops checking while it is in the background, and checks at once
  when you come back to it.
- After 30 minutes without a key press, a tap or a scroll it stops by itself.
  Press **Check for new messages** to load the page again.
- A message someone removes disappears from your screen the same way.

Times show in your own time zone, the one of your weekly email on
[My profile](my-profile.md).

A conversation is the only place in Brain Bank that runs a script in your
browser, and only for this. With scripts switched off, press **Check for new
messages**.

## What not to write here

Messages are company records, like everything in Brain Bank. Do not write
system designs, a customer's details or passwords here.

**Nothing written here goes into the knowledge base by itself.** When
something you wrote is worth keeping, add it to the knowledge (below), or
write it in the [discussion](discussions.md) of the card or the fact it is
about.

## Add a message to the knowledge

When you have the permission to add knowledge (**R2 Add statements**), your
own messages have the button **Add to the knowledge**.

1. Press it and choose the product family your message is about. With one
   family in the company there is nothing to choose.
2. The form of [Adding what you know](adding-knowledge.md) opens with your
   message as its text. Change it as you like, and press **Split into
   statements**.
3. From there it is a text like any other you add: you check the statements,
   and a colleague reviews the ones you keep.

The message then shows **Added to the knowledge** to everyone who reads the
conversation, and **See your text** to you. A message is added once. Only
the person who wrote a message can add it, because what is added carries the
name of the person who knows it: ask your colleague to add theirs.

## How long messages are kept

Messages are kept for the number of days your company chose, **365 days**
unless a CEO changed it. The Messages page and every conversation say how
many. Older messages are deleted every night, in the room and in private
conversations, for everyone, and cannot be brought back. A private
conversation whose messages are all gone leaves your list; you can start it
again.

A text you added to the knowledge from a message stays: it is part of the
knowledge, not of Messages.

## Remove a message

Messages are not edited. You can **Remove** your own message: its text is
gone, and the conversation shows who wrote it, when, and who removed it. In
the room, a CEO can also remove anyone's message; that is written in the
activity log, without the text.

## Long conversations

The newest 50 messages show, oldest first. **Earlier messages** opens the ones
before them.

## Notifications

Two kinds, both of which you can switch off on [My profile](my-profile.md):
**Someone mentions me in the room**, and **A private message, when I had read
all the earlier ones**. They never carry the text of a message. Once you have
the message on your screen, its notification is marked as read and no email
follows for it. See [Notifications](notifications.md).
<!-- only: ceo, super-admin -->

## Switching Messages on

At the bottom of **Messages**, under **Messages for your company**, choose
**On** and press **Save**. The change is written in the activity log.

1. Once on, the CEOs have the room and private messages.
2. Give each other person **Public room** (C2), **Private messages** (C3) or
   both, on their page in [People](people.md), or in a department's starting
   permissions for people who join later ([Departments](departments.md)).
3. The page shows how many people are in the room and how many have private
   messages.

Choosing **Off** hides Messages from everyone but the CEOs and keeps the
messages: switching on again brings them back. While Messages are off, the
messages still follow the days below.

## Choosing how long messages are kept

In the same place, write the number of days in **Days a message is kept**
(30 to 3,650) and press **Save**. It applies to the room and to private
messages, and the change is written in the activity log.

- Every night Brain Bank deletes the messages that are older, counted in full
  days. The activity log gets one line that says how many were deleted,
  never what they said.
- **A shorter period deletes older messages within the hour.** When your
  number would delete messages, Brain Bank first says how many and asks you
  to tick **Yes, delete them**. Nothing changes until you do.
- Deleted messages cannot be brought back.

A company's chat tool may already do this job. Messages earns its place when
your people should ask about products next to the knowledge, with links to
the fact or the task they mean.

## In the activity log

The activity log records switching Messages on or off, a change of the days
messages are kept, how many messages the nightly clean-up deleted, a message
in the room removed by someone other than its author, and that someone added
a message of theirs to the knowledge. It never holds the text of a message,
and it does not record who wrote to whom. Filter by the area **Messages**.
<!-- /only -->
