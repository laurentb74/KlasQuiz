<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/grading.php';
require_once dirname(__DIR__, 2) . '/src/report_render.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
if ($sessionCode === '') {
    http_response_code(400);
    exit('Paramètre session manquant.');
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $httpCode = ($e->getCode() === 403 || $e->getCode() === 404) ? $e->getCode() : 403;
    http_response_code($httpCode);
    exit(e($e->getMessage()));
}

$sessionId = (int) $session['id'];
$allCopies = loadAllSubmittedAttemptsForReport($pdo, $sessionId);
if (count($allCopies) === 0) {
    header('Location: /trainer/report.php?session=' . rawurlencode($sessionCode) . '&all=1');
    exit;
}

if (!class_exists('ZipArchive')) {
    http_response_code(500);
    exit('Extension PHP ZipArchive indisponible.');
}

$cssPath = dirname(__DIR__) . '/assets/style.css';
$embeddedCss = is_file($cssPath) ? ((string) @file_get_contents($cssPath)) : '';

$brandLogoPath = getCustomBrandLogoPath();
$brandLogoDataUri = $brandLogoPath !== null ? buildFileDataUri($brandLogoPath) : null;

$imgDir = IMAGES_DIR . '/' . $sessionCode;
$imageDataCache = [];
$imageResolver = static function (string $filename) use ($imgDir, &$imageDataCache): ?string {
    $safe = basename(str_replace('\\', '/', $filename));
    if ($safe === '' || $safe === '.' || $safe === '..') {
        return null;
    }
    if (!array_key_exists($safe, $imageDataCache)) {
        $imageDataCache[$safe] = buildFileDataUri($imgDir . '/' . $safe);
    }
    return $imageDataCache[$safe];
};

$tmpZip = tempnam(sys_get_temp_dir(), 'copies_zip_');
if ($tmpZip === false) {
    http_response_code(500);
    exit('Impossible de créer le fichier temporaire.');
}
register_shutdown_function(static function () use ($tmpZip): void {
    if (is_file($tmpZip)) {
        @unlink($tmpZip);
    }
});

try {
    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('Impossible de créer l\'archive ZIP.');
    }

    // 1. Synthèse de classe autonome (00_synthese_classe.html)
    $classData = loadClassReportData($pdo, $sessionId);
    $classInner = renderClassReportInner(
        $session,
        $classData['class_attempts'],
        $classData['class_kpis'],
        $classData['question_analytics'],
        $brandLogoDataUri,
        false,
        $sessionCode
    );
    $zip->addFromString(
        '00_synthese_classe.html',
        buildStandaloneReportHtml('Synthèse de classe — ' . $session['code'], $classInner, $embeddedCss)
    );

    // 2. Une copie HTML 100 % autonome par élève
    $usedNames = [];
    $idx = 1;
    foreach ($allCopies as $entry) {
        $att = $entry['attempt'];
        $last = strtoupper(sanitizeReportFilenamePart((string) $att['last_name']));
        $first = ucfirst(strtolower(sanitizeReportFilenamePart((string) $att['first_name'])));
        $prefix = str_pad((string) $idx, 2, '0', STR_PAD_LEFT);
        $baseName = $prefix . '_' . $last . '_' . $first;
        $fileName = $baseName . '.html';
        $dup = 2;
        while (isset($usedNames[strtolower($fileName)])) {
            $fileName = $baseName . '_' . $dup . '.html';
            $dup++;
        }
        $usedNames[strtolower($fileName)] = true;

        $inner = renderIndividualAttemptReportInner(
            $session,
            $att,
            $entry['answers'],
            $entry['focus_events'],
            $imageResolver,
            $brandLogoDataUri
        );
        $docTitle = 'Copie ' . $att['last_name'] . ' ' . $att['first_name'] . ' — ' . $session['code'];
        $zip->addFromString($fileName, buildStandaloneReportHtml($docTitle, $inner, $embeddedCss));
        $idx++;
    }

    $zip->close();

    $downloadName = 'copies_' . $sessionCode . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . (string) filesize($tmpZip));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    readfile($tmpZip);
} finally {
    if (is_file($tmpZip)) {
        @unlink($tmpZip);
    }
}
exit;
