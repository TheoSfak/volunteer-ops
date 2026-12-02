// Run with: node --test tests/js
//
// assets/js/mesh-ble.js: the pure bits of the BLE field harness - turning a
// decoded FromRadio message into a log line, the bounded log, the hex <->
// bytes conversions the Capacitor plugin's bridge needs, and M3's
// NORMAL/MESH hysteresis. The actual Bluetooth stack (native and Web
// Bluetooth) is checked by hand against real hardware.

const test = require('node:test');
const assert = require('node:assert/strict');

const MP = require('../../assets/js/mesh-protocol.js');
const {logLineFor, pushLog, hexToBytes, bytesToHex, FallbackState} = require('../../assets/js/mesh-ble.js');

test('logLineFor describes each message type', () => {
    assert.equal(logLineFor(null), 'empty read (queue drained)');
    assert.equal(logLineFor({type: 'myInfo', nodeNum: 0x570dee8c}), 'myInfo: !570dee8c');
    assert.equal(
        logLineFor({type: 'nodeInfo', node: {num: 0x570dee8c, longName: 'Meshtastic ee8', shortName: 'ee8c'}}),
        'nodeInfo: Meshtastic ee8 !570dee8c'
    );
    assert.equal(
        logLineFor({type: 'nodeInfo', node: {num: 0x570dee8c, longName: '', shortName: ''}}),
        'nodeInfo: (no name) !570dee8c'
    );
    assert.equal(logLineFor({type: 'configComplete', id: 1}), 'configComplete');
    assert.equal(logLineFor({type: 'bad'}), 'bad frame (could not decode)');
    assert.equal(logLineFor({type: 'other'}), 'other (ignored: settings, etc.)');
});

test('logLineFor includes the position when a packet carries one', () => {
    const withPos = {type: 'packet', packet: {from: 0x1234abcd, position: {lat: 35.33, lng: 25.14}}};
    assert.equal(logLineFor(withPos), 'packet from !1234abcd pos 35.33000,25.14000');
    const noFix = {type: 'packet', packet: {from: 0x1234abcd, position: {lat: null, lng: null}}};
    assert.equal(logLineFor(noFix), 'packet from !1234abcd');
    const notPosition = {type: 'packet', packet: {from: 0x1234abcd, position: null}};
    assert.equal(logLineFor(notPosition), 'packet from !1234abcd');
});

test('pushLog keeps only the most recent 50 lines, oldest first dropped', () => {
    let log = [];
    for (let i = 0; i < 55; i++) log = pushLog(log, 'line ' + i);
    assert.equal(log.length, 50);
    assert.equal(log[0], 'line 5');
    assert.equal(log[log.length - 1], 'line 54');
});

test('pushLog does not mutate the array it was given', () => {
    const original = ['a'];
    const next = pushLog(original, 'b');
    assert.deepEqual(original, ['a']);
    assert.deepEqual(next, ['a', 'b']);
});

test('hexToBytes and bytesToHex round-trip, and ignore separators on the way in', () => {
    const bytes = Uint8Array.of(0x94, 0xc3, 0x00, 0x07);
    assert.equal(bytesToHex(bytes), '94c30007');
    assert.deepEqual(hexToBytes('94c30007'), bytes);
    assert.deepEqual(hexToBytes('94 C3 00 07'), bytes);
});

test('a want_config written for BLE is the bare ToRadio bytes, no 0x94 0xC3 frame', () => {
    // mesh-gateway.js wraps the same call in frame() for the serial cable;
    // over BLE the GATT write already is the one message (see mesh-protocol.js).
    const serial = MP.encodeWantConfig(42);
    const ble = MP.encodeVarint(3, 42);
    assert.ok(serial.length > ble.length, 'the serial version carries the extra 4-byte header');
    assert.deepEqual(serial.slice(4), ble, 'once the header is stripped, the payload is identical');
});

// ── M3: NORMAL/MESH hysteresis ──────────────────────────────────────────────

test('a brief poll hiccup never enters MESH', () => {
    const f = new FallbackState(75000, 2);
    const t0 = 1000000;
    assert.equal(f.tick(true, t0), null);
    assert.equal(f.tick(true, t0 + 30000), null, 'well under the 75s entry delay');
    assert.equal(f.mode, 'normal');
});

test('sustained failure enters MESH exactly once, the instant the threshold is crossed', () => {
    const f = new FallbackState(75000, 2);
    const t0 = 1000000;
    assert.equal(f.tick(true, t0), null);
    assert.equal(f.tick(true, t0 + 74999), null, '1ms short');
    assert.equal(f.tick(true, t0 + 75000), 'entered');
    assert.equal(f.mode, 'mesh');
    // Still offline afterwards: no second 'entered', nothing re-fires.
    assert.equal(f.tick(true, t0 + 200000), null);
});

test('leaving MESH needs two successes in a row, not one', () => {
    const f = new FallbackState(75000, 2);
    const t0 = 1000000;
    f.tick(true, t0);
    f.tick(true, t0 + 75000); // entered
    assert.equal(f.mode, 'mesh');
    assert.equal(f.tick(false, t0 + 80000), null, 'first success: not yet');
    assert.equal(f.mode, 'mesh');
    assert.equal(f.tick(false, t0 + 85000), 'exited');
    assert.equal(f.mode, 'normal');
});

test('a success in between resets the exit streak, not just the entry clock', () => {
    const f = new FallbackState(75000, 2);
    const t0 = 1000000;
    f.tick(true, t0);
    f.tick(true, t0 + 75000); // entered
    f.tick(false, t0 + 80000); // 1st success
    f.tick(true, t0 + 85000);  // flaky: fails again before the 2nd success lands
    assert.equal(f.mode, 'mesh', 'still in MESH - the streak broke');
    assert.equal(f.tick(false, t0 + 90000), null, 'this is only the 1st success of a new streak');
    assert.equal(f.tick(false, t0 + 95000), 'exited');
});

test('a failure that clears before the entry delay resets the offline clock too', () => {
    const f = new FallbackState(75000, 2);
    const t0 = 1000000;
    f.tick(true, t0);
    f.tick(true, t0 + 50000);
    f.tick(false, t0 + 60000); // back before 75s - never entered MESH
    assert.equal(f.mode, 'normal');
    // A fresh failure now starts counting from here (t0+60000), not from t0.
    const restart = t0 + 60000;
    f.tick(true, restart);
    assert.equal(f.tick(true, restart + 74999), null);
    assert.equal(f.tick(true, restart + 75000), 'entered');
});

test('a radio dispatch acts only on the phone whose node it names (v3.514.4 broadcast downlink)', () => {
    // No page here: init()/log() look for the modal and find none, which is fine.
    globalThis.document = globalThis.document || {getElementById: () => null};
    const BLE = require('../../assets/js/mesh-ble.js');
    const calls = [];
    BLE.init({onDispatchAssigned: (id, dest) => calls.push({id, dest}), t: k => k, esc: s => s});
    const pkt = target => ({type: 'packet', packet: {from: 0x570dee8c, portnum: MP.PORT.PRIVATE,
        payload: MP.encodeOrderMsg({type: MP.ORDER_MSG.DISPATCH_ASSIGN, orderId: 160, dest: {kind: 'point', lat: 35.14, lng: 24.9}, target})}});
    BLE.state.myNum = null;
    BLE.handleDecodedMessage(pkt(0x11112222));
    assert.equal(calls.length, 0, 'without its own node number the phone cannot tell, so it waits');
    BLE.state.myNum = 0x11112222;
    BLE.handleDecodedMessage(pkt(0x33334444));
    assert.equal(calls.length, 0, 'another team\'s node');
    BLE.handleDecodedMessage(pkt(0x11112222));
    assert.equal(calls.length, 1);
    assert.equal(calls[0].id, 160);
    assert.equal(calls[0].dest.kind, 'point');
});

test('a heard position goes to the page, never this phone\'s own (v3.515.0 offline map)', () => {
    globalThis.document = globalThis.document || {getElementById: () => null};
    const BLE = require('../../assets/js/mesh-ble.js');
    const heard = [];
    BLE.init({onMeshPosition: h => heard.push(h), t: k => k, esc: s => s});
    BLE.state.myNum = 0x11112222;
    const posPkt = (from, lat, lng) => MP.decodeFromRadio(MP.encodeFromRadioPacket({
        from, id: 5, portnum: MP.PORT.POSITION,
        payload: MP.encodePosition({lat, lng, time: 1764500000, precisionBits: 32}),
    }));
    BLE.handleDecodedMessage(posPkt(0x11112222, 35.1, 24.9));
    assert.equal(heard.length, 0, 'our own node echoing our own position');
    BLE.handleDecodedMessage(posPkt(0x33334444, 35.14, 24.9));
    assert.equal(heard.length, 1);
    assert.equal(heard[0].node, 0x33334444);
    assert.ok(Math.abs(heard[0].lat - 35.14) < 1e-6);
    assert.equal(heard[0].time, 1764500000);
    BLE.handleDecodedMessage(posPkt(0x33334444, 0, 0));
    assert.equal(heard.length, 1, 'a node without a fix sends 0,0: not a place');
});

test('a dispatch step is not written without a connected node (the page then relies on its offline queue)', async () => {
    globalThis.document = globalThis.document || {getElementById: () => null};
    const BLE = require('../../assets/js/mesh-ble.js');
    assert.equal(await BLE.sendDispatchStep(160, 'depart'), false);
    assert.equal(await BLE.sendDispatchStep(160, 'nonsense'), false);
    assert.equal(await BLE.sendSectorStep(424, 'en_route', 'assigned'), false);
    assert.equal(await BLE.sectorReceived(424), false);
    assert.equal(await BLE.sendFieldStatus(77, 'needs_help', 1796200000, null), false);
});
