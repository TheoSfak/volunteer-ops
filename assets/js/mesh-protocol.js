/**
 * Meshtastic serial protocol, just enough of it (v3.427.0) - the part of the
 * LoRa gateway (assets/js/mesh-gateway.js) that has to be right and can be
 * tested without a radio.
 *
 * A Meshtastic node on a USB cable speaks protobuf messages, each in a frame:
 *
 *     0x94 0xC3  <length, 2 bytes big-endian>  <protobuf, length bytes>
 *
 * Bytes between frames are the node's own debug text and are skipped. The
 * computer starts the conversation with a ToRadio message holding
 * `want_config_id`; the node answers with its settings and its node list, ends
 * them with `config_complete_id`, and from then on sends every packet it hears
 * as a FromRadio message.
 *
 * Only the fields the gateway needs are decoded, by hand, so that the page
 * needs no protobuf library and nothing from a CDN at a command post that may
 * have lost its own internet. Field numbers are from the Meshtastic protobufs
 * (mesh.proto, portnums.proto):
 *
 *   ToRadio    want_config_id = 3
 *   FromRadio  id = 1, packet = 2, my_info = 3, node_info = 4,
 *              config_complete_id = 7
 *   MeshPacket from = 1, to = 2, channel = 3, decoded = 4, encrypted = 5,
 *              id = 6, rx_time = 7, rx_snr = 8, hop_limit = 9, rx_rssi = 12,
 *              hop_start = 15
 *   Data       portnum = 1, payload = 2
 *   Position   latitude_i = 1, longitude_i = 2, altitude = 3, time = 4,
 *              ground_speed = 15, sats_in_view = 19, precision_bits = 23
 *
 * The node's settings (FromRadio.config) are never decoded or kept: they
 * contain the node's private key.
 *
 * The pure functions are exported for Node (tests/js/mesh-protocol.test.js).
 *
 * Over BLE (assets/js/mesh-ble.js) there is no 0x94 0xC3 frame at all: a GATT
 * characteristic read/write already carries exactly one message, so the same
 * ToRadio/FromRadio bytes go through MP.encodeVarint(3, id) / decodeFromRadio
 * directly - frame()/FrameReader are serial-only. See the BLE map below.
 */
(function (root) {
    'use strict';

    const START1 = 0x94;
    const START2 = 0xC3;
    // MAX_TO_FROM_RADIO_SIZE in the firmware: a longer "length" is line noise.
    const MAX_FRAME = 512;

    // PRIVATE_APP = 256: Meshtastic's own "yours to define" port number, reserved
    // in their portnums.proto for exactly this - an app's own payload that no
    // other node or app on the mesh tries to interpret. See ORDER_MSG below.
    const PORT = {TEXT: 1, POSITION: 3, NODEINFO: 4, ALERT: 11, TELEMETRY: 67, PRIVATE: 256};

    // The node's GATT service and its three characteristics (from the official
    // meshtastic-sdk's transport-ble docs, not from any of their code: these are
    // just identifiers, the same way a URL or a port number is).
    const BLE = {
        SERVICE: '6ba1b218-15a8-461f-9fa8-5dcae273eafd',
        FROMRADIO: '2c55e69e-4993-11ed-b878-0242ac120002',   // read: one FromRadio per read, empty = queue drained
        TORADIO: 'f75c76d2-129e-4dad-a1dd-7866124401e7',      // write: one ToRadio per write
        FROMNUM: 'ed9da18c-a800-4f66-a670-aa7547e34453',      // notify: "something is waiting in fromradio"
    };

    // ── Wire format ─────────────────────────────────────────────────────────
    class Reader {
        constructor(bytes) {
            this.b = bytes;
            this.i = 0;
            this.dv = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
        }
        get done() { return this.i >= this.b.length; }
        // Low 32 bits of a varint. Every field read here fits in 32 bits; a
        // negative int32 is sent as ten bytes and its low word is the value.
        varint() {
            let lo = 0, shift = 0;
            for (let n = 0; n < 10; n++) {
                if (this.i >= this.b.length) throw new Error('truncated varint');
                const byte = this.b[this.i++];
                if (shift < 32) lo |= (byte & 0x7f) << shift;
                shift += 7;
                if (!(byte & 0x80)) return lo >>> 0;
            }
            throw new Error('varint too long');
        }
        fixed32() {
            if (this.i + 4 > this.b.length) throw new Error('truncated fixed32');
            const v = this.dv.getUint32(this.i, true);
            this.i += 4;
            return v;
        }
        take(n) {
            if (n < 0 || this.i + n > this.b.length) throw new Error('truncated field');
            const out = this.b.subarray(this.i, this.i + n);
            this.i += n;
            return out;
        }
        // The next field: {n: number, w: wire type, v: value}. v is a number for
        // varint (unsigned low word) and fixed32 (raw 32 bits), bytes otherwise.
        field() {
            const tag = this.varint();
            const n = tag >>> 3, w = tag & 7;
            if (w === 0) return {n, w, v: this.varint()};
            if (w === 5) return {n, w, v: this.fixed32()};
            if (w === 2) return {n, w, v: this.take(this.varint())};
            if (w === 1) { this.take(8); return {n, w, v: null}; }
            throw new Error('unsupported wire type ' + w);
        }
    }

    const asInt32 = v => v | 0;
    const f32 = raw => { const b = new DataView(new ArrayBuffer(4)); b.setUint32(0, raw >>> 0, true); return b.getFloat32(0, true); };

    // ── Frames ──────────────────────────────────────────────────────────────
    function frame(payload) {
        const out = new Uint8Array(4 + payload.length);
        out[0] = START1; out[1] = START2;
        out[2] = (payload.length >> 8) & 0xff; out[3] = payload.length & 0xff;
        out.set(payload, 4);
        return out;
    }

    /**
     * Cuts a stream of serial bytes into protobuf payloads. push() takes any
     * chunk, however the port happened to split it, and returns the frames
     * completed by it. Garbage between frames - the node prints debug lines - and
     * a header with an impossible length are skipped a byte at a time until the
     * next 0x94 0xC3.
     */
    class FrameReader {
        constructor() { this.buf = new Uint8Array(0); }
        push(chunk) {
            const joined = new Uint8Array(this.buf.length + chunk.length);
            joined.set(this.buf, 0);
            joined.set(chunk, this.buf.length);
            this.buf = joined;
            const frames = [];
            let pos = 0;
            for (;;) {
                while (pos < this.buf.length && this.buf[pos] !== START1) pos++;
                if (this.buf.length - pos < 4) break;
                if (this.buf[pos + 1] !== START2) { pos++; continue; }
                const len = (this.buf[pos + 2] << 8) | this.buf[pos + 3];
                if (len > MAX_FRAME) { pos++; continue; }
                if (this.buf.length - pos < 4 + len) break;
                frames.push(this.buf.slice(pos + 4, pos + 4 + len));
                pos += 4 + len;
            }
            this.buf = this.buf.slice(pos);
            return frames;
        }
    }

    // ── Decoding ────────────────────────────────────────────────────────────
    function decodePosition(bytes) {
        const r = new Reader(bytes);
        const p = {lat: null, lng: null, alt: null, time: null, precisionBits: null, groundSpeed: null, sats: null};
        let latI = null, lngI = null;
        while (!r.done) {
            const f = r.field();
            if (f.n === 1 && f.w === 5) latI = asInt32(f.v);
            else if (f.n === 2 && f.w === 5) lngI = asInt32(f.v);
            else if (f.n === 3 && f.w === 0) p.alt = asInt32(f.v);
            else if (f.n === 4 && f.w === 5) p.time = f.v;
            else if (f.n === 15 && f.w === 0) p.groundSpeed = f.v;
            else if (f.n === 19 && f.w === 0) p.sats = f.v;
            else if (f.n === 23 && f.w === 0) p.precisionBits = f.v;
        }
        // A node without a fix sends 0,0 (or nothing). Neither is a place.
        if (latI !== null && lngI !== null && !(latI === 0 && lngI === 0)) {
            p.lat = latI / 1e7;
            p.lng = lngI / 1e7;
        }
        return p;
    }

    function decodeMeshPacket(bytes) {
        const r = new Reader(bytes);
        const pkt = {
            from: null, to: null, id: null, channel: 0, rxTime: null, rxSnr: null, rxRssi: null,
            hopLimit: null, hopStart: null, portnum: null, payload: null, encrypted: false, position: null,
        };
        while (!r.done) {
            const f = r.field();
            if (f.n === 1 && f.w === 5) pkt.from = f.v;
            else if (f.n === 2 && f.w === 5) pkt.to = f.v;
            else if (f.n === 3 && f.w === 0) pkt.channel = f.v;
            else if (f.n === 4 && f.w === 2) {
                const d = new Reader(f.v);
                while (!d.done) {
                    const g = d.field();
                    if (g.n === 1 && g.w === 0) pkt.portnum = g.v;
                    else if (g.n === 2 && g.w === 2) pkt.payload = g.v;
                }
            }
            else if (f.n === 5 && f.w === 2) pkt.encrypted = true;
            else if (f.n === 6 && f.w === 5) pkt.id = f.v;
            else if (f.n === 7 && f.w === 5) pkt.rxTime = f.v;
            else if (f.n === 8 && f.w === 5) pkt.rxSnr = f32(f.v);
            else if (f.n === 9 && f.w === 0) pkt.hopLimit = f.v;
            else if (f.n === 12 && f.w === 0) pkt.rxRssi = asInt32(f.v);
            else if (f.n === 15 && f.w === 0) pkt.hopStart = f.v;
        }
        if (pkt.portnum === PORT.POSITION && pkt.payload) {
            try { pkt.position = decodePosition(pkt.payload); } catch (e) { pkt.position = null; }
        }
        return pkt;
    }

    function decodeNodeInfo(bytes) {
        const r = new Reader(bytes);
        const info = {num: null, longName: null, shortName: null, lastHeard: null, lat: null, lng: null};
        const text = b => new TextDecoder().decode(b);
        while (!r.done) {
            const f = r.field();
            if (f.n === 1 && f.w === 0) info.num = f.v;
            else if (f.n === 2 && f.w === 2) {
                const u = new Reader(f.v);
                while (!u.done) {
                    const g = u.field();
                    if (g.n === 2 && g.w === 2) info.longName = text(g.v);
                    else if (g.n === 3 && g.w === 2) info.shortName = text(g.v);
                }
            }
            else if (f.n === 3 && f.w === 2) {
                const p = decodePosition(f.v);
                info.lat = p.lat; info.lng = p.lng;
            }
            else if (f.n === 5 && f.w === 5) info.lastHeard = f.v;
        }
        return info;
    }

    /**
     * One FromRadio payload -> {type, ...}. Types: 'packet' (a MeshPacket heard
     * on the air), 'myInfo' (this node's own number), 'nodeInfo' (one entry of
     * the node's list), 'configComplete', 'other' (anything the gateway ignores,
     * settings included). A payload that cannot be read is {type: 'bad'}.
     */
    function decodeFromRadio(bytes) {
        try {
            const r = new Reader(bytes);
            while (!r.done) {
                const f = r.field();
                if (f.n === 2 && f.w === 2) return {type: 'packet', packet: decodeMeshPacket(f.v)};
                if (f.n === 3 && f.w === 2) {
                    const m = new Reader(f.v);
                    while (!m.done) {
                        const g = m.field();
                        if (g.n === 1 && g.w === 0) return {type: 'myInfo', nodeNum: g.v};
                    }
                    return {type: 'other'};
                }
                if (f.n === 4 && f.w === 2) return {type: 'nodeInfo', node: decodeNodeInfo(f.v)};
                if (f.n === 7 && f.w === 0) return {type: 'configComplete', id: f.v};
            }
            return {type: 'other'};
        } catch (e) {
            return {type: 'bad'};
        }
    }

    // ── Encoding (the one message the gateway sends; the rest is for tests) ─
    function varintBytes(value) {
        const out = [];
        let v = value >>> 0;
        while (v > 0x7f) { out.push((v & 0x7f) | 0x80); v >>>= 7; }
        out.push(v);
        return out;
    }
    function concat(parts) {
        const len = parts.reduce((n, p) => n + p.length, 0);
        const out = new Uint8Array(len);
        let o = 0;
        parts.forEach(p => { out.set(p, o); o += p.length; });
        return out;
    }
    const tagBytes = (n, w) => varintBytes((n << 3) | w);
    const encVarint = (n, v) => Uint8Array.from([...tagBytes(n, 0), ...varintBytes(v)]);
    const encFixed32 = (n, v) => {
        const b = new Uint8Array(4);
        new DataView(b.buffer).setUint32(0, v >>> 0, true);
        return concat([Uint8Array.from(tagBytes(n, 5)), b]);
    };
    const encBytes = (n, bytes) => concat([Uint8Array.from([...tagBytes(n, 2), ...varintBytes(bytes.length)]), bytes]);

    /** ToRadio{want_config_id}: asks the node to send its settings and node list. */
    function encodeWantConfig(id) {
        return frame(encVarint(3, id));
    }

    /**
     * ToRadio{heartbeat}: tells the node the computer is still there. A node on
     * a serial cable stops sending after about fifteen minutes of silence from
     * the host (the Python client sends one every five), so the gateway sends
     * one a minute.
     */
    function encodeHeartbeat() {
        return frame(Uint8Array.of(0x3a, 0x00));
    }

    /** ToRadio{disconnect}: a polite goodbye before the port is closed. */
    function encodeDisconnect() {
        return frame(Uint8Array.of(0x20, 0x01));
    }

    /** The 32 bytes of 0xC3 that wake a node that is asleep, sent before the first request. */
    function wakeBytes() {
        return new Uint8Array(32).fill(START2);
    }

    const enc = {
        varint: encVarint, fixed32: encFixed32, bytes: encBytes, concat,
        float32: (n, v) => { const b = new DataView(new ArrayBuffer(4)); b.setFloat32(0, v, true); return encFixed32(n, b.getUint32(0, true)); },
        int32: (n, v) => encVarint(n, v >>> 0),
    };

    /** Position protobuf, for building test packets. */
    function encodePosition(p) {
        const parts = [];
        if (p.lat != null) parts.push(enc.fixed32(1, Math.round(p.lat * 1e7) >>> 0));
        if (p.lng != null) parts.push(enc.fixed32(2, Math.round(p.lng * 1e7) >>> 0));
        if (p.alt != null) parts.push(enc.int32(3, p.alt));
        if (p.time != null) parts.push(enc.fixed32(4, p.time));
        if (p.groundSpeed != null) parts.push(enc.varint(15, p.groundSpeed));
        if (p.sats != null) parts.push(enc.varint(19, p.sats));
        if (p.precisionBits != null) parts.push(enc.varint(23, p.precisionBits));
        return concat(parts);
    }

    /** A MeshPacket carrying `payload` on `portnum`, wrapped in a FromRadio. */
    function encodeFromRadioPacket(p) {
        const data = concat([enc.varint(1, p.portnum), enc.bytes(2, p.payload)]);
        const parts = [enc.fixed32(1, p.from), enc.fixed32(2, p.to != null ? p.to : 0xffffffff), enc.bytes(4, data), enc.fixed32(6, p.id)];
        if (p.rxTime != null) parts.push(enc.fixed32(7, p.rxTime));
        if (p.rxSnr != null) parts.push(enc.float32(8, p.rxSnr));
        if (p.hopLimit != null) parts.push(enc.varint(9, p.hopLimit));
        if (p.rxRssi != null) parts.push(enc.int32(12, p.rxRssi));
        if (p.hopStart != null) parts.push(enc.varint(15, p.hopStart));
        return concat([enc.varint(1, p.fromRadioId || 1), enc.bytes(2, concat(parts))]);
    }

    /**
     * ToRadio{packet: MeshPacket} - the opposite direction from decodeMeshPacket:
     * this is the phone sending its OWN data (M2), not the node reporting what it
     * heard. Unframed, like encodeVarint(3, id) for want_config: write the result
     * straight to the BLE `toradio` characteristic, or wrap in frame() for serial.
     * No `from` - the node fills that in itself from its own node number.
     * Field numbers (packet=1, to=2, channel=3, decoded=4, id=6, want_ack=10)
     * checked against bytes a real ToRadio() from the Meshtastic protobufs wrote.
     */
    function encodeToRadioPacket(p) {
        const data = concat([enc.varint(1, p.portnum), enc.bytes(2, p.payload)]);
        const parts = [enc.fixed32(2, p.to != null ? p.to : 0xffffffff)];
        if (p.channel) parts.push(enc.varint(3, p.channel));
        parts.push(enc.bytes(4, data));
        parts.push(enc.fixed32(6, p.id));
        if (p.wantAck) parts.push(enc.varint(10, 1));
        return enc.bytes(1, concat(parts));
    }

    // ── M4/M5/M6: orders, sectors and dispatch points over the radio (PORT.PRIVATE) ──
    // Not a Meshtastic message - ours alone, so no protobuf. One type byte and
    // a plain big-endian uint32 id, same shape for the plain ones - ACK,
    // SECTOR_ASSIGN, SECTOR_ACK and DISPATCH_ACK are always exactly that, 5
    // bytes. NOTIFY and DISPATCH_ASSIGN alone may carry a few more bytes
    // naming where to go: LoRa airtime is scarce and shared, so even this
    // stays a handful of numbers, never the order's own text, and a volunteer
    // whose node is offline still looks the rest up server-side once back
    // online, same as before.
    // v3.517.0: a team's next step on a dispatch point - «Ξεκινάω», «Έφτασα»,
    // «Ολοκληρώθηκε» - pressed on a phone with no data, sent up the radio to
    // the command post (field -> gateway, plain 5 bytes like the acks).
    // v3.519.0: SECTOR_STEP - the same for a sector: 5-byte head, then the
    // status it moves TO and the status it was pressed FROM (SECTOR_STATUS
    // codes), one byte each - 7 bytes. FROM lets the server tell a repeat of
    // the same press (radio, then the phone's queue) from a real conflict.
    // v3.522.0: FIELD_STATUS - «Σε κίνηση» / «Επί τόπου» / SOS from a phone
    // with no data (field -> gateway). The id is the participation request;
    // then the status (FIELD_STATUS_CODES), the tap time (uint32 unix s), and,
    // when the phone had a fix, lat/lng int32 (1e-7 deg) + accuracy uint16 m
    // (0xffff = unknown): 10 or 20 bytes. FIELD_STATUS_ACK (gateway -> field,
    // targeted): the command post recorded it - id + status, 6 bytes - so the
    // phone stops resending and can say «έφτασε».
    const ORDER_MSG = {NOTIFY: 1, ACK: 2, SECTOR_ASSIGN: 3, SECTOR_ACK: 4, DISPATCH_ASSIGN: 5, DISPATCH_ACK: 6,
        DISPATCH_DEPART: 7, DISPATCH_ARRIVE: 8, DISPATCH_COMPLETE: 9, SECTOR_STEP: 10,
        FIELD_STATUS: 11, FIELD_STATUS_ACK: 12};
    const SECTOR_STATUS = ['', 'assigned', 'en_route', 'in_progress', 'completed', 'needs_recheck'];
    const FIELD_STATUS_CODES = ['', 'on_way', 'on_site', 'needs_help'];
    // The set that may carry an optional destination tail; everything else is
    // always the bare 5-byte head - SECTOR_ASSIGN/SECTOR_ACK need none of
    // their own (the id IS the sector, there is nowhere else it could point),
    // and an ack is never going anywhere.
    const HAS_DEST = new Set([ORDER_MSG.NOTIFY, ORDER_MSG.DISPATCH_ASSIGN]);
    const ORDER_DEST = {NONE: 0, SECTOR: 1, POINT: 2};
    // v3.514.4: the downlink goes as a CHANNEL BROADCAST with the target node
    // inside the payload, not as a MeshPacket addressed to that node. Firmware
    // 2.5+ encrypts a packet addressed to one node with PKI (that node's own
    // key pair) instead of the channel key, and the receiver can only decrypt
    // it if it already holds the SENDER's public key - a field node that has
    // never heard the command post's node drops it silently, no error, no NAK
    // (seen live: uplink broadcasts worked, every unicast downlink vanished).
    // A broadcast uses the channel key, exactly like the uplink that works.
    // Layout: 0x80, target node uint32 BE, then the plain message as before.
    const TARGETED = 0x80;

    // v3.518.0: a SECTOR_ASSIGN may carry the sector's own outline and name, so
    // a phone that lost its data before the sector was drawn can still put it
    // on the map and open its popup. Layout after the 5-byte head:
    //   0x03, vertex count n, anchor lat int32, anchor lng int32 (1e-7 deg),
    //   n x (dlat int16, dlng int16) from the anchor in 1e-5 deg (~1 m),
    //   label length byte, label UTF-8 (at most SHAPE_LABEL_BYTES).
    // At most SHAPE_MAX_VERTICES (an evenly spaced subset beyond that) keeps the
    // whole packet under Meshtastic's 233-byte payload: 5+5+10+160+1+24 = 205.
    const SHAPE_TAG = 3;
    const SHAPE_MAX_VERTICES = 40;
    const SHAPE_LABEL_BYTES = 24;

    function utf8Bytes(text, max) {
        const out = [];
        for (const ch of String(text || '')) {
            const b = Array.from(new TextEncoder().encode(ch));
            if (out.length + b.length > max) break;
            out.push(...b);
        }
        return Uint8Array.from(out);
    }

    /** {geo: [[lat, lng], ...], label} -> the tail bytes, or null when it cannot be sent (too few points, too wide). */
    function encodeShape(shape) {
        let pts = (shape && Array.isArray(shape.geo) ? shape.geo : [])
            .map(p => [Number(p[0]), Number(p[1])]).filter(p => isFinite(p[0]) && isFinite(p[1]));
        if (pts.length < 3) return null;
        if (pts.length > SHAPE_MAX_VERTICES) {
            const step = pts.length / SHAPE_MAX_VERTICES;
            pts = Array.from({length: SHAPE_MAX_VERTICES}, (_, i) => pts[Math.floor(i * step)]);
        }
        const aLat = Math.round(pts[0][0] * 1e7), aLng = Math.round(pts[0][1] * 1e7);
        const deltas = [];
        for (const p of pts) {
            const dLat = Math.round((Math.round(p[0] * 1e7) - aLat) / 100);
            const dLng = Math.round((Math.round(p[1] * 1e7) - aLng) / 100);
            if (Math.abs(dLat) > 32767 || Math.abs(dLng) > 32767) return null;
            deltas.push(dLat, dLng);
        }
        const label = utf8Bytes(shape.label, SHAPE_LABEL_BYTES);
        const out = new Uint8Array(2 + 8 + deltas.length * 2 + 1 + label.length);
        const dv = new DataView(out.buffer);
        out[0] = SHAPE_TAG;
        out[1] = pts.length;
        dv.setInt32(2, aLat, false);
        dv.setInt32(6, aLng, false);
        deltas.forEach((d, i) => dv.setInt16(10 + i * 2, d, false));
        const at = 10 + deltas.length * 2;
        out[at] = label.length;
        out.set(label, at + 1);
        return out;
    }

    /** The reverse of encodeShape(); null for anything malformed. */
    function decodeShape(bytes) {
        if (!bytes || bytes.length < 11 || bytes[0] !== SHAPE_TAG) return null;
        const n = bytes[1];
        const at = 10 + n * 4;
        if (n < 3 || bytes.length < at + 1) return null;
        const labelLen = bytes[at];
        if (bytes.length !== at + 1 + labelLen) return null;
        const dv = new DataView(bytes.buffer, bytes.byteOffset, bytes.length);
        const aLat = dv.getInt32(2, false), aLng = dv.getInt32(6, false);
        const geo = [];
        for (let i = 0; i < n; i++) {
            geo.push([(aLat + dv.getInt16(10 + i * 4, false) * 100) / 1e7, (aLng + dv.getInt16(12 + i * 4, false) * 100) / 1e7]);
        }
        let label = '';
        try { label = new TextDecoder().decode(bytes.subarray(at + 1, at + 1 + labelLen)); } catch (e) { label = ''; }
        return {geo, label};
    }

    /** {type, orderId, dest?, shape?, target?} -> bytes, to go as the Data.payload of a PORT.PRIVATE packet.
     * dest (NOTIFY/DISPATCH_ASSIGN only): null/omitted, {kind:'sector', sectorId}, or {kind:'point', lat, lng}.
     * shape (SECTOR_ASSIGN only): null/omitted, or {geo: [[lat, lng], ...], label}.
     * target: the node number this is meant for (only that phone acts on it); null/omitted = no prefix. */
    function encodeOrderMsg(m) {
        if (m.target != null) {
            const pre = new Uint8Array(5);
            pre[0] = TARGETED;
            new DataView(pre.buffer).setUint32(1, m.target >>> 0, false);
            return concat([pre, encodeOrderMsg(Object.assign({}, m, {target: null}))]);
        }
        const head = new Uint8Array(5);
        head[0] = m.type & 0xff;
        new DataView(head.buffer).setUint32(1, m.orderId >>> 0, false);
        if (m.type === ORDER_MSG.SECTOR_STEP) {
            return concat([head, Uint8Array.of(Math.max(0, SECTOR_STATUS.indexOf(m.status)), Math.max(0, SECTOR_STATUS.indexOf(m.from)))]);
        }
        if (m.type === ORDER_MSG.FIELD_STATUS_ACK) {
            return concat([head, Uint8Array.of(Math.max(0, FIELD_STATUS_CODES.indexOf(m.status)))]);
        }
        if (m.type === ORDER_MSG.FIELD_STATUS) {
            const fix = m.fix && isFinite(m.fix.lat) && isFinite(m.fix.lng) ? m.fix : null;
            const out = new Uint8Array(fix ? 15 : 5);
            const dv = new DataView(out.buffer);
            out[0] = Math.max(0, FIELD_STATUS_CODES.indexOf(m.status));
            dv.setUint32(1, (m.tappedAt >>> 0), false);
            if (fix) {
                dv.setInt32(5, Math.round(fix.lat * 1e7), false);
                dv.setInt32(9, Math.round(fix.lng * 1e7), false);
                const acc = fix.acc === null || fix.acc === undefined || !isFinite(fix.acc) ? 0xffff : Math.min(0xfffe, Math.max(0, Math.round(fix.acc)));
                dv.setUint16(13, acc, false);
            }
            return concat([head, out]);
        }
        if (m.type === ORDER_MSG.SECTOR_ASSIGN && m.shape) {
            const tail = encodeShape(m.shape);
            return tail ? concat([head, tail]) : head;
        }
        if (!HAS_DEST.has(m.type)) return head;

        const dest = m.dest;
        let tail;
        if (!dest) {
            tail = Uint8Array.of(ORDER_DEST.NONE);
        } else if (dest.kind === 'sector') {
            tail = new Uint8Array(5);
            tail[0] = ORDER_DEST.SECTOR;
            new DataView(tail.buffer).setUint32(1, dest.sectorId >>> 0, false);
        } else if (dest.kind === 'point') {
            tail = new Uint8Array(9);
            tail[0] = ORDER_DEST.POINT;
            const dv = new DataView(tail.buffer);
            dv.setInt32(1, Math.round(dest.lat * 1e7), false);
            dv.setInt32(5, Math.round(dest.lng * 1e7), false);
        } else {
            tail = Uint8Array.of(ORDER_DEST.NONE);
        }
        return concat([head, tail]);
    }

    /**
     * The reverse. {type, orderId} for the plain 5-byte kinds (exactly 5
     * bytes); {type, orderId, dest} for NOTIFY/DISPATCH_ASSIGN, dest null
     * when there was none or the tail could not be read. null for anything
     * not ours.
     */
    function decodeOrderMsg(bytes) {
        if (!bytes || bytes.length < 5) return null;
        if (bytes[0] === TARGETED) {
            if (bytes.length < 10) return null;
            const inner = decodeOrderMsg(bytes.subarray(5));
            if (!inner) return null;
            inner.target = new DataView(bytes.buffer, bytes.byteOffset, 5).getUint32(1, false);
            return inner;
        }
        const type = bytes[0];
        if (!Object.values(ORDER_MSG).includes(type)) return null;
        const orderId = new DataView(bytes.buffer, bytes.byteOffset, 5).getUint32(1, false);
        if (type === ORDER_MSG.SECTOR_STEP) {
            const status = SECTOR_STATUS[bytes[5]], from = SECTOR_STATUS[bytes[6]];
            return bytes.length === 7 && status && from ? {type, orderId, status, from} : null;
        }
        if (type === ORDER_MSG.FIELD_STATUS_ACK) {
            const status = FIELD_STATUS_CODES[bytes[5]];
            return bytes.length === 6 && status ? {type, orderId, status} : null;
        }
        if (type === ORDER_MSG.FIELD_STATUS) {
            if (bytes.length !== 10 && bytes.length !== 20) return null;
            const status = FIELD_STATUS_CODES[bytes[5]];
            if (!status) return null;
            const dv = new DataView(bytes.buffer, bytes.byteOffset, bytes.length);
            const out = {type, orderId, status, tappedAt: dv.getUint32(6, false), fix: null};
            if (bytes.length === 20) {
                const acc = dv.getUint16(18, false);
                out.fix = {lat: dv.getInt32(10, false) / 1e7, lng: dv.getInt32(14, false) / 1e7, acc: acc === 0xffff ? null : acc};
            }
            return out;
        }
        if (type === ORDER_MSG.SECTOR_ASSIGN && bytes.length > 5) {
            const shape = decodeShape(bytes.subarray(5));
            return shape ? {type, orderId, shape} : null;
        }
        if (!HAS_DEST.has(type)) {
            return bytes.length === 5 ? {type, orderId} : null;
        }
        if (bytes.length === 5) return {type, orderId, dest: null};
        const destKind = bytes[5];
        if (destKind === ORDER_DEST.SECTOR && bytes.length === 10) {
            const sectorId = new DataView(bytes.buffer, bytes.byteOffset + 6, 4).getUint32(0, false);
            return {type, orderId, dest: {kind: 'sector', sectorId}};
        }
        if (destKind === ORDER_DEST.POINT && bytes.length === 14) {
            const dv = new DataView(bytes.buffer, bytes.byteOffset + 6, 8);
            return {type, orderId, dest: {kind: 'point', lat: dv.getInt32(0, false) / 1e7, lng: dv.getInt32(4, false) / 1e7}};
        }
        return {type, orderId, dest: null};
    }

    // ── What the gateway makes of it ────────────────────────────────────────
    /** "!570dee8c": how Meshtastic shows a node number everywhere. */
    function nodeHex(num) {
        return '!' + (num >>> 0).toString(16).padStart(8, '0');
    }

    /** Hops a packet travelled: what it started with minus what is left. */
    function hopsOf(pkt) {
        return (pkt.hopStart != null && pkt.hopLimit != null && pkt.hopStart >= pkt.hopLimit)
            ? pkt.hopStart - pkt.hopLimit : null;
    }

    /**
     * A heard packet -> the record mesh-ingest.php takes, or null when it is not
     * a position with a place in it. Only positions leave the page: texts and
     * telemetry from strangers on a shared channel are none of our business.
     *
     * `nowMs` is the computer's clock. The position's own `time` (the node's
     * GPS clock) says how old the fix is; when it is missing, in the future or
     * more than two hours old the node's clock is not to be trusted and the fix
     * counts as just taken - the server drops anything older than half an hour
     * on its own account.
     */
    function positionRecord(pkt, nowMs) {
        if (!pkt || pkt.portnum !== PORT.POSITION || !pkt.position || pkt.position.lat === null) return null;
        if (pkt.from === null || pkt.id === null) return null;
        const p = pkt.position;
        let ageS = 0;
        if (p.time && p.time > 1.6e9) {
            const a = Math.round(nowMs / 1000 - p.time);
            if (a >= 0 && a <= 7200) ageS = a;
        }
        return {
            node: pkt.from >>> 0,
            id: pkt.id >>> 0,
            lat: p.lat,
            lng: p.lng,
            prec: p.precisionBits,
            age_s: ageS,
            speed: p.groundSpeed,
            snr: pkt.rxSnr,
            rssi: pkt.rxRssi,
            hops: hopsOf(pkt),
        };
    }

    const api = {
        START1, START2, MAX_FRAME, PORT, BLE, ORDER_MSG, ORDER_DEST,
        frame, FrameReader, encodeWantConfig, encodeHeartbeat, encodeDisconnect, wakeBytes,
        decodeFromRadio, decodeMeshPacket, decodePosition, decodeNodeInfo,
        nodeHex, hopsOf, positionRecord, encodePosition, encodeToRadioPacket, encodeOrderMsg, decodeOrderMsg,
        // For tests: build the bytes a node would send.
        encodeFromRadioPacket, encodeFixed32: enc.fixed32, encodeVarint: enc.varint, encodeBytes: enc.bytes, concat,
    };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    root.MeshProtocol = api;
})(typeof window !== 'undefined' ? window : globalThis);
