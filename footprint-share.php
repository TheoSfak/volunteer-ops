<?php
/**
 * VolunteerOps - A shared footprint video (PUBLIC - no login required)
 *
 * URL: /footprint-share.php?t=TOKEN        the video, with Open Graph tags
 *      /footprint-share.php?t=TOKEN&img=1  its preview picture (&dl=1 saves it)
 *
 * The volunteer created the link; the token is the whole access control. What
 * it shows was fixed when they made it: see footprintPublicSnapshot().
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/footprint.php';

// ?t[]=x must be a dead link, not a TypeError.
$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$share = footprintShareFind($token, footprintSharingEnabled());
header('Cache-Control: no-store');

if ($share && isset($_GET['img'])) {
    header('Content-Type: image/jpeg');
    if (isset($_GET['dl'])) {
        header('Content-Disposition: attachment; filename="footprint-' . $share['year'] . '.jpg"');
    }
    if ($share['image'] !== null && $share['image'] !== '') {
        echo $share['image'];
    } else {
        readfile(__DIR__ . '/assets/images/footprint/title.jpg');
    }
    exit;
}

if (!$share) {
    http_response_code(404);
}

$base = rtrim(BASE_URL, '/');
$pageUrl = $base . '/footprint-share.php?t=' . $token;
if ($share) {
    $data = $share['data'];
    $title = 'Το αποτύπωμα του ' . $data['year'] . ': ' . $data['name'] . ' · ' . $data['org'];
    $facts = [];
    foreach ([['hours', 'ώρα προσφοράς', 'ώρες προσφοράς'], ['missions', 'αποστολή', 'αποστολές'], ['drills', 'εκπαίδευση', 'εκπαιδεύσεις']] as [$key, $one, $many]) {
        $value = (int) round($data['me'][$key] ?? 0);
        if ($value > 0) {
            $facts[] = $value . ' ' . ($value === 1 ? $one : $many);
        }
    }
    $description = ($facts ? implode(' · ', $facts) . '. ' : '') . 'Δες το βίντεο.';
    $config = [
        'assets'   => $base . '/assets',
        'version'  => APP_VERSION,
        'music'    => $base . '/assets/audio/mission-video/10-inspiring-journey.mp3',
        'data'     => $data,
        'sharing'  => true,
        'shareUrl' => $pageUrl,
    ];
}
?>
<!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <title><?= h($share ? $title : 'Ο σύνδεσμος δεν υπάρχει') ?></title>
<?php if ($share): ?>
    <meta name="description" content="<?= h($description) ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= h($pageUrl) ?>">
    <meta property="og:title" content="<?= h($title) ?>">
    <meta property="og:description" content="<?= h($description) ?>">
    <meta property="og:image" content="<?= h($pageUrl . '&img=1') ?>">
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Commissioner:wght@400;600;800&display=swap">
    <link rel="stylesheet" href="<?= h($base) ?>/assets/css/footprint.css?v=<?= APP_VERSION ?>">
<?php endif; ?>
    <style>body { margin: 0; background: #030611; color: #fff; font-family: system-ui, sans-serif; } .gone { padding: 48px 20px; text-align: center; }</style>
</head>
<body>
<?php if ($share): ?>
<script type="application/json" id="fp-config"><?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= h($base) ?>/assets/js/footprint.js?v=<?= APP_VERSION ?>" defer></script>
<noscript><p class="gone">Το βίντεο χρειάζεται JavaScript.</p></noscript>
<?php else: ?>
<p class="gone">Ο σύνδεσμος δεν υπάρχει πια.<br><small>Τα βίντεο της χρονιάς παίζουν ως τις 7 Ιανουαρίου.</small></p>
<?php endif; ?>
</body>
</html>
