<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/db.php';
require_once dirname(__DIR__, 3) . '/src/normalize.php';
require_once dirname(__DIR__, 3) . '/src/auth.php';
require_once dirname(__DIR__, 3) . '/src/grading.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$pdo = getDb();
$trainerId = currentTrainerId($pdo);
if ($trainerId === null) {
    jsonResponse(['ok' => false, 'error' => 'Authentification formateur requise.'], 401);
}

$payload = readJsonBody();
if (!verifyCsrfToken(isset($payload['csrf_token']) ? (string) $payload['csrf_token'] : null)) {
    jsonResponse(['ok' => false, 'error' => 'Jeton de sécurité CSRF invalide. Rechargez la page.'], 403);
}

$sessionCode = sanitizeSessionCode((string) ($payload['session_code'] ?? ''));
$attemptId = isset($payload['attempt_id']) && is_numeric($payload['attempt_id']) ? (int) $payload['attempt_id'] : 0;
if ($sessionCode === '' || $attemptId <= 0) {
    jsonResponse(['ok' => false, 'error' => 'Paramètres session_code ou attempt_id invalides.'], 400);
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $httpCode = ($e->getCode() === 403 || $e->getCode() === 404) ? $e->getCode() : 403;
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], $httpCode);
}

$extraPct = 0;
if (array_key_exists('extra_time_pct', $payload) && is_numeric($payload['extra_time_pct'])) {
    $extraPct = max(0, min(100, (int) $payload['extra_time_pct']));
} else {
    $extraPct = !empty($payload['enabled']) ? 33 : 0;
}

$checkStmt = $pdo->prepare('SELECT id, status FROM attempts WHERE id = :aid AND session_id = :sid LIMIT 1');
$checkStmt->execute([':aid' => $attemptId, ':sid' => (int) $session['id']]);
$attemptRow = $checkStmt->fetch();
if ($attemptRow === false) {
    jsonResponse(['ok' => false, 'error' => 'Tentative élève introuvable dans cette session.'], 404);
}

$upd = $pdo->prepare('UPDATE attempts SET extra_time_pct = :pct WHERE id = :aid AND session_id = :sid');
$upd->execute([
    ':pct' => $extraPct,
    ':aid' => $attemptId,
    ':sid' => (int) $session['id'],
]);

$baseGlobalSec = isset($session['global_time_limit_sec']) && $session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0
    ? (int) $session['global_time_limit_sec']
    : null;

jsonResponse([
    'ok' => true,
    'attempt_id' => $attemptId,
    'extra_time_pct' => $extraPct,
    'base_global_time_limit_sec' => $baseGlobalSec,
    'effective_global_time_limit_sec' => computeEffectiveTimeLimitSec($baseGlobalSec, $extraPct),
]);
