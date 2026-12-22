<?php
/**
 * VolunteerOps - What a search day came to, to print or keep (SAR phase 6). Command staff only,
 * open or closed mission. Printed with the browser, like mission-report-print.php.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/functions-search-summary.php';
requireLogin();

$missionId = (int) get('mission_id');
$mission = dbFetchOne("SELECT id, title, location, responsible_user_id FROM missions WHERE id = ? AND deleted_at IS NULL", [$missionId]);
if (!$mission || !canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, (int) getCurrentUserId())) {
    setFlash('error', t('sector.no_manage_permission'));
    redirect('dashboard.php');
}
session_write_close();

$day = searchDayInput((string) get('day'));
$data = searchDaySummary($missionId, $day);
$rings = ringAreaRings($missionId);
$str = fn(int $m2) => number_format($m2 / 1000, 0, ',', '.');
$list = function (array $lines) {
    if (!$lines) { echo '<p class="muted">' . h(t('search_day.summary_none')) . '</p>'; return; }
    echo '<ul>';
    foreach ($lines as $line) echo '<li>' . h($line) . '</li>';
    echo '</ul>';
};
?><!DOCTYPE html>
<html lang="<?= h(getUserLanguage((int) getCurrentUserId())) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h(t('search_day.summary_title') . ' - ' . $mission['title']) ?></title>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 10pt; margin: 10mm; color: #1a1a1a; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    h1 { font-size: 15pt; margin: 0 0 2mm; } h2 { font-size: 11.5pt; margin: 5mm 0 2mm; }
    #map { height: 120mm; border: 1px solid #ccc; }
    table { border-collapse: collapse; width: 100%; } th, td { border: 1px solid #ccc; padding: 2px 6px; text-align: right; }
    .muted { color: #6c757d; } .manual { color: #7048e8; }
    @media print { .no-print { display: none; } body { margin: 0; } h2 { break-after: avoid; } }
</style>
</head>
<body>
<button type="button" class="no-print" onclick="window.print()"><?= h(t('search_day.summary_print')) ?></button>
<h1><?= h(t('search_day.summary_title')) ?>: <?= h($mission['title']) ?></h1>
<div class="muted"><?= h($day === null ? t('search_day.summary_all_days') : date('d/m/Y', strtotime($day)) . ' 06:00 – ' . date('d/m/Y', strtotime($day . ' +1 day')) . ' 06:00') ?><?= $mission['location'] ? ' · ' . h($mission['location']) : '' ?></div>
<div id="map"></div>

<?php if ($data['ring']['rows']): ?>
<h2><?= h(t('search_day.summary_zones')) ?></h2>
<table>
    <tr><?php foreach (['zone', 'total', 'blocked', 'searched', 'left', 'hours'] as $k): ?><th><?= h(t('ring_area.' . $k)) ?></th><?php endforeach; ?></tr>
    <?php foreach ($data['ring']['rows'] as $r): ?>
    <tr><th><?= $r['pct'] ?>%</th><td><?= $str($r['total_m2']) ?></td><td><?= $str($r['blocked_m2']) ?></td>
        <td><?= $str($r['searched_m2']) ?> (<?= $r['percent'] ?>%)<?php if ($r['manual_m2']): ?> <span class="manual">+<?= $str($r['manual_m2']) ?> <?= h(t('search_day.manual')) ?></span><?php endif; ?></td>
        <td><?= $str($r['left_m2']) ?></td><td><?= $r['team_hours'] === null ? '' : '~' . (int) ceil($r['team_hours']) ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>

<h2><?= h(t('search_day.summary_completed')) ?></h2>
<?php $list(array_map(fn($s) => implode(' · ', array_filter([$s['label'], $s['team'], $s['time']])), $data['completed'])); ?>
<h2><?= h(t('search_day.summary_continue')) ?></h2>
<?php $list(array_column($data['continue'], 'label')); ?>
<h2><?= h(t('search_day.summary_impassable')) ?></h2>
<?php $list(array_map(fn($i) => t('ring_area.reason_' . $i['reason']) . ($i['new'] ? ' (' . t('search_day.summary_new') . ')' : ''), $data['impassable'])); ?>
<?php if ($data['ring']['manual']): ?>
<h2 class="manual"><?= h(t('search_day.manual_title')) ?></h2>
<?php $list(array_map(fn($m) => ($m['label'] !== '' ? $m['label'] : t('search_day.manual_shape')) . ' · ' . $m['day'] . ' · ' . $str($m['m2']), $data['ring']['manual'])); ?>
<?php endif; ?>
<h2><?= h(t('search_day.summary_notes')) ?></h2>
<?php $list(array_map(fn($n) => implode(' · ', array_filter([$n['time'], $n['sector'], $n['team']])) . ': ' . $n['note'], $data['notes'])); ?>

<script>
const D = <?= json_encode(['cells' => $data['cells'], 'cellM' => $data['cell_m'], 'sectors' => $data['sectors'],
    'blocked' => array_column($data['impassable'], 'geo'), 'manual' => array_column($data['ring']['manual'], 'geo'), 'rings' => $rings],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
const map = L.map('map', {preferCanvas: true});
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {attribution: '© OpenStreetMap'}).addTo(map);
const bounds = L.latLngBounds([]);
const half = D.cellM / 2 / 111320;
D.cells.forEach(([lat, lng]) => {
    const w = half / Math.cos(lat * Math.PI / 180);
    L.rectangle([[lat - half, lng - w], [lat + half, lng + w]], {stroke: false, fillColor: '#0d6efd', fillOpacity: 0.35}).addTo(map);
    bounds.extend([lat, lng]);
});
D.manual.forEach(geo => { L.polygon(geo, {color: '#7048e8', weight: 2, dashArray: '2 6', fillOpacity: 0.25}).addTo(map); bounds.extend(geo); });
D.blocked.forEach(geo => L.polygon(geo, {color: '#495057', weight: 2, dashArray: '4 4', fillOpacity: 0.35}).addTo(map));
const colors = {completed: '#198754', in_progress: '#fd7e14', needs_recheck: '#dc3545'};
D.sectors.forEach(s => {
    const label = document.createElement('span');
    label.textContent = s.label;
    L.polygon(s.geo, {color: colors[s.status] || '#495057', weight: s.continue ? 4 : 2, fill: s.status === 'completed', fillOpacity: 0.12})
        .bindTooltip(label, {permanent: true, direction: 'center'}).addTo(map);
    bounds.extend(s.geo);
});
if (D.rings) {
    D.rings[1].forEach(r => L.circle(D.rings[0], {radius: r, color: '#6c757d', weight: 1, fill: false}).addTo(map));
    // The outer ring can be kilometres wide: fit to what was actually worked, else to the second ring.
    if (!bounds.isValid()) bounds.extend(L.latLng(D.rings[0]).toBounds(D.rings[1][1] * 2));
}
if (bounds.isValid()) map.fitBounds(bounds, {padding: [20, 20]}); else map.setView([37.97, 23.73], 7);
</script>
</body>
</html>
