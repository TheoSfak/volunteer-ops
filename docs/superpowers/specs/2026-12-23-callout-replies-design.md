# Call-out with replies (Άμεση Κινητοποίηση)

Date: 2026-12-23. Status: design approved, awaiting review of this document.

## Problem

`mobilization.php` sends a free-text call-out over Telegram and records only
whether it was delivered. The admin does not learn who is coming.

## Goal

Every active internal volunteer gets the call-out and can answer with one tap.
The admin sees the answers as they arrive.

## Decisions

| Question | Decision |
|---|---|
| Who can answer | Telegram users with buttons; everyone else through the app |
| Volunteers without Telegram | In-app notification, web push and email, each with an answer link |
| Link to a mission | None |
| Answer page | No login; personal unguessable link |
| Answers | `yes` Έρχομαι, `later` Έρχομαι σε 1 ώρα, `no` Δεν μπορώ |
| Changing an answer | Allowed while the call-out is open |
| Closing | Manual button, or automatically 24 hours after sending |
| Who sends and sees answers | System admin only, as today |
| Language | Greek, like the existing page |

Known limit: the Android app receives alerts only while a volunteer is on an
active shift, so off duty these volunteers rely on email.

Accepted risk: anyone a volunteer forwards their link to can answer for them.

## Audience

`is_active = 1 AND deleted_at IS NULL AND is_external = 0`. Guests, partner
teams and mission visitors stay excluded.

## Data (migration 239)

`mobilization_broadcast_recipients`, one row per volunteer per call-out:

- `channel` ENUM('telegram','email') NULL
- `token` CHAR(48) NULL, unique
- `answer` ENUM('yes','later','no') NULL
- `answered_at` DATETIME NULL
- `status` gains `pending`

`mobilization_broadcasts`: `closed_at` DATETIME NULL, `closed_by` INT UNSIGNED NULL.

A call-out is open when `closed_at IS NULL` and it is less than 24 hours old.
Older rows have no token and show as closed with no answers.
`sql/schema.sql` and `tests/fixtures/schema-structure.sql` change with the migration.

## Sending

1. Create the broadcast, then one `pending` row with a token per volunteer.
   Rows exist before anything is sent, because buttons and links refer to them.
2. Make sure Telegram delivers button presses (see below).
3. Send Telegram messages first, with three inline buttons.
4. Then, for volunteers without Telegram and for Telegram sends that failed:
   in-app notification and push through `sendNotification()` with no
   notification code (so it cannot be switched off), with the answer link as
   `url`; then email with the same link.
5. Set each row to `delivered` or `failed`. For email rows this reflects the
   email only; push has no delivery receipt. Failed rows show the phone number
   so the admin can call.

If Telegram is not configured, everyone goes through step 4. The send button no
longer depends on anyone having linked Telegram.

A volunteer's Telegram link is cleared only on 403, or on 400 "chat not found".
Today any 400 clears it, and with buttons a malformed request would unlink
every volunteer.

## Telegram button presses

`registerTelegramWebhook()` asks only for `message` updates. It will ask for
`message` and `callback_query`, and on success store the setting
`telegram_webhook_updates`. Before sending, if that setting is missing or old,
register again. If registration fails, send the Telegram message with the
answer link in the text instead of buttons, and warn the admin.

Button data is `mob:<recipient_id>:<answer>`. `telegram-webhook.php` saves the
answer only if the pressing chat is that recipient's `telegram_chat_id` and the
call-out is open, then calls `answerCallbackQuery` with a short confirmation,
or «Η κινητοποίηση έχει κλείσει». It keeps returning 200 and logging each call.

## Answer page: `mobilization-answer.php?t=<token>`

Public. Shows the message, the volunteer's name, the current answer and three
buttons. Opening the page changes nothing (mail scanners open links); only a
button's POST saves. An unknown token shows a plain "invalid link" page. A
closed call-out shows the answer without buttons.

## Admin page

- Send confirmation states how many go by Telegram and how many by email.
- After sending, the admin lands on the call-out's own view,
  `mobilization.php?id=N`.
- That view shows counts for coming, in 1 hour, can't and no answer, and each
  name with phone, channel, delivery status and answer time. It refreshes every
  15 seconds while the call-out is open.
- **Υπενθύμιση** sends again, over the same channels, to those with no answer.
- **Κλείσιμο** closes the call-out.
- The history table shows the answer counts and links to the view.

## Code layout

Recording an answer, the open/closed rule and the recipient list live in
`includes/functions-mobilization.php`, so the webhook, the answer page and the
tests share one implementation.

## Tests

- An answer is saved, can be changed, and is refused after closing or 24 hours.
- A button press from a chat other than the recipient's is refused.
- Opening the answer page saves nothing; an unknown token saves nothing.
- Telegram unlinking happens only for the two errors above.
- Migration 239 runs and the schema fixture matches.

## Not included

Mission link, admin-defined answer options, push for the off-duty Android app,
English version, background queue for email.

With many volunteers, sending email is slow. Telegram goes first and the script
keeps running if the browser is closed, as today.
