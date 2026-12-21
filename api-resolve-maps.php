<?php
/**
 * AJAX endpoint — resolve a Google Maps short link and extract coordinates.
 * POST only, login required.
 * Returns JSON: { lat, lng } on success or { error } on failure.
 */
require_once __DIR__ . '/bootstrap.php';
requireLogin();

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'Μη έγκυρη μέθοδος']);
    exit;
}

if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', (string) $_POST['csrf_token'])) {
    echo json_encode(['error' => 'Μη έγκυρο αίτημα']);
    exit;
}

$url = trim($_POST['url'] ?? '');
if (empty($url)) {
    echo json_encode(['error' => 'Δεν δόθηκε σύνδεσμος']);
    exit;
}

// Strict allowlist — exact host match (and /maps path for www.google.com).
if (!isAllowedMapsUrl($url)) {
    echo json_encode(['error' => 'Μη αποδεκτός σύνδεσμος']);
    exit;
}

if (!function_exists('curl_init')) {
    echo json_encode(['error' => 'cURL δεν είναι διαθέσιμο']);
    exit;
}

// Manually follow up to 5 redirects, validating every hop against the allowlist.
$maxRedirects = 5;
$currentUrl   = $url;
$finalUrl     = $url;
$curlError    = '';

for ($hop = 0; $hop <= $maxRedirects; $hop++) {
    $location = null;
    $ch = curl_init($currentUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; VolunteerOps/' . APP_VERSION . ')',
        CURLOPT_NOBODY         => false,
        CURLOPT_HEADER         => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$location): int {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
            return strlen($header);
        },
    ]);

    curl_exec($ch);
    $httpCode  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError !== '') {
        echo json_encode(['error' => 'Αποτυχία επεξεργασίας συνδέσμου: ' . $curlError]);
        exit;
    }

    if (in_array($httpCode, [301, 302, 303, 307, 308], true) && $location !== null) {
        if ($hop === $maxRedirects) {
            echo json_encode(['error' => 'Αποτυχία επεξεργασίας συνδέσμου: Υπερβολικός αριθμός ανακατευθύνσεων']);
            exit;
        }
        $nextUrl = resolveMapsRedirectUrl($currentUrl, $location);
        if ($nextUrl === null || !isAllowedMapsUrl($nextUrl)) {
            echo json_encode(['error' => 'Μη αποδεκτός σύνδεσμος']);
            exit;
        }
        $currentUrl = $nextUrl;
        $finalUrl   = $nextUrl;
        continue;
    }

    $finalUrl = $currentUrl;
    break;
}

if (empty($finalUrl)) {
    echo json_encode(['error' => 'Αποτυχία επεξεργασίας συνδέσμου: ' . $curlError]);
    exit;
}

// Extract coordinates from the resolved URL — !3d<lat>!4d<lng> takes priority
$lat = null;
$lng = null;

// Priority 1: exact pin (!3d!4d)
if (preg_match('/!3d(-?\d+\.?\d*)!4d(-?\d+\.?\d*)/', $finalUrl, $m)) {
    $lat = $m[1];
    $lng = $m[2];

// Priority 2: ?q=lat,lng
} elseif (preg_match('/[?&]q=(-?\d+\.\d+),(-?\d+\.\d+)/', $finalUrl, $m)) {
    $lat = $m[1];
    $lng = $m[2];

// Priority 3: ll=lat,lng
} elseif (preg_match('/[?&]ll=(-?\d+\.\d+),(-?\d+\.\d+)/', $finalUrl, $m)) {
    $lat = $m[1];
    $lng = $m[2];

// Priority 4 (fallback): @lat,lng — map view center
} elseif (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $finalUrl, $m)) {
    $lat = $m[1];
    $lng = $m[2];
}

if ($lat === null || $lng === null) {
    echo json_encode(['error' => 'Δεν βρέθηκαν συντεταγμένα στον σύνδεσμο. Χρησιμοποιήστε τον κανονικό σύνδεσμο από Google Maps.']);
    exit;
}

echo json_encode(['lat' => $lat, 'lng' => $lng]);
