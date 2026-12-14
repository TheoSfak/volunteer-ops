<?php
/**
 * VolunteerOps - QR Self Sign-up for Volunteers (QR Συμμετοχής)
 *
 * Scanning the mission's "QR Συμμετοχής" signs the volunteer up for one of
 * its shifts without them browsing to mission-view.php and clicking Apply:
 * pickMissionShiftForJoin() chooses the shift, recordQrJoin() approves it on
 * the spot if that shift still has room, or leaves it PENDING for an admin
 * otherwise. There is no button to press. Opening the link again only shows
 * the same outcome — it never creates a second request.
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

$user   = getCurrentUser();
$userId = getCurrentUserId();

$pageTitle = t('join.page_title');
$notice    = null;   // a message that replaces the page: nothing else can be shown
$mission   = null;
$outcome   = null;   // 'approved' | 'pending' | 'already_approved' | 'already_pending'
$shiftInfo = null;   // the shift to show the day/time of, whichever state we ended in

if (getSetting('qr_join_enabled', '0') !== '1') {
    $notice = ['icon' => 'bi-qr-code', 'tone' => 'muted', 'title' => t('join.disabled_title'), 'text' => t('join.disabled_text')];
} else {
    $token = trim(get('token', ''));

    $mission = $token === '' ? null : dbFetchOne(
        "SELECT * FROM missions WHERE join_qr_token = ? AND deleted_at IS NULL",
        [$token]
    );

    if (!$mission) {
        $notice = ['icon' => 'bi-exclamation-triangle', 'tone' => 'danger', 'title' => t('join.invalid_title'), 'text' => t('join.invalid_text')];
    } elseif ($mission['status'] !== STATUS_OPEN || strtotime($mission['end_datetime']) < time()) {
        $notice = ['icon' => 'bi-clock-history', 'tone' => 'warning', 'title' => t('join.not_open_title'), 'text' => t('join.not_open_text')];
    } elseif (!empty($mission['is_locked'])) {
        $notice = ['icon' => 'bi-lock', 'tone' => 'warning', 'title' => t('join.locked_title'), 'text' => t('join.locked_text')];
    }
}

if (!$notice) {
    $candidate = pickMissionShiftForJoin((int) $mission['id'], $userId);

    if (!$candidate) {
        // Either the mission has no shifts at all, or the volunteer already
        // has an active participation on every one of them — show that
        // instead of claiming there is nothing to show.
        $existing = dbFetchOne(
            "SELECT pr.status, s.start_time, s.end_time
             FROM participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status IN (?, ?)
             ORDER BY s.start_time ASC LIMIT 1",
            [$mission['id'], $userId, PARTICIPATION_PENDING, PARTICIPATION_APPROVED]
        );
        if ($existing) {
            $outcome = $existing['status'] === PARTICIPATION_APPROVED ? 'already_approved' : 'already_pending';
            $shiftInfo = $existing;
        } else {
            $notice = ['icon' => 'bi-calendar-x', 'tone' => 'muted', 'title' => t('join.no_shifts_title'), 'text' => t('join.no_shifts_text')];
        }
    } else {
        $result = recordQrJoin((int) $candidate['id'], $userId, (bool) $candidate['has_room']);
        $shiftInfo = $candidate;

        if (!$result['created']) {
            // Raced with another tab/scan: show whatever is there now.
            $existing = dbFetchOne(
                "SELECT status FROM participation_requests WHERE shift_id = ? AND volunteer_id = ? AND status IN (?, ?)",
                [$candidate['id'], $userId, PARTICIPATION_PENDING, PARTICIPATION_APPROVED]
            );
            $outcome = ($existing && $existing['status'] === PARTICIPATION_APPROVED) ? 'already_approved' : 'already_pending';
        } else {
            $outcome = $result['status'] === PARTICIPATION_APPROVED ? 'approved' : 'pending';
            logAudit('qr_join', 'participation_requests', $result['id'], 'Shift ID: ' . $candidate['id'] . ($outcome === 'pending' ? ' (pending)' : ''));
        }
    }
}

include __DIR__ . '/includes/header.php';
?>

<style>
    .join-mission-title { font-size: clamp(2.1rem, 8vw, 3rem); font-weight: 800; line-height: 1.15; letter-spacing: -.01em; overflow-wrap: anywhere; }
</style>

<div class="row justify-content-center mt-<?= $notice ? '5' : '4' ?>">
    <div class="col-md-8 col-lg-6">

<?php if ($notice): ?>
        <div class="card text-center shadow-sm<?= $notice['tone'] === 'muted' ? '' : ' border-' . $notice['tone'] ?>">
            <div class="card-body py-5">
                <i class="bi <?= h($notice['icon']) ?> text-<?= $notice['tone'] === 'muted' ? 'muted' : $notice['tone'] ?>" style="font-size:3rem;"></i>
                <h4 class="mt-3"><?= h($notice['title']) ?></h4>
                <p class="text-muted"><?= h($notice['text']) ?></p>
                <a href="dashboard.php" class="btn btn-outline-secondary mt-2">
                    <i class="bi bi-house me-1"></i><?= h(t('join.home')) ?>
                </a>
            </div>
        </div>
<?php else: ?>
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="bi bi-qr-code me-2"></i><?= h(t('join.page_title')) ?></h5>
            </div>
            <div class="card-body">
                <div class="text-center py-2">
                    <?php if ($outcome === 'approved'): ?>
                        <div class="text-success mb-2" style="font-size:3.5rem;"><i class="bi bi-check-circle-fill"></i></div>
                        <h3 class="fw-bold mb-1"><?= h(t('join.approved_title')) ?></h3>
                    <?php elseif ($outcome === 'pending'): ?>
                        <div class="text-warning mb-2" style="font-size:3.5rem;"><i class="bi bi-hourglass-split"></i></div>
                        <h3 class="fw-bold mb-1"><?= h(t('join.pending_title')) ?></h3>
                        <p class="text-muted mb-0"><?= h(t('join.pending_text')) ?></p>
                    <?php elseif ($outcome === 'already_approved'): ?>
                        <div class="text-success mb-2" style="font-size:3.5rem;"><i class="bi bi-check-circle-fill"></i></div>
                        <h3 class="fw-bold mb-1"><?= h(t('join.already_approved_title')) ?></h3>
                        <p class="text-muted mb-0"><?= h(t('join.already_text')) ?></p>
                    <?php else: ?>
                        <div class="text-warning mb-2" style="font-size:3.5rem;"><i class="bi bi-hourglass-split"></i></div>
                        <h3 class="fw-bold mb-1"><?= h(t('join.already_pending_title')) ?></h3>
                        <p class="text-muted mb-0"><?= h(t('join.already_text')) ?></p>
                    <?php endif; ?>
                    <div class="text-muted small text-uppercase mt-3 mb-2" style="letter-spacing:.04em;"><?= h(t('join.declared')) ?></div>
                    <div class="bg-primary-subtle border border-primary-subtle rounded-4 px-3 py-3 mb-3">
                        <div class="join-mission-title"><?= h($mission['title']) ?></div>
                    </div>
                </div>
                <ul class="list-group list-group-flush text-start mb-0">
                    <li class="list-group-item d-flex justify-content-between gap-3">
                        <span class="text-muted"><i class="bi bi-person-badge me-2"></i><?= h(t('join.row_shift')) ?></span>
                        <strong class="text-end"><?= formatDateTime($shiftInfo['start_time']) ?> – <?= date('H:i', strtotime($shiftInfo['end_time'])) ?></strong>
                    </li>
                    <?php if (!empty($mission['location'])): ?>
                    <li class="list-group-item d-flex justify-content-between gap-3">
                        <span class="text-muted"><i class="bi bi-geo-alt me-2"></i><?= h(t('join.row_place')) ?></span>
                        <strong class="text-end"><?= h($mission['location']) ?></strong>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>

        <div class="text-center">
            <a href="my-participations.php" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-list-check me-1"></i><?= h(t('join.my_participations')) ?>
            </a>
        </div>
<?php endif; ?>

    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
