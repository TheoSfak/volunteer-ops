<?php
/**
 * VolunteerOps - Mission Media Hub
 *
 * Cross-mission view of War Room field photos/videos and generated highlight
 * videos, so command staff can find a mission's media without opening each
 * mission's War Room/archive page one at a time. Read-only aggregation on top
 * of mission_photos/mission_highlight_videos - every actual action (gallery
 * item, ZIP download, highlight video playback) reuses the existing secured
 * endpoints (mission-photo-view.php, exports/export-mission-media.php,
 * mission-highlight-video.php, mission-highlight-video-view.php) rather than
 * duplicating their access checks.
 *
 * Gated via canViewMissionMedia(): every system/department/branch admin
 * account reaches this page (same as the War Room media it links out to),
 * PLUS any volunteer whose custom role was explicitly granted
 * mission_media_view in role-form.php - a read-only grant, no Action Room
 * command power. An admin account sees every mission it could manage
 * (mirrors canManageActionRoom(): sitewide missions_manage, or being that
 * mission's own Υπεύθυνος); a mission_media_view-only volunteer sees every
 * mission in scope instead, since they have no responsible_user_id
 * relationship to narrow by. Both are further scoped by the same
 * department/branch and Τ.Ε.Π. rules missions.php applies.
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

$user = getCurrentUser();
$userId = (int) $user['id'];

$hasMediaOnlyAccess = !isActionRoomAdminAccount() && hasPagePermission('mission_media_view');
if (!isActionRoomAdminAccount() && !$hasMediaOnlyAccess) {
    setFlash('error', t('wr.access_denied'));
    redirect('dashboard.php');
}

$search = trim((string) get('search', ''));
$range = get('range', '30d');
if (!in_array($range, ['7d', '30d', '90d', 'year', 'all'], true)) {
    $range = '30d';
}
// Hidden input (name=only_media value=0) rendered before the checkbox below:
// unchecked, only the hidden value reaches the query string; checked, the
// browser sends both and PHP keeps the last one. Absent entirely (first visit,
// no filters submitted yet) defaults to checked.
$onlyMedia = get('only_media') !== '0';
$page = max(1, (int) get('page', 1));
$perPage = 20;

// A mission_media_view grant carries no responsible_user_id concept at all
// (it is not an Action Room role), so it always sees every mission in scope,
// same as sitewide missions_manage - there is nothing narrower to apply it to.
$canSeeAllMissions = hasPagePermission('missions_manage') || $hasMediaOnlyAccess;

$where = [
    'm.deleted_at IS NULL',
    "m.status IN (?, ?, ?)",
    "(m.status != ? OR m.show_in_ops = 1)",
];
$params = [STATUS_OPEN, STATUS_CLOSED, STATUS_COMPLETED, STATUS_OPEN];

if (!$canSeeAllMissions) {
    $where[] = 'm.responsible_user_id = ?';
    $params[] = $userId;
}

if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $user['department_id']) {
    $where[] = 'm.department_id = ?';
    $params[] = $user['department_id'];
} elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
    $where[] = 'm.branch_id = ?';
    $params[] = $user['warehouse_id'];
}

if (!canSeeTep()) {
    $where[] = '(m.mission_type_id != ? OR m.responsible_user_id = ?)';
    $params[] = getTepMissionTypeId();
    $params[] = $userId;
}

$rangeDays = ['7d' => 7, '30d' => 30, '90d' => 90, 'year' => 365];
if (isset($rangeDays[$range])) {
    $where[] = 'm.start_datetime >= ?';
    $params[] = date('Y-m-d H:i:s', strtotime('-' . $rangeDays[$range] . ' days'));
}

if ($search !== '') {
    $where[] = 'm.title LIKE ?';
    $params[] = '%' . dbEscape($search) . '%';
}

$whereClause = implode(' AND ', $where);
$having = $onlyMedia ? 'HAVING (photo_count + video_count) > 0 OR hv_id IS NOT NULL' : '';

$total = (int) dbFetchValue(
    "SELECT COUNT(*) FROM (
        SELECT m.id,
            COUNT(DISTINCT CASE WHEN p.media_type = 'photo' AND p.file_purged_at IS NULL THEN p.id END) AS photo_count,
            COUNT(DISTINCT CASE WHEN p.media_type = 'video' AND p.file_purged_at IS NULL THEN p.id END) AS video_count,
            MAX(hv.id) AS hv_id
        FROM missions m
        LEFT JOIN mission_photos p ON p.mission_id = m.id
        LEFT JOIN mission_highlight_videos hv ON hv.mission_id = m.id
        WHERE $whereClause
        GROUP BY m.id
        $having
    ) t",
    $params
);
$pagination = paginate($total, $page, $perPage);

$missions = dbFetchAll(
    "SELECT m.id, m.title, m.status, m.start_datetime,
        COUNT(DISTINCT CASE WHEN p.media_type = 'photo' AND p.file_purged_at IS NULL THEN p.id END) AS photo_count,
        COUNT(DISTINCT CASE WHEN p.media_type = 'video' AND p.file_purged_at IS NULL THEN p.id END) AS video_count,
        MAX(hv.id) AS hv_id
     FROM missions m
     LEFT JOIN mission_photos p ON p.mission_id = m.id
     LEFT JOIN mission_highlight_videos hv ON hv.mission_id = m.id
     WHERE $whereClause
     GROUP BY m.id
     $having
     ORDER BY m.start_datetime DESC
     LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}",
    $params
);

// Up to 4 of the most recent thumbnails per mission, fetched separately -
// a GROUP_CONCAT/window-function trick here would save round trips at the
// cost of readability, and a page of 20 missions is 20 cheap indexed queries.
foreach ($missions as &$m) {
    $m['thumbs'] = dbFetchAll(
        "SELECT id, media_type, thumb_stored_name FROM mission_photos
         WHERE mission_id = ? AND file_purged_at IS NULL
         ORDER BY created_at DESC LIMIT 4",
        [$m['id']]
    );
}
unset($m);

$statusBadges = [
    STATUS_OPEN      => ['label' => t('mission_media.badge_open'), 'class' => 'bg-success'],
    STATUS_CLOSED    => ['label' => t('mission_media.badge_closed'), 'class' => 'bg-warning text-dark'],
    STATUS_COMPLETED => ['label' => t('mission_media.badge_completed'), 'class' => 'bg-primary'],
];

include __DIR__ . '/includes/header.php';
?>

<style>
.mm-card { transition: box-shadow .15s ease; }
.mm-card:hover { box-shadow: 0 .25rem .75rem rgba(0,0,0,.08); }
.mm-thumb-strip { display: flex; gap: 4px; }
.mm-thumb { position: relative; flex: 1; aspect-ratio: 1; border-radius: 6px; overflow: hidden; background: #eef1f5; display: flex; align-items: center; justify-content: center; }
.mm-thumb img { width: 100%; height: 100%; object-fit: cover; }
.mm-thumb-more { font-weight: 600; font-size: .85rem; color: #6c757d; cursor: pointer; }
.mm-thumb .bi { font-size: 1.1rem; color: #9aa4b2; }
.mm-thumb-video-badge { position: absolute; bottom: 2px; right: 2px; font-size: .65rem; color: #fff; background: rgba(0,0,0,.55); border-radius: 3px; padding: 0 3px; }
.mm-gallery-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(90px, 1fr)); gap: 6px; max-height: 420px; overflow-y: auto; }
.mm-tile { position: relative; aspect-ratio: 1; border: 0; padding: 0; border-radius: 6px; overflow: hidden; background: #1e293b; cursor: pointer; }
.mm-tile img { width: 100%; height: 100%; object-fit: cover; }
.mm-tile .bi { position: absolute; inset: 0; margin: auto; color: #fff; font-size: 1.4rem; width: fit-content; height: fit-content; }
#mmViewBody img, #mmViewBody video { max-width: 100%; max-height: 70vh; }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <div>
        <h1 class="h3 mb-0"><i class="bi bi-camera-reels me-2"></i><?= t('mission_media.title') ?></h1>
        <p class="text-muted small mb-0"><?= t('mission_media.subtitle') ?></p>
    </div>
</div>

<form method="get" class="card mb-3">
    <div class="card-body d-flex flex-wrap gap-2 align-items-center">
        <div class="flex-grow-1" style="min-width:200px;">
            <input type="text" class="form-control form-control-sm" name="search"
                   placeholder="<?= h(t('mission_media.search_placeholder')) ?>" value="<?= h($search) ?>">
        </div>
        <select name="range" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()">
            <option value="7d" <?= $range === '7d' ? 'selected' : '' ?>><?= t('mission_media.range_week') ?></option>
            <option value="30d" <?= $range === '30d' ? 'selected' : '' ?>><?= t('mission_media.range_month') ?></option>
            <option value="90d" <?= $range === '90d' ? 'selected' : '' ?>><?= t('mission_media.range_quarter') ?></option>
            <option value="year" <?= $range === 'year' ? 'selected' : '' ?>><?= t('mission_media.range_year') ?></option>
            <option value="all" <?= $range === 'all' ? 'selected' : '' ?>><?= t('mission_media.range_all') ?></option>
        </select>
        <div class="form-check d-flex align-items-center gap-1 mb-0">
            <input type="hidden" name="only_media" value="0">
            <input type="checkbox" class="form-check-input mt-0" id="mmOnlyMedia" name="only_media" value="1"
                   <?= $onlyMedia ? 'checked' : '' ?> onchange="this.form.submit()">
            <label class="form-check-label small" for="mmOnlyMedia"><?= t('mission_media.only_media_label') ?></label>
        </div>
        <button type="submit" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-search me-1"></i><?= t('mission_media.filter_btn') ?>
        </button>
    </div>
</form>

<p class="text-muted small mb-3"><?= h(t('mission_media.results_count', ['count' => $total])) ?></p>

<?php if (empty($missions)): ?>
    <div class="card"><div class="card-body text-center text-muted py-5"><?= t('mission_media.empty') ?></div></div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($missions as $m):
            $detailUrl = $m['status'] === STATUS_OPEN ? 'war-room.php?id=' . $m['id'] : 'mission-archive.php?id=' . $m['id'];
            $mediaCount = (int) $m['photo_count'] + (int) $m['video_count'];
            $extraCount = max(0, $mediaCount - count($m['thumbs']));
            $badge = $statusBadges[$m['status']] ?? ['label' => $m['status'], 'class' => 'bg-secondary'];
        ?>
        <div class="col-12 col-md-6 col-xl-4">
            <div class="card h-100 mm-card">
                <div class="card-body d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <div>
                            <?php /* A mission_media_view-only viewer has no Action Room standing on
                                      any mission here (that's what put them on this page at all), so
                                      the War Room/archive link would only bounce them with an access-
                                      denied flash - plain text instead. */ ?>
                            <?php if ($hasMediaOnlyAccess): ?>
                            <span class="fw-semibold"><?= h($m['title']) ?></span>
                            <?php else: ?>
                            <a href="<?= h($detailUrl) ?>" class="fw-semibold text-decoration-none"><?= h($m['title']) ?></a>
                            <?php endif; ?>
                            <div class="text-muted small"><?= h(date('d/m/Y', strtotime($m['start_datetime']))) ?></div>
                        </div>
                        <span class="badge <?= $badge['class'] ?>"><?= h($badge['label']) ?></span>
                    </div>

                    <?php if ($mediaCount > 0): ?>
                    <div class="mm-thumb-strip mb-2">
                        <?php foreach ($m['thumbs'] as $t2):
                            $isVideo = $t2['media_type'] === 'video';
                        ?>
                        <div class="mm-thumb" data-mm-gallery="<?= (int) $m['id'] ?>" data-mm-title="<?= h($m['title']) ?>">
                            <?php if ($t2['media_type'] === 'photo' || $t2['thumb_stored_name'] !== null): ?>
                                <img src="mission-photo-view.php?id=<?= (int) $t2['id'] ?>&amp;thumb=1" alt="" loading="lazy">
                            <?php else: ?>
                                <i class="bi bi-camera-video-fill"></i>
                            <?php endif; ?>
                            <?php if ($isVideo): ?><span class="mm-thumb-video-badge"><i class="bi bi-play-fill"></i></span><?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                        <?php if ($extraCount > 0): ?>
                        <div class="mm-thumb mm-thumb-more" data-mm-gallery="<?= (int) $m['id'] ?>" data-mm-title="<?= h($m['title']) ?>">+<?= $extraCount ?></div>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <div class="text-muted small mb-2"><i class="bi bi-image me-1"></i><?= t('mission_media.no_raw_media') ?></div>
                    <?php endif; ?>

                    <div class="d-flex justify-content-between align-items-center mt-auto pt-2">
                        <div class="d-flex gap-3 small text-muted">
                            <span><i class="bi bi-image me-1"></i><?= (int) $m['photo_count'] ?></span>
                            <span><i class="bi bi-camera-video me-1"></i><?= (int) $m['video_count'] ?></span>
                        </div>
                        <div class="d-flex gap-1">
                            <?php if ($m['hv_id']): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary" title="<?= h(t('mission_media.video_btn_title')) ?>"
                                    data-mm-video="<?= (int) $m['id'] ?>" data-mm-title="<?= h($m['title']) ?>">
                                <i class="bi bi-play-circle-fill"></i>
                            </button>
                            <?php elseif (!$hasMediaOnlyAccess): ?>
                            <a href="<?= h($detailUrl) ?>" class="btn btn-sm btn-outline-secondary" title="<?= h(t('mission_media.video_generate_title')) ?>">
                                <i class="bi bi-film"></i>
                            </a>
                            <?php endif; ?>
                            <?php if ($mediaCount > 0): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary" title="<?= h(t('mission_media.gallery_btn_title')) ?>"
                                    data-mm-gallery="<?= (int) $m['id'] ?>" data-mm-title="<?= h($m['title']) ?>">
                                <i class="bi bi-eye"></i>
                            </button>
                            <a href="exports/export-mission-media.php?mission_id=<?= (int) $m['id'] ?>" class="btn btn-sm btn-outline-secondary" title="<?= h(t('mission_media.zip_btn_title')) ?>">
                                <i class="bi bi-file-earmark-zip"></i>
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if ($pagination['total_pages'] > 1): ?>
        <div class="mt-3"><?= paginationLinks($pagination) ?></div>
    <?php endif; ?>
<?php endif; ?>

<?php /* Gallery: thumbnails for one mission, fetched on demand. */ ?>
<div class="modal fade" id="mmGalleryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title mb-0" id="mmGalleryTitle"></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= h(t('archive.media_close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div id="mmGalleryGrid" class="mm-gallery-grid"
                     data-loading="<?= h(t('common.loading')) ?>"
                     data-empty="<?= h(t('media.empty')) ?>"
                     data-failed="<?= h(t('mission_media.load_failed')) ?>"></div>
            </div>
        </div>
    </div>
</div>

<?php /* Single-item viewer: one photo, one video, or the highlight video. Read only. */ ?>
<div class="modal fade" id="mmViewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <div class="small text-muted" id="mmViewMeta"></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= h(t('archive.media_close')) ?>"></button>
            </div>
            <div class="modal-body text-center p-2" id="mmViewBody"></div>
            <div class="modal-footer py-2">
                <a href="#" id="mmViewDownload" class="btn btn-outline-secondary btn-sm" download><i class="bi bi-download me-1"></i><?= h(t('archive.media_download')) ?></a>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const galleryModalEl = document.getElementById('mmGalleryModal');
    const galleryGrid = document.getElementById('mmGalleryGrid');
    const galleryTitle = document.getElementById('mmGalleryTitle');
    const viewModalEl = document.getElementById('mmViewModal');
    const viewBody = document.getElementById('mmViewBody');
    const viewMeta = document.getElementById('mmViewMeta');
    const viewDownload = document.getElementById('mmViewDownload');

    function openSingleView(url, label, isVideo) {
        viewBody.innerHTML = isVideo
            ? '<video controls autoplay playsinline src="' + url + '"></video>'
            : '<img src="' + url + '" alt="">';
        viewMeta.textContent = label || '';
        viewDownload.href = url;
        bootstrap.Modal.getOrCreateInstance(viewModalEl).show();
    }
    viewModalEl.addEventListener('hidden.bs.modal', () => { viewBody.innerHTML = ''; });

    document.querySelectorAll('[data-mm-gallery]').forEach(el => el.addEventListener('click', () => {
        const missionId = el.dataset.mmGallery;
        galleryTitle.textContent = el.dataset.mmTitle || '';
        galleryGrid.innerHTML = '<span class="text-muted small">' + galleryGrid.dataset.loading + '</span>';
        bootstrap.Modal.getOrCreateInstance(galleryModalEl).show();
        fetch('mission-highlight-video.php?action=media-list&mission_id=' + encodeURIComponent(missionId))
            .then(r => r.json())
            .then(result => {
                if (!result.ok || !result.items.length) {
                    galleryGrid.innerHTML = '<span class="text-muted small">' + galleryGrid.dataset.empty + '</span>';
                    return;
                }
                galleryGrid.innerHTML = '';
                result.items.forEach(item => {
                    const tile = document.createElement('button');
                    tile.type = 'button';
                    tile.className = 'mm-tile';
                    tile.title = item.label || '';
                    if (item.type === 'video') {
                        tile.innerHTML = '<i class="bi bi-play-circle-fill"></i>';
                    }
                    const img = document.createElement('img');
                    img.src = item.thumb_url;
                    img.loading = 'lazy';
                    img.alt = '';
                    tile.prepend(img);
                    tile.addEventListener('click', () => openSingleView(item.full_url, item.label, item.type === 'video'));
                    galleryGrid.appendChild(tile);
                });
            })
            .catch(() => { galleryGrid.innerHTML = '<span class="text-danger small">' + galleryGrid.dataset.failed + '</span>'; });
    }));

    document.querySelectorAll('[data-mm-video]').forEach(el => el.addEventListener('click', () => {
        const missionId = el.dataset.mmVideo;
        openSingleView('mission-highlight-video-view.php?mission_id=' + encodeURIComponent(missionId), el.dataset.mmTitle || '', true);
    }));
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
