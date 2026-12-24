<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';
require_once dirname(__DIR__, 3) . '/src/db.php';
require_once dirname(__DIR__, 3) . '/src/normalize.php';
require_once dirname(__DIR__, 3) . '/src/auth.php';

$pdo = getDb();
$trainerId = currentTrainerId($pdo);
if ($trainerId === null) {
    jsonResponse(['ok' => false, 'error' => 'Authentification formateur requise.'], 401);
}

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
if ($sessionCode === '') {
    jsonResponse(['ok' => false, 'error' => 'Paramètre session manquant.'], 400);
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $httpCode = ($e->getCode() === 403 || $e->getCode() === 404) ? $e->getCode() : 403;
    jsonResponse(['ok' => false, 'error' => $e->getMessage()], $httpCode);
}

$sessionId = (int) $session['id'];

// Charger les questions de la session
$qStmt = $pdo->prepare(
    'SELECT id, position, type, prompt, points, time_limit_sec FROM questions WHERE session_id = :sid ORDER BY position ASC, id ASC'
);
$qStmt->execute([':sid' => $sessionId]);
$questions = $qStmt->fetchAll();
$defaultTotalQuestions = count($questions);
$hasQuestionTimer = false;
foreach ($questions as $qRow) {
    if ($qRow['time_limit_sec'] !== null && (int) $qRow['time_limit_sec'] > 0) {
        $hasQuestionTimer = true;
        break;
    }
}

// Charger les tentatives
$aStmt = $pdo->prepare(
    'SELECT id, last_name, first_name, status, question_order_json,
            current_question_index, answered_count,
            raw_score, raw_max_score, scaled_score, target_scale,
            passed, needs_manual_grading, extra_time_pct, focus_loss_count,
            last_heartbeat_at, started_at, submitted_at
     FROM attempts
     WHERE session_id = :sid
     ORDER BY CASE WHEN status = \'in_progress\' THEN 0 ELSE 1 END,
              last_name COLLATE NOCASE ASC, first_name COLLATE NOCASE ASC, id DESC'
);
$aStmt->execute([':sid' => $sessionId]);
$attemptRows = $aStmt->fetchAll();

$nowTs = time();
$onlineThresholdSec = 20;

$kpis = [
    'total' => 0,
    'in_progress' => 0,
    'submitted' => 0,
    'online' => 0,
    'passed_count' => 0,
    'failed_count' => 0,
    'avg_pct' => null,
    'cheat_flags' => 0,
    'pending_manual' => 0,
];

$pctSum = 0.0;
$pctCount = 0;
$attemptsOut = [];

foreach ($attemptRows as $a) {
    $kpis['total']++;
    $status = (string) $a['status'];
    $lastHb = $a['last_heartbeat_at'] !== null ? (string) $a['last_heartbeat_at'] : null;
    $isOnline = false;
    if ($status === 'in_progress') {
        $kpis['in_progress']++;
        if ($lastHb !== null && $lastHb !== '') {
            $hbTs = strtotime($lastHb);
            if ($hbTs !== false && ($nowTs - $hbTs) <= $onlineThresholdSec) {
                $isOnline = true;
                $kpis['online']++;
            }
        }
    } else {
        $kpis['submitted']++;
    }

    $order = json_decode((string) ($a['question_order_json'] ?? '[]'), true);
    $totalQ = (is_array($order) && count($order) > 0) ? count($order) : $defaultTotalQuestions;

    $rawScore = $a['raw_score'] !== null ? round((float) $a['raw_score'], 2) : null;
    $rawMax = $a['raw_max_score'] !== null ? round((float) $a['raw_max_score'], 2) : null;
    $scaledScore = $a['scaled_score'] !== null ? round((float) $a['scaled_score'], 2) : null;
    $targetScale = $a['target_scale'] !== null ? round((float) $a['target_scale'], 2) : null;
    $pct = ($status === 'submitted' && $rawScore !== null && $rawMax !== null && $rawMax > 0)
        ? round(($rawScore / $rawMax) * 100.0, 1)
        : null;

    $needsManual = (int) ($a['needs_manual_grading'] ?? 0);
    $passed = $a['passed'] !== null ? (int) $a['passed'] : null;

    if ($status === 'submitted') {
        if ($needsManual === 1) {
            $kpis['pending_manual']++;
        } else {
            if ($passed === 1) {
                $kpis['passed_count']++;
            } elseif ($passed === 0) {
                $kpis['failed_count']++;
            }
            if ($pct !== null) {
                $pctSum += $pct;
                $pctCount++;
            }
        }
    }

    $flags = (int) ($a['focus_loss_count'] ?? 0);
    $kpis['cheat_flags'] += $flags;

    $attemptsOut[] = [
        'id' => (int) $a['id'],
        'last_name' => (string) $a['last_name'],
        'first_name' => (string) $a['first_name'],
        'status' => $status,
        'online' => $isOnline,
        'current_question_index' => (int) ($a['current_question_index'] ?? 0),
        'answered_count' => (int) ($a['answered_count'] ?? 0),
        'total_questions' => $totalQ,
        'raw_score' => $rawScore,
        'raw_max_score' => $rawMax,
        'scaled_score' => $scaledScore,
        'target_scale' => $targetScale,
        'pct' => $pct,
        'passed' => $passed,
        'needs_manual_grading' => $needsManual,
        'extra_time_pct' => (int) ($a['extra_time_pct'] ?? 0),
        'focus_loss_count' => $flags,
        'last_heartbeat_at' => $lastHb,
        'started_at' => (string) $a['started_at'],
        'submitted_at' => $a['submitted_at'] !== null ? (string) $a['submitted_at'] : null,
    ];
}

if ($pctCount > 0) {
    $kpis['avg_pct'] = round($pctSum / $pctCount, 1);
}

// Analytics par question (sur les copies soumises + alertes sortie d'écran en direct)
$ansAggStmt = $pdo->prepare(
    "SELECT aa.question_id,
            COUNT(*) AS answered,
            SUM(CASE WHEN aa.is_correct_raw = 1 THEN 1 ELSE 0 END) AS correct_count,
            SUM(CASE WHEN aa.needs_manual_grading = 1 THEN 1 ELSE 0 END) AS pending_manual_count,
            AVG(aa.points_earned) AS avg_points
     FROM attempt_answers aa
     INNER JOIN attempts a ON a.id = aa.attempt_id
     WHERE a.session_id = :sid AND a.status = 'submitted'
     GROUP BY aa.question_id"
);
$ansAggStmt->execute([':sid' => $sessionId]);
$ansByQ = [];
foreach ($ansAggStmt->fetchAll() as $row) {
    $ansByQ[(int) $row['question_id']] = $row;
}

$cheatAggStmt = $pdo->prepare(
    'SELECT fe.question_id, COUNT(DISTINCT fe.attempt_id) AS cheat_count
     FROM focus_events fe
     INNER JOIN attempts a ON a.id = fe.attempt_id
     WHERE a.session_id = :sid AND fe.is_flagged = 1 AND fe.question_id IS NOT NULL
     GROUP BY fe.question_id'
);
$cheatAggStmt->execute([':sid' => $sessionId]);
$cheatByQ = [];
foreach ($cheatAggStmt->fetchAll() as $row) {
    $cheatByQ[(int) $row['question_id']] = (int) $row['cheat_count'];
}

$analyticsOut = [];
foreach ($questions as $q) {
    $qid = (int) $q['id'];
    $pts = (float) $q['points'];
    $agg = $ansByQ[$qid] ?? null;
    $answered = $agg !== null ? (int) $agg['answered'] : 0;
    $correctCount = $agg !== null ? (int) $agg['correct_count'] : 0;
    $pendingManualQ = $agg !== null ? (int) $agg['pending_manual_count'] : 0;
    $avgPoints = $agg !== null ? round((float) $agg['avg_points'], 2) : 0.0;
    $gradedCount = max(0, $answered - $pendingManualQ);
    $successRate = $gradedCount > 0 ? round(($correctCount / $gradedCount) * 100.0, 1) : null;

    $analyticsOut[] = [
        'id' => $qid,
        'position' => (int) $q['position'],
        'type' => (string) $q['type'],
        'prompt' => (string) $q['prompt'],
        'points' => round($pts, 2),
        'answered' => $answered,
        'correct_count' => $correctCount,
        'pending_manual_count' => $pendingManualQ,
        'success_rate_pct' => $successRate,
        'avg_points' => $avgPoints,
        'cheat_count' => $cheatByQ[$qid] ?? 0,
    ];
}

jsonResponse([
    'ok' => true,
    'server_time' => nowIso(),
    'session' => [
        'code' => (string) $session['code'],
        'title' => (string) $session['title'],
        'is_active' => (int) $session['is_active'] === 1,
        'pass_threshold_pct' => (float) ($session['pass_threshold_pct'] ?? 50.0),
        'target_scale' => $session['target_scale'] !== null ? (float) $session['target_scale'] : null,
        'global_time_limit_sec' => ($session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0) ? (int) $session['global_time_limit_sec'] : null,
        'has_time_limit' => (($session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0) || $hasQuestionTimer),
        'total_questions' => $defaultTotalQuestions,
    ],
    'kpis' => $kpis,
    'attempts' => $attemptsOut,
    'analytics' => $analyticsOut,
]);
