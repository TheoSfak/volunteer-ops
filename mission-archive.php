<?php
/**
 * VolunteerOps - Mission archive («Action Room (αρχείο)»)
 *
 * What a CLOSED / COMPLETED mission looked like, after the Action Room itself
 * has refused to open it: the map with every team's GPS trail and a replay
 * scrubber, the geometry that was drawn on it (dispatched points and areas,
 * sectors, routes, incidents, imported map points) and the mission's
 * timestamped timeline.
 *
 * READ ONLY, and deliberately NOT war-room.php with a flag: that page is a
 * 28,000-line live console with dozens of timers, a GPS tick, an SOS button and
 * hundreds of write controls, and a flag would have to hide every one of them.
 * This page has no form, no POST handler and no write endpoint at all, so there
 * is nothing to forget. Every live endpoint it could have called already
 * refuses a mission that is not open.
 *
 * Command staff only (canManageActionRoom) — the same gate as the GPS trail it
 * draws (mission-track.php) and the GPS-quality page. The trail and timeline
 * come from mission-track.php, the one endpoint the live Action Room's trail
 * view and this page share.
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

$user      = getCurrentUser();
$userId    = (int) $user['id'];
$missionId = (int) get('id');

$mission = dbFetchOne("SELECT * FROM missions WHERE id = ? AND deleted_at IS NULL", [$missionId]);
if (!$mission) {
    setFlash('error', t('common.mission_not_found_or_inactive'));
    redirect('dashboard.php');
}
if (!canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId)) {
    setFlash('error', t('archive.command_only'));
    redirect('mission-view.php?id=' . $missionId);
}
if ($mission['status'] === STATUS_OPEN && !empty($mission['show_in_ops'])) {
    redirect('war-room.php?id=' . $missionId);
}
if (!in_array($mission['status'], [STATUS_CLOSED, STATUS_COMPLETED], true) || empty($mission['show_in_ops'])) {
    setFlash('warning', t('wr.mission_not_active'));
    redirect('mission-view.php?id=' . $missionId);
}

// ── Geometry, as it stood when the mission ended ────────────────────────────
// Plain queries rather than the live loaders: those compute ETAs (an external
// routing call per dispatched point) and visibility per viewer, neither of
// which means anything for a finished mission and command sees everything.
$decodeGeo = static function ($raw) {
    $geo = json_decode((string) $raw, true);
    return is_array($geo) ? $geo : null;
};
$teamColor = static fn($c) => (is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c)) ? $c : null;

$teams = [];
foreach (dbFetchAll("SELECT id, codename, team_number FROM mission_teams WHERE mission_id = ? ORDER BY created_at, id", [$missionId]) as $row) {
    $teams[] = ['id' => (int) $row['id'], 'label' => teamLabel($row['codename'], $row['team_number'])];
}

// Every order carries the moments of its own history (v3.442.0), in the same shape the live Action Room's
// payload has them, so assets/js/war-room-time-machine.js can say how it stood at any moment the replay
// scrubber is on, and what was finished by then.
$dispatches = [];
$dispatchRows = dbFetchAll(
    "SELECT d.id, d.team_id, d.type, d.geo, d.label, d.created_at, mt.codename, mt.team_number, mt.color
     FROM mission_dispatch_points d
     LEFT JOIN mission_teams mt ON mt.id = d.team_id
     WHERE d.mission_id = ? ORDER BY d.created_at, d.id",
    [$missionId]
);
$progressByDispatch = $dispatchRows ? loadDispatchProgress(array_map(fn($r) => (int) $r['id'], $dispatchRows)) : [];
$broadcastScopes = missionBroadcastScopes($missionId);
foreach ($dispatchRows as $row) {
    $geo = $decodeGeo($row['geo']);
    if ($geo === null) continue;
    $progress = $progressByDispatch[(int) $row['id']] ?? [];
    $dispatches[] = [
        'type'  => $row['type'],
        'geo'   => $geo,
        'label' => (string) $row['label'],
        'team'  => $row['codename'] !== null ? teamLabel($row['codename'], $row['team_number']) : null,
        'color' => $teamColor($row['color']),
        'team_id'    => $row['team_id'] !== null ? (int) $row['team_id'] : null,
        'sent_ts'    => (int) strtotime($row['created_at']),
        'all_scopes' => $row['team_id'] === null ? $broadcastScopes : null,
        'progress'   => array_values(array_map(fn($p, $scope) => [
            'scope' => $scope, 'label' => $p['label'],
            'departed' => $p['departed'], 'arrived' => $p['arrived'], 'completed' => $p['completed'],
            'departed_ts' => $p['departed_ts'], 'arrived_ts' => $p['arrived_ts'], 'completed_ts' => $p['completed_ts'],
        ], $progress, array_keys($progress))),
    ];
}

$areas = [];
foreach (dbFetchAll("SELECT label, geo FROM mission_search_areas WHERE mission_id = ? AND is_solo = 0 ORDER BY created_at", [$missionId]) as $row) {
    $geo = $decodeGeo($row['geo']);
    if ($geo !== null) $areas[] = ['label' => (string) $row['label'], 'geo' => $geo];
}

$sectors = [];
$sectorRows = dbFetchAll(
    "SELECT s.id, s.label, s.geo, s.status, s.status_updated_at, s.created_at, mt.color
     FROM mission_search_sectors s
     LEFT JOIN mission_teams mt ON mt.id = s.team_id
     WHERE s.mission_id = ? ORDER BY s.created_at, s.id",
    [$missionId]
);
$logBySector = [];
if ($sectorRows) {
    $sph = implode(',', array_fill(0, count($sectorRows), '?'));
    foreach (dbFetchAll(
        "SELECT sector_id, from_status, to_status, created_at FROM mission_sector_status_log
         WHERE sector_id IN ($sph) ORDER BY sector_id, created_at, id",
        array_map(fn($r) => (int) $r['id'], $sectorRows)
    ) as $l) {
        $logBySector[(int) $l['sector_id']][] = [
            'from_status' => $l['from_status'], 'to_status' => $l['to_status'],
            'ts' => (int) strtotime($l['created_at']), 'time' => date('d/m H:i', strtotime($l['created_at'])),
        ];
    }
}
foreach ($sectorRows as $row) {
    $geo = $decodeGeo($row['geo']);
    if ($geo !== null) $sectors[] = [
        'label' => (string) $row['label'], 'geo' => $geo, 'color' => $teamColor($row['color']),
        'status' => $row['status'], 'created_ts' => (int) strtotime($row['created_at']),
        'status_updated_at' => $row['status_updated_at'] ? date('d/m H:i', strtotime($row['status_updated_at'])) : null,
        'completed_ts' => $row['status'] === 'completed' && $row['status_updated_at'] ? (int) strtotime($row['status_updated_at']) : null,
        'status_log' => $logBySector[(int) $row['id']] ?? [],
    ];
}

$routes = [];
$routeRows = dbFetchAll(
    "SELECT r.id, r.title, r.is_closed_loop, r.created_at, r.completed_at, r.cancelled_at, mt.color
     FROM mission_routes r LEFT JOIN mission_teams mt ON mt.id = r.team_id
     WHERE r.mission_id = ? ORDER BY r.created_at",
    [$missionId]
);
if ($routeRows) {
    $routeIds = array_map(fn($r) => (int) $r['id'], $routeRows);
    $ph = implode(',', array_fill(0, count($routeIds), '?'));
    $waypointsByRoute = [];
    foreach (dbFetchAll(
        "SELECT route_id, seq, lat, lng, label FROM mission_route_waypoints WHERE route_id IN ($ph) ORDER BY route_id, seq",
        $routeIds
    ) as $w) {
        $waypointsByRoute[(int) $w['route_id']][] = ['lat' => (float) $w['lat'], 'lng' => (float) $w['lng'], 'label' => (string) $w['label']];
    }
    foreach ($routeRows as $row) {
        $wps = $waypointsByRoute[(int) $row['id']] ?? [];
        if ($wps) {
            $routes[] = [
                'title' => (string) $row['title'], 'closed' => (bool) $row['is_closed_loop'], 'color' => $teamColor($row['color']), 'waypoints' => $wps,
                'status' => $row['cancelled_at'] ? 'cancelled' : ($row['completed_at'] ? 'completed' : 'active'),
                'created_ts' => (int) strtotime($row['created_at']),
                'completed_ts' => $row['completed_at'] ? (int) strtotime($row['completed_at']) : null,
                'cancelled_ts' => $row['cancelled_at'] ? (int) strtotime($row['cancelled_at']) : null,
            ];
        }
    }
}

$incidents = [];
foreach (dbFetchAll(
    "SELECT incident_type, severity, lat, lng, created_at FROM mission_incidents
     WHERE mission_id = ? AND lat IS NOT NULL AND lng IS NOT NULL ORDER BY created_at",
    [$missionId]
) as $row) {
    // Type, severity and time only: no patient name, phone or notes on a map.
    $incidents[] = [
        'lat' => (float) $row['lat'], 'lng' => (float) $row['lng'],
        'severity' => $row['severity'],
        'text' => t('archive.incident_popup', [
            'type'     => incidentTypeLabel($row['incident_type']),
            'severity' => incidentSeverityLabel($row['severity']),
            'time'     => date('d/m H:i', strtotime($row['created_at'])),
        ]),
    ];
}

$mapPoints = array_map(
    fn($p) => ['name' => $p['name'], 'lat' => $p['lat'], 'lng' => $p['lng'], 'status' => $p['status']],
    loadMissionMapPoints($missionId)
);

// Incidents and shortage reports in full. Unmasked: this page is command staff
// only (gate above), the one audience allowed the real patient name, phone and
// the staff-only notes.
require_once __DIR__ . '/includes/mission-review-render.php';
$reviewHtml = renderMissionReviewCards(
    loadMissionReviewData($missionId, true, $user['language'] ?? DEFAULT_LANGUAGE),
    $user['language'] ?? DEFAULT_LANGUAGE
);

// Every photo and video, oldest first. The files themselves are served by
// mission-photo-view.php, which already answers for finished missions to the
// same audience (command staff). Videos older than the retention window have
// had their FILE removed (purgeExpiredMissionVideos()); their tile stays.
$media = loadMissionMediaForArchive($missionId);
$videoRetentionDays = missionVideoRetentionDays();
$mediaForMap = [];
foreach ($media as $m) {
    if ($m['lat'] !== null && $m['lng'] !== null) {
        $mediaForMap[] = [
            'id' => $m['id'], 'video' => $m['media_type'] === 'video', 'purged' => $m['purged'],
            'thumb' => $m['has_thumb'] || $m['media_type'] === 'photo',
            'lat' => $m['lat'], 'lng' => $m['lng'],
            'meta' => trim(implode(' · ', array_filter([$m['team_label'], $m['user_name'], $m['time']]))),
        ];
    }
}

$archive = [
    'missionId' => $missionId,
    'dispatches' => $dispatches, 'areas' => $areas, 'sectors' => $sectors,
    'routes' => $routes, 'incidents' => $incidents, 'mapPoints' => $mapPoints,
    'media' => $mediaForMap,
    'missionLocation' => [
        'lat' => $mission['latitude'] ? (float) $mission['latitude'] : null,
        'lng' => $mission['longitude'] ? (float) $mission['longitude'] : null,
        'title' => $mission['title'],
        'start_datetime' => $mission['start_datetime'],
    ],
];
$jsKeys = [
    'archive.loading', 'archive.load_failed', 'archive.no_trails', 'archive.timeline_empty', 'archive.speed',
    'archive.auto_suffix', 'archive.route_popup', 'archive.waypoint_popup',
    'archive.view_street', 'archive.view_topo', 'archive.view_satellite', 'archive.view_hybrid',
    'archive.media_video_gone',
    'timemachine.summary', 'timemachine.summary_none',
    // Stops and gaps in the trail, the same words as the live Πορεία Ομάδων.
    'trail.stop_title', 'trail.stop_fixes', 'trail.duration_m', 'trail.duration_hm', 'trail.gap_tooltip',
];
$jsStrings = [];
foreach ($jsKeys as $key) $jsStrings[$key] = t($key);
$jsLocale = ($user['language'] ?? DEFAULT_LANGUAGE) === 'en' ? 'en-GB' : 'el-GR';

$pageTitle = t('archive.page_title', ['title' => $mission['title']]);
$clockMission = $mission; // the clock strip names its prefecture (includes/clock-place.php)
include __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous">
<style>
    .ar-hero { background: linear-gradient(135deg, #334155, #172554); color: #fff; border-radius: 16px; padding: 18px 24px; }
    .ar-hero h1 { color: #fff; font-weight: 700; font-size: 1.5rem; margin: 0; }
    .ar-card { background: #fff; border-radius: 14px; box-shadow: 0 2px 10px rgba(0,0,0,.06); padding: 14px 16px; margin-bottom: 16px; }
    .ar-card h2 { font-size: 1.05rem; font-weight: 700; margin-bottom: 10px; }
    #archiveMap { height: 68vh; min-height: 380px; border-radius: 10px; }
    #archiveEventLog { max-height: 68vh; overflow-y: auto; }
    .ar-pin { width: 14px; height: 14px; border-radius: 50%; border: 2px solid #fff; box-shadow: 0 1px 4px #0009; }
    .ar-tile { position: relative; display: block; width: 100%; aspect-ratio: 4 / 3; padding: 0; border: 0; border-radius: 8px; overflow: hidden; background: #1e293b; cursor: pointer; }
    .ar-tile img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .ar-tile-blank { display: flex; align-items: center; justify-content: center; width: 100%; height: 100%; color: #94a3b8; font-size: 2rem; }
    .ar-tile-play { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 2.2rem; text-shadow: 0 1px 6px #000a; }
    .ar-tile-gone { cursor: default; }
    .ar-tile-gone img { filter: grayscale(1) brightness(.55); }
    .ar-tile-badge { position: absolute; left: 0; right: 0; bottom: 0; padding: 3px 6px; background: #000b; color: #fff; font-size: .72rem; text-align: center; }
    .ar-tile-cap { line-height: 1.25; margin-top: 2px; }
    #archiveMediaBody img, #archiveMediaBody video { max-width: 100%; max-height: 75vh; }
</style>

<div class="container-fluid px-0">
    <div class="ar-hero mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h1><i class="bi bi-archive me-2"></i><?= h(t('archive.heading')) ?></h1>
            <div class="small opacity-75"><?= h($mission['title']) ?></div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="mission-report-print.php?mission_id=<?= $missionId ?>" target="_blank" rel="noopener" class="btn btn-outline-light btn-sm"><i class="bi bi-file-earmark-pdf me-1"></i><?= h(t('archive.link_report')) ?></a>
            <a href="mission-stats.php?id=<?= $missionId ?>" class="btn btn-outline-light btn-sm"><i class="bi bi-bar-chart me-1"></i><?= h(t('archive.link_stats')) ?></a>
            <a href="mission-debrief.php?id=<?= $missionId ?>" class="btn btn-outline-light btn-sm"><i class="bi bi-clipboard-check me-1"></i><?= h(t('archive.link_debrief')) ?></a>
            <a href="mission-gps-quality.php?id=<?= $missionId ?>" target="_blank" rel="noopener" class="btn btn-outline-light btn-sm"><i class="bi bi-crosshair me-1"></i><?= h(t('archive.link_gps_quality')) ?></a>
            <a href="mission-view.php?id=<?= $missionId ?>" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i><?= h(t('archive.link_mission')) ?></a>
        </div>
    </div>

    <div class="alert alert-secondary d-flex align-items-center gap-2 py-2" role="status">
        <i class="bi bi-eye"></i><span><?= h(t('archive.banner')) ?></span>
    </div>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="ar-card">
                <div class="row g-2 align-items-center mb-2">
                    <div class="col-auto">
                        <select id="archiveTeam" class="form-select form-select-sm" aria-label="<?= h(t('archive.filter_team')) ?>">
                            <option value="0"><?= h(t('archive.filter_all_teams')) ?></option>
                            <?php foreach ($teams as $team): ?>
                                <option value="<?= $team['id'] ?>"><?= h($team['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-auto form-check ms-2">
                        <input class="form-check-input" type="checkbox" id="archiveAuto" checked>
                        <label class="form-check-label small" for="archiveAuto"><?= h(t('archive.filter_include_auto')) ?></label>
                    </div>
                    <div class="col-auto form-check ms-2">
                        <input class="form-check-input" type="checkbox" id="archiveCollapse" checked>
                        <label class="form-check-label small" for="archiveCollapse"><?= h(t('trail.collapse_stops')) ?></label>
                    </div>
                    <div class="col-auto form-check ms-2">
                        <input class="form-check-input" type="checkbox" id="archiveOrdersAsOf" checked>
                        <label class="form-check-label small" for="archiveOrdersAsOf"><?= h(t('timemachine.orders_toggle')) ?></label>
                    </div>
                    <div class="col-auto">
                        <button type="button" id="archiveShow" class="btn btn-primary btn-sm"><?= h(t('archive.btn_show')) ?></button>
                    </div>
                    <div class="col-auto small text-muted" id="archiveStatus"></div>
                </div>
                <div class="d-flex flex-wrap gap-3 small mb-2" aria-label="<?= h(t('archive.layers')) ?>">
                    <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-layer="dispatch" checked><?= h(t('archive.layer_dispatch')) ?></label>
                    <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-layer="sectors" checked><?= h(t('archive.layer_sectors')) ?></label>
                    <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-layer="routes" checked><?= h(t('archive.layer_routes')) ?></label>
                    <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-layer="incidents" checked><?= h(t('archive.layer_incidents')) ?></label>
                    <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-layer="points" checked><?= h(t('archive.layer_points')) ?></label>
                    <label class="form-check-label"><input type="checkbox" class="form-check-input me-1" data-layer="media" checked><?= h(t('archive.layer_media')) ?></label>
                </div>
                <div id="archiveMap"></div>
                <div class="d-none align-items-center gap-2 mt-2" id="archiveReplayBar">
                    <button type="button" id="archivePlay" class="btn btn-outline-primary btn-sm"><i class="bi bi-play-fill"></i></button>
                    <input type="range" id="archiveScrubber" class="form-range flex-grow-1" step="1">
                    <span class="small text-muted text-nowrap" id="archiveScrubberTime"></span>
                </div>
                <div class="small text-muted mt-1 d-none" id="archiveOrdersSummary"></div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="ar-card">
                <h2><i class="bi bi-clock-history me-1"></i><?= h(t('archive.timeline')) ?></h2>
                <div id="archiveEventLog"></div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <?php /* built by renderMissionReviewCards(); every value inside is escaped there */ ?>
        <div class="col-lg-6"><?= $reviewHtml['incidents'] ?></div>
        <div class="col-lg-6"><?= $reviewHtml['shortages'] ?></div>
    </div>

    <div class="ar-card" id="archiveMedia">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h2 class="mb-0"><i class="bi bi-images me-1"></i><?= h(t('archive.media_title')) ?> <span class="badge bg-secondary"><?= count($media) ?></span></h2>
            <?php if ($media): ?>
            <a href="exports/export-mission-media.php?mission_id=<?= $missionId ?>" class="btn btn-sm btn-outline-secondary" title="<?= h(t('media.download_all_title')) ?>">
                <i class="bi bi-file-earmark-zip me-1"></i><?= h(t('media.download_all_btn')) ?>
            </a>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="highlightVideoBtn" data-bs-toggle="modal" data-bs-target="#highlightVideoModal" title="<?= isSystemAdmin() ? h(t('video.generate_title')) : h(t('video.view_title')) ?>">
                <i class="bi bi-film me-1"></i><?= isSystemAdmin() ? h(t('video.generate_btn')) : h(t('video.view_btn')) ?>
            </button>
        </div>
        <?php if ($videoRetentionDays > 0): ?>
            <p class="small text-muted mb-2"><i class="bi bi-info-circle me-1"></i><?= h(t('archive.media_retention', ['days' => $videoRetentionDays])) ?></p>
        <?php endif; ?>
        <?php if (!$media): ?>
            <p class="text-muted small mb-0"><?= h(t('archive.media_none')) ?></p>
        <?php else: ?>
        <div class="row g-2">
            <?php foreach ($media as $m):
                $isVideo = $m['media_type'] === 'video';
                $meta = trim(implode(' · ', array_filter([$m['team_label'], $m['user_name'], $m['time']])));
                $thumbUrl = 'mission-photo-view.php?id=' . $m['id'] . '&amp;thumb=1';
            ?>
            <div class="col-6 col-md-3 col-xl-2">
                <button type="button" class="ar-tile<?= $m['purged'] ? ' ar-tile-gone' : '' ?>"
                        data-id="<?= $m['id'] ?>" data-video="<?= $isVideo ? '1' : '0' ?>" data-purged="<?= $m['purged'] ? '1' : '0' ?>"
                        data-meta="<?= h($meta) ?>" <?= $m['purged'] ? 'disabled' : '' ?>>
                    <?php if ($m['has_thumb'] || !$isVideo): ?>
                        <img src="<?= $thumbUrl ?>" loading="lazy" alt="">
                    <?php else: ?>
                        <span class="ar-tile-blank"><i class="bi bi-camera-reels"></i></span>
                    <?php endif; ?>
                    <?php if ($isVideo): ?><span class="ar-tile-play"><i class="bi bi-play-circle-fill"></i></span><?php endif; ?>
                    <?php if ($m['purged']): ?><span class="ar-tile-badge"><?= h(t('archive.media_video_gone')) ?></span><?php endif; ?>
                </button>
                <div class="small text-muted ar-tile-cap"><?= h($meta) ?></div>
                <?php if ($m['context'] !== null): ?><div class="small ar-tile-cap"><?= h(mb_strimwidth($m['context'], 0, 70, '…')) ?></div><?php endif; ?>
                <?php if ($m['expires'] !== null): ?><div class="small text-warning-emphasis ar-tile-cap"><i class="bi bi-hourglass-split"></i> <?= h(t('archive.media_video_expires', ['date' => $m['expires']])) ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php /* Read-only viewer: shows one photo or plays one video, nothing else. */ ?>
    <div class="modal fade" id="archiveMediaModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <div class="small text-muted" id="archiveMediaMeta"></div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= h(t('archive.media_close')) ?>"></button>
                </div>
                <div class="modal-body text-center p-2" id="archiveMediaBody"></div>
                <div class="modal-footer py-2">
                    <a href="#" id="archiveMediaDownload" class="btn btn-outline-secondary btn-sm" download><i class="bi bi-download me-1"></i><?= h(t('archive.media_download')) ?></a>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/esri-imagery.js?v=<?= APP_VERSION ?>"></script>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/trail-display.js?v=<?= APP_VERSION ?>"></script>
<?php /* How an order stood at a moment (v3.442.0): the same working-out as the live «Πορεία Ομάδων». */ ?>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/war-room-time-machine.js?v=<?= APP_VERSION ?>.<?= (int) @filemtime(__DIR__ . '/assets/js/war-room-time-machine.js') ?>"></script>
<script>
(function () {
    const ARCHIVE = <?= json_encode($archive, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const STR = <?= json_encode($jsStrings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const LOCALE = <?= json_encode($jsLocale) ?>;
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const fmtTime = ts => new Date(ts * 1000).toLocaleString(LOCALE, {day:'2-digit', month:'2-digit', hour:'2-digit', minute:'2-digit'});

    const map = L.map('archiveMap', {maxZoom: 21});
    // The aerial photo has no text on it; the hybrid view lays Esri's road-name
    // and place-name layers over it so a hillside can be told from a village.
    const satelliteTiles = voEsriImagery({attribution: 'Tiles © Esri', maxNativeZoom: 19, maxZoom: 21});
    const esriReference = 'https://server.arcgisonline.com/ArcGIS/rest/services/Reference/';
    const base = {
        [STR['archive.view_street']]: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {attribution: '© OpenStreetMap', maxNativeZoom: 19, maxZoom: 21}),
        [STR['archive.view_topo']]: L.tileLayer('https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png', {attribution: '© OpenTopoMap (CC-BY-SA)', maxNativeZoom: 17, maxZoom: 21}),
        [STR['archive.view_satellite']]: satelliteTiles,
        [STR['archive.view_hybrid']]: L.layerGroup([
            satelliteTiles,
            L.tileLayer(esriReference + 'World_Transportation/MapServer/tile/{z}/{y}/{x}', {maxNativeZoom: 19, maxZoom: 21, zIndex: 2}),
            L.tileLayer(esriReference + 'World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', {attribution: 'Labels © Esri', maxNativeZoom: 19, maxZoom: 21, zIndex: 3}),
        ]),
    };
    base[STR['archive.view_street']].addTo(map);
    L.control.layers(base, null, {position: 'topright'}).addTo(map);
    map.setView([35.34, 25.14], 10);

    // ── Static geometry, one group per toggle ────────────────────────────────
    const groups = {dispatch: L.layerGroup(), sectors: L.layerGroup(), routes: L.layerGroup(), incidents: L.layerGroup(), points: L.layerGroup(), media: L.layerGroup()};
    const staticBounds = [];
    const extend = (lat, lng) => staticBounds.push([lat, lng]);

    // The orders themselves (points and areas, sectors, routes) are drawn by drawOrders() further down, as they stood at
    // the moment the replay scrubber is on; here only the frame they all fit in, from every one of them.
    ARCHIVE.dispatches.forEach(d => {
        if (d.type === 'point' && d.geo.lat !== undefined) extend(d.geo.lat, d.geo.lng);
        else if (Array.isArray(d.geo) && d.geo.length) d.geo.forEach(p => extend(p[0], p[1]));
    });
    ARCHIVE.areas.forEach(a => {
        if (!Array.isArray(a.geo) || !a.geo.length) return;
        L.polygon(a.geo, {color: '#495057', weight: 2, opacity: 0.5, dashArray: '8,5', fillOpacity: 0.04}).bindTooltip(esc(a.label)).addTo(groups.sectors);
        a.geo.forEach(p => extend(p[0], p[1]));
    });
    ARCHIVE.sectors.forEach(s => {
        if (Array.isArray(s.geo) && s.geo.length) s.geo.forEach(p => extend(p[0], p[1]));
    });
    ARCHIVE.routes.forEach(r => r.waypoints.forEach(w => extend(w.lat, w.lng)));

    // ── The orders, as they stood at a moment (assets/js/war-room-time-machine.js) ──
    // Not given yet: not there. Finished by then: a quiet record of what was covered (a small tick for a point, an
    // outline for a sector, a faint line for a route), as on the live map; still going: drawn full. The end of the
    // scrubber is the end of the mission, when nothing is going any more except what was never finished.
    const sectorOrders = L.layerGroup().addTo(groups.sectors);
    function drawOrders(T) {
        groups.dispatch.clearLayers();
        groups.routes.clearLayers();
        sectorOrders.clearLayers();
        const ds = ARCHIVE.dispatches.map(d => wrTimeDispatch(d, T)).filter(Boolean);
        const ss = ARCHIVE.sectors.map(s => wrTimeSector(s, T)).filter(Boolean);
        const rs = ARCHIVE.routes.map(r => wrTimeRoute(r, T)).filter(Boolean);
        ds.forEach(d => {
            const total = Array.isArray(d.all_scopes) ? d.all_scopes.length : 0;
            const part = total && d.teams_done > 0 && d.teams_done < total ? ' ✓' + d.teams_done + '/' + total : '';
            const done = !!d.completed_ts;
            const tip = esc(d.label || '') + (d.team ? ' — ' + esc(d.team) : '') + part + (done ? ' · ✓ ' + esc(d.completed_display || '') : '');
            const color = d.color || '#7c3aed';
            if (d.type === 'point' && d.geo.lat !== undefined) {
                L.circleMarker([d.geo.lat, d.geo.lng], done
                    ? {radius: 5, color: '#fff', weight: 1.5, fillColor: color, fillOpacity: 0.4}
                    : {radius: 8, color: '#fff', weight: 2, fillColor: color, fillOpacity: 0.9}).bindTooltip(tip).addTo(groups.dispatch);
            } else if (Array.isArray(d.geo) && d.geo.length) {
                L.polygon(d.geo, done
                    ? {color, weight: 1.5, opacity: 0.35, dashArray: '4,4', fillOpacity: 0.02}
                    : {color, weight: 2, opacity: 0.6, dashArray: '6,4', fillOpacity: 0.06}).bindTooltip(tip).addTo(groups.dispatch);
            }
        });
        ss.forEach(s => {
            if (!Array.isArray(s.geo) || !s.geo.length) return;
            const done = s.status === 'completed';
            L.polygon(s.geo, done
                ? {color: s.color || '#0d9488', weight: 2, opacity: 0.85, fillOpacity: 0.04}
                : {color: s.color || '#0d9488', weight: 1.5, opacity: 0.6, fillOpacity: 0.22})
                .bindTooltip(esc(s.label) + (done && s.status_updated_at ? ' · ✓ ' + esc(s.status_updated_at) : '')).addTo(sectorOrders);
        });
        rs.forEach(r => {
            const faint = r.status !== 'active';
            const color = r.color || '#2563eb';
            const pts = r.waypoints.map(w => [w.lat, w.lng]);
            if (r.closed && pts.length > 2) pts.push(pts[0]);
            if (pts.length > 1) L.polyline(pts, {color, weight: faint ? 2 : 3, opacity: faint ? 0.25 : 0.55, dashArray: '2,8'}).bindTooltip(esc(STR['archive.route_popup'].replace('{title}', r.title))).addTo(groups.routes);
            r.waypoints.forEach((w, i) => {
                L.circleMarker([w.lat, w.lng], {radius: faint ? 3.5 : 5, color: '#fff', weight: faint ? 1 : 2, fillColor: color, fillOpacity: faint ? 0.4 : 1})
                    .bindTooltip(esc(STR['archive.waypoint_popup'].replace('{n}', i + 1).replace('{label}', w.label))).addTo(groups.routes);
            });
        });
        return wrTimeCounts(ds, ss, rs);
    }
    const sevColor = {low: '#16a34a', medium: '#f59e0b', high: '#ea580c', critical: '#dc2626'};
    ARCHIVE.incidents.forEach(i => {
        L.circleMarker([i.lat, i.lng], {radius: 9, color: '#fff', weight: 2, fillColor: sevColor[i.severity] || '#dc2626', fillOpacity: 1}).bindPopup(esc(i.text)).addTo(groups.incidents);
        extend(i.lat, i.lng);
    });
    const pointColor = {free: '#6c757d', active: '#f59e0b', done: '#198754'};
    ARCHIVE.mapPoints.forEach(p => {
        L.circleMarker([p.lat, p.lng], {radius: 5, color: '#fff', weight: 1.5, fillColor: pointColor[p.status] || '#6c757d', fillOpacity: 1}).bindTooltip(esc(p.name)).addTo(groups.points);
        extend(p.lat, p.lng);
    });
    // Photos/videos with a position: a marker whose popup shows the picture; a
    // click on the picture opens the same viewer as the gallery tiles below.
    ARCHIVE.media.forEach(m => {
        const marker = L.circleMarker([m.lat, m.lng], {radius: 7, color: '#fff', weight: 2, fillColor: m.video ? '#7c3aed' : '#0891b2', fillOpacity: 1}).addTo(groups.media);
        const pic = m.thumb && !m.purged
            ? '<img src="mission-photo-view.php?id=' + m.id + '&thumb=1" data-open-media="' + m.id + '" style="width:140px;border-radius:4px;cursor:pointer;display:block;margin-bottom:4px;">'
            : '';
        marker.bindPopup(pic + '<span class="small">' + esc(m.meta) + (m.purged ? '<br>' + esc(STR['archive.media_video_gone']) : '') + '</span>');
        extend(m.lat, m.lng);
    });
    map.on('popupopen', e => {
        const img = e.popup.getElement().querySelector('[data-open-media]');
        if (!img) return;
        const tile = document.querySelector('.ar-tile[data-id="' + img.dataset.openMedia + '"]');
        if (tile) img.addEventListener('click', () => tile.click());
    });
    Object.values(groups).forEach(g => g.addTo(map));
    document.querySelectorAll('[data-layer]').forEach(box => box.addEventListener('change', () => {
        const g = groups[box.dataset.layer];
        if (box.checked) g.addTo(map); else map.removeLayer(g);
    }));
    if (staticBounds.length) map.fitBounds(L.latLngBounds(staticBounds), {padding: [40, 40]});

    // ── Trails + replay (mission-track.php, the same endpoint the live view uses) ──
    const trailLayer = L.layerGroup().addTo(map);
    let trails = [], events = [], minTs = null, maxTs = null, timer = null;
    const statusEl = document.getElementById('archiveStatus');
    const bar = document.getElementById('archiveReplayBar');
    const scrubber = document.getElementById('archiveScrubber');
    const playBtn = document.getElementById('archivePlay');
    const timeLabel = document.getElementById('archiveScrubberTime');

    function renderEvents(cutoff) {
        const log = document.getElementById('archiveEventLog');
        const list = cutoff === Infinity ? events : events.filter(e => e.ts <= cutoff);
        if (!list.length) { log.innerHTML = '<p class="text-muted small mb-0">' + esc(STR['archive.timeline_empty']) + '</p>'; return; }
        // e.text is already HTML-escaped server-side (loadMissionActivityEventsForReport).
        log.innerHTML = list.slice().sort((a, b) => b.ts - a.ts).map(e =>
            '<div class="small py-1 border-bottom d-flex justify-content-between gap-2"><span>' + e.icon + ' ' + e.text + '</span><span class="text-muted text-nowrap">' + fmtTime(e.ts) + '</span></div>'
        ).join('');
    }
    // The longest silence still drawn as one line (mission-track.php), 0 until a trail has loaded.
    let gapSeconds = 0;
    const durLabel = sec => {
        const d = trailDurationParts(sec);
        return (d.h ? STR['trail.duration_hm'] : STR['trail.duration_m']).replace('{h}', d.h).replace('{m}', d.m);
    };
    function renderTrails(cutoff, fit) {
        trailLayer.clearLayers();
        const bounds = [];
        const collapse = document.getElementById('archiveCollapse').checked;
        trails.forEach(trail => {
            const color = trail.team_color || '#2563eb';
            const pts = cutoff === Infinity ? trail.points : trail.points.filter(p => p.ts <= cutoff);
            if (!pts.length) return;
            // Stops folded, silences dashed: assets/js/trail-display.js, shared with the live Πορεία Ομάδων.
            const model = trailDisplayModel(pts, {collapseStops: collapse, gapSeconds: trailEffectiveGapSeconds(trail.points, gapSeconds)});
            model.solid.forEach(run => L.polyline(run, {color, weight: 3, opacity: 0.8}).addTo(trailLayer));
            model.gaps.forEach(g => L.polyline([g.from, g.to], {color, weight: 3, opacity: 0.7, dashArray: '8 8'})
                .bindTooltip(esc(STR['trail.gap_tooltip'].replace('{duration}', durLabel(g.seconds)).replace('{from}', g.fromPoint.time).replace('{to}', g.toPoint.time)), {sticky: true})
                .addTo(trailLayer));
            pts.forEach(p => bounds.push([p.lat, p.lng]));
            const addStop = (item, ongoing) => {
                const lasted = durLabel(item.endTs - item.startTs);
                const icon = L.divIcon({className: '', html: trailStopBadgeHtml(color, lasted, ongoing), iconSize: [0, 0]});
                L.marker([item.lat, item.lng], {icon, zIndexOffset: ongoing ? 0 : 200})
                    .bindPopup('<strong>' + esc(trail.name) + '</strong><br><i class="bi bi-pause-circle-fill"></i> ' + esc(STR['trail.stop_title']) + ' · ' + esc(lasted)
                        + '<br>' + esc(item.firstPoint.time) + ' – ' + esc(item.lastPoint.time)
                        + '<br><span class="small text-muted">' + esc(STR['trail.stop_fixes'].replace('{count}', item.stop.count)) + '</span>')
                    .addTo(trailLayer);
            };
            const addPoint = i => {
                const p = pts[i];
                const last = i === model.lastIndex;
                const prev = pts[i - 1];
                const kmh = (prev && p.ts > prev.ts) ? L.latLng(prev.lat, prev.lng).distanceTo(L.latLng(p.lat, p.lng)) / (p.ts - prev.ts) * 3.6 : null;
                const popup = '<strong>' + esc(trail.name) + '</strong><br>' + esc(p.time) + (p.source === 'auto' ? esc(STR['archive.auto_suffix']) : '')
                    + '<br>' + esc(STR['archive.speed']) + ': ' + (kmh === null ? '—' : kmh.toFixed(1) + ' km/h');
                const m = last
                    ? L.circleMarker([p.lat, p.lng], {radius: 9, color: '#fff', weight: 3, fillColor: color, fillOpacity: 1}).bindTooltip(esc(trail.name), {permanent: true, direction: 'top', offset: [0, -8]})
                    : L.circleMarker([p.lat, p.lng], {radius: 4, color: '#fff', weight: 1.5, fillColor: color, fillOpacity: 1});
                m.bindPopup(popup).addTo(trailLayer);
            };
            model.items.forEach(item => {
                if (item.type === 'stop') {
                    const ongoing = item.stop.to === model.lastIndex;
                    addStop(item, ongoing);
                    // Where the person is NOW stays a pin, inside a stop that has not ended too.
                    if (ongoing) addPoint(item.stop.to);
                } else {
                    addPoint(item.index);
                }
            });
        });
        if (fit && bounds.length) { map.invalidateSize(); map.fitBounds(L.latLngBounds(bounds.concat(staticBounds)), {padding: [40, 40]}); }
        renderEvents(cutoff);
        // The orders stand as they did at this instant too: one place, so no call site can move the trails and leave them behind.
        applyOrders(cutoff);
    }
    // The end of the scrubber (or no scrubber, or «Οι εντολές όπως ήταν» unticked) is the end of the mission.
    const ordersSummary = document.getElementById('archiveOrdersSummary');
    function applyOrders(cutoff) {
        const on = document.getElementById('archiveOrdersAsOf').checked;
        const past = on && cutoff !== Infinity && !(maxTs !== null && cutoff >= maxTs);
        const n = drawOrders(past ? cutoff : Infinity);
        if (!past) { ordersSummary.textContent = ''; ordersSummary.classList.add('d-none'); return; }
        const text = (n.d + n.s + n.r === 0) ? STR['timemachine.summary_none'] : STR['timemachine.summary'];
        ordersSummary.textContent = text.replace('{time}', fmtTime(cutoff))
            .replace('{d}', n.d).replace('{dc}', n.dc).replace('{s}', n.s).replace('{sc}', n.sc).replace('{r}', n.r).replace('{rc}', n.rc);
        ordersSummary.classList.remove('d-none');
    }
    function setLabel(ts) { timeLabel.textContent = fmtTime(ts); }
    function stopReplay() { if (timer) { clearInterval(timer); timer = null; } playBtn.innerHTML = '<i class="bi bi-play-fill"></i>'; }
    function setupReplay() {
        stopReplay();
        const all = trails.flatMap(t => t.points.map(p => p.ts)).concat(events.map(e => e.ts)).filter(v => v != null);
        minTs = all.length ? Math.min(...all) : null;
        maxTs = all.length ? Math.max(...all) : null;
        if (minTs === null || minTs === maxTs) { bar.classList.add('d-none'); bar.classList.remove('d-flex'); return; }
        bar.classList.remove('d-none'); bar.classList.add('d-flex');
        scrubber.min = minTs; scrubber.max = maxTs; scrubber.value = maxTs; setLabel(maxTs);
    }
    scrubber.addEventListener('input', () => { stopReplay(); const ts = Number(scrubber.value); renderTrails(ts, false); setLabel(ts); });
    playBtn.addEventListener('click', () => {
        if (timer) { stopReplay(); return; }
        if (Number(scrubber.value) >= maxTs - 1) { scrubber.value = minTs; renderTrails(minTs, false); setLabel(minTs); }
        playBtn.innerHTML = '<i class="bi bi-pause-fill"></i>';
        const step = Math.max(1, Math.round((maxTs - minTs) / 60));
        timer = setInterval(() => {
            const next = Number(scrubber.value) + step;
            if (next >= maxTs) { scrubber.value = maxTs; renderTrails(maxTs, false); setLabel(maxTs); stopReplay(); return; }
            scrubber.value = next; renderTrails(next, false); setLabel(next);
        }, 400);
    });

    function loadTrails() {
        const params = new URLSearchParams({
            mission_id: ARCHIVE.missionId,
            team_id: document.getElementById('archiveTeam').value || '0',
            include_auto: document.getElementById('archiveAuto').checked ? '1' : '0',
        });
        statusEl.textContent = STR['archive.loading'];
        fetch('mission-track.php?' + params).then(r => r.json()).then(result => {
            if (!result.ok) { statusEl.textContent = result.error || STR['archive.load_failed']; return; }
            trails = result.trails || [];
            gapSeconds = Number(result.gap_seconds) || 0;
            events = result.events || [];
            statusEl.textContent = trails.length ? '' : STR['archive.no_trails'];
            renderTrails(Infinity, true);
            setupReplay();
        }).catch(() => { statusEl.textContent = STR['archive.load_failed']; });
    }
    document.getElementById('archiveShow').addEventListener('click', loadTrails);
    // Folding stops only changes how the loaded fixes are drawn: redraw them where the scrubber is.
    document.getElementById('archiveCollapse').addEventListener('change', () => {
        renderTrails(bar.classList.contains('d-none') ? Infinity : Number(scrubber.value), false);
    });
    // Ticking «Οι εντολές όπως ήταν εκείνη την ώρα» or not changes only the orders: redraw where the scrubber is.
    document.getElementById('archiveOrdersAsOf').addEventListener('change', () => {
        renderTrails(bar.classList.contains('d-none') ? Infinity : Number(scrubber.value), false);
    });
    drawOrders(Infinity);   // the first picture, before the trails have come
    loadTrails();

    // ── Gallery viewer: one photo or one video at a time, read only ──────────
    const mediaModalEl = document.getElementById('archiveMediaModal');
    const mediaBody = document.getElementById('archiveMediaBody');
    document.querySelectorAll('.ar-tile').forEach(tile => tile.addEventListener('click', () => {
        // Looked up at click time: bootstrap.bundle.js is loaded by the footer,
        // AFTER this inline script has run, so it does not exist yet up here.
        const mediaModal = mediaModalEl && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(mediaModalEl) : null;
        if (!mediaModal || tile.dataset.purged === '1') return;
        const url = 'mission-photo-view.php?id=' + encodeURIComponent(tile.dataset.id);
        mediaBody.innerHTML = tile.dataset.video === '1'
            ? '<video controls autoplay playsinline src="' + url + '"></video>'
            : '<img src="' + url + '" alt="">';
        document.getElementById('archiveMediaMeta').textContent = tile.dataset.meta || '';
        document.getElementById('archiveMediaDownload').href = url;
        mediaModal.show();
    }));
    // Closing the viewer must stop a playing video, not just hide it.
    if (mediaModalEl) mediaModalEl.addEventListener('hidden.bs.modal', () => { mediaBody.innerHTML = ''; });
})();
</script>

<?php include __DIR__ . '/includes/highlight-video-modal.php'; ?>
<script>
// Not ARCHIVE.missionId/.missionLocation: ARCHIVE is declared inside the page's
// own (function(){...})() block above and is not a global, so it is not
// reachable from this later, separate <script> tag.
window.HV_CONTEXT = {
    missionId: <?= (int) $missionId ?>,
    missionLocation: <?= json_encode($archive['missionLocation'], JSON_UNESCAPED_UNICODE) ?>,
    csrf: <?= json_encode(csrfToken()) ?>,
    canGenerate: <?= json_encode(isSystemAdmin()) ?>,
    // Same app_logo setting/file the header and print views already use (see
    // includes/header.php) - drawn as a persistent corner mark + outro logo.
    teamLogoUrl: <?= (!empty($appLogo) && file_exists(__DIR__ . '/uploads/logos/' . $appLogo)) ? json_encode('uploads/logos/' . $appLogo, JSON_UNESCAPED_UNICODE) : 'null' ?>,
    // Same default-tagline localization fallback as includes/header.php's sidebar.
    orgTagline: <?= json_encode((!empty($appDescription) && $appDescription === 'Σύστημα Διαχείρισης Εθελοντών') ? localizedLabel('gui.app_description', $appDescription) : ($appDescription ?? ''), JSON_UNESCAPED_UNICODE) ?>,
};
</script>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/mission-highlight-video.js?v=<?= APP_VERSION ?>.<?= (int) @filemtime(__DIR__ . '/assets/js/mission-highlight-video.js') ?>"></script>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/mission-highlight-video-ui.js?v=<?= APP_VERSION ?>.<?= (int) @filemtime(__DIR__ . '/assets/js/mission-highlight-video-ui.js') ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
