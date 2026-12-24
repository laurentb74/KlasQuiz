<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/live_quiz.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$payload = readJsonBody();
$sessionCode = sanitizeSessionCode((string) ($payload['session_code'] ?? ''));
$nickname = (string) ($payload['nickname'] ?? '');
$existingKey = isset($payload['participant_key']) ? (string) $payload['participant_key'] : null;

if ($sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Code de séance manquant.'], 400);
}

$pdo = getDb();
$session = getLiveSessionByCode($pdo, $sessionCode);
if ($session === null) {
    jsonResponse(['ok' => false, 'error' => 'Séance introuvable.'], 404);
}
if ((string) ($session['session_mode'] ?? 'exam') !== 'live') {
    jsonResponse(['ok' => false, 'error' => 'Ce code ne correspond pas à un quiz en direct.'], 400);
}

// Anti-spam par IP : max 120 connexions / 60 s
$ipBucket = 'live_join:ip:' . getClientIp();
$waitSec = checkRateLimit($pdo, $ipBucket, 120, 60, 60);
if ($waitSec > 0) {
    jsonResponse(['ok' => false, 'error' => "Trop de requêtes. Réessayez dans {$waitSec} seconde(s)."], 429);
}
recordRateLimitFailure($pdo, $ipBucket, 120, 60, 60);

// Plafond de 300 participants actifs (non retirés) par séance pour les nouveaux entrants
$isReconnect = false;
if ($existingKey !== null && trim($existingKey) !== '') {
    $rk = $pdo->prepare('SELECT 1 FROM live_participants WHERE session_id = :sid AND participant_key = :k LIMIT 1');
    $rk->execute([':sid' => (int) $session['id'], ':k' => trim($existingKey)]);
    $isReconnect = $rk->fetchColumn() !== false;
}
if (!$isReconnect) {
    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM live_participants WHERE session_id = :sid AND is_kicked = 0');
    $cntStmt->execute([':sid' => (int) $session['id']]);
    if ((int) ($cntStmt->fetchColumn() ?: 0) >= 300) {
        jsonResponse(['ok' => false, 'error' => 'Cette séance a atteint la limite maximale de 300 participants actifs.'], 429);
    }
}

$result = joinLiveSession($pdo, $session, $nickname, $existingKey);
if (!$result['ok']) {
    $status = !empty($result['kicked']) ? 403 : 400;
    jsonResponse($result, $status);
}

jsonResponse($result);
