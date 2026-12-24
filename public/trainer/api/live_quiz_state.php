<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/db.php';
require_once dirname(__DIR__, 3) . '/src/auth.php';
require_once dirname(__DIR__, 3) . '/src/normalize.php';
require_once dirname(__DIR__, 3) . '/src/live_quiz.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$pdo = getDb();
$trainerId = currentTrainerId($pdo);
if ($trainerId === null) {
    jsonResponse(['ok' => false, 'error' => 'Authentification requise.'], 401);
}

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
if ($sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Paramètre session manquant.'], 400);
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $httpCode = in_array($e->getCode(), [403, 404], true) ? $e->getCode() : 403;
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], $httpCode);
}

if ((string) ($session['session_mode'] ?? 'exam') !== 'live') {
    jsonResponse(['ok' => false, 'error' => 'Cette session n\'est pas un quiz en direct.'], 400);
}

jsonResponse(buildTrainerLiveState($pdo, $session));
