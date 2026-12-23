<?php
/**
 * The footprint video on the dashboard: the card, the popup and the script.
 * Expects $footprintPopup (bool) from dashboard.php. The numbers are fetched by
 * the script, so a slow count never holds the dashboard back.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

$fpBase = rtrim(BASE_URL, '/');
$fpYear = footprintYear();
$fpSharing = footprintSharingEnabled() && festiveInSeason(new DateTimeImmutable());
$fpShare = $fpSharing ? footprintShareTokenOf((int) getCurrentUserId(), $fpYear) : null;
$fpConfig = [
    'assets'   => $fpBase . '/assets',
    'version'  => APP_VERSION,
    'music'    => $fpBase . '/assets/audio/mission-video/10-inspiring-journey.mp3',
    'api'      => $fpBase . '/footprint-api.php',
    'csrf'     => csrfToken(),
    'sharing'  => $fpSharing,
    'shareUrl' => $fpShare ? $fpBase . '/footprint-share.php?t=' . $fpShare : null,
];
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Commissioner:wght@400;600;800&display=swap">
<link rel="stylesheet" href="<?= h($fpBase) ?>/assets/css/footprint.css?v=<?= APP_VERSION ?>">

<div class="fp-card mb-4" id="fp-card">
    <canvas data-fp-play aria-hidden="true"></canvas>
    <div class="fp-card-text">
        <h5>Το αποτύπωμά σου <?= $fpYear ?></h5>
        <p data-fp-summary>Η χρονιά σου σε ένα βίντεο, με μουσική.</p>
        <button type="button" class="btn btn-light btn-sm fw-bold" data-fp-play>▶ Δες το βίντεο</button>
    </div>
</div>

<?php if ($footprintPopup): ?>
<div class="modal fade" id="fp-modal" tabindex="-1" aria-label="Το αποτύπωμά σου <?= $fpYear ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <canvas aria-hidden="true"></canvas>
            <div class="fp-modal-actions">
                <button type="button" class="btn btn-light fw-bold" data-fp-play>▶ Δες τη χρονιά σου</button>
                <button type="button" class="btn btn-link text-white-50" data-bs-dismiss="modal">Αργότερα</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script type="application/json" id="fp-config"><?= json_encode($fpConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= h($fpBase) ?>/assets/js/footprint.js?v=<?= APP_VERSION ?>" defer></script>
