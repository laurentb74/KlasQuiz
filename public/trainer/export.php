<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/grading.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
if ($sessionCode === '') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Paramètre session manquant.';
    exit;
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $httpCode = ($e->getCode() === 403 || $e->getCode() === 404) ? $e->getCode() : 403;
    http_response_code($httpCode);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage();
    exit;
}

/**
 * Protège les cellules texte contre l'injection de formules CSV dans Excel
 * tout en préservant les nombres négatifs légitimes (ex. "-5").
 */
function csvSafeCell(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (preg_match('/^[\t\r\n]/', $value) === 1) {
        return "'" . $value;
    }
    $trimmed = ltrim($value, " \t\r\n");
    if ($trimmed === '') {
        return $value;
    }
    if (preg_match('/^[=+@|]/', $trimmed) === 1) {
        return "'" . $value;
    }
    if (str_starts_with($trimmed, '-') && preg_match('/^-\d+(?:[.,]\d+)?$/', $trimmed) !== 1) {
        return "'" . $value;
    }
    return $value;
}

$qStmt = $pdo->prepare(
    "SELECT
        a.id AS attempt_id,
        a.last_name,
        a.first_name,
        a.status,
        a.raw_score,
        a.raw_max_score,
        a.scaled_score,
        a.target_scale,
        a.passed,
        a.needs_manual_grading AS attempt_pending_manual,
        a.extra_time_pct,
        a.focus_loss_count,
        a.question_order_json,
        a.started_at,
        a.submitted_at,
        q.id AS question_id,
        q.position AS question_position,
        q.type,
        q.prompt AS question_prompt,
        q.options_json,
        q.correct_json,
        q.points AS question_points,
        aa.id AS answer_row_id,
        aa.answer_display,
        aa.is_correct_raw,
        aa.cheat_flagged,
        aa.cheat_details,
        aa.points_earned,
        aa.points_max,
        aa.manual_comment,
        aa.needs_manual_grading AS answer_pending_manual,
        (SELECT COUNT(*) FROM focus_events fe
         WHERE fe.attempt_id = a.id AND fe.question_id = q.id AND fe.is_flagged = 1) AS live_cheat_count
     FROM attempts a
     INNER JOIN questions q ON q.session_id = a.session_id
     LEFT JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.question_id = q.id
     WHERE a.session_id = :sid
     ORDER BY a.last_name COLLATE NOCASE ASC, a.first_name COLLATE NOCASE ASC, a.id ASC, q.position ASC"
);
$qStmt->execute([':sid' => (int) $session['id']]);
$rows = $qStmt->fetchAll();

$safeFilename = 'bilan_' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $session['code']) . '_' . date('Ymd_His') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'w');
if ($out === false) {
    exit;
}

// BOM UTF-8 indispensable pour une ouverture directe sans problème d'accents dans Microsoft Excel
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, [
    'Code session',
    'Titre évaluation',
    'Nom',
    'Prénom',
    'Statut copie',
    'Note obtenue (brut)',
    'Barème total copie (brut)',
    'Pourcentage (%)',
    'Note ramenée (barème cible)',
    'Barème cible',
    'Résultat',
    'Aménagement',
    'Total pertes de focus (copie)',
    'N° Question',
    'Type question',
    'Intitulé de la question',
    'Réponse fournie par l\'élève',
    'Réponse attendue',
    'À corriger manuellement',
    'Commentaire correcteur',
    'Sortie d\'écran détectée (question)',
    'Détails sortie d\'écran',
    'Points marqués',
    'Barème question',
    'Date/heure de début',
    'Date/heure de soumission',
], ';', '"', '');

foreach ($rows as $r) {
    $isSubmitted = ($r['status'] === 'submitted');
    $rawScoreStr = $isSubmitted && $r['raw_score'] !== null ? formatScore((float) $r['raw_score']) : '';
    $rawMaxStr = $isSubmitted && $r['raw_max_score'] !== null ? formatScore((float) $r['raw_max_score']) : '';
    $pctStr = '';
    if ($isSubmitted && $r['raw_score'] !== null && $r['raw_max_score'] !== null && (float) $r['raw_max_score'] > 0) {
        $pctStr = formatScore(round(((float) $r['raw_score'] / (float) $r['raw_max_score']) * 100.0, 1));
    }
    $scaledStr = $isSubmitted && $r['scaled_score'] !== null ? formatScore((float) $r['scaled_score']) : '';
    $targetStr = $r['target_scale'] !== null ? formatScore((float) $r['target_scale']) : '';

    if (!$isSubmitted) {
        $resultLabel = 'En cours';
    } elseif ((int) ($r['attempt_pending_manual'] ?? 0) === 1) {
        $resultLabel = 'En attente';
    } elseif ((int) ($r['passed'] ?? 0) === 1) {
        $resultLabel = 'Acquis';
    } else {
        $resultLabel = 'Non acquis';
    }

    $isCheatFlagged = $r['answer_row_id'] !== null
        ? ((int) $r['cheat_flagged'] === 1)
        : ((int) $r['live_cheat_count'] > 0);
    $cheatFlagStr = $isCheatFlagged ? 'OUI' : 'NON';
    $pendingManualStr = ((int) ($r['answer_pending_manual'] ?? 0) === 1) ? 'OUI' : 'NON';
    $pointsEarnedStr = $isSubmitted && $r['points_earned'] !== null ? formatScore((float) $r['points_earned']) : '';
    $pointsMaxStr = $r['points_max'] !== null ? formatScore((float) $r['points_max']) : formatScore((float) $r['question_points']);
    $expectedDisplay = formatCorrectDisplay($r);

    $fallbackAnswer = 'Non soumise';
    if ($isSubmitted) {
        $drawnList = json_decode((string) ($r['question_order_json'] ?? '[]'), true);
        $qidInt = (int) ($r['question_id'] ?? 0);
        if (is_array($drawnList) && count($drawnList) > 0 && !in_array($qidInt, array_map('intval', $drawnList), true)) {
            $fallbackAnswer = 'Non tirée (tirage aléatoire)';
        } else {
            $fallbackAnswer = 'Aucune réponse';
        }
    }

    $extraTimePct = (int) ($r['extra_time_pct'] ?? 0);
    $extraTimeLabel = $extraTimePct === 33 ? '1/3 temps' : ($extraTimePct > 0 ? '+' . $extraTimePct . ' % temps' : 'Standard');

    fputcsv($out, [
        csvSafeCell((string) $session['code']),
        csvSafeCell((string) $session['title']),
        csvSafeCell((string) $r['last_name']),
        csvSafeCell((string) $r['first_name']),
        $isSubmitted ? 'Soumise' : 'En cours (non soumise)',
        $rawScoreStr,
        $rawMaxStr,
        $pctStr,
        $scaledStr,
        $targetStr,
        $resultLabel,
        $extraTimeLabel,
        (string) ((int) $r['focus_loss_count']),
        (string) ((int) $r['question_position']),
        csvSafeCell((string) $r['type']),
        csvSafeCell((string) $r['question_prompt']),
        csvSafeCell((string) ($r['answer_display'] ?? $fallbackAnswer)),
        csvSafeCell($expectedDisplay),
        $pendingManualStr,
        csvSafeCell((string) ($r['manual_comment'] ?? '')),
        $cheatFlagStr,
        csvSafeCell((string) ($r['cheat_details'] ?? '')),
        $pointsEarnedStr,
        $pointsMaxStr,
        (string) ($r['started_at'] ?? ''),
        (string) ($r['submitted_at'] ?? ''),
    ], ';', '"', '');
}

fclose($out);
exit;
