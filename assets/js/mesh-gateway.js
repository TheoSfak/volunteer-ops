/**
 * The LoRa gateway at the command post (v3.427.0): the Action Room page holds
 * a Meshtastic node on its USB cable, over Web Serial, and forwards the
 * positions the node hears to mesh-ingest.php. Nothing is installed; the page
 * is the gateway. See includes/functions-mesh.php for what the server does
 * with them and assets/js/mesh-protocol.js for the bytes.
 *
 * The page stays the gateway for as long as it is open and the cable is in:
 * closing the window of this feature changes nothing, and a port that was
 * granted once is reopened by itself when the page loads again.
 *
 * Web Serial gives one program the port at a time. While this page holds it, a
 * second program (the Meshtastic app, a flasher, `meshtastic --info`) gets
 * "access denied" - and the other way round.
 *
 * The page that loads this file (war-room.php) calls MeshGateway.init() with
 * what it owns: the mission, a post() for its CSRF-protected endpoints, t() and
 * escapeHtml(). The pure bookkeeping is exported for Node
 * (tests/js/mesh-gateway.test.js).
 */
(function (root) {
    'use strict';

    const MP = root.MeshProtocol || (typeof require === 'function' ? require('./mesh-protocol.js') : null);

    const BAUD_RATE = 115200;
    const FLUSH_EVERY_MS = 4000;
    const HEARTBEAT_EVERY_MS = 60000;
    const NODES_EVERY_MS = 10000;
    const BATCH_SIZE = 50;
    // The same radio packet is heard again when another node repeats it; only
    // this many recent ones are remembered, which is hours of traffic.
    const SEEN_MAX = 2000;
    // A page that cannot reach the server keeps this many records waiting; past
    // it the oldest go, as the fix of an hour ago is worth less than the new one.
    const QUEUE_MAX = 500;
    const AUTO_KEY = 'vo_mesh_gateway_auto';
    // v3.516.0: automatic downlink to people whose phones are offline (see
    // meshAutoPending() in includes/functions-mesh.php for who and what). On
    // unless command staff switched it off on this computer.
    const AUTO_SEND_KEY = 'vo_mesh_gateway_autosend';
    const AUTO_EVERY_MS = 20000;
    // Not acked by radio yet: once more after this long, at most AUTO_MAX_TRIES
    // times in all - the phone may be out of range, and LoRa airtime is shared.
    const AUTO_RESEND_MS = 120000;
    const AUTO_MAX_TRIES = 3;
    // Between two writes of one round, so the node's transmit queue never
    // receives a burst (each packet takes ~1 s of air on LongFast).
    const AUTO_GAP_MS = 3000;

    // ── Pure bookkeeping ────────────────────────────────────────────────────
    /** Remembers which (node, packet id) pairs were already taken. */
    class SeenSet {
        constructor(max) { this.max = max || SEEN_MAX; this.set = new Set(); }
        // True the first time a pair is offered, false after.
        add(node, id) {
            const key = (node >>> 0) + ':' + (id >>> 0);
            if (this.set.has(key)) return false;
            this.set.add(key);
            if (this.set.size > this.max) this.set.delete(this.set.values().next().value);
            return true;
        }
    }

    /** Records waiting for the server: take() hands out a batch, giveBack() returns it after a failure. */
    class SendQueue {
        constructor(max) { this.max = max || QUEUE_MAX; this.items = []; }
        push(rec) {
            this.items.push(rec);
            if (this.items.length > this.max) this.items.splice(0, this.items.length - this.max);
        }
        get length() { return this.items.length; }
        take(n) { return this.items.splice(0, n); }
        giveBack(batch) { this.items.unshift(...batch); if (this.items.length > this.max) this.items.splice(0, this.items.length - this.max); }
    }

    /**
     * v3.516.0: what the automatic downlink already sent - key "node:kind:id"
     * -> {tries, lastAt}. due() says whether to send it (again) now; forget()
     * drops whatever the server no longer lists (acked, deleted, or the phone
     * back online), so a later new item with nothing in common starts fresh.
     */
    class AutoSendLog {
        constructor(resendMs, maxTries) {
            this.resendMs = resendMs == null ? AUTO_RESEND_MS : resendMs;
            this.maxTries = maxTries == null ? AUTO_MAX_TRIES : maxTries;
            this.map = new Map();
        }
        due(key, now) {
            const e = this.map.get(key);
            if (!e) return true;
            return e.tries < this.maxTries && now - e.lastAt >= this.resendMs;
        }
        mark(key, now) {
            const e = this.map.get(key);
            this.map.set(key, {tries: (e ? e.tries : 0) + 1, lastAt: now});
        }
        forget(activeKeys) {
            const keep = new Set(activeKeys);
            Array.from(this.map.keys()).forEach(k => { if (!keep.has(k)) this.map.delete(k); });
        }
    }

    /** The server's auto_pending answer -> one flat list of {key, kind, node, item}. */
    function autoItems(people) {
        const out = [];
        (people || []).forEach(p => {
            const node = p.node >>> 0;
            (p.dispatches || []).forEach(item => out.push({key: node + ':dispatch:' + item.id, kind: 'dispatch', node, item}));
            (p.orders || []).forEach(item => out.push({key: node + ':order:' + item.id, kind: 'order', node, item}));
            (p.sectors || []).forEach(item => out.push({key: node + ':sector:' + item.id, kind: 'sector', node, item}));
        });
        return out;
    }

    /** "12 s", "4 min", "2 h" from seconds. Language-neutral on purpose; the units are universal. */
    function ageText(seconds) {
        if (seconds === null || seconds === undefined) return '';
        if (seconds < 60) return Math.max(0, Math.round(seconds)) + ' s';
        if (seconds < 3600) return Math.round(seconds / 60) + ' min';
        return Math.round(seconds / 3600) + ' h';
    }

    /** "SNR 6.5 dB · −97 dBm · 1 hop" with whatever is known. */
    function signalText(node) {
        const parts = [];
        if (node.snr !== null && node.snr !== undefined) parts.push('SNR ' + node.snr + ' dB');
        if (node.rssi !== null && node.rssi !== undefined) parts.push(node.rssi + ' dBm');
        if (node.hops !== null && node.hops !== undefined) parts.push(node.hops + ' hop');
        return parts.join(' · ');
    }

    // ── The gateway ─────────────────────────────────────────────────────────
    const seen = new SeenSet();
    const queue = new SendQueue();
    const state = {
        phase: 'idle',      // idle | connecting | listening | lost | error
        error: '',
        ownNode: null,      // {num, name}
        heard: 0,           // positions the radio heard
        sent: 0,            // records the server acknowledged
        recorded: 0,        // ...of which became a position
        lastSummary: null,
        bound: [], heardUnbound: [], people: [],
        // M4: which bound node's order picker is open, and what it loaded -
        // null orders means "loading", [] means "nothing pending".
        orderPicker: {node: null, orders: null},
        // M5: the sector-assignment counterpart, same shape.
        sectorPicker: {node: null, sectors: null},
        // M6: the dispatch-point counterpart, same shape again.
        dispatchPicker: {node: null, dispatches: null},
        // v3.516.0: the automatic downlink - on/off, and its last round's line.
        autoSend: true,
        autoLast: '',
    };
    try { state.autoSend = localStorage.getItem(AUTO_SEND_KEY) !== '0'; } catch (e) { /* private window */ }
    const autoLog = new AutoSendLog();
    let autoBusy = false;
    let host = null;
    let port = null, reader = null, writer = null;
    let frames = null;
    let timers = {flush: null, heartbeat: null, nodes: null, auto: null};
    let flushing = false, closing = false;
    let myNum = null;

    function setPhase(phase, error) {
        state.phase = phase;
        state.error = error || '';
        render();
    }

    // Throws when there is no node connected, rather than silently doing
    // nothing: the heartbeat/want_config callers already .catch() and do not
    // care, but M4's sendOrderOverMesh() needs this to tell command staff the
    // truth - found live, clicking "send" with no node connected quietly
    // showed "sent" with nothing actually transmitted.
    async function write(bytes) {
        if (!writer) throw new Error('not connected');
        await writer.write(bytes);
    }

    /**
     * A ToRadio{packet} to this laptop's node, over SERIAL: it must go inside
     * the 0x94 0xC3 <len> frame. encodeToRadioPacket() is unframed (BLE writes
     * it as is), and unframed bytes on the serial line are skipped by the node
     * as debug noise - the write "succeeds" and nothing is ever transmitted.
     * That was the whole downlink bug (v3.513.0-v3.514.2): every order, sector
     * and dispatch point written here was silently dropped by the node.
     */
    function packetFrame(p) {
        return MP.frame(MP.encodeToRadioPacket(p));
    }

    async function connect(existingPort) {
        if (!('serial' in navigator)) return;
        closing = false;
        setPhase('connecting');
        try {
            port = existingPort || await navigator.serial.requestPort();
            await port.open({baudRate: BAUD_RATE});
            // DTR high, not low: a native-USB CDC-ACM board (the ThinkNode-M3 is
            // nRF52840) commonly gates its serial stream on DTR being asserted -
            // the firmware only starts writing to the endpoint once the host says
            // "I'm listening". Low was chosen to protect auto-reset boards (classic
            // Arduino/CH340 adapters toggle into the bootloader on a DTR edge), but
            // that is a different class of hardware from this one, and asserting
            // true is what let the earlier raw pyserial test (which defaults DTR
            // true) receive data at all, while this code's own `listening` state
            // never got a single byte back through a real navigator.serial
            // connection (confirmed via console logging: reader.read() never
            // resolved even once - a real receive problem, not a parsing one).
            try { await port.setSignals({dataTerminalReady: true, requestToSend: true}); } catch (e) { /* not every adapter has them */ }
            frames = new MP.FrameReader();
            writer = port.writable.getWriter();
            reader = port.readable.getReader();
            try { localStorage.setItem(AUTO_KEY, '1'); } catch (e) { /* private window */ }
            await write(MP.wakeBytes());
            await write(MP.encodeWantConfig((Math.random() * 0xffffffff) >>> 0 || 1));
            timers.heartbeat = setInterval(() => { write(MP.encodeHeartbeat()).catch(() => {}); }, HEARTBEAT_EVERY_MS);
            timers.flush = setInterval(flush, FLUSH_EVERY_MS);
            timers.auto = setInterval(autoRound, AUTO_EVERY_MS);
            setPhase('listening');
            readLoop();
        } catch (e) {
            await release();
            setPhase('error', e && e.message ? e.message : String(e));
        }
    }

    async function readLoop() {
        const mine = reader;
        try {
            for (;;) {
                const {value, done} = await mine.read();
                if (done) break;
                if (value && value.length) handleBytes(value);
            }
        } catch (e) {
            if (!closing) { await release(); setPhase('lost', e && e.message ? e.message : ''); return; }
        }
        if (!closing) { await release(); setPhase('lost'); }
    }

    function handleBytes(chunk) {
        frames.push(chunk).forEach(payload => {
            const msg = MP.decodeFromRadio(payload);
            if (msg.type === 'myInfo') {
                myNum = msg.nodeNum;
                state.ownNode = {num: myNum, name: MP.nodeHex(myNum)};
                render();
            } else if (msg.type === 'nodeInfo' && msg.node.num === myNum && myNum !== null) {
                state.ownNode = {num: myNum, name: (msg.node.longName || msg.node.shortName || '') + ' ' + MP.nodeHex(myNum)};
                render();
            } else if (msg.type === 'packet' && msg.packet.portnum === MP.PORT.PRIVATE) {
                // M4/M5/M6: an order's, a sector's or a dispatch point's
                // "Ελήφθη" arriving by radio instead of the app. Same dedupe
                // set as positions - a repeated/relayed ack must not call
                // receiveMission{Order,Sector,Dispatch}() twice (harmless,
                // since all three are idempotent, but there is no reason to
                // spam the request).
                const order = MP.decodeOrderMsg(msg.packet.payload);
                const node = msg.packet.from;
                if (node === myNum || !seen.add(node, msg.packet.id)) return;
                // v3.520.0: ours, but not a message this code knows - in the
                // field that meant a phone on a newer release than this page,
                // and it used to vanish without a trace.
                if (!order) {
                    const p = msg.packet.payload;
                    if (p && p.length >= 5 && p.length <= 233) report(host.t('mesh.toast_unknown_message'), false);
                    return;
                }
                if (order.type === MP.ORDER_MSG.ACK) {
                    if (host) host.post({action: 'order_ack', node, order_id: order.orderId}).then(res => {
                        report(res && res.ok ? host.t('mesh.toast_order_acked', {id: order.orderId}) : (res && res.error) || host.t('common.failed'),
                            !!(res && res.ok));
                    });
                } else if (order.type === MP.ORDER_MSG.SECTOR_ACK) {
                    if (host) host.post({action: 'sector_ack', node, sector_id: order.orderId}).then(res => {
                        report(res && res.ok ? host.t('mesh.toast_sector_acked', {id: order.orderId}) : (res && res.error) || host.t('common.failed'),
                            !!(res && res.ok));
                    });
                } else if (order.type === MP.ORDER_MSG.DISPATCH_DEPART || order.type === MP.ORDER_MSG.DISPATCH_ARRIVE || order.type === MP.ORDER_MSG.DISPATCH_COMPLETE) {
                    // v3.517.0: the team's next step, pressed with no data.
                    const step = order.type === MP.ORDER_MSG.DISPATCH_DEPART ? 'depart' : (order.type === MP.ORDER_MSG.DISPATCH_ARRIVE ? 'arrive' : 'complete');
                    if (host) host.post({action: 'dispatch_step', node, dispatch_id: order.orderId, step}).then(res => {
                        report(res && res.ok ? host.t('mesh.toast_dispatch_step', {id: order.orderId, step: host.t(step === 'depart' ? 'popup.step.depart' : (step === 'arrive' ? 'popup.step.arrive' : 'popup.step.finish'))}) : (res && res.error) || host.t('common.failed'),
                            !!(res && res.ok));
                    });
                } else if (order.type === MP.ORDER_MSG.SECTOR_STEP) {
                    // v3.519.0: the same for a sector.
                    if (host) host.post({action: 'sector_step', node, sector_id: order.orderId, status: order.status, from: order.from}).then(res => {
                        report(res && res.ok ? host.t('mesh.toast_sector_step', {id: order.orderId, status: host.t('sector.status.' + order.status)}) : (res && res.error) || host.t('common.failed'),
                            !!(res && res.ok));
                    });
                } else if (order.type === MP.ORDER_MSG.FIELD_STATUS) {
                    // v3.522.0: «Σε κίνηση» / «Επί τόπου» / SOS by radio. Once the
                    // server has it, a receipt goes back to that phone alone, so
                    // it stops resending and tells its holder help was called.
                    const fix = order.fix;
                    if (host) host.post({
                        action: 'field_status', node, pr_id: order.orderId, status: order.status, tapped_at: order.tappedAt,
                        lat: fix ? fix.lat : '', lng: fix ? fix.lng : '', accuracy: fix && fix.acc !== null ? fix.acc : '',
                    }).then(res => {
                        const ok = !!(res && res.ok);
                        report(ok
                            ? host.t(order.status === 'needs_help' ? 'mesh.toast_sos' : 'mesh.toast_field_status', {name: res.name || MP.nodeHex(node), status: res.label || order.status})
                            : (res && res.error) || host.t('common.failed'), ok);
                        if (ok) {
                            write(packetFrame({
                                portnum: MP.PORT.PRIVATE,
                                payload: MP.encodeOrderMsg({type: MP.ORDER_MSG.FIELD_STATUS_ACK, orderId: order.orderId, status: order.status, target: node}),
                                id: (Math.random() * 0xffffffff) >>> 0 || 1,
                            })).catch(() => {});
                        }
                    });
                } else if (order.type === MP.ORDER_MSG.DISPATCH_ACK) {
                    if (host) host.post({action: 'dispatch_ack', node, dispatch_id: order.orderId}).then(res => {
                        report(res && res.ok ? host.t('mesh.toast_dispatch_acked', {id: order.orderId}) : (res && res.error) || host.t('common.failed'),
                            !!(res && res.ok));
                    });
                }
            } else if (msg.type === 'packet') {
                const rec = MP.positionRecord(msg.packet, Date.now());
                // The gateway's own node reports itself too; its position is
                // the command post's, not a rescuer's.
                if (!rec || rec.node === myNum || !seen.add(rec.node, rec.id)) return;
                state.heard++;
                queue.push(rec);
                render();
            }
        });
    }

    async function release() {
        clearInterval(timers.heartbeat); clearInterval(timers.flush); clearInterval(timers.auto);
        timers.heartbeat = timers.flush = timers.auto = null;
        try { if (reader) { await reader.cancel(); reader.releaseLock(); } } catch (e) { /* already gone */ }
        try { if (writer) { await writer.close(); } } catch (e) { /* already gone */ }
        try { if (port) await port.close(); } catch (e) { /* already gone */ }
        reader = writer = port = null;
    }

    async function disconnect() {
        closing = true;
        try { await write(MP.encodeDisconnect()); } catch (e) { /* the cable may be out */ }
        await release();
        try { localStorage.removeItem(AUTO_KEY); } catch (e) { /* private window */ }
        state.ownNode = null; myNum = null;
        setPhase('idle');
    }

    function flush() {
        if (flushing || !queue.length || !host) return;
        flushing = true;
        const batch = queue.take(BATCH_SIZE);
        host.post({action: 'ingest', packets: JSON.stringify(batch)}).then(res => {
            if (!res || !res.ok) { queue.giveBack(batch); return; }
            state.sent += batch.length;
            state.recorded += res.recorded || 0;
            state.lastSummary = res;
            render();
        }).catch(() => queue.giveBack(batch)).finally(() => { flushing = false; });
    }

    function loadNodes() {
        if (!host) return Promise.resolve();
        return host.post({action: 'nodes'}).then(res => {
            if (!res || !res.ok) return;
            state.bound = res.bound || [];
            state.heardUnbound = res.heard || [];
            state.people = res.people || [];
            render();
        });
    }

    /** M4: toggles the order list under one bound node; fetched once per open, not kept fresh. */
    function toggleOrderPicker(node) {
        if (state.orderPicker.node === node) {
            state.orderPicker = {node: null, orders: null};
            render();
            return;
        }
        state.orderPicker = {node, orders: null};
        render();
        host.post({action: 'pending_orders', node}).then(res => {
            if (state.orderPicker.node !== node) return; // picked another node, or closed, while this was in flight
            state.orderPicker = {node, orders: (res && res.ok) ? res.orders : []};
            render();
        });
    }

    /**
     * M4: writes an order-notify meant for one node. Since v3.514.4 it goes
     * out as a channel broadcast with that node's number inside the payload
     * (see TARGETED in mesh-protocol.js for why unicast never arrived); only
     * the phone whose node matches acts on it. M5: a 'route' order's dest (its first waypoint, from
     * meshPendingOrders()) rides along if the currently loaded picker has one
     * for this order - looked up here rather than threaded through the click
     * event, since the list is already in state and a stale id just finds
     * nothing.
     */
    function sendOrderOverMesh(node, orderId) {
        const order = (state.orderPicker.orders || []).find(o => o.id === orderId);
        write(packetFrame({
            portnum: MP.PORT.PRIVATE,
            payload: MP.encodeOrderMsg({type: MP.ORDER_MSG.NOTIFY, orderId, dest: order ? order.dest : null, target: node}),
            id: (Math.random() * 0xffffffff) >>> 0 || 1,
        })).then(() => message(t('mesh.toast_order_sent', {id: orderId}), 'text-success'))
            .catch(e => message((e && e.message) || t('common.failed'), 'text-danger'));
    }

    /** M5: the sector-assignment counterpart of toggleOrderPicker(). */
    function toggleSectorPicker(node) {
        if (state.sectorPicker.node === node) {
            state.sectorPicker = {node: null, sectors: null};
            render();
            return;
        }
        state.sectorPicker = {node, sectors: null};
        render();
        host.post({action: 'pending_sectors', node}).then(res => {
            if (state.sectorPicker.node !== node) return;
            state.sectorPicker = {node, sectors: (res && res.ok) ? res.sectors : []};
            render();
        });
    }

    /** M5: SECTOR_ASSIGN. v3.518.0: with the sector's outline and name (meshPendingSectors()'s geo/label), since the phone very often lost its data before the sector was drawn. */
    function sendSectorOverMesh(node, sectorId) {
        const s = (state.sectorPicker.sectors || []).find(x => x.id === sectorId);
        write(downlinkBytes('sector', node, s || {id: sectorId}))
            .then(() => message(t('mesh.toast_sector_sent', {id: sectorId}), 'text-success'))
            .catch(e => message((e && e.message) || t('common.failed'), 'text-danger'));
    }

    /** M6: the dispatch-point counterpart of toggleOrderPicker()/toggleSectorPicker(). */
    function toggleDispatchPicker(node) {
        if (state.dispatchPicker.node === node) {
            state.dispatchPicker = {node: null, dispatches: null};
            render();
            return;
        }
        state.dispatchPicker = {node, dispatches: null};
        render();
        host.post({action: 'pending_dispatches', node}).then(res => {
            if (state.dispatchPicker.node !== node) return;
            state.dispatchPicker = {node, dispatches: (res && res.ok) ? res.dispatches : []};
            render();
        });
    }

    /** M6: a point dispatch's own coordinates ride along (meshPendingDispatches()'s dest) - very often brand new, unlike a sector the phone likely already has cached. */
    function sendDispatchOverMesh(node, dispatchId) {
        const d = (state.dispatchPicker.dispatches || []).find(x => x.id === dispatchId);
        write(downlinkBytes('dispatch', node, d || {id: dispatchId, dest: null}))
            .then(() => message(t('mesh.toast_dispatch_sent', {id: dispatchId}), 'text-success'))
            .catch(e => message((e && e.message) || t('common.failed'), 'text-danger'));
    }

    /** One downlink packet, framed for the serial node: an order, a sector or a dispatch point meant for `node`. */
    function downlinkBytes(kind, node, item) {
        const type = kind === 'order' ? MP.ORDER_MSG.NOTIFY : (kind === 'sector' ? MP.ORDER_MSG.SECTOR_ASSIGN : MP.ORDER_MSG.DISPATCH_ASSIGN);
        const msg = {type, orderId: item.id, target: node};
        if (kind !== 'sector') msg.dest = item.dest || null;
        else msg.shape = item.geo ? {geo: item.geo, label: item.label || ''} : null;
        return packetFrame({portnum: MP.PORT.PRIVATE, payload: MP.encodeOrderMsg(msg), id: (Math.random() * 0xffffffff) >>> 0 || 1});
    }

    const sleep = ms => new Promise(r => setTimeout(r, ms));

    /**
     * v3.516.0: one round of the automatic downlink. Asks the server what was
     * made for people whose phones are offline since they last polled, and
     * writes whatever is due (AutoSendLog) to the node, a few seconds apart.
     * The phone acks by radio on its own, which takes the item off the
     * server's list, which ends the resends.
     */
    async function autoRound() {
        if (!state.autoSend || autoBusy || state.phase !== 'listening' || !host) return;
        autoBusy = true;
        try {
            const res = await host.post({action: 'auto_pending'});
            if (!res || !res.ok) return;
            const items = autoItems(res.people);
            autoLog.forget(items.map(x => x.key));
            const now = Date.now();
            const due = items.filter(x => autoLog.due(x.key, now));
            let sent = 0;
            for (const x of due) {
                if (state.phase !== 'listening' || !state.autoSend) break;
                if (sent) await sleep(AUTO_GAP_MS);
                try {
                    await write(downlinkBytes(x.kind, x.node, x.item));
                    autoLog.mark(x.key, Date.now());
                    sent++;
                } catch (e) { break; } // the cable is gone; the next round starts over
            }
            if (sent) {
                const nodes = new Set(due.slice(0, sent).map(x => x.node)).size;
                const time = new Date().toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', hourCycle: 'h23'});
                state.autoLast = host.t('mesh.auto_sent_line', {count: sent, people: nodes, time});
                render();
            }
        } catch (e) {
            /* the server is unreachable: the next round tries again */
        } finally {
            autoBusy = false;
        }
    }

    // ── The window ──────────────────────────────────────────────────────────
    function el(id) { return document.getElementById(id); }

    function render() {
        // The buttons that open the window show whether the radio is up.
        document.querySelectorAll('[data-mesh-btn]').forEach(b => {
            b.classList.toggle('text-success', state.phase === 'listening');
            b.classList.toggle('text-danger', state.phase === 'lost');
        });
        const body = el('meshGatewayBody');
        if (!body || !host) return;
        const t = host.t, esc = host.esc;
        const supported = 'serial' in navigator;

        let status;
        if (!supported) status = `<div class="alert alert-warning small mb-0">${esc(t('mesh.unsupported'))}</div>`;
        else if (state.phase === 'listening') status = `<div class="text-success"><i class="bi bi-broadcast me-1"></i>${esc(t('mesh.state_listening', {name: state.ownNode ? state.ownNode.name : '…'}))}</div>`;
        else if (state.phase === 'connecting') status = `<div class="text-muted">${esc(t('mesh.state_connecting'))}</div>`;
        else if (state.phase === 'lost') status = `<div class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>${esc(t('mesh.state_lost'))}</div>`;
        else if (state.phase === 'error') status = `<div class="text-danger">${esc(t('mesh.state_error', {error: state.error}))}<div class="small text-muted mt-1">${esc(t('mesh.hint_busy'))}</div></div>`;
        else status = `<div class="text-muted">${esc(t('mesh.state_idle'))}</div>`;

        const connectBtn = !supported ? ''
            : (state.phase === 'listening' || state.phase === 'connecting')
                ? `<button type="button" class="btn btn-sm btn-outline-secondary" id="meshDisconnectBtn">${esc(t('mesh.disconnect'))}</button>`
                : `<button type="button" class="btn btn-sm btn-primary" id="meshConnectBtn"><i class="bi bi-usb-symbol me-1"></i>${esc(t('mesh.connect'))}</button>`;

        const counts = state.phase === 'listening' || state.heard
            ? `<div class="small text-muted mt-1">${esc(t('mesh.counts', {heard: state.heard, sent: state.sent, recorded: state.recorded, waiting: queue.length}))}</div>` : '';
        // v3.516.0: the automatic downlink's switch and what it last did.
        const autoHtml = supported
            ? `<div class="form-check form-switch small mt-2 mb-0">
                    <input class="form-check-input" type="checkbox" id="meshAutoSendSwitch"${state.autoSend ? ' checked' : ''}>
                    <label class="form-check-label" for="meshAutoSendSwitch">${esc(t('mesh.auto_send_label'))}</label>
                    <div class="text-muted">${esc(state.autoLast || t('mesh.auto_send_hint'))}</div>
               </div>` : '';

        const ageOf = n => n.age_s === null || n.age_s === undefined ? esc(t('mesh.never')) : esc(t('mesh.heard_ago', {age: ageText(n.age_s)}));
        // M4: the order list under whichever bound node currently has it open.
        const orderPickerHtml = node => {
            if (state.orderPicker.node !== node) return '';
            const orders = state.orderPicker.orders;
            let body2;
            if (orders === null) body2 = `<div class="small text-muted">${esc(t('mesh.orders_loading'))}</div>`;
            else if (!orders.length) body2 = `<div class="small text-muted">${esc(t('mesh.orders_none'))}</div>`;
            else body2 = orders.map(o => `<div class="d-flex align-items-center gap-2 mb-1">
                    <span class="small flex-grow-1">#${o.id} — ${esc(o.label)}${o.dest ? ` <i class="bi bi-geo-alt-fill text-muted" title="${esc(t('mesh.has_destination'))}"></i>` : ''}</span>
                    <button type="button" class="btn btn-sm btn-outline-primary mesh-send-order" data-node="${node}" data-order="${o.id}">${esc(t('mesh.send_order_btn'))}</button>
                </div>`).join('');
            return `<div class="ms-3 ps-2 border-start mb-2">${body2}</div>`;
        };
        // M5: the sector-assignment counterpart of orderPickerHtml - a sector
        // carries no "dest" marker of its own since it's always a place.
        const sectorPickerHtml = node => {
            if (state.sectorPicker.node !== node) return '';
            const secs = state.sectorPicker.sectors;
            let body2;
            if (secs === null) body2 = `<div class="small text-muted">${esc(t('mesh.sectors_loading'))}</div>`;
            else if (!secs.length) body2 = `<div class="small text-muted">${esc(t('mesh.sectors_none'))}</div>`;
            else body2 = secs.map(s => `<div class="d-flex align-items-center gap-2 mb-1">
                    <span class="small flex-grow-1">#${s.id} — ${esc(s.label)}</span>
                    <button type="button" class="btn btn-sm btn-outline-primary mesh-send-sector" data-node="${node}" data-sector="${s.id}">${esc(t('mesh.send_order_btn'))}</button>
                </div>`).join('');
            return `<div class="ms-3 ps-2 border-start mb-2">${body2}</div>`;
        };
        // M6: the dispatch-point counterpart - a point dispatch DOES carry a
        // dest marker (its own coordinates, likely brand new); an area one never does.
        const dispatchPickerHtml = node => {
            if (state.dispatchPicker.node !== node) return '';
            const dps = state.dispatchPicker.dispatches;
            let body2;
            if (dps === null) body2 = `<div class="small text-muted">${esc(t('mesh.dispatches_loading'))}</div>`;
            else if (!dps.length) body2 = `<div class="small text-muted">${esc(t('mesh.dispatches_none'))}</div>`;
            else body2 = dps.map(d => `<div class="d-flex align-items-center gap-2 mb-1">
                    <span class="small flex-grow-1">#${d.id} — ${esc(d.label || t('mesh.dispatch_unlabeled'))}${d.dest ? ` <i class="bi bi-geo-alt-fill text-muted" title="${esc(t('mesh.has_destination'))}"></i>` : ''}</span>
                    <button type="button" class="btn btn-sm btn-outline-primary mesh-send-dispatch" data-node="${node}" data-dispatch="${d.id}">${esc(t('mesh.send_order_btn'))}</button>
                </div>`).join('');
            return `<div class="ms-3 ps-2 border-start mb-2">${body2}</div>`;
        };
        const bound = state.bound.length
            ? state.bound.map(n => `<div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                    <span class="fw-semibold">${esc(n.name)}</span>
                    <code class="small">${esc(MP.nodeHex(n.node))}</code>${n.label ? `<span class="small text-muted">${esc(n.label)}</span>` : ''}
                    <span class="small text-muted ms-auto">${ageOf(n)}${signalText(n) ? ' · ' + esc(signalText(n)) : ''}</span>
                    <button type="button" class="btn btn-sm btn-link p-0 mesh-order-toggle" data-node="${n.node}" title="${esc(t('mesh.orders_btn_title'))}"><i class="bi bi-envelope${state.orderPicker.node === n.node ? '-open' : ''}"></i></button>
                    <button type="button" class="btn btn-sm btn-link p-0 mesh-sector-toggle" data-node="${n.node}" title="${esc(t('mesh.sectors_btn_title'))}"><i class="bi bi-geo-alt${state.sectorPicker.node === n.node ? '-fill' : ''}"></i></button>
                    <button type="button" class="btn btn-sm btn-link p-0 mesh-dispatch-toggle" data-node="${n.node}" title="${esc(t('mesh.dispatches_btn_title'))}"><i class="bi bi-send${state.dispatchPicker.node === n.node ? '-fill' : ''}"></i></button>
                    <button type="button" class="btn btn-sm btn-link text-danger p-0 mesh-unbind" data-node="${n.node}" title="${esc(t('mesh.unbind_btn'))}"><i class="bi bi-x-circle"></i></button>
                </div>${orderPickerHtml(n.node)}${sectorPickerHtml(n.node)}${dispatchPickerHtml(n.node)}`).join('')
            : `<div class="small text-muted">${esc(t('mesh.bound_none'))}</div>`;

        const options = `<option value="">${esc(t('mesh.pick_person'))}</option>` + state.people.map(g =>
            `<optgroup label="${esc(g.label || t('mesh.no_team'))}">${g.members.map(m => `<option value="${m.user_id}">${esc(m.name)}</option>`).join('')}</optgroup>`).join('');
        const heard = state.heardUnbound.length
            ? state.heardUnbound.map(n => `<div class="d-flex align-items-center gap-2 mb-1 flex-wrap" data-node="${n.node}">
                    <code class="small">${esc(MP.nodeHex(n.node))}</code>
                    <span class="small text-muted">${ageOf(n)}${signalText(n) ? ' · ' + esc(signalText(n)) : ''}</span>
                    <select class="form-select form-select-sm ms-auto mesh-person" style="max-width:14rem">${options}</select>
                    <button type="button" class="btn btn-sm btn-outline-primary mesh-bind">${esc(t('mesh.bind_btn'))}</button>
                </div>`).join('')
            : `<div class="small text-muted">${esc(t('mesh.heard_none'))}</div>`;

        // Keep a half-made choice while the lists refresh under it.
        const picks = {};
        body.querySelectorAll('[data-node] .mesh-person').forEach(s => { picks[s.closest('[data-node]').dataset.node] = s.value; });

        body.innerHTML = `
            <p class="small text-muted mb-2">${esc(t('mesh.intro'))}</p>
            <div class="d-flex align-items-center gap-3 mb-1 flex-wrap"><div class="flex-grow-1">${status}${counts}</div>${connectBtn}</div>${autoHtml}
            <h6 class="mt-3 mb-2">${esc(t('mesh.bound_title'))}</h6>${bound}
            <h6 class="mt-3 mb-1">${esc(t('mesh.heard_title'))}</h6>
            <div class="small text-muted mb-2">${esc(t('mesh.heard_hint'))}</div>${heard}
            <div id="meshGatewayMsg" class="small mt-3" role="status"></div>`;
        body.querySelectorAll('[data-node] .mesh-person').forEach(s => {
            const v = picks[s.closest('[data-node]').dataset.node];
            if (v) s.value = v;
        });
    }

    // v3.520.0: what the radio brought in, also on the command post's own
    // screen (host.toast) - in the gateway window alone it went unseen.
    function report(text, ok) {
        message(text, ok ? 'text-success' : 'text-danger');
        if (host && typeof host.toast === 'function') host.toast(text, ok);
    }

    function message(text, cls) {
        const m = el('meshGatewayMsg');
        if (m) { m.className = 'small mt-3 ' + (cls || ''); m.textContent = text || ''; }
    }

    function onClick(e) {
        const t = host.t;
        if (e.target.closest('#meshAutoSendSwitch')) {
            state.autoSend = e.target.closest('#meshAutoSendSwitch').checked;
            try { localStorage.setItem(AUTO_SEND_KEY, state.autoSend ? '1' : '0'); } catch (err) { /* private window */ }
            if (state.autoSend) autoRound();
            return;
        }
        if (e.target.closest('#meshConnectBtn')) { connect(); return; }
        if (e.target.closest('#meshDisconnectBtn')) { disconnect(); return; }
        const bind = e.target.closest('.mesh-bind');
        if (bind) {
            const row = bind.closest('[data-node]');
            const userId = Number(row.querySelector('.mesh-person').value);
            if (!userId) { message(t('mesh.pick_person'), 'text-danger'); return; }
            host.post({action: 'bind', node: row.dataset.node, user_id: userId}).then(res => {
                if (!res || !res.ok) { message((res && res.error) || t('common.failed'), 'text-danger'); return; }
                message(t('mesh.toast_bound'), 'text-success');
                loadNodes();
            });
            return;
        }
        const unbind = e.target.closest('.mesh-unbind');
        if (unbind) {
            host.post({action: 'unbind', node: unbind.dataset.node}).then(res => {
                if (!res || !res.ok) { message((res && res.error) || t('common.failed'), 'text-danger'); return; }
                message(t('mesh.toast_unbound'), 'text-success');
                loadNodes();
            });
            return;
        }
        const orderToggle = e.target.closest('.mesh-order-toggle');
        if (orderToggle) { toggleOrderPicker(Number(orderToggle.dataset.node)); return; }
        const sendOrder = e.target.closest('.mesh-send-order');
        if (sendOrder) { sendOrderOverMesh(Number(sendOrder.dataset.node), Number(sendOrder.dataset.order)); return; }
        const sectorToggle = e.target.closest('.mesh-sector-toggle');
        if (sectorToggle) { toggleSectorPicker(Number(sectorToggle.dataset.node)); return; }
        const sendSector = e.target.closest('.mesh-send-sector');
        if (sendSector) { sendSectorOverMesh(Number(sendSector.dataset.node), Number(sendSector.dataset.sector)); return; }
        const dispatchToggle = e.target.closest('.mesh-dispatch-toggle');
        if (dispatchToggle) { toggleDispatchPicker(Number(dispatchToggle.dataset.node)); return; }
        const sendDispatch = e.target.closest('.mesh-send-dispatch');
        if (sendDispatch) { sendDispatchOverMesh(Number(sendDispatch.dataset.node), Number(sendDispatch.dataset.dispatch)); return; }
    }

    function open() {
        const modal = el('meshGatewayModal');
        if (!modal) return;
        render();
        bootstrap.Modal.getOrCreateInstance(modal).show();
        loadNodes();
    }

    function init(h) {
        host = h;
        const modal = el('meshGatewayModal');
        if (modal) {
            modal.addEventListener('click', onClick);
            // Fresh lists while the window is open; the gateway itself needs no window.
            modal.addEventListener('shown.bs.modal', () => { clearInterval(timers.nodes); timers.nodes = setInterval(loadNodes, NODES_EVERY_MS); });
            modal.addEventListener('hidden.bs.modal', () => { clearInterval(timers.nodes); timers.nodes = null; });
        }
        if (!('serial' in navigator)) return;
        navigator.serial.addEventListener('disconnect', () => { if (state.phase === 'listening') { release().then(() => setPhase('lost')); } });
        // A cable that was granted once reopens by itself, so a page reload at
        // the command post does not silently end the gateway.
        let wanted = false;
        try { wanted = localStorage.getItem(AUTO_KEY) === '1'; } catch (e) { /* private window */ }
        if (wanted) {
            navigator.serial.getPorts().then(ports => { if (ports.length) connect(ports[0]); }).catch(() => {});
        }
    }

    const api = {init, open, connect, disconnect, state, SeenSet, SendQueue, ageText, signalText, packetFrame,
        AutoSendLog, autoItems, downlinkBytes, autoRound};
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    root.MeshGateway = api;
})(typeof window !== 'undefined' ? window : globalThis);
