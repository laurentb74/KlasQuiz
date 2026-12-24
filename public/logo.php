<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$path = getCustomBrandLogoPath();
if ($path === null) {
    http_response_code(404);
    exit;
}

$baseReal = realpath(BRANDING_DIR);
$fileReal = realpath($path);
if (
    $baseReal === false ||
    $fileReal === false ||
    !str_starts_with($fileReal, $baseReal . DIRECTORY_SEPARATOR) ||
    !is_file($fileReal) ||
    !is_readable($fileReal)
) {
    http_response_code(404);
    exit;
}

$ext = strtolower(pathinfo($fileReal, PATHINFO_EXTENSION));
$mimeMap = [
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'gif' => 'image/gif',
];
if (!isset($mimeMap[$ext])) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $mimeMap[$ext]);
header('Content-Length: ' . (string) filesize($fileReal));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
readfile($fileReal);
exit;
