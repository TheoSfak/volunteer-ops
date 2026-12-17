# Drone live video in the Action Room — design

Date: 2026-12-17
Status: approved by Theodore, ready for implementation planning

## 1. Scope

**In scope:** on-demand live video from a DJI Phantom 4 Advanced into the Action
Room, reusing the existing LiveKit infrastructure (`includes/livekit.php`,
`mission-live.php`, `mission-live-webhook.php`) that already carries live video
from a volunteer's phone. Also: a per-mission "drone pilot" / "drone assistant"
role on Action Room teams, with a badge next to the person's name wherever
names render.

**Explicitly out of scope** (may come back as separate specs later):
- Fleet/asset management (battery cycles, maintenance, pilot certification
  records) — this spec adds nothing to `vehicles.php`-style asset tracking.
- The DJI Mini 2 (no RTMP output in DJI Fly) — no capture-card/screen-mirror
  bridge is built now.
- Live GPS position of the drone on the map, or sector-coverage credit from a
  drone's flight path. Confirmed with Theodore: not needed. The system never
  learns, and never needs to know, whether the drone has physically taken off —
  it only reacts to video actually arriving, exactly as it already does for a
  volunteer's phone.
- Any gating of the pilot/assistant role by certification — anyone can be
  tagged, same trust level as team leader today.

**Forward-looking, cost nothing extra:** the design generalizes to a future
DJI Enterprise drone (DJI Pilot app) with zero new code — just one more row in
settings. DJI Pilot's native RTMP support is more official/stable than DJI GO
4's, so it should work at least as well.

## 2. The one accepted trade-off

A drone's video is **not mission-scoped** the way a phone's is today. Each
drone has one fixed LiveKit room for its whole lifetime (not one room per
mission), so its RTMP destination can be configured once in DJI GO 4 and never
touched again. Consequence: if two missions are open (`show_in_ops`) at the
same time, both Action Rooms show the same drone feed. Accepted as correct
(one physical drone is in one place at a time) rather than a bug to design
around.

## 3. Data model

### New table `drones`
Admin-managed registry, configured from `settings.php` next to the existing
LiveKit fields.

```sql
CREATE TABLE IF NOT EXISTS `drones` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,          -- e.g. "Phantom 4 Advanced"
    `model` VARCHAR(100) NULL,
    `livekit_ingress_id` VARCHAR(100) NULL,
    `livekit_rtmp_url` VARCHAR(255) NULL,  -- shown to the pilot, set once in DJI GO 4
    `livekit_stream_key` VARCHAR(255) NULL,-- LiveKit returns this only at creation time; must be stored
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` INT UNSIGNED NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

The drone's LiveKit room name is derived the same way mission rooms are:
`<siteKey>-drone-<id>` (reuses `livekit_site_key`, so two installs sharing one
LiveKit project still can't collide). No new column needed for it — compute it
the way `livekitRoomName()` does for missions.

### New table `drone_live_sessions`
Tracks request → live → ended for history/audit, mirroring
`mission_live_streams` but not FK'd to one mission (a drone can be "pinged" by
whichever mission is active; `requested_for_mission_id` is informational only).

```sql
CREATE TABLE IF NOT EXISTS `drone_live_sessions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `drone_id` INT UNSIGNED NOT NULL,
    `requested_for_mission_id` INT UNSIGNED NULL,
    `pilot_user_id` INT UNSIGNED NULL,     -- who was pinged, if anyone
    `order_id` INT UNSIGNED NULL,          -- ties into the existing mission_orders ack/fulfilled flow
    `status` ENUM('requested','live','ended') NOT NULL DEFAULT 'requested',
    `started_at` TIMESTAMP NULL,
    `ended_at` TIMESTAMP NULL,
    `end_reason` VARCHAR(30) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`drone_id`) REFERENCES `drones`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`requested_for_mission_id`) REFERENCES `missions`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`pilot_user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### `mission_teams`: two new nullable columns
Same shape as the existing `leader_id` — per-mission, re-picked every time a
team is formed, no standing profile property.

```sql
ALTER TABLE `mission_teams`
    ADD COLUMN `drone_pilot_id` INT UNSIGNED NULL AFTER `leader_id`,
    ADD COLUMN `drone_assistant_id` INT UNSIGNED NULL AFTER `drone_pilot_id`,
    ADD FOREIGN KEY (`drone_pilot_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    ADD FOREIGN KEY (`drone_assistant_id`) REFERENCES `users`(`id`) ON DELETE SET NULL;
```

## 4. Settings UI (`settings.php`)

Next to the existing LiveKit URL/key/secret fields, a small "Drones" list:
- Add a drone: name + optional model note. On save, calls a new
  `livekitCreateIngress()` (RTMP input, bound to `<siteKey>-drone-<id>`) and
  stores the returned `ingressId` / `url` / `streamKey`.
- Each row shows its RTMP URL and stream key with copy buttons and one line of
  instruction: *"Βάλε αυτό ΜΙΑ φορά στο DJI GO 4 → Live Broadcast → Custom
  RTMP. Δεν το ξαναλλάζεις ανά αποστολή."*
- "Νέο κλειδί" button: deletes the old ingress, creates a new one (only if the
  key ever leaks or the drone is re-provisioned — not routine).
- Deactivate (soft): `is_active = 0`, hides it from the request picker without
  losing history.

`includes/livekit.php` gets two new functions, following the exact pattern
`livekitTestConnection()` / `livekitRemoveParticipant()` already use (build a
short-lived admin JWT, POST to the Twirp endpoint):

```php
function livekitCreateIngress(string $roomName, string $identity, string $name): ?array
// POST /twirp/livekit.IngressService/CreateIngress, input_type RTMP_INPUT
// returns ['ingressId' => ..., 'url' => ..., 'streamKey' => ...] or null

function livekitDeleteIngress(string $ingressId): bool
// POST /twirp/livekit.IngressService/DeleteIngress
```

Implementation note to verify against current LiveKit docs during the plan: the
admin JWT's video grant for Ingress management (likely `ingressAdmin: true`,
mirroring `roomAdmin: true` used for `RemoveParticipant`) — confirm the exact
grant name against LiveKit's server SDK/API reference before relying on it,
the same way `livekitTestConnection()` already proves the LiveKit credentials
actually work before anyone depends on them live.

## 5. Request / notify flow

The existing "Ζήτα βίντεο" card in the Action Room gains a drone option
(only shown when at least one active drone exists):

- Command picks a drone. The pilot field **pre-filters to whoever holds
  `drone_pilot_id` on any team of the current mission** (the filtering
  Theodore asked for); if no team has a pilot tagged yet, it falls back to the
  normal full list of approved active participants, same eligibility rule
  `mission-live.php` already enforces for phone requests.
- Creates a `mission_orders` row exactly like the phone flow does (reuses the
  same order/push/ack machinery), and a `drone_live_sessions` row with
  `status = 'requested'`, closing any prior non-ended session for that same
  drone first (mirrors the "only one live session" rule `war-room.php:331-346`
  already applies to phone requests).
- The pilot is pushed a notification naming the drone and the mission. There
  is nothing for them to tap that starts anything — the physical action (fly,
  open DJI GO 4, toggle Live Broadcast) happens entirely outside the app. No
  "accept" step exists for a drone row; the request simply sits as pending
  until video actually arrives (handled by the webhook, §6) or it times out
  unanswered, same as an unanswered phone request does today.

## 6. Automatic live detection (the answer to "how do we know it took off")

We don't track takeoff. `mission-live-webhook.php` is extended to recognize
drone rooms (`<siteKey>-drone-(\d+)`) alongside mission rooms:

- **`track_published`** (video track, on the drone's room): if a
  `drone_live_sessions` row is `requested` for this drone, flip it to `live`,
  set `started_at`. If none is `requested` (pilot started the feed without
  being asked — judgment call in the field), create a `live` row anyway with
  no `pilot_user_id`/`order_id`. The feed is never hidden just because the
  request step didn't happen, consistent with how the rest of this codebase
  treats field-truth (e.g. the mass-casualty triage comment: an assessment
  made before a step was toggled is still accepted).
  Going live also marks the tied order (if any) acknowledged + fulfilled in
  the same stroke — the live picture *is* the response, same reasoning
  `mission-live.php` already applies.
- **`participant_left` / `track_unpublished` / `room_finished`** (drone room):
  close the matching open `drone_live_sessions` row (`status = 'ended'`),
  same shape as `endStreamByIdentity()` today.

## 7. Auto-appearing window in the Action Room

No frontend rendering changes. The existing poll (`pollWarRoomData` →
`data.liveStreams` → `renderLiveStreams()`) gets one extra synthetic row per
drone currently `live`, injected server-side by
`loadActiveLiveStreamsForMission()` (or a thin wrapper around it) whenever the
mission is open and shown in ops — regardless of which mission actually
triggered the request (§2's accepted trade-off). The synthetic row carries a
`is_drone: true` / `drone_id` flag so the client can show the 🚁 icon and route
its "watch" click differently:

- `mission-live.php`'s `viewer_token` action gains a `drone_id` param: when
  present (command staff only, same permission check as today), it issues a
  LiveKit viewer token for the **drone's own fixed room**, not the mission's
  room.
- The `stop` action gains the same branch: command's stop button calls
  `livekitRemoveParticipant()` against the drone's room (unchanged function),
  which disconnects the RTMP publish — DJI GO 4 will show a dropped
  connection on the controller. The Ingress itself is never deleted on stop;
  it's meant to be permanent. Only the explicit "Νέο κλειδί" settings action
  deletes/recreates it.

## 8. Drone pilot / assistant role and badge (per mission, like the team leader ⭐)

- `mission_teams.drone_pilot_id` / `drone_assistant_id`, set from the same
  team create/edit form that already has the leader picker — two more
  optional dropdowns, defaulting to empty.
- A new mission-scoped helper, structurally mirroring `k9Handlers()` /
  `teamCaptains()` but scoped to the current mission instead of the whole org
  (because this is a per-mission role, not a standing profile property):

  ```php
  function missionDroneRoles(int $missionId): array // [userId => 'pilot'|'assistant']
  function dronePilotBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string
  function droneAssistantBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string
  ```

  Appended at the same call sites `k9BadgeHtml()`/`captainBadgeHtml()` already
  appear at (participants list, team rosters, map marker labels, chat, SOS,
  shortage, incidents, voice messages) — so the pilot is recognizable
  everywhere a name shows, not just the team panel.
- Icon: Bootstrap Icons has no drone glyph (same gap K9 hit, solved there with
  🐕). Proposed: 🚁 for the pilot, 🧰 for the assistant, so the two badges are
  visually distinct even in compact mode (glyph-only, no text). Easy to change
  during implementation if a better pair turns up.
- The drone-live-video request's pilot pre-filter (§5) reads straight off
  `mission_teams.drone_pilot_id` for the current mission — no separate
  storage.

## 9. What happens to an in-flight request if nobody ever starts the feed

Unchanged from today's phone behaviour: `expireStaleLiveStreams()`-style
timeout logic applies the same way to `drone_live_sessions` rows stuck at
`requested` — closed automatically rather than left looking pending forever.
