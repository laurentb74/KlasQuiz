<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/normalize.php';
require_once dirname(__DIR__) . '/src/library.php';

$rawFile = (string) ($_GET['file'] ?? '');
$rawSession = (string) ($_GET['session'] ?? '');
$rawQuestionnaire = $_GET['questionnaire'] ?? null;

if ($rawFile === '') {
    http_response_code(400);
    exit('Paramètre file manquant.');
}

$safeFile = basename(str_replace('\\', '/', $rawFile));
if ($safeFile === '' || $safeFile === '.' || $safeFile === '..' || $safeFile !== $rawFile) {
    http_response_code(400);
    exit('Nom de fichier invalide.');
}

$ext = strtolower(pathinfo($safeFile, PATHINFO_EXTENSION));
if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
    http_response_code(403);
    exit('Type de fichier non autorisé.');
}

if ($rawQuestionnaire !== null && $rawQuestionnaire !== '') {
    // Mode bibliothèque : authentification formateur + propriété stricte requises
    if (!is_numeric($rawQuestionnaire) || (int) $rawQuestionnaire <= 0) {
        http_response_code(400);
        exit('Identifiant de questionnaire invalide.');
    }
    $questionnaireId = (int) $rawQuestionnaire;

    startAppSession();
    if (!isTrainerAuthenticated()) {
        http_response_code(403);
        exit('Authentification requise.');
    }

    $pdo = getDb();
    $trainerId = currentTrainerId($pdo);
    if ($trainerId === null) {
        http_response_code(403);
        exit('Authentification requise.');
    }

    $existsStmt = $pdo->prepare('SELECT trainer_id FROM questionnaires WHERE id = :id LIMIT 1');
    $existsStmt->execute([':id' => $questionnaireId]);
    $ownerId = $existsStmt->fetchColumn();
    if ($ownerId === false) {
        http_response_code(404);
        exit('Questionnaire introuvable.');
    }
    if ((int) $ownerId !== $trainerId) {
        http_response_code(403);
        exit('Accès refusé.');
    }

    $baseDir = getQuestionnaireFilesDir($questionnaireId);
    $cacheControl = 'private, no-store';
} else {
    // Mode session élève / formateur : vérifier que la session existe en base
    $sessionCode = sanitizeSessionCode($rawSession);
    if ($sessionCode === '') {
        http_response_code(400);
        exit('Paramètre session manquant.');
    }
    $pdo = getDb();
    $sStmt = $pdo->prepare('SELECT 1 FROM sessions WHERE code = :code LIMIT 1');
    $sStmt->execute([':code' => $sessionCode]);
    if ($sStmt->fetchColumn() === false) {
        http_response_code(404);
        exit('Session introuvable.');
    }
    $baseDir = FILES_DIR . '/' . $sessionCode;
    $cacheControl = 'private, max-age=3600';
}

$baseReal = realpath($baseDir);
$fullPath = $baseDir . '/' . $safeFile;
$fileReal = realpath($fullPath);

if (
    $baseReal === false ||
    $fileReal === false ||
    !str_starts_with($fileReal, $baseReal . DIRECTORY_SEPARATOR) ||
    !is_file($fileReal) ||
    !is_readable($fileReal)
) {
    http_response_code(404);
    exit('Fichier introuvable.');
}

$asciiFallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $safeFile) ?? 'fichier';
if ($asciiFallback === '') {
    $asciiFallback = 'fichier';
}

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $asciiFallback . '"; filename*=UTF-8\'\'' . rawurlencode($safeFile));
header('Content-Length: ' . (string) filesize($fileReal));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: ' . $cacheControl);
readfile($fileReal);
exit;
