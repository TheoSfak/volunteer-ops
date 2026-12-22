/*
 * The team's sector screen (SAR phase 3): outline, lanes, own position, ground not yet covered,
 * and «Τέλος τομέα». No numbered points. Uses the page's globals; lanes come from sector-lanes.js.
 */
let sectorScreenState = null;

function sectorScreenItem(id) {
    return (sectors || []).find(s => String(s.id) === String(id)) || null;
}

function sectorScreenOpen(id) {
    const item = sectorScreenItem(id);
    const root = document.getElementById('sectorScreen');
    if (!item || !root || !item.geo) return;
    sectorScreenClose();
    const st = sectorScreenState = {id: item.id, fix: null, sig: null};
    root.hidden = false;
    document.body.classList.add('wr-sector-open');
    sectorScreenShowForm(false);
    st.map = L.map('sectorScreenMap');
    addMapBaseLayers(st.map, null);
    st.coverage = L.layerGroup().addTo(st.map);
    st.lines = L.layerGroup().addTo(st.map);
    st.me = L.layerGroup().addTo(st.map);
    st.map.fitBounds(L.latLngBounds(item.geo), {padding: [20, 20]});

    if (latestAutoPosition && latestAutoPosition.coords && Date.now() - latestAutoPosition.timestamp < 60000) st.fix = latestAutoPosition.coords;
    if (navigator.geolocation) {
        st.watchId = navigator.geolocation.watchPosition(pos => {
            if (sectorScreenState !== st) return;
            st.fix = pos.coords;
            sectorScreenDraw();
        }, () => {}, {enableHighAccuracy: true, maximumAge: 0, timeout: 20000});
    }
    if (navigator.wakeLock && navigator.wakeLock.request) {
        navigator.wakeLock.request('screen')
            .then(lock => { if (sectorScreenState === st) st.wakeLock = lock; else lock.release().catch(() => {}); })
            .catch(() => {});
    }
    st.timer = setInterval(sectorScreenDraw, 5000);
    st.coverageTimer = setInterval(sectorScreenCoverage, 60000);
    sectorScreenCoverage();
    sectorScreenDraw();
}

function sectorScreenClose() {
    const st = sectorScreenState;
    if (!st) return;
    if (typeof impassableScreenReset === 'function') impassableScreenReset();
    sectorScreenState = null;
    if (st.watchId !== undefined) navigator.geolocation.clearWatch(st.watchId);
    if (st.wakeLock) st.wakeLock.release().catch(() => {});
    clearInterval(st.timer);
    clearInterval(st.coverageTimer);
    st.map.remove();
    document.getElementById('sectorScreen').hidden = true;
    document.body.classList.remove('wr-sector-open');
}

// Dark = not covered yet. The server answers a volunteer only for their own team's sector.
function sectorScreenCoverage() {
    const st = sectorScreenState;
    if (!st || document.hidden) return;
    if (typeof impassableScreenLoad === 'function') impassableScreenLoad();
    fetch('mission-sector-coverage.php?mission_id=' + WR_MISSION_ID + '&sector_id=' + st.id).then(r => r.json()).then(result => {
        const cov = result.ok && result.coverage ? result.coverage[st.id] : null;
        if (sectorScreenState !== st || !cov) return;
        st.coverage.clearLayers();
        (cov.gap_cells || []).forEach(c => L.rectangle([[c[0], c[1]], [c[2], c[3]]],
            {stroke: false, fillColor: '#000', fillOpacity: 0.3, interactive: false}).addTo(st.coverage));
    }).catch(() => {}); // no signal: the last picture stays
}

function sectorScreenDraw() {
    const st = sectorScreenState;
    if (!st) return;
    const item = sectorScreenItem(st.id);
    // Finished, handed back or taken away: there is nothing left to walk.
    if (!item || !item.is_my_team || item.status === 'completed' || item.declined) { sectorScreenClose(); return; }

    const result = sectorLanes(item.geo, item.lane_width_m, item.lane_bearing);
    const fix = st.fix;
    const near = fix ? sectorNearestLane(result, fix.latitude, fix.longitude) : null;
    const inside = fix ? pointInPolygon(fix.latitude, fix.longitude, item.geo) : false;

    document.getElementById('sectorScreenTitle').textContent = item.label;
    const lane = near && inside ? near.lane : result && result.lanes[0];
    document.getElementById('sectorScreenHow').textContent = item.tactic === 'sweep'
        ? t(lane ? 'sector.screen.how_sweep' : 'sector.screen.how_sweep_nodir',
            {m: item.spacing_m, dir: lane ? t('sector.dir.' + sectorDirKey(lane.bearing)) : ''})
        : item.tactic_instruction || '';
    if (item.continue) {
        const how = document.getElementById('sectorScreenHow');
        how.textContent = [t('search_day.continue_badge'), how.textContent].filter(Boolean).join(' · ');
    }

    let now;
    const along = item.path && fix ? sectorPathProgress(item.path, fix.latitude, fix.longitude) : null;
    if (!fix) {
        now = t('sector.screen.no_fix');
    } else if (along) {
        // The same 25 m each side the zone is made of.
        now = along.distanceM > 25
            ? t('sector.screen.off_route', {d: formatDistanceMeters(along.distanceM)})
            : t('sector.screen.on_route', {d: formatDistanceMeters(along.remainingM)});
    } else if (!inside) {
        const nav = polygonNavPoint(item.geo);
        now = t('sector.screen.outside', {d: formatDistanceMeters(L.latLng(fix.latitude, fix.longitude).distanceTo([nav.lat, nav.lng]))});
    } else if (near) {
        now = t('sector.screen.lane', {n: near.lane.n, total: result.count, dir: t('sector.dir.' + sectorDirKey(near.lane.bearing)), d: formatDistanceMeters(near.distanceM)});
    } else {
        now = t('sector.screen.inside');
    }
    document.getElementById('sectorScreenNow').textContent = now;

    const sig = JSON.stringify([item.geo, item.lane_width_m, item.lane_bearing, item.path, near ? near.lane.n : null]);
    if (sig !== st.sig) {
        st.sig = sig;
        st.lines.clearLayers();
        L.polygon(item.geo, {color: '#ffc107', weight: 3, fill: false, interactive: false}).addTo(st.lines);
        ((result && result.lanes) || []).forEach(l => {
            const mine = near && l.n === near.lane.n;
            l.segments.forEach(seg => L.polyline(seg, {color: mine ? '#0dcaf0' : '#0d6efd', weight: mine ? 6 : 2, interactive: false}).addTo(st.lines));
        });
        if (item.path) {
            L.polyline(item.path, {color: '#0dcaf0', weight: 6, interactive: false}).addTo(st.lines);
            L.circleMarker(item.path[0], {radius: 9, color: '#fff', weight: 3, fillColor: '#198754', fillOpacity: 1, interactive: false}).addTo(st.lines);
        }
    }
    st.me.clearLayers();
    if (fix) {
        L.circle([fix.latitude, fix.longitude], {radius: fix.accuracy || 0, weight: 1, fillOpacity: 0.1, interactive: false}).addTo(st.me);
        L.circleMarker([fix.latitude, fix.longitude], {radius: 7, color: '#fff', weight: 2, fillColor: '#0d6efd', fillOpacity: 1}).addTo(st.me);
    }

    const step = document.getElementById('sectorScreenStep');
    step.hidden = !item.can_acknowledge && !item.can_self_report;
    step.disabled = false;
    step.textContent = item.can_acknowledge ? t('banner.ack_btn')
        : item.status === 'in_progress' ? t('sector.screen.finish') : sectorActionLabel(item.status);
}

function sectorScreenShowForm(show) {
    const form = document.getElementById('sectorFinishForm');
    form.hidden = !show;
    document.getElementById('sectorScreenMap').hidden = show;
    document.getElementById('sectorScreenNow').hidden = show;
    document.getElementById('sectorScreenActions').hidden = show;
}

document.getElementById('sectorScreen')?.addEventListener('click', event => {
    const btn = event.target.closest('[data-sector]');
    const st = sectorScreenState;
    if (!btn || !st) return;
    const act = btn.dataset.sector;
    if (act === 'close') { sectorScreenClose(); return; }
    if (act === 'back') { sectorScreenShowForm(false); st.map.invalidateSize(); return; }
    if (act === 'clue') {
        sectorScreenClose();
        opGotoCard('incidentFormCard');
        const body = document.getElementById('incidentFormCollapse');
        if (body) bootstrap.Collapse.getOrCreateInstance(body, {toggle: false}).show();
        return;
    }
    const item = sectorScreenItem(st.id);
    if (!item) return;
    if (item.can_acknowledge) sectorAcknowledge(item.id, btn);
    else if (item.can_self_report) sectorSelfAdvance(item.id, item.next_status, btn);
});

// The clue button has nowhere to go for somebody without the incident form.
if (!document.querySelector('[data-card-id="incidentFormCard"]')) {
    const clue = document.querySelector('#sectorScreen [data-sector="clue"]');
    if (clue) clue.hidden = true;
}

// «Τέλος τομέα»: what was found, whether the line held, what was left out.
function sectorFinishOpen(id, typedNote) {
    if (!sectorScreenState || String(sectorScreenState.id) !== String(id)) sectorScreenOpen(id);
    const st = sectorScreenState;
    const item = st && sectorScreenItem(st.id);
    if (!item) return;
    // The order popup sits above this screen and would cover the form.
    if (opMode !== 'closed') opMinimize();
    const form = document.getElementById('sectorFinishForm');
    form.reset();
    form.elements.missed.value = typedNote || '';
    const sweep = item.tactic === 'sweep';
    document.getElementById('sectorFinishKept').hidden = !sweep;
    form.querySelectorAll('[name="kept"]').forEach(r => { r.required = sweep; });
    document.getElementById('sectorFinishSend').disabled = false;
    if (typeof impassableScreenReset === 'function') impassableScreenReset();
    sectorScreenShowForm(true);
}

document.getElementById('sectorFinishForm')?.addEventListener('submit', event => {
    event.preventDefault();
    const st = sectorScreenState;
    if (!st) return;
    const data = new FormData(event.target);
    const note = sectorFinishNote({found: data.get('found'), kept: data.get('kept'), missed: data.get('missed')}, t);
    // Sent, or queued when there is no signal; either way the sector reads completed and the screen closes.
    sectorSelfAdvance(st.id, 'completed', document.getElementById('sectorFinishSend'), note);
});
