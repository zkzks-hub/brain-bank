# Messages: the room and private messages (S13)

System plan 14.3 (public room and private messages) and B12, switches C2 and
C3. Built in two parts, one pull request each:

1. **The room, private messages, unread counts, the check of open screens,
   the company switch** (built).
2. **Retention, turning a message into a statement** (next).

Help page: `docs/help/messages.md`. Rules: `App\Chat\Messages`. Screens:
`App\Http\Controllers\MessagesController`, `resources/views/messages/`.

## Decisions

- **Off by default.** A company has no Messages until one of its CEOs or the
  Super Admin switches them on (`Setting` key `chat.on.{tenant}`, logged as
  `chat.switched`). Off hides everything and keeps the rows.
- **Who.** The room: the Super Admin inside the company, CEOs, C2. Private
  messages: CEOs and C3, with each other. No department starts with C2 or C3:
  the CEO gives them in People.
- **Privacy.** Only the two people of a private conversation open it. Not a
  CEO, not the Super Admin: there is no path, as for Ask conversations
  (docs/ASK.md). The Super Admin has no private messages.
- **The log never holds message text**, and sending is not logged at all (who
  wrote to whom is not in the log). Logged: the switch, and a room message
  removed by someone other than its author (`chat.message_removed`, with the
  author's name). Area **Messages** (`chat.`).
- **Nothing reaches the knowledge by itself.** The banner on every
  conversation says so.
- **One script.** The hosting cannot hold live connections, so an open
  conversation asks for news every `POLL_SECONDS` (12). A page reload would
  lose a half-written message, so this is the one place Brain Bank runs a
  script: `public/js/messages.js`, loaded on `messages.room` and
  `messages.show` only. `SecurityHeaders::SCRIPT_ROUTES` adds
  `script-src 'self'; connect-src 'self'` for those two routes; every other
  page keeps `default-src 'none'`. No inline script, nothing from other hosts.
  Without scripts the page works ("Check for new messages" loads it again).

## Tables (migration `2026_11_20_000100_create_chat_tables`)

- `chat_conversations`: `kind` `room` / `direct`; `pair_key` `room`, or
  `low:high` (the two user ids), unique per company, so two people have one
  conversation; `last_message_id`, `last_message_at` (the list order, and
  "nothing new" without reading messages).
- `chat_members`: `last_read_id` per person and conversation. Two rows for a
  private conversation, written when it starts; a person's room row is written
  the first time they read the room.
- `chat_messages`: `body` (plain text, at most `BODY_MAX` = 2000; null once
  removed), `removed_at`, `removed_by`, `addition_id` (part 2). Indexes
  `(tenant_id, conversation_id, id)` and `(tenant_id, created_at)` (retention).
- `chat_mentions`: the people a room message tells.

## Rules (`App\Chat\Messages`)

- `on`, `canSwitch`, `switch`; `canRoom`, `canDirect`, `canOpen` (the side
  menu item: users, and the people who can switch it on).
- `room($company)`: made on first use. `direct($company, $user, $otherId)`:
  only colleagues from `people($company, 'direct')`, never oneself; finds or
  starts the pair's conversation.
- `find($user, $company, $id)`: the room, or a private conversation the user
  is in; anything else is null ("not found").
- `closed(...)`: why nothing can be sent (the other person left or lost C3);
  the conversation stays readable.
- `send(...)`: cleans the text as discussions do, locks the author's row (the
  same text twice in `REPEAT_SECONDS` (30) is one message), then **locks the
  conversation's row before the message is written**: a conversation takes
  one message at a time, so ids follow the order in which messages become
  visible, and a screen that asks for "everything after the last id I show"
  never misses one that was written earlier and committed later. In the room,
  `@Full Name` of people in the room are mentions (at most `MENTIONS_MAX` =
  10). Marks the author's own read position.
- **Bell** (`Notices::notify`, no activity entry, key `chat:{message}`):
  `chat_mention` to each person mentioned in the room; `chat_direct` to the
  other person of a private conversation only when they had read everything
  the author wrote before (so one notice per burst). Title and company name
  only, never the text.
- `seen($conversation, $user, $ids)`: the person has those messages on
  screen, so their notices about them (found by their keys) are read and, when
  still waiting for an email, are not emailed (the email is for people who are
  not looking).
- `remove(...)`: the author; in the room also CEOs and the Super Admin. The
  row stays without its text; its mentions are deleted, and the notices about
  it are read the same way (nobody is called to a message that is gone).
- `html($body)`: escaped text; only addresses under `APP_URL` become links.
- `when($at, $reader)`, `whenFull(...)`: the time in the reader's time zone
  (their choice on My profile, else `BRAINBANK_TIMEZONE`), as the weekly email.

## Unread counts

- `unread($user, $company, $except)`: one query, capped at `COUNT_MAX + 1`
  (99+), for the side menu on every page. Two `union all` parts: the room (by
  the unique `pair_key`, left join of the person's row: a person who never
  opened the room counts from its start) and the person's private
  conversations (from `chat_members`). Own and removed messages do not count;
  `last_message_id > last_read_id` skips conversations with nothing new before
  any message is read.
- `unreadIn(...)`: per conversation, for the Messages page.
- Read: opening the newest page of a conversation (up to the last message
  that page shows), and each check of an open screen that brought messages.
- Where it shows (`messages._count`): next to Messages in the side rail and
  the account menu, on its tab on phones, and, when the tab bar is full and
  Messages is in the account menu, on the account picture (phones only).
  Every one is a `[data-messages-unread]` element the script updates.

## The check of open screens

`GET /messages/{conversation}/news?after=ID&since=TIME&unread=N` (limiter
`messages-news`, 60 a minute per person, apart from `messages-send`, 30 a
minute):

- What it brings is marked as read only for the page's own script (the
  `X-Requested-With` header, which another site cannot send): the address
  opened as a link marks nothing.
- `204` when nothing came after `after`, nothing shown was removed since
  `since`, and the unread count of the other conversations is still `unread`.
- Else JSON: `last`, `since` (server time for the next check), `count`,
  `from` (names, for the screen reader line), `html` (the new messages,
  rendered by `messages._message`), `removed` (ids of shown messages removed
  since `since`, within the last `REMOVED_WINDOW` = 500 messages), `unread`,
  `unreadLabel`, `more` (more than `NEWS_MAX` = 50 came: the screen offers to
  load the page instead; nothing is marked read).

The script (`public/js/messages.js`): asks only while the page is visible, at
once when it becomes visible again; pauses after `IDLE_MINUTES` (30) without a
key press, a tap or a scroll, and starts again at the next one; backs off up
to a minute when the server cannot be reached; stops when the answer is not
JSON (the sign-in ended). It reads the rendered messages into a separate
document, where nothing can run, and moves them into the page (never one that
is shown already); keeps the form where it is when the reader was at the end;
tells screen readers through a polite live region; replaces removed messages;
and updates every `[data-messages-unread]` count in the navigation. Opened
without a place to go to, the page starts at its end, the form on screen.

The session has an absolute end (docs: `AccountGuard`), so an open screen
never keeps a sign-in alive past it.

## Screens

- `/messages`: the room line, the private conversations (latest
  `LIST_MAX` = 50 with messages), the colleague picker, and for CEOs and the
  Super Admin the switch with how many people have C2 and C3.
- `/messages/room`, `/messages/{conversation}`: newest `PAGE` (50) messages,
  oldest first, "Earlier messages" (`?before=`; no checking there), the form.

## Tests

`tests/Feature/MessagesTest.php` (9): off until switched on, and the log; who
is in the room, escaping and links; mentions and the bell (read once the
message is on screen); private messages for the two people only, one ring
until read, a closed conversation; unread counts, where they show, and what an
open screen is sent; removing, open screens hearing of it, and the bell going
quiet; limits, paging, the order of ids and constant queries; times in the
reader's time zone; the script policy.

### Browser check

The script itself is checked in a real browser, by hand (the test suite has
none): `tests/browser/messages.js` signs two people in and checks that a
message reaches the other's open screen within 15 seconds without a reload,
the half-written message, the unread counts, a removed message, pausing and
starting again, a server that cannot be reached, a sign-in that ended, the
page without scripts, and (with `axe-core` next to it) accessibility and
sideways scrolling at 1280, 390 and 320 px, light and dark.

    BRAIN_BANK_PRIVATE=/path/to/private php artisan migrate:fresh --force
    BRAIN_BANK_PRIVATE=/path/to/private php tests/browser/seed.php
    BRAIN_BANK_PRIVATE=/path/to/private php artisan serve --port=8123
    node tests/browser/messages.js http://127.0.0.1:8123

`seed.php` writes accounts with a known password. It refuses to run unless
`APP_ENV=local`, and in databases that already hold a company or an account. Run the check again after any change to `messages.js`, the
conversation page or the `/news` answer.
