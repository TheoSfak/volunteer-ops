# Changelog

All notable changes to VolunteerOps.

### v3.561.0 - 2026-12-23 (Latest)
- «Αποτύπωμα» now comes and goes with the holidays: volunteers see it from 1 December to 7 January, every year, with that year's numbers. It no longer needs to be switched off by hand, and the public links close with it.
- The video's year turns over by itself, and so do its wishes.
- The dashboard wishes «Καλές γιορτές και καλή χρονιά» with the coming year under the large logo, while the decorations are on, from 1 December to 7 January. It replaces the small wish of the snowy theme and shows with every theme.

### v3.560.0 - 2026-12-23
- Feature: «Αποτύπωμα 2026», a video with music for every rescuer: their hours, missions, nights and trainings, the team's totals, a thank you and wishes for 2027, with the team's own photos. It appears as a popup after login and as a card on the dashboard. Trainees, external guests and mission visitors do not get it.
- It can be shared to Facebook, WhatsApp, Viber or any app on the phone. The volunteer makes a public link themselves and can delete it. The public copy carries no GPS tracks and only rough places.
- It is off until an administrator switches it on in «Ρυθμίσεις» → «Αποτύπωμα 2026», which also has a preview and a switch that stops all public links.

### v3.559.0 - 2026-12-23
- A damaged or missing item on return no longer puts the vehicle into maintenance. The vehicle stays available, and a maintenance job is opened by hand when one is needed. Vehicles already in maintenance stay there until their job is closed.
- Feature: «Παραλαβή» lists what the last return reported damaged or missing, with the notes, and fills those rows in. «Επιστροφή» starts from what was recorded at pickup, so an item stays reported until it is marked «Εντάξει».
- The vehicle's «Ημερολόγιο Οχήματος» shows the note next to each damaged or missing item.

### v3.558.0 - 2026-12-23
- Feature: newsletters can be deleted, including sent ones, one at a time or several together. Their send log and statistics go with them; unsubscribe links in emails already delivered keep working.
- A newsletter that is still being sent cannot be deleted.
- Fix: on a phone, the buttons of a draft newsletter stay inside its card.

### v3.557.0 - 2026-12-23
- Feature: «Άμεση Κινητοποίηση» now asks for an answer. Volunteers tap Έρχομαι, Έρχομαι σε 1 ώρα or Δεν μπορώ, and the page shows the counts, names and phone numbers as answers arrive, with a reminder button for those who have not answered.
- It now reaches every active volunteer: Telegram with buttons, and notification plus email for those without Telegram.
- A Telegram link is now removed only when the bot is blocked or the chat no longer exists.

### v3.556.0 - 2026-12-23
- Feature: a Christmas picture behind the large logo, picked in Settings → «Γιορτινός Στολισμός»: warm lights, a snowy forest or a village at night. It starts as «Καμία εικόνα» and follows the same season, excluded screens and per-device switch as the other decorations.

### v3.555.0 - 2026-12-23
- Feature: holiday decorations, in three looks an admin picks in Settings → «Γιορτινός Στολισμός»: garlands with Santa looking out on the dashboard once per login, a string of lights, or a snowy red-and-green Christmas. By default it shows from 1 December to 7 January and can be set to always on or off.
- Each person can switch it off on their own device from the user menu. It never shows in the Action Room, on the operational maps or on tests, takes no taps, and holds still when the device asks for less motion.
- The Android apps show it too, with no new APK.

### v3.554.1 - 2026-12-23
- Android: new APKs with the Back handling. ΕΠΙΔΡΑΣΙΣ 1.1.26 (versionCode 29) and Εθελοντές Σε Δράση 1.0.27 (versionCode 28), signed with the existing keys, so they update over the old install.

### v3.554.0 - 2026-12-22
- Feature: in a browser, Back asks «Θέλετε να βγείτε;» before it takes you out of the app, and always in the Action Room.
- Feature: a mission visitor who left by mistake gets straight back into the Action Room, without the QR code or phone number, while the mission is open. Signing out now asks first.
- Android: the same Back handling is in the source of both apps; it needs new APKs (docs/handover-apk-back-button.md).

### v3.553.0 - 2026-12-22
- Change: one sector card for command. It shows «Σχεδίασε τομέα» and the sectors with how much of each was searched; a sector's actions are under «Ενέργειες» and everything else under «Περισσότερα». The day filter appears from the second day of a search.
- Removed: «Φόρτωση γκρεμών και νερού». The search rings no longer count cliffs and water from OpenStreetMap; impassable ground is what you mark or a team reports, and the restricted areas. The map's OpenStreetMap layer is unchanged.

### v3.552.2 - 2026-12-22
- Fix: a volunteer whose team had a sector got an empty «Οι Τομείς μου» and the rest of the page's loading stopped (since v3.552.0).

### v3.552.1 - 2026-12-22
- Fix: in the dark console looks the sector drawing box had faint text on white and «Αποθήκευση» reached outside it.
- Fix: the purple «χωρίς GPS» text is readable on dark backgrounds.

### v3.552.0 - 2026-12-22
- Feature: a search that runs over days can be read by «Σήμερα», «Χθες» or «Όλες» (the day changes at 06:00): ring figures, team coverage and heat layer.
- Feature: «Ψάχτηκε χωρίς GPS» marks a whole sector or a drawn shape, in its own colour and figure.
- Feature: «Συνέχεια αύριο» frees a half-searched sector's team and keeps it flagged until it is completed.
- Feature: «Σύνοψη ημέρας», a printable page with map, rings, sectors, impassable ground and team notes.
- Database: migration 238 adds one table and two columns; it runs on the first page load.

### v3.551.0 - 2026-12-22
- Feature: «Δεν περνιέται εδώ» on the sector screen. A team reports impassable ground (point, radius, reason, photo), also with no signal.
- Feature: the coordinator approves or rejects each report; only approved ones are counted out of the search rings.
- Database: migration 237 adds columns to one table; it runs on the first page load.

### v3.550.0 - 2026-12-22
- Feature: ground per search ring. The coordinator reads total, impassable, searched and left in στρέμματα, with a rough number of team hours, and the same line under each sector.
- Feature: «Σημάδεψε άβατο» marks ground that cannot be walked (cliff, fence, vegetation, water). It is counted out and listed for drone or binoculars. Restricted areas and the cliffs and water of OpenStreetMap count too.
- Database: migration 236 adds one table; it runs on the first page load.

### v3.549.0 - 2026-12-22
- Feature: «Σχεδίασε τομέα» draws a sector straight on the live map, from the sectors card or the map menu. Points snap to roads, paths, streams and neighbouring sectors.
- Feature: hasty search. Draw a route along a path or stream and give it to a team; they see the line, where it starts, how much is left and whether they have strayed from it.
- New setting: hasty search speed (3 km/h), for the time estimate.
- Database: migration 235 adds two columns; it runs on the first page load.

### v3.548.0 - 2026-12-22
- Feature: a sweeping team now sees its sector cut into lanes, as wide as the team in line. The sector screen shows the outline, the lanes, where you are, the ground not yet covered and what to do in plain words, with "I found a clue" and "Finish sector". Finishing asks what was found, whether the spacing was kept and what was left out. The coordinator sees the lanes before sending, can turn them, and reads GPS coverage and the team's note in the sector list.

### v3.547.0 - 2026-12-22
- Feature: a search sector is now given to a team in one window that says how to search it. Sweep (with the gap between searchers chosen by visibility, and a time estimate) or village (walk the streets, check yards and sheds). The team gets that instruction with the notification and on its sector card, and Verified Coverage measures a village sector as a town. Large sectors raise a warning. The map menu gains "Lookout post here". Spacing, speed and the warning size are settings.

### v3.546.0 - 2026-12-22
- Change: the missing-person search rings are now information only. They are drawn faint and dashed and their popup gives the percentage and distance. The five ring actions (send team, perimeter route, interior sweep, divide into sectors, auto-assign) are gone: their routes put up to 30 numbered points on the map and their radial legs left kilometres of ground between them. Work is given out as sectors, routes and dispatches. Data created from rings earlier stays and "Reset search zones" still clears it.

### v3.545.11 - 2026-12-22
- Fix: volunteers approved or rejected from the Participations page (single or bulk) never received an email — that page only created in-app/push notifications and never called `sendNotificationEmail()`. It now sends the same `participation_approved` (with calendar link) / `participation_rejected` emails as the shift page; per-user and global opt-outs still apply, and a mail failure never blocks the decision.

### v3.545.10 - 2026-12-22
- Security fix: the chunked AJAX backup endpoint's CSRF check used a manual `empty()`/`hash_equals()` pattern instead of the project's standard `isValidCsrfToken()` helper. A malformed token (`csrf_token[]=x`) crashed it with an uncaught `TypeError` instead of returning the intended 403 — missed by the earlier sitewide CSRF sweep because this file assigned tokens to local variables first. Now uses the same helper as every other endpoint.

### v3.545.9 - 2026-12-22
- Fix: media streaming (voice messages, photos, highlight videos) mishandled RFC 7233 suffix-length Range requests (`bytes=-500`, meaning "the last 500 bytes") — serving the first 501 bytes of the file instead of the actual last 500. Affected `mission-voice-play.php`, `mission-photo-view.php` and `mission-highlight-video-view.php` whenever a player seeks near the end of a clip.

### v3.545.8 - 2026-12-22
- Security fix: bulk CSV volunteer import generated each new volunteer's initial account password with `rand()`/`uniqid()`/`md5` — non-cryptographic, timestamp-influenced, and truncated to ~40 bits — instead of the `random_bytes()` CSPRNG already used for every other generated secret in the codebase. Now uses a proper 64-bit random value.

### v3.545.7 - 2026-12-21
- Fix: training material downloads now trust the real bytes of the uploaded file, not the DB-stored (and previously unvalidated) MIME type — closes a validate-X-store-Y gap where the upload path checked the file's real contents via `finfo` but stored the browser-supplied `Content-Type` instead; the download endpoint also picks up the hardening its sibling `volunteer-doc-download.php` already had (`X-Content-Type-Options: nosniff`, output-buffer clearing before `readfile()`, and a `Content-Length`/filename extension derived from the real file rather than DB columns that can drift from it).

### v3.545.6 - 2026-12-21
- Feature: added a "Επιλογή όλων" / "Αποεπιλογή όλων" toggle to the newsletter recipient filter, so targeting every role at once is a single explicit click again — restoring the convenience the fail-closed fix in v3.545.2 removed, without reintroducing the silent "nothing checked means everyone" behavior.

### v3.545.5 - 2026-12-21
- Fix: the same `intval()`-on-a-tampered-array footgun fixed in earlier rounds (a crafted nested request field silently targeting row ID 1 instead of being rejected) closed in the last 7 remaining spots — team equipment, mission teams, war room volunteer targeting, the municipality report's mission-type filter, and the training case library's export.

### v3.545.4 - 2026-12-21
- Security fix: the CSRF empty-token bypass closed in v3.545.3 for the shared `verifyCsrf()` check was still wide open on 49 standalone AJAX/API endpoints that never call it — mission chat, SOS, mobile token issuance, dispatch/order tracking, war room live updates, OSM/map tooling and more each had their own copy-pasted, unpatched version of the same check. All 49 now use the same fixed logic.

### v3.545.3 - 2026-12-21
- Security fix: closed a CSRF bypass in the shared `verifyCsrf()` check used across ~115 pages — a session that never received a CSRF token (a state-changing request landing cold, before any page in that session rendered a form) would accept a forged request with an empty `csrf_token`. Two individual pages had already found and fixed this for themselves; it's now fixed once, for all of them, in the shared check itself.

### v3.545.2 - 2026-12-21
- Fix: creating a certificate recipient list, syncing shift vehicles, or filtering newsletter recipients by role could fail with a server error (or, worse, silently target the wrong row) if the request was shaped unexpectedly — same fail-closed input validation as v3.545.1's dashboard fix, now applied to three more actions
- Fix: a newsletter with no roles checked and a department selected now blocks sending (same as no roles + no department) instead of silently emailing everyone in that department; the recipient-count label no longer falsely claims "Everyone" when nobody would actually be emailed

### v3.545.1 - 2026-12-21
- Fix: selecting "Ανά Ρόλο/Τύπο/Θέση" for mission-open notifications with no boxes checked silently emailed every active user instead of nobody; it now blocks the send and shows a warning, with an inline check that catches the mistake before the form even submits
- Security fix: closed a server-side request forgery in the Google Maps link resolver (api-resolve-maps.php) — the host check was a regex prefix match bypassable via a suffixed domain (e.g. `maps.google.com.evil.com`), and blindly followed redirects with no revalidation of where they led
- Fix: dashboard bulk "mark overdue missions complete" crashed (server error) on a tampered request, and could silently target the wrong mission if the request was shaped as a nested list instead of a flat one

### v3.544.4 - 2026-12-18
- Fix: creating a new, non-recurring mission (Αποστολές → Νέα Αποστολή) always failed with a database error — the INSERT statement was missing one value placeholder, leaving it one short of its column list

### v3.544.3 - 2026-12-18
- Confirmed root cause: LiveKit Cloud rejected drone Ingress creation with "total ingress object limit exceeded" — past failures had left real Ingress objects on LiveKit's side with no local record to delete them by
- Add an admin "Καθαρισμός ορφανών Ingress" button (Settings → Ζωντανή Μετάδοση) that lists and deletes any Ingress on the LiveKit project not referenced by a local drone, recoverable from the app itself without the LiveKit Cloud dashboard

### v3.544.2 - 2026-12-17
- Fix: drone Ingress creation kept failing after v3.544.1 and silently leaked real LiveKit Ingress objects (consuming the project's concurrent-Ingress quota) — the code only recognised camelCase response fields (`ingressId`/`streamKey`); now accepts either casing and best-effort deletes an Ingress it fails to recognise
- Admin-only flash message now shows the real HTTP code/curl error/response body on an Ingress failure, instead of only a generic message

### v3.544.1 - 2026-12-17
- Fix: drone Ingress creation (Settings → Ζωντανή Μετάδοση) always failed against a real LiveKit Cloud project — the code called the wrong Twirp service name (`IngressService` instead of `Ingress`)

### v3.544.0 - 2026-12-17
- Add live video from the Phantom 4 Advanced drone in the Action Room (RTMP via DJI GO 4), with on-demand request to the pilot and auto-detection without tracking takeoff
- Add per-mission drone pilot and drone assistant team roles with badges in the Action Room and team edit

### v3.63.25 - 2026-04-28
- Harden attendance and hour counting across QR check-in, bulk attendance, and point reversal

### v3.63.24 - 2026-04-28
- Add AFM field to volunteer personal details, import, and export

### v3.63.23 - 2026-04-28
- Rename shelf inventory quantity labels to item number

### v3.63.22 - 2026-04-28
- Add seminar type dropdown to citizen registration, list, search, and CSV export

### v3.63.21 - 2026-04-28
- Keep bulk attendance no-shows as absent instead of showing them as QR check-ins

### v3.63.20 - 2026-04-28
- Make QR check-in count as attended participation in reports and history

### v3.63.19 - 2026-04-28
- Sort active mission lists by soonest upcoming start date first

### v3.63.18 - 2026-04-28
- Sort volunteers by the stored surname-first name format

### v3.63.17 - 2026-04-28
- Normalize newsletter default template selection across production sites

### v3.63.16 - 2026-04-28
- Sort volunteers and citizens alphabetically by surname

### v3.63.15 - 2026-04-28
- Sort active/available mission coverage lists newest date first

### v3.63.14 - 2026-04-28
- Add bulk dashboard workflow for overdue mission attendance, points, coverage, and completion

### v3.63.13 - 2026-04-28
- Fix newsletter template rendering so preview and sent email use the same email-safe design

### v3.63.12 - 2026-04-28
- Harden PWA caching, push CSRF, private upload access, and push runtime guards

### v3.53.7 — 2026-03-04
- Swap sidebar nav links & layout adjustments

### v3.53.x — 2026-03-04
- v3.53.6: Phone number display fixes
- v3.53.5: Mobile layout improvements
- v3.53.4: Swap sidebar elements
- v3.53.3: Restore previous navigation structure
- v3.53.2: Fix various UI issues
- v3.53.1: Fix sidebar/nav bugs
- v3.53.0: Shift management overhaul

### v3.52.x — 2026-03-03
- v3.52.9: Code cleanup round
- v3.52.8: Deep UI refactor
- v3.52.7: Health check improvements
- v3.52.6: Component completion pass
- v3.52.5: Deep feature review
- v3.52.4 / v3.52.3: Calendar improvements
- v3.52.2: UI beautification
- v3.52.1: ICS export fixes
- v3.52.0: FullCalendar integration overhaul

### v3.51.x — 2026-03-03
- v3.51.2: Email system improvements
- v3.51.0: Σύστημα notifications overhaul

### v3.50.x — 2026-03-02
- v3.50.2 / v3.50.1: Task management fixes
- v3.50.0: Εγχειρίδιο (manual/help) module

### v3.49.0 — 2026-03-01
- Application performance improvements

### v3.48.x — 2026-03-01
- v3.48.1: Bug fix
- v3.48.0: Enforce strict role access control

### v3.47.x — 2026-02-27
- v3.47.7: Performance optimisations
- v3.47.6: Skip irrelevant migrations
- v3.47.5 / v3.47.4 / v3.47.3 / v3.47.2 / v3.47.1: Email template migration & styling fixes
- v3.47.0: All email templates fully styled

### v3.46.x — 2026-02-27
- v3.46.1: Styled citizen cert email templates
- v3.46.0: Citizen Certificate Expiry Notifications

### v3.45.0 — 2026-02-27
- Citizens Module (citizens register, certificate issuance, expiry tracking)

### v3.42.0 — 2026-02-27
- Notification Center (in-app + per-user preferences)

### v3.41.0 — 2026-02-27
- Fix GPS location access

### v3.40.x — 2026-02-27
- v3.40.3: Shelf expiry email template
- v3.40.2 / v3.40.1: Cron execution fixes
- v3.40.0: Manual Cron Job Execution from admin UI

### v3.39.0 — 2026-02-27
- Schema Consolidation & Security Hardening

### v3.38.0 — 2026-02-27
- Security Hardening (CSRF, PDO, output escaping audit)

### v3.37.x — 2026-02-26 / 2026-02-27
- v3.37.7: Fix Yahoo spam placement
- v3.37.6: Auto-create email_logs table
- v3.37.5: Email Delivery Logs & Analytics
- v3.37.4: Fix Yahoo Email Delivery
- v3.37.3: Database Query Performance Optimization (composite indexes)
- v3.37.2: Quiz/Exam navigation warning
- v3.37.1: Quiz retake fix
- v3.37.0: Quiz random pool selection

### v3.36.x — 2026-02-26
- v3.36.5 / v3.36.4 / v3.36.3: Question pool seed & schema fixes
- v3.36.2 / v3.36.1: Question pool UI
- v3.36.0: Reset Data (admin tool)

### v3.35.0 — v3.33.0 — 2026-02-25
- True/False question save bug fix, bulletproof TF quiz scoring, complete quiz system fix

### v3.32.0 — 2026-02-25
- Dashboard greeting & motivational quotes

### v3.31.0 — 2026-02-25
- Security hardening pass

### v3.30.0 — 2026-02-25
- Mobile card view for tables (responsive overhaul)

### v3.29.x — 2026-02-25
- v3.29.1: Backfill achievements tool
- v3.29.0: Expanded achievements + confetti popup

### v3.28.x — 2026-02-25
- v3.28.4 / v3.28.3 / v3.28.2: Footer on auth pages
- v3.28.1: Forgot Password & no self-registration option
- v3.28.0: Email verification & admin approval on registration

### v3.27.x — 2026-02-24 / 2026-02-25
- v3.27.9: Fix invalid volunteer type in email targeting
- v3.27.8: Position badge in volunteers list
- v3.27.7: Draft missions sidebar link
- v3.27.6: Position targeting for mission email
- v3.27.5: Targeted email on mission publish
- v3.27.4: Fix missions CSV export
- v3.27.3: Performance — composite DB indexes + auto-migration
- v3.27.2: Educational missions progress bar
- v3.27.0: Simplify volunteer type system

### v3.26.x — 2026-02-23 / 2026-02-24
- v3.26.18: Hide attendance button on open missions
- v3.26.5: Google Calendar integration for shift notifications
- v3.26.4: Clickable phone numbers
- v3.26.2: Random pool questions for exams
- v3.26.1: Exam system overhaul
- v3.26.0: Enriched volunteer dashboard

### v3.25.x — 2026-02-23
- v3.25.9: Attendance progress bar in profile
- v3.25.2: Beautified dashboard
- v3.25.1: Beautified volunteer profiles
- v3.25.0: Εύρεση προσφύγων / Συντονισμός αποστολών

### v3.24.0 — 2026-02-23
- Mega Analytics & Reports Page

### v3.23.x — 2026-02-23
- v3.23.0: Overdue mission alerts & COMPLETED mission lock

### v3.22.x — 2026-02-23
- v3.22.0: Certificate expiry tracking (default 3 years)

### v3.21.0 — 2026-02-23
- Αυξήσεις ειδοποιήσεων αρχείου

### v3.20.0 / v3.19.0 — 2026-02-23
- Code smell fixes & code quality audit

### v3.18.0 — 2026-02-23
- Mass add volunteers to missions/shifts

### v3.17.x — 2026-02-22 / 2026-02-23
- v3.17.4: Fix duplicate debrief error
- v3.17.3: Keep completed missions on Ops Dashboard
- v3.17.2: Return equipment kits via barcode
- v3.17.1: Print labels for equipment kits
- v3.17.0: Equipment Kits module

### v3.16.x — 2026-02-22
- v3.16.2: Fix map markers
- v3.16.1: Dismiss "needs help" alerts
- v3.16.0: Post-mission debrief (Ανάφορά Μετά την Αποστολή)

### v3.15.x — 2026-02-22
- v3.15.20: Ops Dashboard — active vs upcoming missions
- v3.15.0: Live Ops — GPS pings, field status & broadcast

### v3.14.0 — 2026-02-22
- Επιχειρησιακό dashboard

### v3.13.x — 2026-02-22
- v3.13.28: Search volunteers by skill
- v3.13.26: Admin skill management in volunteer profile
- v3.13.22: Volunteer Activity Report (Print/PDF)
- v3.13.21: Google Calendar link in approval emails
- v3.13.18: Mass delete backups
- v3.13.12: Logo in all email headers
- v3.13.11: Beautiful email templates + enable all notifications

---
