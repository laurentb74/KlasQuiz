<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/live_quiz.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
$participantKey = trim((string) ($_GET['key'] ?? ''));

if ($sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Paramètre session manquant.'], 400);
}

$pdo = getDb();
$session = getLiveSessionByCode($pdo, $sessionCode);
if ($session === null) {
    jsonResponse(['ok' => false, 'error' => 'Séance introuvable.'], 404);
}
if ((string) ($session['session_mode'] ?? 'exam') !== 'live') {
    jsonResponse(['ok' => false, 'error' => 'Ce code ne correspond pas à un quiz en direct.'], 400);
}

$state = buildStudentLiveState($pdo, $session, $participantKey);
jsonResponse($state);
