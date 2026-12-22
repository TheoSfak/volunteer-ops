'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {metersPerDegreeLat, metersPerDegreeLng} = require('../../assets/js/war-room-utils.js');
const {sectorLanes, sectorNearestLane, sectorDirKey, sectorLanesSvg, sectorFinishNote} = require('../../assets/js/sector-lanes.js');

// A polygon given in metres east/north of a point on Crete.
const at = (x, y) => [35 + y / metersPerDegreeLat(35), 25 + x / metersPerDegreeLng(35)];
const poly = pts => pts.map(([x, y]) => at(x, y));
const len = ([a, b]) => Math.hypot((b[1] - a[1]) * metersPerDegreeLng(35), (b[0] - a[0]) * metersPerDegreeLat(35));
const total = r => r.lanes.reduce((s, l) => s + l.segments.reduce((t, g) => t + len(g), 0), 0);
const tall = poly([[0, 0], [200, 0], [200, 600], [0, 600]]);

test('lanes follow the long side and go back and forth', () => {
    const r = sectorLanes(tall, 50, null);
    assert.equal(r.bearing, 0);
    assert.equal(r.lanes.length, 4);
    assert.deepEqual(r.lanes.map(l => l.bearing), [0, 180, 0, 180]);
    assert.ok(r.lanes[0].segments[0][0][0] < r.lanes[0].segments[0][1][0], 'first lane walks north');
    assert.ok(r.lanes[1].segments[0][0][0] > r.lanes[1].segments[0][1][0], 'second walks south');
    assert.ok(Math.abs(total(r) - 2400) < 10);
});

test('the coordinator can turn them', () => {
    const r = sectorLanes(tall, 50, 90);
    assert.equal(r.lanes.length, 12);
    assert.ok(Math.abs(len(r.lanes[0].segments[0]) - 200) < 2);
});

test('a concave sector gives a lane two pieces', () => {
    const u = poly([[0, 0], [300, 0], [300, 300], [200, 300], [200, 100], [100, 100], [100, 300], [0, 300]]);
    const r = sectorLanes(u, 100, 90);
    assert.deepEqual(r.lanes.map(l => l.segments.length), [2, 2, 1]);
});

test('a sector narrower than the lane gets one lane down the middle', () => {
    const r = sectorLanes(poly([[0, 0], [20, 0], [20, 300], [0, 300]]), 50, null);
    assert.equal(r.lanes.length, 1);
    assert.ok(Math.abs((r.lanes[0].segments[0][0][1] - 25) * metersPerDegreeLng(35) - 10) < 1);
});

test('too many lanes are counted, not drawn', () => {
    const r = sectorLanes(tall, 0.7, null);
    assert.equal(r.tooMany, true);
    assert.equal(r.count, 285);
    assert.deepEqual(r.lanes, []);
});

test('nothing to draw', () => {
    assert.equal(sectorLanes(tall, 0, null), null);
    assert.equal(sectorLanes(tall.slice(0, 2), 50, null), null);
});

test('nearest lane', () => {
    const r = sectorLanes(tall, 50, null);
    const near = sectorNearestLane(r, ...at(80, 300));
    assert.equal(near.lane.n, 2);
    assert.ok(Math.abs(near.distanceM - 5) < 0.5);
    assert.equal(sectorNearestLane({lanes: []}, ...at(0, 0)), null);
});

test('compass words, preview and finish note', () => {
    assert.deepEqual([0, 44, 90, 180, 270, 359].map(sectorDirKey), ['n', 'ne', 'e', 's', 'w', 'n']);
    const svg = sectorLanesSvg(tall, sectorLanes(tall, 50, null), 200);
    assert.equal((svg.match(/<line /g) || []).length, 4);
    const tr = (k, p) => k + (p ? ':' + p.text : '');
    assert.equal(sectorFinishNote({found: 'no', kept: 'yes', missed: ' the gully '}, tr),
        'sector.finish.note_nothing sector.finish.note_kept sector.finish.note_missed:the gully');
    assert.equal(sectorFinishNote({found: 'yes', kept: null, missed: ''}, tr), 'sector.finish.note_found');
    assert.equal(sectorFinishNote({missed: 'x'.repeat(900)}, tr).length, 500);
});
