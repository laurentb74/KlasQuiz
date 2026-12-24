<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/db.php';
require_once dirname(__DIR__, 3) . '/src/auth.php';
require_once dirname(__DIR__, 3) . '/src/normalize.php';
require_once dirname(__DIR__, 3) . '/src/live_quiz.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$pdo = getDb();
$trainerId = currentTrainerId($pdo);
if ($trainerId === null) {
    jsonResponse(['ok' => false, 'error' => 'Authentification requise.'], 401);
}

$payload = readJsonBody();
$csrfToken = isset($payload['csrf_token']) ? (string) $payload['csrf_token'] : null;
if (!verifyCsrfToken($csrfToken)) {
    jsonResponse(['ok' => false, 'error' => 'Jeton CSRF invalide. Rechargez la page.'], 403);
}

$sessionCode = sanitizeSessionCode((string) ($payload['session_code'] ?? ''));
$command = strtolower(trim((string) ($payload['command'] ?? '')));
$participantId = isset($payload['participant_id']) && is_numeric($payload['participant_id'])
    ? (int) $payload['participant_id']
    : null;

if ($sessionCode === '' || $command === '') {
    jsonResponse(['ok' => false, 'error' => 'Paramètres de pilotage manquants.'], 400);
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
    $state = controlLiveSession($pdo, $session, $command, $participantId);
    jsonResponse($state);
} catch (RuntimeException $e) {
    $httpCode = in_array($e->getCode(), [400, 403, 404, 409], true) ? $e->getCode() : 400;
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], $httpCode);
}
