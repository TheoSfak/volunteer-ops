// Run with: node --test tests/js
//
// assets/js/media-queue.js: the offline queue for photos and videos. The
// IndexedDB half is checked in a browser (Node has no IndexedDB); these are the
// decisions around it - what is sent, what is retried, what goes first.

const test = require('node:test');
const assert = require('node:assert/strict');

const {
    isIosDevice, newMediaId, mediaFileName, mediaKind, makeSpec, buildFormData,
    classifyFailure, queuedMediaFor, countQueuedMedia, nextQueueIndex,
    PING_QUEUE_MAX_AGE_MS, PING_QUEUE_MAX, PING_BATCH_MAX, countQueuedPings, prunePings, collectPingBatch,
    caseAnswerDeferral, CASE_DEFER_WINDOW_MS,
} = require('../../assets/js/media-queue.js');

const entries = fd => Array.from(fd.entries()).reduce((o, [k, v]) => { o[k] = v; return o; }, {});

test('an iPhone and an iPad are told apart from a Mac and from Android', () => {
    assert.equal(isIosDevice({userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X)', platform: 'iPhone', maxTouchPoints: 5}), true);
    assert.equal(isIosDevice({userAgent: 'Mozilla/5.0 (iPad; CPU OS 16_0 like Mac OS X)', platform: 'iPad', maxTouchPoints: 5}), true);
    // iPadOS 13+ reports a Mac; only its touch screen gives it away.
    assert.equal(isIosDevice({userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', platform: 'MacIntel', maxTouchPoints: 5}), true);
    assert.equal(isIosDevice({userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)', platform: 'MacIntel', maxTouchPoints: 0}), false);
    assert.equal(isIosDevice({userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/120', platform: 'Linux armv8l', maxTouchPoints: 5}), false);
    assert.equal(isIosDevice({userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', platform: 'Win32', maxTouchPoints: 0}), false);
    assert.equal(isIosDevice(null), false);
});

test('a media id is something the server accepts as a client_uuid', () => {
    const accepts = /^[A-Za-z0-9-]{8,64}$/;
    assert.match(newMediaId(), accepts);
    // Without randomUUID() (an insecure context) the fallback is still valid and still unique.
    const bare = {getRandomValues: bytes => { for (let i = 0; i < bytes.length; i++) bytes[i] = (i * 37 + 11) & 255; return bytes; }};
    assert.match(newMediaId(bare), accepts);
    assert.match(newMediaId({}), accepts);
    assert.notEqual(newMediaId({}), newMediaId({}));
});

test('a file with no usable name gets one from its type, a good name is kept', () => {
    assert.equal(mediaFileName({name: 'IMG_0042.MOV', type: 'video/quicktime'}), 'IMG_0042.MOV');
    assert.equal(mediaFileName({name: '', type: 'video/mp4'}), 'field-video.mp4');
    assert.equal(mediaFileName({name: 'blob', type: 'video/webm;codecs=vp9'}), 'field-video.webm');
    assert.equal(mediaFileName({name: 'image', type: 'image/png'}), 'field-photo.png');
    assert.equal(mediaFileName({type: ''}), 'field-photo.jpg');
    assert.equal(mediaKind({type: 'video/mp4'}), 'video');
    assert.equal(mediaKind({type: 'image/jpeg'}), 'photo');
});

test('the form of a first attempt carries the guard but not the capture time', () => {
    const file = new Blob(['x'.repeat(10)], {type: 'image/jpeg'});
    const spec = makeSpec({missionId: 77, file, fix: {lat: 35.31, lng: 25.12, acc: 8}, capturedAt: '2026-11-02T10:00:00.000Z'});
    const form = entries(buildFormData(spec, 'tok', false));
    assert.equal(form.csrf_token, 'tok');
    assert.equal(form.action, 'upload');
    assert.equal(form.mission_id, '77');
    assert.equal(form.client_uuid, spec.id);
    assert.equal(form.media.name, 'field-photo.jpg');
    assert.equal(form.lat, '35.31');
    assert.equal(form.lng, '25.12');
    assert.equal(form.accuracy, '8');
    assert.equal('reported_at' in form, false);
    assert.equal('queued' in form, false);
    assert.equal('is_poi' in form, false);
    assert.equal('route_waypoint_id' in form, false);
});

test('a replay carries the moment it was taken, and the same guard as the first attempt', () => {
    const file = new Blob(['v'], {type: 'video/mp4'});
    const thumb = new Blob(['t'], {type: 'image/jpeg'});
    const spec = makeSpec({missionId: 5, file, thumb, fix: null, waypointId: '31', capturedAt: '2026-11-02T10:00:00.000Z'});
    const first = entries(buildFormData(spec, 'tok', false));
    const replay = entries(buildFormData(spec, 'tok', true));
    assert.equal(replay.client_uuid, first.client_uuid);
    assert.equal(replay.reported_at, '2026-11-02T10:00:00.000Z');
    assert.equal(replay.queued, '1');
    assert.equal(replay.route_waypoint_id, '31');
    assert.equal(replay.thumb.name, 'thumb.jpg');
    // No fix: no lat/lng at all, never an empty or zero one (the server drops 0,0 anyway).
    assert.equal('lat' in replay, false);
    assert.equal('accuracy' in replay, false);
});

test('a fix without an accuracy sends the position only', () => {
    const spec = makeSpec({missionId: 1, file: new Blob(['x'], {type: 'image/jpeg'}), fix: {lat: 35, lng: 25, acc: null}});
    const form = entries(buildFormData(spec, 't', false));
    assert.equal(form.lat, '35');
    assert.equal('accuracy' in form, false);
});

test('a point of interest sends its flag and its note, even an empty one', () => {
    const spec = makeSpec({missionId: 1, file: new Blob(['x'], {type: 'image/jpeg'}), fix: {lat: 35, lng: 25, acc: 5}, isPoi: true, note: ''});
    const form = entries(buildFormData(spec, 't', true));
    assert.equal(form.is_poi, '1');
    assert.equal(form.note, '');
});

test('a failed upload is sorted into what to do about it', () => {
    assert.equal(classifyFailure({wrConnection: true, wrWrite: true}), 'network');
    // Login expired: the XHR followed the redirect and got the login page.
    assert.equal(classifyFailure({wrRedirected: true, wrStatus: 200}), 'retry');
    assert.equal(classifyFailure({wrStatus: 503}), 'retry');
    assert.equal(classifyFailure({wrStatus: 502}), 'retry');
    assert.equal(classifyFailure({wrStatus: 504}), 'retry');
    // Over the server's own size limit: sending it again changes nothing.
    assert.equal(classifyFailure({wrStatus: 413}), 'reject');
    assert.equal(classifyFailure({wrStatus: 500}), 'count');
    assert.equal(classifyFailure(new SyntaxError('Unexpected token <')), 'count');
    assert.equal(classifyFailure(null), 'count');
});

test('what is waiting for a route point is read from the queue', () => {
    const queue = [
        {kind: 'status', prId: 3, status: 'needs_help'},
        {kind: 'media', mediaId: 'a', mediaType: 'photo', waypointId: 31},
        {kind: 'media', mediaId: 'b', mediaType: 'video', waypointId: 32},
        {kind: 'media', mediaId: 'c', mediaType: 'photo', waypointId: null},
    ];
    assert.deepEqual(queuedMediaFor(queue, 31), {photo: true, video: false, any: true});
    assert.deepEqual(queuedMediaFor(queue, '32'), {photo: false, video: true, any: true});
    assert.deepEqual(queuedMediaFor(queue, 99), {photo: false, video: false, any: false});
    assert.equal(countQueuedMedia(queue), 3);
    assert.equal(countQueuedMedia([]), 0);
});

test('an SOS never waits behind a file, and files go in their own order', () => {
    const queue = [
        {kind: 'media', mediaId: 'a', mediaType: 'video', waypointId: null},
        {kind: 'media', mediaId: 'b', mediaType: 'photo', waypointId: null},
        {kind: 'status', prId: 3, status: 'needs_help'},
    ];
    assert.equal(nextQueueIndex(queue, 'fast'), 2);
    assert.equal(nextQueueIndex(queue, 'media'), 0);
});

test('a training case answer is an ordinary text item: fast lane, in order, never behind a video', () => {
    const queue = [
        {kind: 'media', mediaId: 'a', mediaType: 'video', waypointId: null},
        {kind: 'case_answer', placementId: 7, stepId: 's1', choiceId: 'a', ms: 10, at: 1},
        {kind: 'case_answer', placementId: 7, stepId: 's2', choiceId: 'b', ms: 10, at: 2},
    ];
    assert.equal(nextQueueIndex(queue, 'fast'), 1);
    assert.equal(nextQueueIndex(queue, 'media'), 0);
    assert.equal(nextQueueIndex(queue, 'gps'), -1);
});

test('a queue with no files behaves exactly as before: first item first', () => {
    const queue = [
        {kind: 'route', action: 'arrive', id: '9'},
        {kind: 'status', prId: 3, status: 'on_site'},
    ];
    assert.equal(nextQueueIndex(queue, 'fast'), 0);
    assert.equal(nextQueueIndex(queue, 'media'), -1);
    assert.equal(nextQueueIndex([], 'fast'), -1);
    assert.equal(nextQueueIndex([], 'media'), -1);
});

test('completing a point waits for its own photo, and holds the route behind it', () => {
    const queue = [
        {kind: 'media', mediaId: 'a', mediaType: 'photo', waypointId: 31},
        {kind: 'route', action: 'complete', id: '31'},
        {kind: 'route', action: 'depart', id: '32'},
        {kind: 'status', prId: 3, status: 'on_site'},
    ];
    // The point's completion and the next departure both wait; the status does not.
    assert.equal(nextQueueIndex(queue, 'fast'), 3);
    assert.equal(nextQueueIndex(queue, 'media'), 0);
    // Once the photo has gone, the route is released in order.
    assert.equal(nextQueueIndex(queue.slice(1), 'fast'), 0);
});

test('a point is not held by a file that belongs to a different point', () => {
    const queue = [
        {kind: 'media', mediaId: 'a', mediaType: 'photo', waypointId: 40},
        {kind: 'route', action: 'complete', id: '31'},
    ];
    assert.equal(nextQueueIndex(queue, 'fast'), 1);
});

// ── GPS positions kept by the page (v3.425.0) ───────────────────────────────

const NOW = Date.UTC(2026, 10, 2, 12, 0, 0);
const ping = (minutesAgo, extra) => Object.assign({kind: 'ping', shiftId: 94, lat: 35.3, lng: 25.1, acc: 8, source: 'auto', at: NOW - minutesAgo * 60000}, extra);

test('positions get their own lane: they never hold an SOS and an SOS never holds them', () => {
    const queue = [ping(5), ping(4), {kind: 'status', prId: 3, status: 'needs_help'}, {kind: 'chat', teamId: '', text: 'hi', uuid: 'u'}];
    assert.equal(nextQueueIndex(queue, 'fast'), 2, 'the SOS goes first in its lane, past the positions');
    assert.equal(nextQueueIndex(queue, 'gps'), 0);
    assert.equal(nextQueueIndex(queue, 'media'), -1);
    // Only positions queued: the fast lane has nothing, the gps lane has all of it.
    assert.equal(nextQueueIndex([ping(3)], 'fast'), -1);
    assert.equal(nextQueueIndex([ping(3)], 'gps'), 0);
});

test('a position never ends up in the media lane or blocks a route point', () => {
    const queue = [
        {kind: 'media', mediaId: 'a', mediaType: 'photo', waypointId: 31}, ping(2),
        {kind: 'route', action: 'complete', id: '31'}, {kind: 'route', action: 'depart', id: '32'},
    ];
    assert.equal(nextQueueIndex(queue, 'media'), 0);
    assert.equal(nextQueueIndex(queue, 'gps'), 1);
    // The completion still waits for its photo: the position in between changes nothing.
    assert.equal(nextQueueIndex(queue, 'fast'), -1);
});

test('positions older than half an hour are pruned, everything else is left alone', () => {
    const sos = {kind: 'status', prId: 3, status: 'needs_help'};
    const queue = [ping(45), sos, ping(31), ping(29), ping(1)];
    const kept = prunePings(queue, NOW);
    assert.deepEqual(kept.map(q => q.kind === 'ping' ? Math.round((NOW - q.at) / 60000) : q.kind), ['status', 29, 1]);
    assert.equal(PING_QUEUE_MAX_AGE_MS, 30 * 60000, 'the same half hour the server refuses past');
    // Exactly at the line is still kept.
    assert.equal(prunePings([ping(30)], NOW).length, 1);
});

test('past the cap the oldest positions go and the newest are kept, with room for one more', () => {
    const queue = [];
    for (let i = 0; i < PING_QUEUE_MAX + 25; i++) queue.push(ping(29, {at: NOW - 1700000 + i * 1000, lat: i}));
    const kept = prunePings(queue, NOW);
    assert.equal(countQueuedPings(kept), PING_QUEUE_MAX - 1);
    assert.equal(kept[kept.length - 1].lat, PING_QUEUE_MAX + 24, 'the newest survived');
    assert.equal(kept[0].lat, 26, 'the 26 oldest went');
    // A queue under the cap is returned whole.
    assert.equal(prunePings([ping(3), ping(2)], NOW).length, 2);
});

test('a batch is the oldest live positions of one shift, in the order they were taken', () => {
    const queue = [ping(40), ping(20, {lat: 1}), ping(10, {shiftId: 95, lat: 2}), ping(5, {lat: 3}), {kind: 'chat', teamId: '', text: 'x', uuid: 'u'}];
    const batch = collectPingBatch(queue, NOW);
    assert.equal(batch.shiftId, 94);
    assert.deepEqual(batch.items.map(q => q.lat), [1, 3], 'the other shift waits for its own request');
    assert.equal(batch.expired.length, 1, 'the 40-minute-old one is dropped, not sent');
    assert.deepEqual(collectPingBatch([], NOW), {shiftId: null, items: [], expired: []});
    assert.equal(collectPingBatch([{kind: 'status'}], NOW).items.length, 0);
});

test('a batch is never larger than the server is willing to take at once', () => {
    const queue = [];
    for (let i = 0; i < PING_BATCH_MAX + 30; i++) queue.push(ping(20, {at: NOW - 1200000 + i * 1000, lat: i}));
    const batch = collectPingBatch(queue, NOW);
    assert.equal(batch.items.length, PING_BATCH_MAX);
    assert.equal(batch.items[0].lat, 0, 'oldest first');
    assert.equal(batch.items[PING_BATCH_MAX - 1].lat, PING_BATCH_MAX - 1);
});

// ── A stuck training-case answer and what waits behind it ───────────────────
const answer = (stepId, placementId = 7) => ({kind: 'case_answer', placementId, stepId, choiceId: 'a', ms: 1, at: 1});
const order = id => ({kind: 'order', action: 'acknowledge', orderId: id});

test('caseAnswerDeferral: media or a position alongside a stuck answer never causes a re-flush', () => {
    const media = {kind: 'media', mediaId: 'm1', waypointId: null};
    assert.equal(caseAnswerDeferral([answer('s1'), media], 7, 0, 1000), null);
    assert.equal(caseAnswerDeferral([answer('s1'), {kind: 'ping', shiftId: 1, lat: 1, lng: 2, at: 1}], 7, 0, 1000), null);
    assert.equal(caseAnswerDeferral([media, answer('s1'), {kind: 'ping', shiftId: 1, at: 1}], 7, 0, 1000), null);
});

test('caseAnswerDeferral: another placement\'s answer is not something to defer behind (no ping-pong)', () => {
    assert.equal(caseAnswerDeferral([answer('s1', 7), answer('s1', 8)], 7, 0, 1000), null);
});

test('caseAnswerDeferral: a real fast-lane item (order, triage, chat, status) is sent first', () => {
    for (const other of [order(5), {kind: 'triage', params: {}}, {kind: 'chat', teamId: '', text: 'x', uuid: 'u', at: 1}, {kind: 'status', prId: 1, status: 'needs_help'}]) {
        const queue = [answer('s1'), answer('s2'), other];
        const next = caseAnswerDeferral(queue, 7, 0, 1000);
        assert.deepEqual(next, [other, answer('s1'), answer('s2')], other.kind + ': the answers move behind it, in their own order');
        assert.equal(nextQueueIndex(next, 'fast'), 0);
    }
});

test('caseAnswerDeferral: media in the queue does not hide a real item behind it', () => {
    const media = {kind: 'media', mediaId: 'm1', waypointId: null};
    const next = caseAnswerDeferral([answer('s1'), media, order(5)], 7, 0, 1000);
    assert.deepEqual(next, [media, order(5), answer('s1')]);
});

test('caseAnswerDeferral: at most one deferral per tick - none again inside the window', () => {
    const queue = [answer('s1'), order(5)];
    assert.notEqual(caseAnswerDeferral(queue, 7, 0, 1000), null, 'never deferred before');
    assert.equal(caseAnswerDeferral(queue, 7, 1000, 1000 + CASE_DEFER_WINDOW_MS - 1), null, 'deferred a moment ago');
    assert.notEqual(caseAnswerDeferral(queue, 7, 1000, 1000 + CASE_DEFER_WINDOW_MS), null, 'a new tick');
});

test('caseAnswerDeferral: nothing to do when the answers are not queued or already trail everything', () => {
    assert.equal(caseAnswerDeferral([order(5)], 7, 0, 1000), null);
    assert.equal(caseAnswerDeferral([answer('s1')], 7, 0, 1000), null);
    assert.equal(caseAnswerDeferral([order(5), answer('s1')], 7, 0, 1000), null, 'already behind it');
});

test('caseAnswerDeferral: a route completion held for its own file is not "something else waiting"', () => {
    const held = {kind: 'route', action: 'complete', id: 9};
    const media = {kind: 'media', mediaId: 'm1', waypointId: 9};
    // The held completion cannot be sent by the fast lane (its photo is still ahead), so deferring for it would only spin.
    assert.equal(caseAnswerDeferral([answer('s1'), media, held], 7, 0, 1000), null);
});

test('caseAnswerDeferral keeps a placement\'s found report ahead of its answers', () => {
    const found = {kind: 'case_found', placementId: 7};
    const a1 = {kind: 'case_answer', placementId: 7, stepId: 's1'};
    const sos = {kind: 'status', prId: 1, status: 'needs_help'};
    const reordered = caseAnswerDeferral([found, a1, sos], 7, 0, 100000);
    assert.deepEqual(reordered, [sos, found, a1], 'the SOS goes first; the found report stays before the answers');
    assert.equal(caseAnswerDeferral([found, a1], 7, 0, 100000), null, 'nothing else to let through');
});

test('a report travels with its photo, first time and replayed', () => {
    const file = new Blob(['x'], {type: 'image/jpeg'});
    const report = {reason: 'cliff', radius: 50, lat: 35.1, lng: 25.2};
    const spec = makeSpec({missionId: 7, file, report});
    for (const queued of [false, true]) {
        const form = entries(buildFormData(spec, 'tok', queued));
        assert.equal(form.imp_reason, 'cliff');
        assert.equal(form.imp_radius, '50');
        assert.equal(form.imp_lat, '35.1');
        assert.equal(form.imp_lng, '25.2');
    }
    assert.equal(entries(buildFormData(makeSpec({missionId: 7, file}), 'tok', false)).imp_reason, undefined);
});
