/*
 * «Δεν περνιέται εδώ» on the sector screen (SAR phase 5b): a point, a radius, a reason,
 * perhaps a photo. It waits on the phone when there is no signal.
 */
let impassableDraft = null;   // {point: [lat, lng] | null, layer}
let impassableShapes = [];
let impassableShapesLayer = null;

function impassableRadius() {
    return Number(document.querySelector('[name="sectorBlockRadius"]:checked').value);
}

function impassableDrawDraft() {
    const d = impassableDraft;
    if (!d) return;
    d.layer.clearLayers();
    if (!d.point) return;
    L.circle(d.point, {radius: impassableRadius(), color: '#ffc107', weight: 3, fillOpacity: 0.3, interactive: false}).addTo(d.layer);
    L.circleMarker(d.point, {radius: 6, color: '#000', weight: 2, fillColor: '#ffc107', fillOpacity: 1, interactive: false}).addTo(d.layer);
}

function impassableTap(e) {
    if (!impassableDraft) return;
    impassableDraft.point = [e.latlng.lat, e.latlng.lng];
    impassableDrawDraft();
}

function impassableOpen() {
    const st = sectorScreenState;
    if (!st) return;
    impassableScreenReset();
    impassableDraft = {point: st.fix ? [st.fix.latitude, st.fix.longitude] : null, layer: L.layerGroup().addTo(st.map), map: st.map};
    document.getElementById('sectorBlockForm').hidden = false;
    document.getElementById('sectorScreenActions').hidden = true;
    document.getElementById('sectorScreenNow').hidden = true;
    if (!WR_IS_IOS) document.getElementById('sectorBlockPhoto').setAttribute('capture', 'environment');
    st.map.invalidateSize();
    st.map.on('click', impassableTap);
    if (impassableDraft.point) st.map.setView(impassableDraft.point, Math.max(st.map.getZoom(), 17));
    impassableDrawDraft();
}

function impassableScreenReset() {
    const form = document.getElementById('sectorBlockForm');
    if (!form) return;
    const d = impassableDraft;
    impassableDraft = null;
    if (d) { d.map.off('click', impassableTap); d.layer.remove(); }
    if (!form.hidden) {
        form.hidden = true;
        document.getElementById('sectorScreenActions').hidden = false;
        document.getElementById('sectorScreenNow').hidden = false;
        if (sectorScreenState) sectorScreenState.map.invalidateSize();
    }
    document.getElementById('sectorBlockPhoto').value = '';
}

function impassableDrawShapes() {
    const st = sectorScreenState;
    if (!st) return;
    if (impassableShapesLayer) impassableShapesLayer.remove();
    impassableShapesLayer = L.layerGroup().addTo(st.map);
    impassableShapes.forEach(s => {
        L.polygon(s.geo, {color: s.pending ? '#ffc107' : '#adb5bd', weight: 2, dashArray: '4 4', fillOpacity: s.pending ? 0.15 : 0.45})
            .bindTooltip(escapeHtml(t('ring_area.reason_' + s.reason) + (s.pending ? ' · ' + t('ring_area.waiting') : '')), {sticky: true})
            .addTo(impassableShapesLayer);
    });
}

function impassableScreenLoad() {
    if (!sectorScreenState) return;
    impassableDrawShapes(); // the last known ones, also with no signal
    fetch('mission-impassable-report.php?mission_id=' + WR_MISSION_ID).then(r => r.json())
        .then(data => { if (data.ok) { impassableShapes = data.shapes; impassableDrawShapes(); } }).catch(() => {});
}

// Also called by the offline queue when a waiting report goes out.
function impassableReportSent(shapes) {
    if (shapes) { impassableShapes = shapes; impassableDrawShapes(); } else impassableScreenLoad();
}

function impassableDone(message) {
    impassableScreenReset();
    opToast(t(message), {ms: 6000});
}

function impassableSend() {
    const d = impassableDraft;
    const st = sectorScreenState;
    if (!d || !st) return;
    if (!d.point) { alert(t('ring_area.report_need_point')); return; }
    const report = {reason: document.getElementById('sectorBlockReason').value, radius: impassableRadius(), lat: d.point[0], lng: d.point[1]};
    const at = new Date().toISOString();
    const file = document.getElementById('sectorBlockPhoto').files[0];
    const button = document.querySelector('[data-block="send"]');
    button.disabled = true;
    const finish = () => { button.disabled = false; };

    if (file) {
        const fix = st.fix ? {lat: st.fix.latitude, lng: st.fix.longitude, acc: st.fix.accuracy} : null;
        compressPhotoForUpload(file).then(finalFile => {
            const spec = VoMediaQueue.makeSpec({missionId: WR_MISSION_ID, file: finalFile, fix, capturedAt: at, report});
            return sendMediaOrQueue(spec, () => {});
        }).then(outcome => {
            if (outcome.queued) impassableDone('ring_area.report_queued');
            else if (outcome.result && outcome.result.ok) { impassableDone('ring_area.report_sent'); impassableScreenLoad(); }
            else alert(outcome.saveFailed ? t('media.save_failed') : ((outcome.result && outcome.result.error) || t('common.send_failed')));
        }).finally(finish);
        return;
    }

    const item = {kind: 'impassable', ...report, uuid: VoMediaQueue.newMediaId(), at};
    const keep = () => { enqueueAction(item); impassableDone('ring_area.report_queued'); };
    if (navigator.onLine === false) { keep(); finish(); return; }
    postQueuedForm('mission-impassable-report.php', {
        mission_id: String(WR_MISSION_ID), reason: item.reason, radius: String(item.radius),
        lat: String(item.lat), lng: String(item.lng), client_uuid: item.uuid
    }).then(result => {
        if (!result || result.networkError || result.csrf) keep();
        else if (!result.ok) alert(result.error || t('common.send_failed'));
        else { impassableReportSent(result.shapes); impassableDone('ring_area.report_sent'); }
    }).finally(finish);
}

document.getElementById('sectorScreen')?.addEventListener('click', event => {
    const btn = event.target.closest('[data-block]');
    if (!btn) return;
    if (btn.dataset.block === 'open') impassableOpen();
    else if (btn.dataset.block === 'cancel') impassableScreenReset();
    else if (btn.dataset.block === 'send') impassableSend();
});
document.querySelectorAll('[name="sectorBlockRadius"]').forEach(r => r.addEventListener('change', impassableDrawDraft));
