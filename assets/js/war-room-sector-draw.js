/*
 * «Σχεδίασε τομέα» and «Γρήγορη έρευνα»: drawing straight on the live map (SAR phase 4).
 * Each tap within 20 px of a road, path, stream or neighbouring corner lands on it.
 */
let sectorDraw = null;

const SECTOR_SNAP_PX = 20;
const SECTOR_SNAP_MIN_ZOOM = 14;
const SECTOR_SNAP_KINDS = ['path', 'track', 'road', 'water'];

function sectorDrawStart(shape, firstPoint) {
    if (!map) return;
    sectorDrawStop();
    measureDisarm();
    if (activeTool) setActiveTool(activeTool);
    map.closePopup();
    const st = sectorDraw = {shape, points: [], lines: new Map(), snap: 'loading', layer: L.layerGroup().addTo(map), saving: false};

    const Bar = L.Control.extend({
        options: {position: 'bottomleft'},
        onAdd: function () {
            const div = L.DomUtil.create('div', 'leaflet-control wr-draw-bar');
            L.DomEvent.disableClickPropagation(div);
            L.DomEvent.disableScrollPropagation(div);
            const block = shape === 'block';
            const searched = shape === 'searched';
            const count = (sectors || []).filter(s => !!s.path === (shape === 'line')).length + 1;
            const name = block || searched ? '' : t(shape === 'line' ? 'sector.draw.default_line' : 'sector.draw.default_area', {n: count});
            const hint = searched ? 'search_day.manual_draw_hint' : block ? 'ring_area.draw_hint' : shape === 'line' ? 'sector.draw.hint_line' : 'sector.draw.hint_area';
            const field = searched ? '' : block
                ? `<select class="form-select form-select-sm mb-1" data-draw="reason">${['cliff', 'fence', 'vegetation', 'water', 'other']
                    .map(r => `<option value="${r}">${escapeHtml(t('ring_area.reason_' + r))}</option>`).join('')}</select>`
                : `<input type="text" class="form-control form-control-sm mb-1" maxlength="255" data-draw="name" value="${escapeHtml(name)}">`;
            div.innerHTML = `<div class="small fw-semibold mb-1">${escapeHtml(t(hint))}</div>
                <div class="small text-muted mb-1" data-draw="status"></div>
                ${field}
                <div class="d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-draw="undo">${escapeHtml(t('sector.draw.undo'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-draw="cancel">${escapeHtml(t('sector.draw.cancel'))}</button>
                    <button type="button" class="btn btn-sm btn-success flex-grow-1" data-draw="save" disabled>${escapeHtml(t('sector.draw.save'))}</button>
                </div>`;
            div.addEventListener('click', ev => {
                const act = ev.target.closest('button')?.dataset.draw;
                if (act === 'cancel') sectorDrawStop();
                else if (act === 'undo') { st.points.pop(); sectorDrawRender(); }
                else if (act === 'save') sectorDrawSave();
            });
            return div;
        },
    });
    st.bar = new Bar().addTo(map);
    map.getContainer().classList.add('wr-sector-drawing');
    map.doubleClickZoom.disable();
    map.on('click', sectorDrawClick);
    map.on('moveend', sectorDrawLoadSnap);
    map.on('popupopen', sectorDrawNoPopup);
    if (firstPoint) sectorDrawAdd(firstPoint.lat, firstPoint.lng);
    sectorDrawRender();
    sectorDrawLoadSnap();
}

function sectorDrawStop() {
    const st = sectorDraw;
    if (!st) return;
    sectorDraw = null;
    map.off('click', sectorDrawClick);
    map.off('moveend', sectorDrawLoadSnap);
    map.off('popupopen', sectorDrawNoPopup);
    map.removeControl(st.bar);
    map.removeLayer(st.layer);
    map.getContainer().classList.remove('wr-sector-drawing');
    map.doubleClickZoom.enable();
}

function sectorDrawNoPopup(e) { map.closePopup(e.popup); }

function sectorDrawClick(e) {
    const st = sectorDraw;
    if (!st || st.saving) return;
    // Tapping the first corner again closes the shape.
    if (st.shape !== 'line' && st.points.length >= 3
        && map.latLngToContainerPoint(st.points[0]).distanceTo(map.latLngToContainerPoint(e.latlng)) < 16) {
        sectorDrawSave();
        return;
    }
    sectorDrawAdd(e.latlng.lat, e.latlng.lng);
    sectorDrawRender();
}

function sectorDrawTargets() {
    const points = [];
    (sectors || []).forEach(s => (s.path || s.geo || []).forEach(p => points.push(p)));
    return {points, lines: [...sectorDraw.lines.values()]};
}

function sectorDrawAdd(lat, lng) {
    const reach = map.distance(map.containerPointToLatLng([0, 0]), map.containerPointToLatLng([SECTOR_SNAP_PX, 0]));
    const p = sectorSnap(lat, lng, sectorDrawTargets(), reach);
    sectorDraw.points.push([p.lat, p.lng]);
}

function sectorDrawRender() {
    const st = sectorDraw;
    if (!st) return;
    st.layer.clearLayers();
    const style = {color: '#0dcaf0', weight: 4, interactive: false};
    if (st.shape !== 'line' && st.points.length >= 3) L.polygon(st.points, {...style, fillOpacity: 0.2}).addTo(st.layer);
    else if (st.points.length >= 2) L.polyline(st.points, style).addTo(st.layer);
    st.points.forEach((p, i) => L.circleMarker(p, {radius: i ? 5 : 8, color: '#fff', weight: 2, fillColor: '#0dcaf0', fillOpacity: 1, interactive: false}).addTo(st.layer));
    const bar = st.bar.getContainer();
    bar.querySelector('[data-draw="save"]').disabled = st.saving || st.points.length < (st.shape === 'line' ? 2 : 3);
    const size = st.shape === 'line'
        ? (st.points.length >= 2 ? formatDistanceMeters(sectorPathLength(st.points)) : '')
        : (st.points.length >= 3 ? formatAreaSquareMeters(polygonAreaSquareMeters(st.points)) : '');
    bar.querySelector('[data-draw="status"]').textContent = [t('sector.draw.snap_' + st.snap), size].filter(Boolean).join(' · ');
}

// Roads, paths and water of the ground on screen. The server asks Overpass for one piece at a time,
// so it is asked again while some are still pending. No answer = drawing goes on without snapping.
async function sectorDrawLoadSnap() {
    const st = sectorDraw;
    if (!st) return;
    if (map.getZoom() < SECTOR_SNAP_MIN_ZOOM) { st.snap = 'zoom'; sectorDrawRender(); return; }
    const ticket = st.ticket = (st.ticket || 0) + 1;
    const b = map.getBounds();
    const body = {south: b.getSouth(), north: b.getNorth(), west: b.getWest(), east: b.getEast(), groups: 'paths,tracks,roads,water'};
    st.snap = 'loading';
    sectorDrawRender();
    let data = null;
    for (let attempt = 0; attempt < 6; attempt++) {
        try { data = await osmRequest(body); } catch (e) { data = null; }
        if (sectorDraw !== st || st.ticket !== ticket) return;
        if (!data || !data.ok) break;
        (data.items || []).forEach(it => { if (it.p && SECTOR_SNAP_KINDS.includes(it.c)) st.lines.set(it.t + it.id, it.p); });
        if (!(data.pending || []).length) break;
        await new Promise(r => setTimeout(r, 1500));
        if (sectorDraw !== st || st.ticket !== ticket) return;
    }
    st.snap = st.lines.size ? 'on' : 'off';
    sectorDrawRender();
}

function sectorDrawSave() {
    const st = sectorDraw;
    if (!st || st.saving || st.points.length < (st.shape === 'line' ? 2 : 3)) return;
    if (st.shape === 'searched') {
        st.saving = true;
        sectorDrawRender();
        // A refused save keeps the drawing, so it can be sent again.
        searchedPost({action: 'searched', points: JSON.stringify(st.points)}).then(ok => {
            if (ok) sectorDrawStop();
            else { st.saving = false; sectorDrawRender(); }
        });
        return;
    }
    if (st.shape === 'block') {
        const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, day: wrSearchDay, action: 'create',
            reason: st.bar.getContainer().querySelector('[data-draw="reason"]').value, points: JSON.stringify(st.points)});
        st.saving = true;
        sectorDrawRender();
        const fail = message => { st.saving = false; sectorDrawRender(); alert(message || t('common.send_failed')); };
        fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json()).then(data => {
            if (!data.ok) { fail(data.error); return; }
            sectorDrawStop();
            ringAreaApply(data);
        }).catch(() => fail());
        return;
    }
    const input = st.bar.getContainer().querySelector('[data-draw="name"]');
    const label = input.value.trim();
    if (!label) { alert(t('sector.invalid_label')); return; }
    st.saving = true;
    sectorDrawRender();
    const data = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action: 'create_free', label, shape: st.shape, points: JSON.stringify(st.points)});
    const failed = message => { st.saving = false; sectorDrawRender(); alert(message || t('common.send_failed')); };
    fetch('mission-sector.php', {method: 'POST', body: data}).then(r => r.json()).then(result => {
        if (!result.ok) { failed(result.error); return; }
        sectorDrawStop();
        sectorRefreshAfter(result.sectors, result.areas);
        openSectorAssignModal(result.id);
    }).catch(() => failed());
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && sectorDraw && !document.querySelector('.modal.show')) sectorDrawStop();
});
document.getElementById('sectorDrawAreaBtn')?.addEventListener('click', () => sectorDrawFromCard('area'));
document.getElementById('sectorDrawLineBtn')?.addEventListener('click', () => sectorDrawFromCard('line'));

function sectorDrawFromCard(shape) {
    document.getElementById('mapCard')?.scrollIntoView({behavior: 'smooth', block: 'start'});
    sectorDrawStart(shape);
}
