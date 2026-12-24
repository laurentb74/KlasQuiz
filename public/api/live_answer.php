<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/live_quiz.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$payload = readJsonBody();
$sessionCode = sanitizeSessionCode((string) ($payload['session_code'] ?? ''));
$participantKey = trim((string) ($payload['participant_key'] ?? ''));
$questionId = (int) ($payload['question_id'] ?? 0);
$rawAnswer = $payload['answer'] ?? null;

if ($sessionCode === '' || $participantKey === '' || $questionId <= 0) {
    jsonResponse(['ok' => false, 'error' => 'Paramètres de réponse incomplets.'], 400);
}

$pdo = getDb();
$session = getLiveSessionByCode($pdo, $sessionCode);
if ($session === null) {
    jsonResponse(['ok' => false, 'error' => 'Séance introuvable.'], 404);
}

$result = submitLiveAnswer($pdo, $session, $participantKey, $questionId, $rawAnswer);
if (!$result['ok']) {
    $status = (int) ($result['status'] ?? 400);
    unset($result['status']);
    jsonResponse($result, $status);
}

jsonResponse($result);
