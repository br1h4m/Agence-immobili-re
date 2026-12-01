<?php
/**
 * admin/media.php - Proxy authentifié pour servir les pièces d'identité et signatures (accès admin uniquement)
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/admin_helpers.php';

$currentUser = require_admin($conn);

$rawFile = trim((string)($_GET['file'] ?? ''));
$rawFile = str_replace('\\', '/', $rawFile);
$rawFile = preg_replace('#^/?immolode-php/#i', '', $rawFile) ?? $rawFile;
$rawFile = ltrim($rawFile, '/');

if (!preg_match('#^uploads/(documents|signatures)/([a-zA-Z0-9._-]+)$#', $rawFile, $m)) {
    http_response_code(400);
    exit('Fichier invalide.');
}

$folder   = $m[1];
$filename = $m[2];

$baseDir = realpath(ROOT_PATH . '/uploads/' . $folder);
$target  = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $filename) : false;

if (!$baseDir || !$target || !is_file($target) || !str_starts_with($target, $baseDir . DIRECTORY_SEPARATOR)) {
    http_response_code(404);
    exit('Fichier introuvable.');
}

$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
$allowedExtMimes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
    'pdf'  => 'application/pdf',
];

if (!isset($allowedExtMimes[$ext])) {
    http_response_code(403);
    exit('Type de fichier non autorisé.');
}

$mime = $allowedExtMimes[$ext];
if (function_exists('finfo_open')) {
    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $detected = (string)@finfo_file($finfo, $target);
        @finfo_close($finfo);
        if ($ext === 'pdf') {
            if (!in_array($detected, ['application/pdf', 'application/x-pdf'], true)) {
                http_response_code(403);
                exit('Document PDF invalide.');
            }
        } elseif (!in_array($detected, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            http_response_code(403);
            exit('Image invalide.');
        }
        $mime = $detected;
    }
}

$disposition = ($ext === 'pdf') ? 'attachment' : 'inline';
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($target));
header('Content-Disposition: ' . $disposition . '; filename="' . basename($target) . '"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
header('Cache-Control: private, no-store, max-age=0');

readfile($target);
exit;
