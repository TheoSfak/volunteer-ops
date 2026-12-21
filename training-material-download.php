<?php
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$id = (int) get('id');
if (empty($id)) {
    setFlash('error', 'Μη έγκυρο ID υλικού.');
    redirect('training.php');
}

// Fetch material
$material = dbFetchOne("SELECT * FROM training_materials WHERE id = ?", [$id]);

if (!$material) {
    setFlash('error', 'Το υλικό δεν βρέθηκε.');
    redirect('training.php');
}

// Build file path — strip any directory traversal from DB value
$safeFile = basename($material['file_path']);
$filePath = TRAINING_UPLOAD_PATH . $safeFile;

if (!file_exists($filePath)) {
    setFlash('error', 'Το αρχείο δεν βρέθηκε στον διακομιστή.');
    redirect('training.php');
}

// Track material view
trackMaterialView(getCurrentUserId(), $material['category_id'], $id);

// Sanitize filename for header injection prevention
$safeFilename = preg_replace('/[^\w\s\-.]/', '', $material['title']);
$safeFilename = preg_replace('/\s+/', '_', trim($safeFilename));

// Trust the actual file contents rather than the MIME value stored in the DB.
$finfo = new finfo(FILEINFO_MIME_TYPE);
$contentType = $finfo->file($filePath) ?: 'application/octet-stream';
$allowedTypes = [
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'image/jpeg',
    'image/png',
    'video/mp4'
];
if (!in_array($contentType, $allowedTypes, true)) {
    $contentType = 'application/octet-stream';
}
$ext = strtolower(pathinfo($safeFile, PATHINFO_EXTENSION)) ?: 'pdf';

// Serve a clean binary response. Even one buffered whitespace/BOM byte before a
// JPEG can make the browser display it as a broken image.
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: ' . $contentType);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . $safeFilename . '.' . $ext . '"');
header('Content-Length: ' . filesize($filePath));
header('Cache-Control: public, max-age=3600');

readfile($filePath);
exit;
