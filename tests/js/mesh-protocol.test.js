// Run with: node --test tests/js
//
// assets/js/mesh-protocol.js: the Meshtastic serial protocol as the LoRa
// gateway reads it. No radio is needed - the bytes a node sends are built with
// the same field numbers (mesh.proto) and read back.

const test = require('node:test');
const assert = require('node:assert/strict');

const M = require('../../assets/js/mesh-protocol.js');

const NOW = Date.UTC(2026, 10, 2, 12, 0, 0);
const NOW_S = NOW / 1000;

function positionPacket(over = {}) {
    return M.frame(M.encodeFromRadioPacket(Object.assign({
        from: 0x570dee8c, id: 0xdeadbeef, portnum: M.PORT.POSITION,
        payload: M.encodePosition({lat: 35.3387, lng: 25.1442, alt: 120, time: NOW_S - 30, precisionBits: 32, groundSpeed: 2, sats: 9}),
        rxTime: NOW_S, rxSnr: 6.5, rxRssi: -97, hopStart: 3, hopLimit: 2,
    }, over)));
}

test('a frame is 0x94 0xC3, a big-endian length and the payload', () => {
    const f = M.frame(Uint8Array.from([1, 2, 3]));
    assert.deepEqual(Array.from(f), [0x94, 0xc3, 0, 3, 1, 2, 3]);
    const long = M.frame(new Uint8Array(300));
    assert.equal(long[2], 1);
    assert.equal(long[3], 44);
});

test('the request that starts the conversation is ToRadio{want_config_id}', () => {
    // field 3, varint: tag 0x18, then the id.
    assert.deepEqual(Array.from(M.encodeWantConfig(5)), [0x94, 0xc3, 0, 2, 0x18, 5]);
    // A large id takes more than one varint byte.
    assert.deepEqual(Array.from(M.encodeWantConfig(300)), [0x94, 0xc3, 0, 3, 0x18, 0xac, 0x02]);
});

test('the reader returns frames however the port splits the bytes', () => {
    const a = positionPacket({id: 1});
    const b = positionPacket({id: 2});
    const all = M.concat([a, b]);
    // One byte at a time.
    const r = new M.FrameReader();
    let frames = [];
    for (const byte of all) frames = frames.concat(r.push(Uint8Array.of(byte)));
    assert.equal(frames.length, 2);
    assert.equal(M.decodeFromRadio(frames[0]).packet.id, 1);
    assert.equal(M.decodeFromRadio(frames[1]).packet.id, 2);
    // Both in one chunk, and a half frame carried over to the next chunk.
    const r2 = new M.FrameReader();
    assert.equal(r2.push(all.slice(0, a.length + 5)).length, 1);
    assert.equal(r2.push(all.slice(a.length + 5)).length, 1);
});

test('debug text and a frame header with an impossible length are skipped', () => {
    const text = new TextEncoder().encode('INFO  | 12:00:00 5 [Router] got something\r\n');
    const noise = Uint8Array.from([0x94, 0xc3, 0xff, 0xff]);
    const r = new M.FrameReader();
    const frames = r.push(M.concat([text, noise, positionPacket({id: 7}), text]));
    assert.equal(frames.length, 1);
    assert.equal(M.decodeFromRadio(frames[0]).packet.id, 7);
});

test('a heard position decodes to place, node, signal and hops', () => {
    const [payload] = new M.FrameReader().push(positionPacket());
    const msg = M.decodeFromRadio(payload);
    assert.equal(msg.type, 'packet');
    const p = msg.packet;
    assert.equal(p.from, 0x570dee8c);
    assert.equal(p.id, 0xdeadbeef);
    assert.equal(p.portnum, M.PORT.POSITION);
    assert.equal(p.rxSnr, 6.5);
    assert.equal(p.rxRssi, -97);
    assert.equal(M.hopsOf(p), 1);
    assert.ok(Math.abs(p.position.lat - 35.3387) < 1e-6);
    assert.ok(Math.abs(p.position.lng - 25.1442) < 1e-6);
    assert.equal(p.position.alt, 120);
    assert.equal(p.position.precisionBits, 32);
    assert.equal(p.position.groundSpeed, 2);
    assert.equal(p.position.sats, 9);
});

test('a negative coordinate and a negative RSSI survive the round trip', () => {
    const [payload] = new M.FrameReader().push(positionPacket({
        payload: M.encodePosition({lat: -33.8688, lng: -70.6693, time: NOW_S}),
        rxRssi: -120,
    }));
    const p = M.decodeFromRadio(payload).packet;
    assert.ok(Math.abs(p.position.lat + 33.8688) < 1e-6);
    assert.ok(Math.abs(p.position.lng + 70.6693) < 1e-6);
    assert.equal(p.rxRssi, -120);
});

test('a node number is shown the way Meshtastic shows it', () => {
    assert.equal(M.nodeHex(0x570dee8c), '!570dee8c');
    assert.equal(M.nodeHex(0x1234), '!00001234');
    // 32 bits unsigned: no negative number leaks out of a high node number.
    assert.equal(M.nodeHex(0xfffffffe), '!fffffffe');
});

test('positionRecord keeps what the server needs and nothing else', () => {
    const [payload] = new M.FrameReader().push(positionPacket());
    const rec = M.positionRecord(M.decodeFromRadio(payload).packet, NOW);
    assert.equal(rec.node, 0x570dee8c);
    assert.equal(rec.id, 0xdeadbeef);
    assert.equal(rec.prec, 32);
    assert.equal(rec.age_s, 30);
    assert.equal(rec.snr, 6.5);
    assert.equal(rec.rssi, -97);
    assert.equal(rec.hops, 1);
    assert.equal(rec.speed, 2);
    assert.deepEqual(Object.keys(rec).sort(), ['age_s', 'hops', 'id', 'lat', 'lng', 'node', 'prec', 'rssi', 'snr', 'speed']);
});

test('a position with no time, or a time the node cannot know, counts as just taken', () => {
    const rec = time => {
        const [payload] = new M.FrameReader().push(positionPacket({payload: M.encodePosition({lat: 35.1, lng: 25.1, time})}));
        return M.positionRecord(M.decodeFromRadio(payload).packet, NOW);
    };
    assert.equal(rec(undefined).age_s, 0);          // no clock on the node
    assert.equal(rec(12345).age_s, 0);              // clock never set (1970)
    assert.equal(rec(NOW_S + 3600).age_s, 0);       // in the future
    assert.equal(rec(NOW_S - 3 * 3600).age_s, 0);   // older than two hours: not trusted
    assert.equal(rec(NOW_S - 90).age_s, 90);
});

test('only a position with a place in it leaves the page', () => {
    const decode = bytes => M.decodeFromRadio(new M.FrameReader().push(bytes)[0]).packet;
    // No fix: the node sends 0,0.
    assert.equal(M.positionRecord(decode(positionPacket({payload: M.encodePosition({lat: 0, lng: 0, time: NOW_S})})), NOW), null);
    // A text message is not a position.
    const text = M.frame(M.encodeFromRadioPacket({from: 1, id: 2, portnum: M.PORT.TEXT, payload: new TextEncoder().encode('hello')}));
    assert.equal(M.positionRecord(decode(text), NOW), null);
    // A packet this node could not decrypt has no portnum.
    assert.equal(M.positionRecord({portnum: null, position: null}, NOW), null);
    assert.equal(M.positionRecord(null, NOW), null);
});

test('the other FromRadio messages the gateway cares about', () => {
    // my_info{my_node_num = 0x570dee8c}
    const myInfo = M.concat([M.encodeVarint(1, 1), M.encodeBytes(3, M.encodeVarint(1, 0x570dee8c))]);
    assert.deepEqual(M.decodeFromRadio(myInfo), {type: 'myInfo', nodeNum: 0x570dee8c});
    // config_complete_id
    assert.deepEqual(M.decodeFromRadio(M.encodeVarint(7, 42)), {type: 'configComplete', id: 42});
    // node_info{num, user{long_name, short_name}, position}
    const user = M.concat([M.encodeBytes(2, new TextEncoder().encode('Meshtastic ee8')), M.encodeBytes(3, new TextEncoder().encode('ee8c'))]);
    const info = M.concat([
        M.encodeVarint(1, 0x570dee8c), M.encodeBytes(2, user),
        M.encodeBytes(3, M.encodePosition({lat: 35.5, lng: 24.0})),
        M.encodeFixed32(5, NOW_S - 600),
    ]);
    const n = M.decodeFromRadio(M.encodeBytes(4, info)).node;
    assert.equal(n.num, 0x570dee8c);
    assert.equal(n.longName, 'Meshtastic ee8');
    assert.equal(n.shortName, 'ee8c');
    assert.ok(Math.abs(n.lat - 35.5) < 1e-6);
    assert.equal(n.lastHeard, NOW_S - 600);
});

test('the node settings, which hold its private key, are never decoded', () => {
    // FromRadio.config (field 5) carrying arbitrary bytes.
    const config = M.encodeBytes(5, new TextEncoder().encode('private-key-bytes'));
    assert.deepEqual(M.decodeFromRadio(config), {type: 'other'});
});

test('bytes that are not a message do not throw', () => {
    assert.equal(M.decodeFromRadio(Uint8Array.from([0x12, 0xff, 0xff])).type, 'bad');
    assert.equal(M.decodeFromRadio(Uint8Array.from([0x12])).type, 'bad');
    assert.equal(M.decodeFromRadio(new Uint8Array(0)).type, 'other');
});

// Bytes produced by the real Meshtastic protobuf definitions (the `meshtastic`
// Python package, mesh_pb2), not by the encoder above - the one check that the
// field numbers in mesh-protocol.js are the firmware's and not only its own.
const REAL = {
    position: '080712470d8cee0d5715ffffffff221d080312190df84110151550b3fc0e187825227be86a7802980109b8012035efbeadde3d407be86a450000d0404802609fffffffffffffffff017803',
    blurred: '12280dcdab341222110803120d0d0008d0eb1578b8e0d5b8010d35630000006088ffffffffffffffff01',
    myInfo: '1a06088cddb7b805',
    configComplete: '382a',
    nodeInfo: '222f088cddb7b8051216120e4d657368746173746963206565381a04656538631a0a0dc0de281515001c4e0e2de878e86a',
    wantConfig: '18ac02',
};
const hex = s => Uint8Array.from(s.match(/../g).map(h => parseInt(h, 16)));

test('bytes written by the real Meshtastic definitions decode field for field', () => {
    const p = M.decodeFromRadio(hex(REAL.position)).packet;
    assert.equal(p.from, 0x570dee8c);
    assert.equal(p.to, 0xffffffff);
    assert.equal(p.id, 0xdeadbeef);
    assert.equal(p.rxTime, 1793620800);
    assert.equal(p.rxSnr, 6.5);
    assert.equal(p.rxRssi, -97);
    assert.equal(p.hopStart, 3);
    assert.equal(p.hopLimit, 2);
    assert.equal(p.portnum, M.PORT.POSITION);
    assert.ok(Math.abs(p.position.lat - 35.3387) < 1e-6);
    assert.ok(Math.abs(p.position.lng - 25.1442) < 1e-6);
    assert.equal(p.position.alt, 120);
    assert.equal(p.position.time, 1793620770);
    assert.equal(p.position.groundSpeed, 2);
    assert.equal(p.position.sats, 9);
    assert.equal(p.position.precisionBits, 32);

    const blurred = M.decodeFromRadio(hex(REAL.blurred)).packet;
    assert.equal(blurred.from, 0x1234abcd);
    assert.equal(blurred.rxRssi, -120);
    assert.equal(blurred.position.precisionBits, 13);
    assert.ok(Math.abs(blurred.position.lat + 33.8688) < 1e-6);

    assert.deepEqual(M.decodeFromRadio(hex(REAL.myInfo)), {type: 'myInfo', nodeNum: 0x570dee8c});
    assert.deepEqual(M.decodeFromRadio(hex(REAL.configComplete)), {type: 'configComplete', id: 42});
    const n = M.decodeFromRadio(hex(REAL.nodeInfo)).node;
    assert.equal(n.num, 0x570dee8c);
    assert.equal(n.longName, 'Meshtastic ee8');
    assert.equal(n.shortName, 'ee8c');
    assert.equal(n.lastHeard, 1793620200);
    assert.ok(Math.abs(n.lat - 35.5) < 1e-6);
});

test('the start-of-conversation request matches what the real definitions write', () => {
    const framed = M.encodeWantConfig(300);
    assert.deepEqual(Array.from(framed.slice(4)), Array.from(hex(REAL.wantConfig)));
});

test('heartbeat, goodbye and wake-up bytes match what the real Meshtastic client sends', () => {
    // ToRadio{heartbeat} = 3a 00 and ToRadio{disconnect: true} = 20 01 as the
    // Python client's protobufs serialise them; its wake-up is 32 x 0xC3.
    assert.deepEqual(Array.from(M.encodeHeartbeat()), [0x94, 0xc3, 0, 2, 0x3a, 0x00]);
    assert.deepEqual(Array.from(M.encodeDisconnect()), [0x94, 0xc3, 0, 2, 0x20, 0x01]);
    const wake = M.wakeBytes();
    assert.equal(wake.length, 32);
    assert.ok(wake.every(b => b === 0xc3));
});

// M2: the phone sending its own position. Bytes from a real ToRadio() with its
// `packet` field set, from the Meshtastic protobufs (same library, same lat/lng/
// time as REAL.position above, so this also doubles as a round-trip check:
// encode here, decode as decodeMeshPacket would see it on the way back).
const REAL_TORADIO = {
    // to=broadcast, channel 0 (omitted, proto3 default), POSITION_APP, want_ack.
    withAck: '0a2415ffffffff2216080312120df84110151550b3fc0e25227be86ab8012035efbeadde5001',
    // channel 2, no want_ack, a different id and no time/precision on the position.
    channel2: '0a1c15ffffffff1802220e0803120a0df84110151550b3fc0e3507000000',
};

test('encodeToRadioPacket matches a real ToRadio{packet} byte for byte', () => {
    const payload = M.encodePosition({lat: 35.3387, lng: 25.1442, time: NOW_S - 30, precisionBits: 32});
    const withAck = M.encodeToRadioPacket({portnum: M.PORT.POSITION, payload, id: 0xdeadbeef, wantAck: true});
    assert.deepEqual(Array.from(withAck), Array.from(hex(REAL_TORADIO.withAck)));

    const payload2 = M.encodePosition({lat: 35.3387, lng: 25.1442});
    const channel2 = M.encodeToRadioPacket({portnum: M.PORT.POSITION, payload: payload2, id: 7, channel: 2});
    assert.deepEqual(Array.from(channel2), Array.from(hex(REAL_TORADIO.channel2)));
});

test('encodeToRadioPacket is unframed: the node reads it back as a plain MeshPacket, no from, no 0x94 0xC3', () => {
    const payload = M.encodePosition({lat: 35.3387, lng: 25.1442});
    const bytes = M.encodeToRadioPacket({portnum: M.PORT.POSITION, payload, id: 99, to: 0x1234abcd});
    // Strip the ToRadio{packet=1} wrapper by hand to get at the MeshPacket a
    // receiving decodeMeshPacket() would be given (the node does this part).
    const tag = bytes[0];
    assert.equal(tag >>> 3, 1, 'field 1');
    assert.equal(tag & 7, 2, 'length-delimited');
    const inner = bytes.slice(2); // skip tag + 1-byte varint length
    const pkt = M.decodeMeshPacket(inner);
    assert.equal(pkt.from, null, 'the phone never sets its own node number');
    assert.equal(pkt.to, 0x1234abcd);
    assert.equal(pkt.id, 99);
    assert.equal(pkt.portnum, M.PORT.POSITION);
    assert.ok(Math.abs(pkt.position.lat - 35.3387) < 1e-6);
});

// M4: order notify/ack over PORT.PRIVATE - ours alone, not a Meshtastic
// message, so there is no real-definitions fixture to check against; just the
// round trip and the exact wire size (every byte counts on a shared radio).
test('encodeOrderMsg/decodeOrderMsg round-trips type and a 32-bit order id', () => {
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.NOTIFY, orderId: 42});
    assert.equal(bytes.length, 6, 'type byte + 4-byte id + a 1-byte "no destination" tail');
    assert.deepEqual(M.decodeOrderMsg(bytes), {type: M.ORDER_MSG.NOTIFY, orderId: 42, dest: null});

    const big = M.encodeOrderMsg({type: M.ORDER_MSG.ACK, orderId: 0xfffffffe});
    assert.equal(big.length, 5, 'ACK never carries a destination');
    assert.deepEqual(M.decodeOrderMsg(big), {type: M.ORDER_MSG.ACK, orderId: 0xfffffffe});
});

// M5 (2026-11-30): a NOTIFY can point somewhere - a sector by id (the volunteer's
// own phone already has its geometry cached from before going offline, in the
// common case) or a bare point (a route order's first waypoint).
test('encodeOrderMsg/decodeOrderMsg carries a sector destination', () => {
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.NOTIFY, orderId: 5, dest: {kind: 'sector', sectorId: 91}});
    assert.equal(bytes.length, 10);
    assert.deepEqual(M.decodeOrderMsg(bytes), {type: M.ORDER_MSG.NOTIFY, orderId: 5, dest: {kind: 'sector', sectorId: 91}});
});

test('encodeOrderMsg/decodeOrderMsg carries a point destination, same precision as a position fix', () => {
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.NOTIFY, orderId: 6, dest: {kind: 'point', lat: 35.338712, lng: 25.144511}});
    assert.equal(bytes.length, 14);
    const back = M.decodeOrderMsg(bytes);
    assert.equal(back.type, M.ORDER_MSG.NOTIFY);
    assert.ok(Math.abs(back.dest.lat - 35.338712) < 1e-6);
    assert.ok(Math.abs(back.dest.lng - 25.144511) < 1e-6);
});

test('SECTOR_ASSIGN/SECTOR_ACK round-trip the same 5-byte shape as ACK, no destination field at all', () => {
    const assign = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 14});
    assert.equal(assign.length, 5);
    assert.deepEqual(M.decodeOrderMsg(assign), {type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 14});

    const ack = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ACK, orderId: 14});
    assert.deepEqual(M.decodeOrderMsg(ack), {type: M.ORDER_MSG.SECTOR_ACK, orderId: 14});
});

// M6 (2026-11-30): a dispatch point ("Στείλε ομάδα εδώ") is its own third kind,
// separate from both orders and sectors (mission_dispatch_points/_receipts,
// never mission_orders or mission_search_sectors) - DISPATCH_ASSIGN shares
// NOTIFY's optional destination (a point dispatch is very often brand new,
// created while the team may already be offline, so its coordinates are
// usually worth sending outright rather than hoping the phone cached it).
test('DISPATCH_ASSIGN carries a destination like NOTIFY does, DISPATCH_ACK is a plain 5-byte ack', () => {
    const assign = M.encodeOrderMsg({type: M.ORDER_MSG.DISPATCH_ASSIGN, orderId: 21, dest: {kind: 'point', lat: 35.33, lng: 25.14}});
    assert.equal(assign.length, 14);
    const back = M.decodeOrderMsg(assign);
    assert.equal(back.type, M.ORDER_MSG.DISPATCH_ASSIGN);
    assert.equal(back.orderId, 21);
    assert.ok(Math.abs(back.dest.lat - 35.33) < 1e-6);
    assert.ok(Math.abs(back.dest.lng - 25.14) < 1e-6);

    const bare = M.encodeOrderMsg({type: M.ORDER_MSG.DISPATCH_ASSIGN, orderId: 22});
    assert.equal(bare.length, 6, 'no dest given - still the 1-byte "none" tail, same as a bare NOTIFY');
    assert.deepEqual(M.decodeOrderMsg(bare), {type: M.ORDER_MSG.DISPATCH_ASSIGN, orderId: 22, dest: null});

    const ack = M.encodeOrderMsg({type: M.ORDER_MSG.DISPATCH_ACK, orderId: 21});
    assert.equal(ack.length, 5);
    assert.deepEqual(M.decodeOrderMsg(ack), {type: M.ORDER_MSG.DISPATCH_ACK, orderId: 21});
});

test('decodeOrderMsg refuses anything too short, an unknown type, or a mismatched destination tail', () => {
    assert.equal(M.decodeOrderMsg(null), null);
    assert.equal(M.decodeOrderMsg(Uint8Array.of(1, 2, 3)), null);
    assert.equal(M.decodeOrderMsg(Uint8Array.of(99, 0, 0, 0, 1)), null, 'not one of our six types');
    // ACK/SECTOR_* must be exactly 5 bytes - extra bytes are not a destination they can have.
    assert.equal(M.decodeOrderMsg(Uint8Array.of(M.ORDER_MSG.ACK, 0, 0, 0, 1, 0)), null);
    // A NOTIFY tail that claims SECTOR but is the wrong length is dropped, not misread.
    assert.deepEqual(
        M.decodeOrderMsg(Uint8Array.of(M.ORDER_MSG.NOTIFY, 0, 0, 0, 1, M.ORDER_DEST.SECTOR, 0, 0)),
        {type: M.ORDER_MSG.NOTIFY, orderId: 1, dest: null}
    );
});

test('an order notify with a sector destination travels end to end through the same ToRadio/MeshPacket path as a position', () => {
    const payload = M.encodeOrderMsg({type: M.ORDER_MSG.NOTIFY, orderId: 123456, dest: {kind: 'sector', sectorId: 7}});
    const bytes = M.encodeToRadioPacket({portnum: M.PORT.PRIVATE, payload, id: 7, to: 0x570dee8c});
    const inner = bytes.slice(2);
    const pkt = M.decodeMeshPacket(inner);
    assert.equal(pkt.portnum, M.PORT.PRIVATE);
    assert.equal(pkt.to, 0x570dee8c);
    assert.deepEqual(M.decodeOrderMsg(pkt.payload), {type: M.ORDER_MSG.NOTIFY, orderId: 123456, dest: {kind: 'sector', sectorId: 7}});
});

test('a targeted downlink names its node in front of the plain message and round-trips (v3.514.4 broadcast downlink)', () => {
    const plain = M.encodeOrderMsg({type: M.ORDER_MSG.DISPATCH_ASSIGN, orderId: 42, dest: {kind: 'point', lat: 35.3387, lng: 25.1442}});
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.DISPATCH_ASSIGN, orderId: 42, dest: {kind: 'point', lat: 35.3387, lng: 25.1442}, target: 0x570dee8c});
    assert.deepEqual(Array.from(bytes.subarray(0, 5)), [0x80, 0x57, 0x0d, 0xee, 0x8c]);
    assert.deepEqual(Array.from(bytes.subarray(5)), Array.from(plain));
    const back = M.decodeOrderMsg(bytes);
    assert.equal(back.type, M.ORDER_MSG.DISPATCH_ASSIGN);
    assert.equal(back.orderId, 42);
    assert.equal(back.target, 0x570dee8c);
    assert.equal(back.dest.kind, 'point');
    assert.ok(Math.abs(back.dest.lat - 35.3387) < 1e-6);
    // The plain 5-byte kinds keep their exact-length rule behind the prefix.
    const sec = M.decodeOrderMsg(M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 7, target: 0xfffffffe}));
    assert.deepEqual(sec, {type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 7, target: 0xfffffffe});
    // Untargeted messages (the phone's acks) carry no target at all.
    assert.equal(M.decodeOrderMsg(M.encodeOrderMsg({type: M.ORDER_MSG.ACK, orderId: 3})).target, undefined);
    // A truncated or garbage prefix is not ours.
    assert.equal(M.decodeOrderMsg(Uint8Array.of(0x80, 1, 2, 3, 4)), null);
    assert.equal(M.decodeOrderMsg(Uint8Array.of(0x80, 1, 2, 3, 4, 99, 0, 0, 0, 1)), null);
});

test('the downlink ToRadio is a channel broadcast, so the channel key encrypts it, not PKI', () => {
    const payload = M.encodeOrderMsg({type: M.ORDER_MSG.NOTIFY, orderId: 5, target: 0x570dee8c});
    const toRadio = M.encodeToRadioPacket({portnum: M.PORT.PRIVATE, payload, id: 9});
    // ToRadio{packet = 1}: tag 0x0a, then a one-byte length (short packet), then the MeshPacket.
    assert.equal(toRadio[0], 0x0a);
    assert.equal(toRadio[1], toRadio.length - 2);
    const pkt = M.decodeMeshPacket(toRadio.subarray(2));
    assert.equal(pkt.to, 0xffffffff);
    assert.equal(M.decodeOrderMsg(pkt.payload).target, 0x570dee8c);
});

test('a dispatch step pressed offline is a plain 5-byte message (v3.517.0)', () => {
    for (const type of [M.ORDER_MSG.DISPATCH_DEPART, M.ORDER_MSG.DISPATCH_ARRIVE, M.ORDER_MSG.DISPATCH_COMPLETE]) {
        const bytes = M.encodeOrderMsg({type, orderId: 160});
        assert.equal(bytes.length, 5);
        assert.deepEqual(M.decodeOrderMsg(bytes), {type, orderId: 160});
    }
    assert.deepEqual([M.ORDER_MSG.DISPATCH_DEPART, M.ORDER_MSG.DISPATCH_ARRIVE, M.ORDER_MSG.DISPATCH_COMPLETE], [7, 8, 9]);
});

test('v3.518.0: SECTOR_ASSIGN carries the outline and name, to ~1 m, under the 233-byte payload', () => {
    const geo = [[35.24225, 25.17425], [35.24225, 25.1825], [35.2495, 25.1825], [35.2495, 25.17425]];
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 424, shape: {geo, label: 'Τομέας Β'}, target: 0x570dee8c});
    const back = M.decodeOrderMsg(bytes);
    assert.equal(back.type, M.ORDER_MSG.SECTOR_ASSIGN);
    assert.equal(back.orderId, 424);
    assert.equal(back.target, 0x570dee8c);
    assert.equal(back.shape.label, 'Τομέας Β');
    assert.equal(back.shape.geo.length, 4);
    back.shape.geo.forEach((p, i) => {
        assert.ok(Math.abs(p[0] - geo[i][0]) < 1e-5);
        assert.ok(Math.abs(p[1] - geo[i][1]) < 1e-5);
    });
});

test('v3.518.0: a big outline is thinned to 40 points and a long name cut on a character boundary', () => {
    const geo = Array.from({length: 120}, (_, i) => [35 + 0.01 * Math.cos(i / 19), 25 + 0.01 * Math.sin(i / 19)]);
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 1, shape: {geo, label: 'Πολύ μεγάλο όνομα τομέα αναζήτησης'}, target: 1});
    assert.ok(bytes.length <= 233);
    const back = M.decodeOrderMsg(bytes);
    assert.equal(back.shape.geo.length, 40);
    assert.ok(new TextEncoder().encode(back.shape.label).length <= 24);
    assert.ok('Πολύ μεγάλο όνομα τομέα αναζήτησης'.startsWith(back.shape.label));
});

test('v3.518.0: an outline too wide for the deltas, or with under 3 points, falls back to the bare id', () => {
    const wide = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 9, shape: {geo: [[35, 25], [36, 25], [36, 26]], label: 'x'}});
    assert.deepEqual(M.decodeOrderMsg(wide), {type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 9});
    const few = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 9, shape: {geo: [[35, 25], [35.1, 25]], label: 'x'}});
    assert.deepEqual(M.decodeOrderMsg(few), {type: M.ORDER_MSG.SECTOR_ASSIGN, orderId: 9});
});

test('v3.519.0: SECTOR_STEP carries the status it moves to and the one it was pressed from, 7 bytes', () => {
    const bytes = M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_STEP, orderId: 424, status: 'in_progress', from: 'en_route'});
    assert.equal(bytes.length, 7);
    assert.deepEqual(M.decodeOrderMsg(bytes), {type: M.ORDER_MSG.SECTOR_STEP, orderId: 424, status: 'in_progress', from: 'en_route'});
    const targeted = M.decodeOrderMsg(M.encodeOrderMsg({type: M.ORDER_MSG.SECTOR_STEP, orderId: 1, status: 'completed', from: 'in_progress', target: 5}));
    assert.equal(targeted.target, 5);
    assert.equal(M.decodeOrderMsg(Uint8Array.of(10, 0, 0, 0, 1, 9, 2)), null);
});

test('v3.522.0: FIELD_STATUS (SOS) round-trips with and without a fix; its receipt is 6 bytes', () => {
    const withFix = M.encodeOrderMsg({type: M.ORDER_MSG.FIELD_STATUS, orderId: 77, status: 'needs_help', tappedAt: 1796200000, fix: {lat: 35.1612345, lng: 24.9433, acc: 8}});
    assert.equal(withFix.length, 20);
    const a = M.decodeOrderMsg(withFix);
    assert.equal(a.status, 'needs_help');
    assert.equal(a.orderId, 77);
    assert.equal(a.tappedAt, 1796200000);
    assert.ok(Math.abs(a.fix.lat - 35.1612345) < 1e-7);
    assert.equal(a.fix.acc, 8);
    const noFix = M.decodeOrderMsg(M.encodeOrderMsg({type: M.ORDER_MSG.FIELD_STATUS, orderId: 77, status: 'on_way', tappedAt: 5, fix: null}));
    assert.deepEqual(noFix, {type: M.ORDER_MSG.FIELD_STATUS, orderId: 77, status: 'on_way', tappedAt: 5, fix: null});
    const unknownAcc = M.decodeOrderMsg(M.encodeOrderMsg({type: M.ORDER_MSG.FIELD_STATUS, orderId: 1, status: 'on_site', tappedAt: 5, fix: {lat: 1, lng: 2, acc: null}}));
    assert.equal(unknownAcc.fix.acc, null);
    const ack = M.encodeOrderMsg({type: M.ORDER_MSG.FIELD_STATUS_ACK, orderId: 77, status: 'needs_help', target: 9});
    assert.equal(ack.length, 11);
    assert.deepEqual(M.decodeOrderMsg(ack), {type: M.ORDER_MSG.FIELD_STATUS_ACK, orderId: 77, status: 'needs_help', target: 9});
});
