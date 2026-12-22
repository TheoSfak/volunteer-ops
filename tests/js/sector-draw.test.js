'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {metersPerDegreeLat, metersPerDegreeLng} = require('../../assets/js/war-room-utils.js');
const {sectorSnap, sectorPathLength, sectorPathProgress} = require('../../assets/js/sector-draw.js');

// A point x metres east and y metres north of a spot on Crete.
const at = (x, y) => [35 + y / metersPerDegreeLat(35), 25 + x / metersPerDegreeLng(35)];
const xy = p => [(p.lng - 25) * metersPerDegreeLng(35), (p.lat - 35) * metersPerDegreeLat(35)];
const near = (actual, expected, tol = 0.5) => assert.ok(Math.abs(actual - expected) <= tol, `${actual} vs ${expected}`);

test('a tap near a road lands on it', () => {
    const got = sectorSnap(...at(50, 8), {points: [], lines: [[at(0, 0), at(100, 0)]]}, 20);
    assert.equal(got.kind, 'line');
    near(xy(got)[0], 50); near(xy(got)[1], 0);
});

test('a neighbouring corner wins over a nearer line', () => {
    const got = sectorSnap(...at(50, 3), {points: [at(60, 3)], lines: [[at(0, 0), at(100, 0)]]}, 20);
    assert.equal(got.kind, 'vertex');
    near(xy(got)[0], 60); near(xy(got)[1], 3);
});

test('nothing within reach leaves the tap where it was', () => {
    const tap = at(50, 40);
    const got = sectorSnap(...tap, {points: [at(0, 0)], lines: [[at(0, 0), at(100, 0)]]}, 20);
    assert.deepEqual(got, {lat: tap[0], lng: tap[1], kind: null});
});

test('length and progress along a line with a corner', () => {
    const path = [at(0, 0), at(100, 0), at(100, 100)];
    near(sectorPathLength(path), 200);
    const got = sectorPathProgress(path, ...at(40, 10));
    near(got.distanceM, 10); near(got.remainingM, 160);
    assert.equal(sectorPathProgress([at(0, 0)], ...at(0, 0)), null);
});
