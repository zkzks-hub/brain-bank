# Messages: the room and private messages (S13)

System plan 14.3 (public room and private messages) and B12, switches C2 and
C3. Built in two parts:

1. **The room, private messages, unread counts, the check of open screens,
   the company switch** (built).
2. **How long messages are kept, adding a message to the knowledge** (built;
   "Part 2" below).

Help page: `docs/help/messages.md`. Rules: `App\Chat\Messages`. Screens:
`App\Http\Controllers\MessagesController`, `resources/views/messages/`.

## Decisions

- **Off by default.** A company has no Messages until one of its CEOs or the
  Super Admin switches them on (`Setting` key `chat.on.{tenant}`, logged as
  `chat.switched`). Off hides everything and keeps the rows (for as long as
  the company keeps messages, part 2).
- **Who.** The room: the Super Admin inside the company, CEOs, C2. Private
  messages: CEOs and C3, with each other. No department starts with C2 or C3:
  the CEO gives them in People.
- **Privacy.** Only the two people of a private conversation open it. Not a
  CEO, not the Super Admin: there is no path, as for Ask conversations
  (docs/ASK.md). The Super Admin has no private messages.
- **The log never holds message text**, and sending is not logged at all (who
  wrote to whom is not in the log). Logged: the switch, a room message
  removed by someone other than its author (`chat.message_removed`, with the
  author's name), and in part 2 the period (`chat.kept_changed`), how many
  messages a night's clean-up deleted (`chat.messages_deleted`) and a message
  added to the knowledge by its author (`chat.message_added`). Area
  **Messages** (`chat.`).
- **Nothing reaches the knowledge by itself.** The banner on every
  conversation says so. The author of a message can add it through Add
  (part 2).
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
  removed), `removed_at`, `removed_by`, `addition_id` (the Add text made from
  it, part 2). Indexes `(tenant_id, conversation_id, id)` and
  `(tenant_id, created_at)` (the nightly deletion, part 2).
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
  any message is read. The private part is written with `straight_join`, so
  the database always starts from the person's own conversations: left to
  choose, it started from all the company's once there were many (measured
  on 220,000 messages and 20,300 conversations: 38 ms a page against 0.6 ms).
- `unreadIn(...)`: per conversation, for the Messages page, in two
  statements: how far the person read each conversation that has something
  new, then at most `COUNT_MAX + 1` messages of each from there. A person who
  never opened a room of 200,000 messages reads 100 of them, not all (0.2 ms
  against 330 ms).
- Read: opening the newest page of a conversation (up to the last message
  that page shows), and each check of an open screen that brought messages.
- Where it shows (`messages._count`): next to Messages in the side rail and
  the account menu, on its tab on phones, and, when the tab bar is full and
  Messages is in the account menu, on the account picture (phones only).
  Every one is a `[data-messages-unread]` element the script updates.

## The check of open screens

`GET /messages/{conversation}/news?after=ID&since=TIME&unread=N`:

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

### The check never writes the session

`App\Http\Middleware\StartSession` takes the place of Laravel's session
middleware in the `web` and `api` groups (`bootstrap/app.php`). It is the
same, except that the routes in `READ_ONLY_ROUTES` (`messages.news`) read the
session and do not save it.

Why: Laravel saves the whole session at the end of every request, and with
it uses up what is kept for one request only: the error of a form, what was
typed into it, the line that says what was saved. A check that lands between
a form and the page that follows it took those away (reproduced over HTTP:
the error and the typed text were gone; by chance about one refused form in
a hundred while a conversation is open, more on a slow connection, and the
conversation's own form is one of them). A check that started before the
form also wrote its older copy of the session over the newer one.

What follows from it:

- **A check is not use.** The idle time of a session (`SESSION_LIFETIME`)
  runs on while a page only checks; sending a message or opening a page is
  use. With the 14 days of the setup guide nobody notices; with 120, reading
  one conversation for two hours without doing anything else ends the
  session. The end of a session after 12 hours or 14 days is `AccountGuard`'s
  as before, so an open screen never keeps a sign-in alive.
- **A check signs nobody in.** `TrustedBrowserSignIn` leaves these routes
  out: the sign-in would not be saved, and the key of the browser would
  change at every check. A guest's check is answered 401, the page says that
  the sign-in ended, and loading it again signs the trusted browser in.
- **Signing out does not wait for the save.** A session that ended is
  deleted from storage at once (`invalidate`), on a check too.
- Nothing a check puts into the session is kept: do not make it remember
  anything there.

### No limiter, and what one check costs

Sending and removing have the limiter `messages-send` (30 a minute per
person). The check has none. On the database cache, as on the server,
Laravel's limiter costs 10 statements a request, 3 of them writes (one in a
transaction, on a locked row), next to the 12 reads of the check itself. The
script asks one check at a time, at most every 5 seconds a screen, and the
pages around it cost more than a check (the room about 22 statements, the
dashboard about 20), with no limiter either.

Measured on MariaDB with database sessions and the database cache, a check
that brings nothing is 12 statements, all of them reads: 5 that every
signed-in request makes (the session, the account, the two-step rule, the
person's companies, the contract), 4 for who may read (the conversation, the
switch, the membership, its department) and 3 for what is new (the messages,
the removals, the unread count). As first built it was 23 statements with 4
writes: the limiter, and the session saved at every check. A hundred open
screens are about 500 checks a minute. (Laravel clears expired sessions on 2
requests in 100, by chance, and a check can be one of them: that statement
is the framework's, as on every request.)

## Screens

- `/messages`: the room line, the private conversations (latest
  `LIST_MAX` = 50 with messages), the colleague picker, and for CEOs and the
  Super Admin the switch with how many people have C2 and C3.
- `/messages/room`, `/messages/{conversation}`: newest `PAGE` (50) messages,
  oldest first, "Earlier messages" (`?before=`; no checking there), the form.
- Part 2: the days messages are kept in the settings of `/messages`, and
  `/messages/{conversation}/add/{message}` (the family of a message that goes
  into the knowledge).

## Part 2: how long messages are kept, and adding a message to the knowledge

### How long messages are kept

System plan 14.3: "Messages are company records with a retention period set
in Settings"; the acceptance of S13: "follow the retention rule".

- **The period**: days per company, `Setting` key `chat.keep.{tenant}`,
  `KEEP_DAYS` = 365 at the start, 30 at least, 3,650 at most. For the room
  and private messages alike. `keepDays($company)`: only a whole number from
  the least on counts as a choice (the form writes nothing else). A setting
  that holds anything else, written by hand, is read as the 365 days of the
  start (a number above the most as the most), never as the shortest period:
  deleting is final.
- **Who sets it**: the people who switch Messages on (`canSwitch`), in the
  same form (`POST /messages/setting`, field `days`; without the field the
  period stays). `keep(...)` logs `chat.kept_changed` with before and after.
- **A shorter period deletes, so the screen asks first**: when `days` is less
  than the period and `olderThan($company, $days)` finds messages, the form
  comes back with how many and a checkbox `sure` whose value is that number
  of days. Nothing is saved until `sure` equals `days`, so a yes given for
  one number never covers another.
- **The moment** (`keptSince`): the start of the day, that many days ago, in
  Brain Bank's time zone (`BRAINBANK_TIMEZONE`), so it moves once a day (also
  across a change of the clocks).
- **Deleting** (`prune()`, hourly with `App\Support\Cleanup`, key `messages`
  of its result): per company with messages, rows of `chat_messages` with
  `created_at` before that moment, by the `(tenant_id, created_at)` index, in
  batches of 2,000 and at most 25 batches a run (the rest goes in the next
  hour). With them: their `chat_mentions`; the bell's unread notices about
  them are read and not emailed (found by company, kind and time: a notice is
  written with its message); a conversation whose last message is gone gets
  `last_message_id` null, so it leaves the list (the pair can start it
  again). Removed messages (rows without text) go the same way.
- **When a statement fails** (a busy table): the delete is tried three times
  when the database asks for it again; any other failure is reported (the
  alert email of the server) and ends that company's turn. What was deleted
  before it is still written in the log, the other companies go on, and the
  next run takes up the rest.
- Because the moment moves once a day, the first run after midnight does the
  work and writes **one line in the company's log** (`chat.messages_deleted`,
  actor system: `deleted` = how many, `older_than` = the period), and the
  other runs of the day find nothing. Never the text.
- Off does not stop it: hidden messages still follow the period.
- Read positions (`chat_members.last_read_id`) stay: ids only grow, so the
  unread counts stay right.
- A deleted message's Add text stays: it is knowledge, with its own copy.
- An open screen keeps showing a deleted message until its next load (the
  check tells of removed messages, and these rows are gone).
- Shown: on the Messages page and at the top of every conversation
  ("Messages are kept for 365 days, then deleted.").

### Adding a message to the knowledge

System plan 14.3: "A message can be turned into a statement, which then goes
through review." It reuses the review app's Add (docs/KNOWLEDGE.md "Review
app, part 2"), as a comment in a discussion does (docs/WORK.md "Part 3").

- **Who** (`canAddAsKnowledge`): the message's author, with R2
  (`Adding::canAdd`), once, and not a removed message. Nobody adds someone
  else's message: what is added carries the name of the person who knows it.
- **The button** "Add to the knowledge" is on the author's own messages (the
  page and the `/news` answer render the same `messages._message`; the
  controller passes `canAdd` once).
- **The family**: a message has none, so `GET /messages/{conversation}/add/{message}`
  (`messages.add`) lists the company's families that have products.
  `?family=ID` goes on to `review.add` with `message=ID`; with one family it
  goes on at once. "Not found" for anyone but the author, a message of
  another conversation, a removed or already added message.
- **The Add form** (`Review\AddController`): `Messages::forAdding` gives the
  message (the author's, in a conversation they still open), its text fills
  the form and a hidden `message` field goes with it. After `Adding::create`,
  `addedAsKnowledge` sets `chat_messages.addition_id` (once) and logs
  `chat.message_added` (the person and that it happened, never the text or
  the conversation).
- **Shown**: "Added to the knowledge" on the message for everyone who reads
  the conversation, "See your text" for the author. Open screens see it at
  their next load (the check brings new and removed messages only).
- The page's script takes the buttons (`data-actions`) and that mark
  (`data-with-text`) away with the text when a message is removed.

## Tests

`tests/Feature/MessagesTest.php` (14; the last 4 are part 2: the nightly
deletion by each company's period, its line in the log and the batches; a
statement of the clean-up that fails; the setting, its limits, a setting
that is no number, the question before a shorter period deletes; adding a
message to the knowledge through Add, for its author only, once, and the Add
form coming back with an error). Part 1 (10): off until switched on, and the log; who
is in the room, escaping and links; mentions and the bell (read once the
message is on screen); private messages for the two people only, one ring
until read, a closed conversation; unread counts, where they show, and what an
open screen is sent; removing, open screens hearing of it, and the bell going
quiet; limits, paging, the order of ids and constant queries; the check and
the session (with sessions in the database and every request starting from
what is stored, as on the server: a form keeps its error, its text and its
"saved" line across checks, a check writes nothing, is not use, and an ended
session is signed out by a check too); times in the reader's time zone; the
script policy. `tests/Feature/TrustedBrowsersTest.php`: a check signs no
trusted browser in.

### Browser check

The script itself is checked in a real browser, by hand (the test suite has
none): `tests/browser/messages.js` signs two people in and checks that a
message reaches the other's open screen within 15 seconds without a reload,
the half-written message, the unread counts, a removed message (its buttons
go with it), pausing and starting again, a server that cannot be reached, a
sign-in that ended, the page without scripts, the family chooser and the
settings with the question before a shorter period deletes, and (with
`axe-core` next to it) accessibility and sideways scrolling at 1280, 390 and
320 px, light and dark.

    BRAIN_BANK_PRIVATE=/path/to/private php artisan db:wipe --database=public --force
    BRAIN_BANK_PRIVATE=/path/to/private php artisan migrate:fresh --force
    BRAIN_BANK_PRIVATE=/path/to/private php tests/browser/seed.php
    BRAIN_BANK_PRIVATE=/path/to/private php artisan serve --port=8123
    node tests/browser/messages.js http://127.0.0.1:8123

`migrate:fresh` empties the core database only, hence the first line for the
public one. `seed.php` writes accounts with a known password. It refuses to
run unless `APP_ENV=local`, and in databases that already hold a company or
an account, and it ends with an error when a step fails. Run the check again
after any change to `messages.js`, the conversation page, the `/news` answer
or the Add form.
