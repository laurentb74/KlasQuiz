<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/grading.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
}

$payload = readJsonBody();
$studentKey = trim((string) ($payload['student_key'] ?? ''));
$sessionCode = sanitizeSessionCode((string) ($payload['session_code'] ?? ''));
$currentQuestionIndexRaw = $payload['current_question_index'] ?? 0;
$answeredCountRaw = $payload['answered_count'] ?? 0;

if ($studentKey === '' || $sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Identifiants manquants.'], 400);
}

$currentQuestionIndex = is_numeric($currentQuestionIndexRaw) ? max(0, min(10000, (int) $currentQuestionIndexRaw)) : 0;
$answeredCount = is_numeric($answeredCountRaw) ? max(0, min(10000, (int) $answeredCountRaw)) : 0;

$pdo = getDb();

$stmt = $pdo->prepare(
    'SELECT a.id, a.status, a.extra_time_pct, s.global_time_limit_sec
     FROM attempts a
     INNER JOIN sessions s ON s.id = a.session_id
     WHERE a.student_key = :skey AND s.code = :scode
     LIMIT 1'
);
$stmt->execute([':skey' => $studentKey, ':scode' => $sessionCode]);
$row = $stmt->fetch();

if ($row === false) {
    jsonResponse(['ok' => false, 'error' => 'Tentative introuvable.'], 404);
}

if ($row['status'] !== 'in_progress') {
    jsonResponse(['ok' => true, 'ignored' => true]);
}

$upd = $pdo->prepare(
    'UPDATE attempts
     SET current_question_index = :qidx,
         answered_count = :acnt,
         last_heartbeat_at = :hb
     WHERE id = :id AND status = \'in_progress\''
);
$upd->execute([
    ':qidx' => $currentQuestionIndex,
    ':acnt' => $answeredCount,
    ':hb' => nowIso(),
    ':id' => (int) $row['id'],
]);

$extraPct = max(0, min(100, (int) ($row['extra_time_pct'] ?? 0)));
$baseGlobal = ($row['global_time_limit_sec'] !== null && (int) $row['global_time_limit_sec'] > 0)
    ? (int) $row['global_time_limit_sec']
    : null;

jsonResponse([
    'ok' => true,
    'extra_time_pct' => $extraPct,
    'base_global_time_limit_sec' => $baseGlobal,
    'effective_global_time_limit_sec' => computeEffectiveTimeLimitSec($baseGlobal, $extraPct),
    'server_now_ms' => nowMs(),
]);
