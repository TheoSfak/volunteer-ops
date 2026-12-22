/*
 * «Έδαφος ανά ζώνη»: what each ring holds, what cannot be walked, what is left (SAR phase 5a).
 * Command only. The figures come from mission-ring-area.php.
 */
let ringAreaData = null, ringAreaLayer = null, ringAreaLoadingOsm = false;

const ringAreaStr = m2 => Math.round(m2 / 1000).toLocaleString(jsLocale);

function ringAreaLoad(force) {
    if (!document.getElementById('ringAreaBox') || document.hidden) return;
    const sig = !force && ringAreaData ? ringAreaData.sig : '';
    fetch('mission-ring-area.php?mission_id=' + WR_MISSION_ID + wrDayQuery() + '&sig=' + encodeURIComponent(sig)).then(r => r.json())
        .then(data => { if (data.ok && !data.unchanged) ringAreaApply(data); }).catch(() => {});
}

function ringAreaApply(data) {
    if (data.day_param && data.day_param !== wrSearchDay) return; // an answer for the day just left
    ringAreaData = data;
    ringAreaRender();
    ringAreaRenderLayer();
    renderSectorsList(sectors);
}

function ringAreaSectorLineHtml(id) {
    const s = ringAreaData && ringAreaData.sectors[id];
    if (!s || !s.total_m2) return '';
    return `<div class="small text-muted">${escapeHtml(t('ring_area.sector_line', {blocked: ringAreaStr(s.blocked_m2), searched: ringAreaStr(s.searched_m2), left: ringAreaStr(s.left_m2)})) + (s.manual_m2 ? ' · ' + escapeHtml(t('search_day.manual')) + ' ' + ringAreaStr(s.manual_m2) : '')}</div>`;
}

function ringAreaRender() {
    const d = ringAreaData;
    const reports = d.reports || [];
    document.getElementById('ringAreaReports').innerHTML = reports.length
        ? `<div class="alert alert-warning py-2 px-2 small mb-2"><div class="fw-semibold mb-1">${escapeHtml(t('ring_area.pending_title'))}</div>${reports.map(r => `
            <div class="border-top pt-1 mt-1">
                <div><strong>${escapeHtml(t('ring_area.reason_' + r.reason))}</strong> · ${r.radius_m} m · ${escapeHtml([r.team_label, r.user_name, r.time].filter(Boolean).join(' · '))}</div>
                <div class="d-flex gap-1 flex-wrap mt-1">
                    <button type="button" class="btn btn-sm btn-success" data-ring-review="approve" data-id="${r.id}">${escapeHtml(t('ring_area.approve'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-ring-review="reject" data-id="${r.id}">${escapeHtml(t('ring_area.reject'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-ring-show="${r.id}">${escapeHtml(t('ring_area.show'))}</button>
                    ${r.photo_id ? `<a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="mission-photo-view.php?id=${r.photo_id}">${escapeHtml(t('ring_area.photo'))}</a>` : ''}
                </div>
            </div>`).join('')}</div>` : '';
    const rings = document.getElementById('ringAreaRings');
    rings.classList.toggle('d-none', !d.rows.length);
    const head = ['zone', 'total', 'blocked', 'searched', 'left', 'hours'].map(k => `<th>${escapeHtml(t('ring_area.' + k))}</th>`).join('');
    const rows = d.rows.map(r => `<tr><th>${r.pct}%</th><td>${ringAreaStr(r.total_m2)}</td><td>${ringAreaStr(r.blocked_m2)}</td>
        <td>${ringAreaStr(r.searched_m2)} <span class="text-muted">${r.percent}%</span>${r.manual_m2 ? `<div style="color:#7048e8">+${ringAreaStr(r.manual_m2)} ${escapeHtml(t('search_day.manual'))}</div>` : ''}</td><td class="fw-semibold">${ringAreaStr(r.left_m2)}</td>
        <td>${r.team_hours === null ? '' : '~' + Math.ceil(r.team_hours)}</td></tr>`).join('');
    document.getElementById('ringAreaTable').innerHTML = d.rows.length
        ? `<table class="table table-sm small text-end mb-1"><thead><tr>${head}</tr></thead><tbody>${rows}</tbody></table>
           <div class="small text-muted mb-2">${escapeHtml(t('ring_area.assume', {...d.assume, speed: d.assume.speed.toLocaleString(jsLocale)}))}</div>` : '';

    const line = (label, m2, del) => `<li class="d-flex justify-content-between gap-2"><span>${escapeHtml(label)}</span><span class="text-nowrap">${ringAreaStr(m2)}${del}</span></li>`;
    const items = d.blocked.map(b => line(t('ring_area.reason_' + b.reason), b.m2,
        ` <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1" data-ring-del="${b.id}"><i class="bi bi-x-lg"></i></button>`))
        .concat(d.restricted.map(r => line(r.label, r.m2, '')))
        .concat(d.osm.cliffs_m2 ? [line(t('ring_area.osm_cliffs'), d.osm.cliffs_m2, '')] : [])
        .concat(d.osm.lakes_m2 ? [line(t('ring_area.osm_lakes'), d.osm.lakes_m2, '')] : []);
    document.getElementById('ringAreaOther').innerHTML = items.length
        ? `<div class="small fw-semibold">${escapeHtml(t('ring_area.other_means'))}</div><ul class="list-unstyled small mb-2">${items.join('')}</ul>` : '';
    const manual = d.manual || [];
    document.getElementById('ringAreaManual').innerHTML = manual.length
        ? `<div class="small fw-semibold" style="color:#7048e8">${escapeHtml(t('search_day.manual_title'))}</div><ul class="list-unstyled small mb-2">${manual.map(m =>
            line((m.label || t('search_day.manual_shape')) + ' · ' + m.day, m.m2,
                ` <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1" data-searched-del="${m.id}"><i class="bi bi-x-lg"></i></button>`)).join('')}</ul>` : '';
    const btn = document.getElementById('ringAreaOsmBtn');
    if (!ringAreaLoadingOsm) btn.classList.toggle('d-none', !d.osm.missing.length || !d.rows.length);
}

function ringAreaRenderLayer() {
    if (!map) return;
    if (!ringAreaLayer) ringAreaLayer = L.layerGroup().addTo(map);
    ringAreaLayer.clearLayers();
    ringAreaData.blocked.forEach(b => {
        L.polygon(b.geo, {color: '#495057', weight: 2, dashArray: '4 4', fillColor: '#495057', fillOpacity: 0.35})
            .bindTooltip(escapeHtml(t('ring_area.reason_' + b.reason)), {sticky: true}).addTo(ringAreaLayer);
    });
    (ringAreaData.manual || []).forEach(m => {
        L.polygon(m.geo, {color: '#7048e8', weight: 2, dashArray: '2 6', fillColor: '#7048e8', fillOpacity: 0.25, interactive: false}).addTo(ringAreaLayer);
    });
    (ringAreaData.reports || []).forEach(r => {
        L.polygon(r.geo, {color: '#fd7e14', weight: 3, dashArray: '6 4', fillOpacity: 0.15})
            .bindTooltip(escapeHtml(t('ring_area.reason_' + r.reason) + ' · ' + t('ring_area.waiting')), {sticky: true}).addTo(ringAreaLayer);
    });
}

function ringAreaReview(action, id) {
    const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, day: wrSearchDay, action, id});
    fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json())
        .then(data => { if (data.ok) ringAreaApply(data); else alert(data.error || t('common.send_failed')); })
        .catch(() => alert(t('common.send_failed')));
}

function ringAreaShow(id) {
    const r = (ringAreaData.reports || []).find(x => x.id === id);
    if (!r || !map) return;
    map.fitBounds(L.latLngBounds(r.geo), {maxZoom: 17, padding: [40, 40]});
    document.getElementById('warRoomMap')?.scrollIntoView({block: 'center'});
}

// One tile at a time: the server asks Overpass for one piece per request.
async function ringAreaLoadOsm() {
    if (ringAreaLoadingOsm || !ringAreaData) return;
    ringAreaLoadingOsm = true;
    const btn = document.getElementById('ringAreaOsmBtn');
    btn.disabled = true;
    const tiles = ringAreaData.osm.missing.slice();
    let failed = false;
    for (let i = 0; i < tiles.length && !failed; i++) {
        btn.textContent = t('ring_area.loading', {n: tiles.length - i});
        const [south, west, north, east] = tiles[i];
        for (let attempt = 0; attempt < 4; attempt++) {
            let data = null;
            try { data = await osmRequest({south, west, north, east, groups: 'cliffs,lakes'}); } catch (e) { data = null; }
            if (!data || !data.ok || data.unavailable) { failed = true; break; }
            if (!(data.pending || []).length) break;
            await new Promise(r => setTimeout(r, 1500));
        }
    }
    ringAreaLoadingOsm = false;
    btn.disabled = false;
    btn.textContent = t('ring_area.load_osm');
    if (failed) alert(t('ring_area.load_failed'));
    ringAreaLoad(true);
}

function searchedPost(fields) {
    const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, day: wrSearchDay, ...fields});
    return fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json())
        .then(data => { if (data.ok) ringAreaApply(data); else alert(data.error || t('common.send_failed')); return !!data.ok; })
        .catch(() => { alert(t('common.send_failed')); return false; });
}

function searchedSector(id) {
    const item = sectors.find(s => String(s.id) === String(id));
    if (item && confirm(t('search_day.manual_confirm', {label: item.label}))) searchedPost({action: 'searched', sector_id: id});
}

function searchedDelete(id) {
    const m = (ringAreaData.manual || []).find(x => x.id === id);
    if (m && confirm(t('search_day.manual_delete_confirm', {label: m.label || t('search_day.manual_shape')}))) searchedPost({action: 'searched_delete', id});
}

function ringAreaDelete(id) {
    const b = ringAreaData.blocked.find(x => x.id === id);
    if (!b || !confirm(t('ring_area.delete_confirm', {reason: t('ring_area.reason_' + b.reason)}))) return;
    const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, day: wrSearchDay, action: 'delete', id});
    fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json())
        .then(data => { if (data.ok) ringAreaApply(data); else alert(data.error || t('common.send_failed')); })
        .catch(() => alert(t('common.send_failed')));
}

document.getElementById('ringAreaBox')?.addEventListener('click', event => {
    const review = event.target.closest('[data-ring-review]');
    const show = event.target.closest('[data-ring-show]');
    if (review) { ringAreaReview(review.dataset.ringReview, Number(review.dataset.id)); return; }
    if (show) { ringAreaShow(Number(show.dataset.ringShow)); return; }
    const unmark = event.target.closest('[data-searched-del]');
    if (unmark) { searchedDelete(Number(unmark.dataset.searchedDel)); return; }
    if (event.target.closest('#ringAreaSearchedBtn')) { sectorDrawFromCard('searched'); return; }
    const del = event.target.closest('[data-ring-del]');
    if (del) ringAreaDelete(Number(del.dataset.ringDel));
    else if (event.target.closest('#ringAreaOsmBtn')) ringAreaLoadOsm();
    else if (event.target.closest('#ringAreaDrawBtn')) sectorDrawFromCard('block');
});
if (document.getElementById('ringAreaBox')) {
    setTimeout(ringAreaLoad, 3000);
    setInterval(ringAreaLoad, 30000);
}
