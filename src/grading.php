<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';

/**
 * Moteur de suivi des sorties d'écran serveur, correction automatique/manuelle des 10 formats V2
 * et construction du feedback élève.
 */

/**
 * Indique si la question autorise la sortie d'écran (ex. ouvrir Excel, PDF, logiciel externe).
 */
function isQuestionFocusLossAllowed(PDO $pdo, ?int $questionId): bool
{
    if ($questionId === null || $questionId <= 0) {
        return false;
    }
    $stmt = $pdo->prepare('SELECT allow_focus_loss FROM questions WHERE id = :qid LIMIT 1');
    $stmt->execute([':qid' => $questionId]);
    return (int) ($stmt->fetchColumn() ?: 0) === 1;
}

/**
 * Calcule le ratio largeur / hauteur (W / H) d'une image de session avec cache statique.
 */
function getSessionImageAspectRatio(?string $sessionCode, ?string $imageFilename): ?float
{
    static $cache = [];

    if ($sessionCode === null || $sessionCode === '' || $imageFilename === null || $imageFilename === '') {
        return null;
    }
    $safeCode = basename(str_replace('\\', '/', $sessionCode));
    $safeFile = basename(str_replace('\\', '/', $imageFilename));
    if ($safeCode === '' || $safeCode === '.' || $safeCode === '..' || $safeFile === '' || $safeFile === '.' || $safeFile === '..') {
        return null;
    }
    $path = IMAGES_DIR . '/' . $safeCode . '/' . $safeFile;
    if (array_key_exists($path, $cache)) {
        return $cache[$path];
    }
    if (!is_file($path)) {
        $cache[$path] = null;
        return null;
    }
    $info = @getimagesize($path);
    if (!is_array($info)) {
        $cache[$path] = null;
        return null;
    }
    $w = (int) ($info[0] ?? 0);
    $h = (int) ($info[1] ?? 0);
    $ratio = ($w > 0 && $h > 0) ? ($w / $h) : null;
    $cache[$path] = $ratio;
    return $ratio;
}

/**
 * Clôture et qualifie d'éventuelles sorties d'onglet restées ouvertes (ex. rechargement F5 ou fermeture).
 */
function finalizeUnclosedLeaveEvents(
    PDO $pdo,
    int $attemptId,
    array $session,
    int $referenceServerMs,
    bool $manageTx = true,
    int $ignoreRecentMs = 0
): void {
    $inTx = false;
    if ($manageTx) {
        $pdo->exec('BEGIN IMMEDIATE');
        $inTx = true;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT id, question_id, server_ts_ms FROM focus_events
             WHERE attempt_id = :attempt_id AND phase = 'leave' AND duration_ms IS NULL
             ORDER BY id ASC"
        );
        $stmt->execute([':attempt_id' => $attemptId]);
        $openLeaves = $stmt->fetchAll();

        if (!$openLeaves) {
            if ($inTx) {
                $pdo->exec('COMMIT');
                $inTx = false;
            }
            return;
        }

        $graceMs = (int) ($session['grace_ms'] ?? 1000);
        $penaltyMode = (string) ($session['penalty_mode'] ?? 'question_zero');

        $update = $pdo->prepare(
            'UPDATE focus_events SET duration_ms = :duration_ms, is_flagged = :is_flagged WHERE id = :id'
        );

        foreach ($openLeaves as $leaf) {
            $elapsed = max(0, $referenceServerMs - (int) $leaf['server_ts_ms']);
            $leafQid = $leaf['question_id'] !== null ? (int) $leaf['question_id'] : null;
            $allowLeave = isQuestionFocusLossAllowed($pdo, $leafQid);
            $supersededBurst = ($graceMs === 0 && $ignoreRecentMs > 0 && $elapsed <= $ignoreRecentMs);
            $flagged = ($penaltyMode !== 'none' && !$allowLeave && !$supersededBurst && $elapsed >= $graceMs) ? 1 : 0;
            $update->execute([
                ':duration_ms' => $elapsed,
                ':is_flagged' => $flagged,
                ':id' => (int) $leaf['id'],
            ]);
        }

        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM focus_events WHERE attempt_id = :attempt_id AND is_flagged = 1'
        );
        $countStmt->execute([':attempt_id' => $attemptId]);
        $totalFlags = (int) $countStmt->fetchColumn();

        $updAttempt = $pdo->prepare('UPDATE attempts SET focus_loss_count = :cnt WHERE id = :id');
        $updAttempt->execute([
            ':cnt' => $totalFlags,
            ':id' => $attemptId,
        ]);

        if ($inTx) {
            $pdo->exec('COMMIT');
            $inTx = false;
        }
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

/**
 * Enregistre un événement de perte ou retour de focus envoyé par exam.js.
 *
 * @return array{recorded:bool,flagged:bool,total_flags:int}
 */
function recordFocusEvent(
    PDO $pdo,
    array $attempt,
    array $session,
    ?int $questionId,
    string $eventType,
    string $phase,
    ?int $clientTsMs,
    ?int $clientDurationMs
): array {
    $attemptId = (int) $attempt['id'];
    $nowServerMs = nowMs();
    $nowIso = nowIso();
    $graceMs = (int) ($session['grace_ms'] ?? 1000);
    $penaltyMode = (string) ($session['penalty_mode'] ?? 'question_zero');

    $allowedEvents = ['visibility_hidden', 'window_blur', 'visibility_visible', 'window_focus', 'pagehide'];
    if (!in_array($eventType, $allowedEvents, true)) {
        $eventType = $phase === 'leave' ? 'window_blur' : 'window_focus';
    }

    // Vérifier que la question appartient bien à la session de l'élève
    if ($questionId !== null) {
        $qCheck = $pdo->prepare('SELECT 1 FROM questions WHERE id = :qid AND session_id = :sid LIMIT 1');
        $qCheck->execute([':qid' => $questionId, ':sid' => (int) $session['id']]);
        if ($qCheck->fetchColumn() === false) {
            $questionId = null;
        }
    }

    $flaggedNow = false;

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        if ($phase === 'leave') {
            // Si grace_ms = 0, éviter un double flag lors d'un burst visibility_hidden + window_blur (< 50 ms)
            finalizeUnclosedLeaveEvents($pdo, $attemptId, $session, $nowServerMs, false, 50);

            $ins = $pdo->prepare(
                'INSERT INTO focus_events (attempt_id, question_id, event_type, phase, client_ts_ms, server_ts_ms, duration_ms, is_flagged, created_at)
                 VALUES (:attempt_id, :question_id, :event_type, :phase, :client_ts_ms, :server_ts_ms, NULL, 0, :created_at)'
            );
            $ins->execute([
                ':attempt_id' => $attemptId,
                ':question_id' => $questionId,
                ':event_type' => $eventType,
                ':phase' => 'leave',
                ':client_ts_ms' => $clientTsMs,
                ':server_ts_ms' => $nowServerMs,
                ':created_at' => $nowIso,
            ]);
        } else {
            $findLeave = $pdo->prepare(
                "SELECT id, question_id, client_ts_ms, server_ts_ms
                 FROM focus_events
                 WHERE attempt_id = :attempt_id AND phase = 'leave' AND duration_ms IS NULL
                 ORDER BY id DESC LIMIT 1"
            );
            $findLeave->execute([':attempt_id' => $attemptId]);
            $lastLeave = $findLeave->fetch();

            $durationMs = 0;
            if ($lastLeave !== false) {
                $serverDiff = max(0, $nowServerMs - (int) $lastLeave['server_ts_ms']);
                $clientDiff = null;
                if ($clientTsMs !== null && $lastLeave['client_ts_ms'] !== null) {
                    $clientDiff = max(0, $clientTsMs - (int) $lastLeave['client_ts_ms']);
                }
                // Empêcher le client de raccourcir la durée sous le temps réel mesuré côté serveur
                $candidateDuration = null;
                if ($clientDurationMs !== null && $clientDurationMs >= 0) {
                    $candidateDuration = $clientDurationMs;
                } elseif ($clientDiff !== null) {
                    $candidateDuration = $clientDiff;
                }
                if ($candidateDuration !== null) {
                    // Borner l'excédent client éventuel à +10 s par rapport au serveur pour éviter une inflation aberrante
                    $durationMs = max($serverDiff, min($candidateDuration, $serverDiff + 10000));
                } else {
                    $durationMs = $serverDiff;
                }

                $impactedQid = $lastLeave['question_id'] !== null ? (int) $lastLeave['question_id'] : $questionId;
                $allowLeave = isQuestionFocusLossAllowed($pdo, $impactedQid);
                $isFlagged = ($penaltyMode !== 'none' && !$allowLeave && $durationMs >= $graceMs) ? 1 : 0;
                $flaggedNow = ($isFlagged === 1);

                $upd = $pdo->prepare(
                    'UPDATE focus_events SET duration_ms = :duration_ms, is_flagged = :is_flagged WHERE id = :id'
                );
                $upd->execute([
                    ':duration_ms' => $durationMs,
                    ':is_flagged' => $isFlagged,
                    ':id' => (int) $lastLeave['id'],
                ]);

                if ($questionId === null && $lastLeave['question_id'] !== null) {
                    $questionId = (int) $lastLeave['question_id'];
                }
            }

            $insReturn = $pdo->prepare(
                'INSERT INTO focus_events (attempt_id, question_id, event_type, phase, client_ts_ms, server_ts_ms, duration_ms, is_flagged, created_at)
                 VALUES (:attempt_id, :question_id, :event_type, :phase, :client_ts_ms, :server_ts_ms, :duration_ms, 0, :created_at)'
            );
            $insReturn->execute([
                ':attempt_id' => $attemptId,
                ':question_id' => $questionId,
                ':event_type' => $eventType,
                ':phase' => 'return',
                ':client_ts_ms' => $clientTsMs,
                ':server_ts_ms' => $nowServerMs,
                ':duration_ms' => $durationMs,
                ':created_at' => $nowIso,
            ]);
        }

        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM focus_events WHERE attempt_id = :attempt_id AND is_flagged = 1'
        );
        $countStmt->execute([':attempt_id' => $attemptId]);
        $totalFlags = (int) $countStmt->fetchColumn();

        $updAttempt = $pdo->prepare(
            'UPDATE attempts SET focus_loss_count = :cnt WHERE id = :id'
        );
        $updAttempt->execute([
            ':cnt' => $totalFlags,
            ':id' => $attemptId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'recorded' => true,
            'flagged' => $flaggedNow,
            'total_flags' => $totalFlags,
        ];
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

/**
 * Formate lisiblement la réponse attendue pour l'affichage élève/formateur (feedback détaillé).
 */
function formatCorrectDisplay(array $questionRow): string
{
    $type = (string) ($questionRow['type'] ?? '');
    $options = json_decode((string) ($questionRow['options_json'] ?? '[]'), true);
    if (!is_array($options)) {
        $options = [];
    }
    $correct = json_decode((string) ($questionRow['correct_json'] ?? '{}'), true);

    switch ($type) {
        case 'single':
        case 'boolean':
            $idx = is_array($correct) ? (int) ($correct[0] ?? 0) : 0;
            return $idx > 0 ? (string) ($options[$idx - 1] ?? ('Choix ' . $idx)) : '';

        case 'multiple':
            if (!is_array($correct)) {
                return '';
            }
            $labels = [];
            foreach ($correct as $idx) {
                $i = (int) $idx;
                $labels[] = (string) ($options[$i - 1] ?? ('Choix ' . $i));
            }
            return implode(' | ', $labels);

        case 'text':
            if (is_array($correct) && isset($correct['raw']) && is_array($correct['raw'])) {
                return implode(' / ', array_map('strval', $correct['raw']));
            }
            return '';

        case 'numeric':
            if (!is_array($correct)) {
                return '';
            }
            $unit = trim((string) ($correct['unit'] ?? ''));
            $unitSuffix = $unit !== '' ? ' ' . $unit : '';
            if (($correct['min'] ?? null) !== null || ($correct['max'] ?? null) !== null) {
                $minStr = ($correct['min'] ?? null) !== null ? formatScore((float) $correct['min']) : '-∞';
                $maxStr = ($correct['max'] ?? null) !== null ? formatScore((float) $correct['max']) : '+∞';
                return "[{$minStr} ; {$maxStr}]{$unitSuffix}";
            }
            $val = (float) ($correct['value'] ?? 0);
            $tol = (float) ($correct['tolerance'] ?? 0);
            $tolType = (string) ($correct['tolerance_type'] ?? 'abs');
            $res = formatScore($val);
            if ($tol > 0) {
                $res .= ' (±' . formatScore($tol) . ($tolType === 'pct' ? ' %' : '') . ')';
            }
            return $res . $unitSuffix;

        case 'ordering':
            if (!is_array($correct)) {
                return '';
            }
            $labels = [];
            foreach ($correct as $idx) {
                $i = (int) $idx;
                $labels[] = (string) ($options[$i - 1] ?? ('#' . $i));
            }
            return implode(' → ', $labels);

        case 'matching':
            $left = is_array($options['left'] ?? null) ? $options['left'] : [];
            $right = is_array($options['right'] ?? null) ? $options['right'] : [];
            if (!is_array($correct)) {
                return '';
            }
            $parts = [];
            foreach ($correct as $lk => $rv) {
                $li = (int) $lk;
                $ri = (int) $rv;
                $lLbl = (string) ($left[$li - 1] ?? ('G' . $li));
                $rLbl = (string) ($right[$ri - 1] ?? ('D' . $ri));
                $parts[] = "{$lLbl} → {$rLbl}";
            }
            return implode(' | ', $parts);

        case 'fill_blanks':
            if (!is_array($correct)) {
                return '';
            }
            $parts = [];
            foreach ($correct as $idx => $blank) {
                $rawList = is_array($blank['raw'] ?? null) ? $blank['raw'] : [];
                $parts[] = '#' . ($idx + 1) . ' : ' . implode(' / ', array_map('strval', $rawList));
            }
            return implode(' | ', $parts);

        case 'open':
            $rubric = is_array($correct) ? trim((string) ($correct['rubric'] ?? '')) : '';
            return $rubric !== '' ? 'Correction manuelle — ' . $rubric : 'Correction manuelle';

        case 'hotspot':
            if (!is_array($correct)) {
                return '';
            }
            $zones = extractHotspotZones($correct);
            if (count($zones) === 0) {
                return '';
            }
            $descs = [];
            foreach ($zones as $z) {
                $descs[] = formatSingleHotspotZoneLabel($z);
            }
            if (count($descs) === 1) {
                return $descs[0];
            }
            return count($descs) . ' zones valides (OU) : ' . implode(' ; ', $descs);

        default:
            return '';
    }
}

/**
 * Formate lisiblement une zone unique de hotspot.
 */
function formatSingleHotspotZoneLabel(array $zone): string
{
    $shape = strtolower(trim((string) ($zone['shape'] ?? 'circle')));
    if ($shape === 'polygon') {
        $pts = is_array($zone['points'] ?? null) ? $zone['points'] : [];
        return 'Zone polygone libre (' . count($pts) . ' sommets)';
    }
    if ($shape === 'rect') {
        $x1 = (float) ($zone['x'] ?? 0);
        $y1 = (float) ($zone['y'] ?? 0);
        $w = (float) ($zone['width'] ?? 0);
        $h = (float) ($zone['height'] ?? 0);
        return 'Zone rectangle (X ' . formatScore($x1) . ' %–' . formatScore(min(100.0, $x1 + $w))
            . ' %, Y ' . formatScore($y1) . ' %–' . formatScore(min(100.0, $y1 + $h)) . ' %)';
    }
    $x = formatScore((float) ($zone['x'] ?? 0));
    $y = formatScore((float) ($zone['y'] ?? 0));
    $r = formatScore((float) ($zone['radius'] ?? 0));
    return "Zone ({$x} %, {$y} %, rayon {$r} %)";
}

/**
 * Teste si un clic (en %) se situe dans une zone hotspot unique (polygon, rect ou circle).
 * Pour les cercles, $imageAspectWH (largeur / hauteur) aligne la zone de test sur le rendu CSS
 * `width: (2*radius)%; aspect-ratio: 1/1`.
 */
function isPointInHotspotZone(float $sx, float $sy, array $zone, ?float $imageAspectWH = null): bool
{
    $shape = strtolower(trim((string) ($zone['shape'] ?? 'circle')));
    $tx = (float) ($zone['x'] ?? -999);
    $ty = (float) ($zone['y'] ?? -999);

    if ($shape === 'polygon') {
        $pts = is_array($zone['points'] ?? null) ? $zone['points'] : [];
        return isPointInPolygon($sx, $sy, $pts);
    }
    if ($shape === 'rect') {
        $tw = max(0.0, (float) ($zone['width'] ?? 0));
        $th = max(0.0, (float) ($zone['height'] ?? 0));
        return ($sx >= $tx - 1e-9 && $sx <= ($tx + $tw) + 1e-9 && $sy >= $ty - 1e-9 && $sy <= ($ty + $th) + 1e-9);
    }
    $radius = max(0.0, (float) ($zone['radius'] ?? 0));
    $aspect = ($imageAspectWH !== null && $imageAspectWH > 0.0)
        ? $imageAspectWH
        : ((isset($zone['aspect_ratio']) && is_numeric($zone['aspect_ratio']) && (float) $zone['aspect_ratio'] > 0.0)
            ? (float) $zone['aspect_ratio']
            : 1.0);
    $dx = $sx - $tx;
    $dy = ($sy - $ty) / $aspect;
    $dist = sqrt(($dx ** 2) + ($dy ** 2));
    return $dist <= $radius + 1e-9;
}

/**
 * Génère le rendu HTML visuel sécurisé d'une question Hotspot (image, zones valides + clic élève).
 *
 * @param array<int, array<string, mixed>> $zones
 * @param array{x?:mixed,y?:mixed}|null $studentClick
 */
function renderHotspotReviewHtml(string $imageUrl, array $zones, ?array $studentClick, bool $isCorrect): string
{
    if ($imageUrl === '') {
        return '';
    }

    $polygonsHtml = '';
    $overlaysHtml = '';
    foreach ($zones as $z) {
        if (!is_array($z)) {
            continue;
        }
        $shape = strtolower(trim((string) ($z['shape'] ?? 'circle')));
        if ($shape === 'polygon' && is_array($z['points'] ?? null) && count($z['points']) >= 3) {
            $pairs = [];
            foreach ($z['points'] as $pt) {
                if (is_array($pt) && isset($pt['x'], $pt['y']) && is_numeric($pt['x']) && is_numeric($pt['y'])) {
                    $pairs[] = round((float) $pt['x'], 2) . ',' . round((float) $pt['y'], 2);
                }
            }
            if (count($pairs) >= 3) {
                $polygonsHtml .= '<polygon class="hotspot-review-poly" points="' . e(implode(' ', $pairs)) . '"/>';
            }
        } elseif ($shape === 'rect') {
            $x = max(0.0, min(100.0, (float) ($z['x'] ?? 0)));
            $y = max(0.0, min(100.0, (float) ($z['y'] ?? 0)));
            $w = max(0.0, min(100.0, (float) ($z['width'] ?? 0)));
            $h = max(0.0, min(100.0, (float) ($z['height'] ?? 0)));
            $overlaysHtml .= '<div class="hotspot-review-rect" style="left:' . e($x) . '%; top:' . e($y) . '%; width:' . e($w) . '%; height:' . e($h) . '%;"></div>';
        } else {
            $x = max(0.0, min(100.0, (float) ($z['x'] ?? 0)));
            $y = max(0.0, min(100.0, (float) ($z['y'] ?? 0)));
            $r = max(0.0, min(100.0, (float) ($z['radius'] ?? 0)));
            $diam = round($r * 2.0, 2);
            $overlaysHtml .= '<div class="hotspot-review-circle" style="left:' . e($x) . '%; top:' . e($y) . '%; width:' . e($diam) . '%; aspect-ratio:1/1;"></div>';
        }
    }

    $svgHtml = $polygonsHtml !== ''
        ? '<svg class="hotspot-review-svg" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">' . $polygonsHtml . '</svg>'
        : '';

    $hasClick = is_array($studentClick)
        && isset($studentClick['x'], $studentClick['y'])
        && is_numeric($studentClick['x'])
        && is_numeric($studentClick['y'])
        && (float) $studentClick['x'] >= 0.0
        && (float) $studentClick['x'] <= 100.0
        && (float) $studentClick['y'] >= 0.0
        && (float) $studentClick['y'] <= 100.0;

    $pinHtml = '';
    $legendClickHtml = '';
    if ($hasClick) {
        $cx = round((float) $studentClick['x'], 2);
        $cy = round((float) $studentClick['y'], 2);
        $pinClass = $isCorrect ? 'is-ok' : 'is-ko';
        $pinTitle = 'Clic élève (' . formatScore(round($cx, 1)) . ' %, ' . formatScore(round($cy, 1)) . ' %)';
        $pinHtml = '<div class="hotspot-review-pin ' . $pinClass . '" style="left:' . e($cx) . '%; top:' . e($cy) . '%;" title="' . e($pinTitle) . '"></div>';
        $legendLabel = $isCorrect ? 'Clic élève (valide)' : 'Clic élève (hors zone)';
        $legendClickHtml = '<span class="hotspot-legend-item"><span class="hotspot-legend-swatch ' . $pinClass . '" aria-hidden="true"></span>' . e($legendLabel . ' : ' . formatScore(round($cx, 1)) . ' %, ' . formatScore(round($cy, 1)) . ' %') . '</span>';
    }

    $zoneLabel = count($zones) > 1 ? 'Zones attendues (OU)' : 'Zone attendue';
    $legendZoneHtml = '<span class="hotspot-legend-item"><span class="hotspot-legend-swatch is-zone" aria-hidden="true"></span>' . e($zoneLabel) . '</span>';

    return '<div class="hotspot-review-wrap">'
        . '<div class="hotspot-review-stage">'
        . '<img src="' . e($imageUrl) . '" alt="Image de la question zone cliquable" draggable="false">'
        . $svgHtml
        . $overlaysHtml
        . $pinHtml
        . '</div>'
        . '<div class="hotspot-review-legend">' . $legendZoneHtml . $legendClickHtml . '</div>'
        . '</div>';
}

/**
 * Teste si un point (en %) se trouve à l'intérieur ou sur le contour d'un polygone (ray-casting).
 *
 * @param array<int, mixed> $polygon
 */
function isPointInPolygon(float $px, float $py, array $polygon): bool
{
    $n = count($polygon);
    if ($n < 3) {
        return false;
    }

    $pts = [];
    foreach ($polygon as $p) {
        if (!is_array($p) || !isset($p['x'], $p['y']) || !is_numeric($p['x']) || !is_numeric($p['y'])) {
            return false;
        }
        $pts[] = [(float) $p['x'], (float) $p['y']];
    }

    $eps = 1e-6;
    $inside = false;

    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$xi, $yi] = $pts[$i];
        [$xj, $yj] = $pts[$j];

        // Vérification d'appartenance au segment [j, i] (bord / sommet inclus)
        $cross = ($px - $xj) * ($yi - $yj) - ($py - $yj) * ($xi - $xj);
        if (abs($cross) <= $eps) {
            if ($px >= min($xi, $xj) - $eps && $px <= max($xi, $xj) + $eps
                && $py >= min($yi, $yj) - $eps && $py <= max($yi, $yj) + $eps) {
                return true;
            }
        }

        $intersect = (($yi > $py) !== ($yj > $py))
            && ($px < ($xj - $xi) * ($py - $yi) / (($yj - $yi) ?: 1e-12) + $xi);
        if ($intersect) {
            $inside = !$inside;
        }
    }

    return $inside;
}

/**
 * Corrige une question individuelle et retourne :
 *   [scoreBeforeCheat, isCorrectRaw, needsManualGrading, answerJson, answerDisplay]
 *
 * @return array{score:float,is_correct_raw:int,needs_manual_grading:int,answer_json:string,answer_display:string}
 */
function gradeSingleQuestion(array $q, mixed $rawInput, ?float $imageAspectWH = null): array
{
    $qType = (string) $q['type'];
    $qPoints = (float) $q['points'];
    $options = json_decode((string) ($q['options_json'] ?? '[]'), true);
    if (!is_array($options)) {
        $options = [];
    }
    $correctData = json_decode((string) ($q['correct_json'] ?? '{}'), true);
    $configData = json_decode((string) ($q['config_json'] ?? '{}'), true);
    if (!is_array($configData)) {
        $configData = [];
    }
    $scoringMode = (string) ($configData['scoring_mode'] ?? 'all_or_nothing');

    $score = 0.0;
    $isCorrectRaw = 0;
    $needsManual = 0;
    $answerJson = 'null';
    $answerDisplay = 'Aucune réponse';

    switch ($qType) {
        case 'single':
        case 'boolean':
            $chosen = null;
            if ($rawInput !== null && $rawInput !== '' && is_scalar($rawInput)) {
                $str = trim((string) $rawInput);
                if ($qType === 'boolean' && $str === '0') {
                    $chosen = 2;
                } elseif (ctype_digit($str)) {
                    $idx = (int) $str;
                    if ($idx >= 1 && $idx <= count($options)) {
                        $chosen = $idx;
                    }
                } elseif ($qType === 'boolean') {
                    $norm = normalizeTextAnswer(is_bool($rawInput) ? ($rawInput ? 'true' : 'false') : $str);
                    if (in_array($norm, ['true', 'vrai', 'oui', 'yes'], true)) {
                        $chosen = 1;
                    } elseif (in_array($norm, ['false', 'faux', 'non', 'no', '0'], true)) {
                        $chosen = 2;
                    }
                }
            }
            if ($chosen !== null) {
                $answerJson = json_encode([$chosen], JSON_UNESCAPED_UNICODE);
                $answerDisplay = (string) ($options[$chosen - 1] ?? ('Choix ' . $chosen));
                $expected = is_array($correctData) ? (int) ($correctData[0] ?? -1) : -1;
                if ($chosen === $expected) {
                    $isCorrectRaw = 1;
                    $score = $qPoints;
                }
            } else {
                $answerJson = '[]';
            }
            break;

        case 'multiple':
            $chosenList = [];
            if (is_array($rawInput)) {
                foreach ($rawInput as $val) {
                    if (is_scalar($val)) {
                        $str = trim((string) $val);
                        if (ctype_digit($str)) {
                            $idx = (int) $str;
                            if ($idx >= 1 && $idx <= count($options)) {
                                $chosenList[] = $idx;
                            }
                        }
                    }
                }
            }
            $chosenList = array_values(array_unique($chosenList));
            sort($chosenList, SORT_NUMERIC);

            if (count($chosenList) > 0) {
                $answerJson = json_encode($chosenList, JSON_UNESCAPED_UNICODE);
                $labels = [];
                foreach ($chosenList as $idx) {
                    $labels[] = (string) ($options[$idx - 1] ?? ('Choix ' . $idx));
                }
                $answerDisplay = implode(' | ', $labels);

                $expectedList = is_array($correctData) ? array_values(array_unique(array_map('intval', $correctData))) : [];
                sort($expectedList, SORT_NUMERIC);

                if ($chosenList === $expectedList) {
                    $isCorrectRaw = 1;
                    $score = $qPoints;
                } elseif ($scoringMode === 'partial' && count($expectedList) > 0) {
                    $right = count(array_intersect($chosenList, $expectedList));
                    $wrong = count(array_diff($chosenList, $expectedList));
                    $ratio = max(0.0, ($right - 0.5 * $wrong) / count($expectedList));
                    $score = round(min(1.0, $ratio) * $qPoints, 2);
                } elseif ($scoringMode === 'negative' && count($expectedList) > 0) {
                    $right = count(array_intersect($chosenList, $expectedList));
                    $wrong = count(array_diff($chosenList, $expectedList));
                    $ratio = max(0.0, ($right - $wrong) / count($expectedList));
                    $score = round(min(1.0, $ratio) * $qPoints, 2);
                }
            } else {
                $answerJson = '[]';
            }
            break;

        case 'text':
            $textVal = is_scalar($rawInput) ? trim((string) $rawInput) : '';
            $answerJson = json_encode($textVal, JSON_UNESCAPED_UNICODE);
            $answerDisplay = $textVal !== '' ? $textVal : 'Aucune réponse';

            $normalizedStudent = normalizeTextAnswer($textVal);
            $expectedNormalized = is_array($correctData['normalized'] ?? null) ? $correctData['normalized'] : [];
            if ($normalizedStudent !== '' && in_array($normalizedStudent, $expectedNormalized, true)) {
                $isCorrectRaw = 1;
                $score = $qPoints;
            }
            break;

        case 'numeric':
            $baseCfg = $configData;
            if (is_array($correctData) && count($correctData) > 0) {
                $hasCorrectMinMax = (array_key_exists('min', $correctData) && $correctData['min'] !== null)
                    || (array_key_exists('max', $correctData) && $correctData['max'] !== null);
                $hasCorrectValue = array_key_exists('value', $correctData) && $correctData['value'] !== null;
                if ($hasCorrectValue && !$hasCorrectMinMax) {
                    unset($baseCfg['min'], $baseCfg['max']);
                } elseif ($hasCorrectMinMax && !$hasCorrectValue) {
                    unset($baseCfg['value']);
                }
                $spec = array_merge($baseCfg, $correctData);
            } else {
                $spec = $baseCfg;
            }
            $rawStr = is_scalar($rawInput) ? trim((string) $rawInput) : '';
            $answerJson = json_encode($rawStr, JSON_UNESCAPED_UNICODE);
            $unit = trim((string) ($spec['unit'] ?? ''));
            $answerDisplay = $rawStr !== '' ? ($rawStr . ($unit !== '' ? ' ' . $unit : '')) : 'Aucune réponse';

            if ($rawStr !== '') {
                $cleanNum = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $rawStr) ?? $rawStr;
                $cleanNum = str_replace(',', '.', $cleanNum);
                if (is_numeric($cleanNum)) {
                    $studentVal = (float) $cleanNum;
                    $minVal = isset($spec['min']) && $spec['min'] !== null ? (float) $spec['min'] : null;
                    $maxVal = isset($spec['max']) && $spec['max'] !== null ? (float) $spec['max'] : null;
                    $eps = 1e-9;

                    $ok = false;
                    if ($minVal !== null || $maxVal !== null) {
                        $aboveMin = ($minVal === null) || ($studentVal >= $minVal - $eps);
                        $belowMax = ($maxVal === null) || ($studentVal <= $maxVal + $eps);
                        $ok = $aboveMin && $belowMax;
                    } elseif (isset($spec['value']) && $spec['value'] !== null) {
                        $target = (float) $spec['value'];
                        $tol = max(0.0, (float) ($spec['tolerance'] ?? 0.0));
                        $tolType = (string) ($spec['tolerance_type'] ?? 'abs');
                        $allowedTol = ($tolType === 'pct') ? abs($target) * ($tol / 100.0) : $tol;
                        $ok = abs($studentVal - $target) <= ($allowedTol + $eps);
                    }

                    if ($ok) {
                        $isCorrectRaw = 1;
                        $score = $qPoints;
                    }
                }
            }
            break;

        case 'ordering':
            $n = count($options);
            $expected = is_array($correctData) ? array_map('intval', $correctData) : range(1, $n);
            $submittedOrder = [];
            $seenOrder = [];
            $hasInvalidOrder = false;
            if (is_array($rawInput)) {
                foreach ($rawInput as $val) {
                    if (is_scalar($val) && ctype_digit(trim((string) $val))) {
                        $idx = (int) trim((string) $val);
                        if ($idx >= 1 && $idx <= $n) {
                            if (isset($seenOrder[$idx])) {
                                $hasInvalidOrder = true;
                                continue;
                            }
                            $seenOrder[$idx] = true;
                            $submittedOrder[] = $idx;
                        } else {
                            $hasInvalidOrder = true;
                        }
                    } else {
                        $hasInvalidOrder = true;
                    }
                }
            }
            $isValidPermutation = (!$hasInvalidOrder && count($submittedOrder) === $n);
            if (count($submittedOrder) > 0) {
                $answerJson = json_encode($submittedOrder, JSON_UNESCAPED_UNICODE);
                $labels = [];
                foreach ($submittedOrder as $idx) {
                    $labels[] = (string) ($options[$idx - 1] ?? ('#' . $idx));
                }
                $answerDisplay = implode(' → ', $labels);

                if ($isValidPermutation && $submittedOrder === $expected) {
                    $isCorrectRaw = 1;
                    $score = $qPoints;
                } elseif ($isValidPermutation && $scoringMode === 'partial' && count($expected) > 0) {
                    $matches = 0;
                    foreach ($expected as $posIdx => $expVal) {
                        if (isset($submittedOrder[$posIdx]) && $submittedOrder[$posIdx] === $expVal) {
                            $matches++;
                        }
                    }
                    $score = round(($matches / count($expected)) * $qPoints, 2);
                }
            } else {
                $answerJson = '[]';
            }
            break;

        case 'matching':
            $left = is_array($options['left'] ?? null) ? $options['left'] : [];
            $right = is_array($options['right'] ?? null) ? $options['right'] : [];
            $expectedMap = is_array($correctData) ? $correctData : [];
            $totalPairs = count($expectedMap);
            $submittedMap = [];

            if (is_array($rawInput)) {
                foreach ($rawInput as $lk => $rv) {
                    if (!is_scalar($rv)) {
                        continue;
                    }
                    $lIdx = is_int($lk) ? $lk : (ctype_digit((string) $lk) ? (int) $lk : 0);
                    $rStr = trim((string) $rv);
                    $rIdx = ctype_digit($rStr) ? (int) $rStr : 0;
                    if ($lIdx >= 1 && $lIdx <= count($left) && $rIdx >= 1 && $rIdx <= count($right)) {
                        $submittedMap[(string) $lIdx] = $rIdx;
                    }
                }
            }

            if (count($submittedMap) > 0) {
                $answerJson = json_encode($submittedMap, JSON_UNESCAPED_UNICODE);
                $parts = [];
                foreach ($submittedMap as $lk => $rIdx) {
                    $li = (int) $lk;
                    $lLbl = (string) ($left[$li - 1] ?? ('G' . $li));
                    $rLbl = (string) ($right[$rIdx - 1] ?? ('D' . $rIdx));
                    $parts[] = "{$lLbl} → {$rLbl}";
                }
                $answerDisplay = implode(' | ', $parts);

                $rightCount = 0;
                $wrongCount = 0;
                foreach ($expectedMap as $lk => $expR) {
                    $key = (string) $lk;
                    if (!isset($submittedMap[$key])) {
                        continue;
                    }
                    if ((int) $submittedMap[$key] === (int) $expR) {
                        $rightCount++;
                    } else {
                        $wrongCount++;
                    }
                }

                if ($totalPairs > 0 && $rightCount === $totalPairs && $wrongCount === 0) {
                    $isCorrectRaw = 1;
                    $score = $qPoints;
                } elseif ($scoringMode === 'partial' && $totalPairs > 0) {
                    $score = round(($rightCount / $totalPairs) * $qPoints, 2);
                } elseif ($scoringMode === 'negative' && $totalPairs > 0) {
                    $ratio = max(0.0, ($rightCount - $wrongCount) / $totalPairs);
                    $score = round($ratio * $qPoints, 2);
                }
            } else {
                $answerJson = '{}';
            }
            break;

        case 'fill_blanks':
            $blanksExpected = is_array($correctData) ? array_values($correctData) : [];
            $totalBlanks = count($blanksExpected);
            $submittedList = [];
            if (is_array($rawInput)) {
                $slotCount = max($totalBlanks, 1);
                for ($slot = 0; $slot < $slotCount; $slot++) {
                    $val = $rawInput[$slot] ?? ($rawInput[(string) $slot] ?? '');
                    $submittedList[$slot] = is_scalar($val) ? trim((string) $val) : '';
                }
            } elseif (is_scalar($rawInput) && trim((string) $rawInput) !== '') {
                $submittedList = [0 => trim((string) $rawInput)];
                for ($slot = 1; $slot < $totalBlanks; $slot++) {
                    $submittedList[$slot] = '';
                }
            }

            $answerJson = json_encode($submittedList, JSON_UNESCAPED_UNICODE);
            $hasAny = false;
            $displayParts = [];
            foreach ($submittedList as $i => $val) {
                if ($val !== '') {
                    $hasAny = true;
                }
                $displayParts[] = '#' . ($i + 1) . ' : ' . ($val !== '' ? $val : '(vide)');
            }
            $answerDisplay = $hasAny ? implode(' | ', $displayParts) : 'Aucune réponse';

            if ($totalBlanks > 0 && $hasAny) {
                $rightCount = 0;
                $wrongCount = 0;
                foreach ($blanksExpected as $idx => $spec) {
                    $studRaw = $submittedList[$idx] ?? '';
                    $studNorm = normalizeTextAnswer($studRaw);
                    $acceptedNorms = is_array($spec['normalized'] ?? null) ? $spec['normalized'] : [];
                    if ($studNorm !== '' && in_array($studNorm, $acceptedNorms, true)) {
                        $rightCount++;
                    } elseif ($studNorm !== '') {
                        $wrongCount++;
                    }
                }

                if ($rightCount === $totalBlanks && $wrongCount === 0) {
                    $isCorrectRaw = 1;
                    $score = $qPoints;
                } elseif ($scoringMode === 'partial') {
                    $score = round(($rightCount / $totalBlanks) * $qPoints, 2);
                } elseif ($scoringMode === 'negative') {
                    $ratio = max(0.0, ($rightCount - $wrongCount) / $totalBlanks);
                    $score = round($ratio * $qPoints, 2);
                }
            }
            break;

        case 'open':
            $textVal = is_scalar($rawInput) ? trim((string) $rawInput) : '';
            $answerJson = json_encode($textVal, JSON_UNESCAPED_UNICODE);
            $answerDisplay = $textVal !== '' ? $textVal : 'Aucune réponse';
            $score = 0.0;
            $isCorrectRaw = 0;
            $needsManual = 1;
            break;

        case 'hotspot':
            if (is_array($correctData) && count($correctData) > 0) {
                $hasCorrectZones = array_key_exists('zones', $correctData);
                $hasCorrectFlat = array_key_exists('x', $correctData)
                    || array_key_exists('y', $correctData)
                    || array_key_exists('points', $correctData)
                    || array_key_exists('shape', $correctData);
                if ($hasCorrectZones) {
                    $spec = $correctData;
                } elseif ($hasCorrectFlat) {
                    $baseCfg = $configData;
                    unset($baseCfg['zones'], $baseCfg['points'], $baseCfg['x'], $baseCfg['y'], $baseCfg['width'], $baseCfg['height'], $baseCfg['radius'], $baseCfg['shape']);
                    $spec = array_merge($baseCfg, $correctData);
                } else {
                    $spec = array_merge($configData, $correctData);
                }
            } else {
                $spec = $configData;
            }
            $sx = null;
            $sy = null;
            if (is_array($rawInput) && isset($rawInput['x'], $rawInput['y']) && is_numeric($rawInput['x']) && is_numeric($rawInput['y'])) {
                $sx = (float) $rawInput['x'];
                $sy = (float) $rawInput['y'];
            }
            if ($sx !== null && $sy !== null && $sx >= 0 && $sx <= 100 && $sy >= 0 && $sy <= 100) {
                $answerJson = json_encode(['x' => round($sx, 4), 'y' => round($sy, 4)], JSON_UNESCAPED_UNICODE);
                $answerDisplay = 'Clic (' . formatScore(round($sx, 1)) . ' %, ' . formatScore(round($sy, 1)) . ' %)';
                $zones = extractHotspotZones($spec);
                foreach ($zones as $zone) {
                    if (isPointInHotspotZone($sx, $sy, $zone, $imageAspectWH)) {
                        $isCorrectRaw = 1;
                        $score = $qPoints;
                        break;
                    }
                }
            } else {
                $answerJson = 'null';
            }
            break;
    }

    $score = round(max(0.0, min($qPoints, $score)), 2);

    return [
        'score' => $score,
        'is_correct_raw' => $isCorrectRaw,
        'needs_manual_grading' => $needsManual,
        'answer_json' => $answerJson,
        'answer_display' => $answerDisplay,
    ];
}

/**
 * Calcule la durée effective (en secondes) en tenant compte d'un aménagement (ex. 33 % = +1/3 temps).
 */
function computeEffectiveTimeLimitSec(?int $baseSec, int $extraTimePct): ?int
{
    if ($baseSec === null || $baseSec <= 0) {
        return null;
    }
    if ($extraTimePct <= 0) {
        return $baseSec;
    }
    if ($extraTimePct === 33) {
        return $baseSec + (int) round($baseSec / 3.0);
    }
    return $baseSec + (int) round($baseSec * ($extraTimePct / 100.0));
}

/**
 * Corrige intégralement une copie côté serveur, applique les règles de sortie d'écran et verrouille la tentative.
 *
 * @param array<string|int, mixed> $submittedAnswers Map question_id => valeur soumise
 * @return array{
 *   already_submitted:bool,
 *   raw_score:float,
 *   raw_max_score:float,
 *   scaled_score:?float,
 *   target_scale:?float,
 *   focus_loss_count:int,
 *   passed:?int,
 *   needs_manual_grading:int
 * }
 */
function gradeAndSubmitAttempt(PDO $pdo, array $attempt, array $session, array $submittedAnswers): array
{
    $attemptId = (int) $attempt['id'];
    $sessionId = (int) $session['id'];
    $penaltyMode = (string) ($session['penalty_mode'] ?? 'question_zero');
    $targetScale = $session['target_scale'] !== null ? (float) $session['target_scale'] : null;
    $passThresholdPct = (float) ($session['pass_threshold_pct'] ?? 50.0);

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        $lockStmt = $pdo->prepare(
            'SELECT status, raw_score, raw_max_score, scaled_score, target_scale, focus_loss_count, passed, needs_manual_grading, extra_time_pct, question_order_json, started_at_ms
             FROM attempts WHERE id = :id'
        );
        $lockStmt->execute([':id' => $attemptId]);
        $freshAttempt = $lockStmt->fetch();

        if ($freshAttempt === false) {
            throw new RuntimeException('Tentative introuvable.');
        }

        if ($freshAttempt['status'] === 'submitted') {
            $pdo->exec('COMMIT');
            return [
                'already_submitted' => true,
                'raw_score' => (float) $freshAttempt['raw_score'],
                'raw_max_score' => (float) $freshAttempt['raw_max_score'],
                'scaled_score' => $freshAttempt['scaled_score'] !== null ? (float) $freshAttempt['scaled_score'] : null,
                'target_scale' => $freshAttempt['target_scale'] !== null ? (float) $freshAttempt['target_scale'] : null,
                'focus_loss_count' => (int) $freshAttempt['focus_loss_count'],
                'passed' => $freshAttempt['passed'] !== null ? (int) $freshAttempt['passed'] : null,
                'needs_manual_grading' => (int) $freshAttempt['needs_manual_grading'],
            ];
        }

        $nowServerMs = nowMs();
        $startedAtMs = (int) ($freshAttempt['started_at_ms'] ?? 0);
        $baseGlobalTimeLimitSec = isset($session['global_time_limit_sec']) && $session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0
            ? (int) $session['global_time_limit_sec']
            : null;
        $attemptExtraTimePct = max(0, min(100, (int) ($freshAttempt['extra_time_pct'] ?? 0)));
        $globalTimeLimitSec = computeEffectiveTimeLimitSec($baseGlobalTimeLimitSec, $attemptExtraTimePct);
        if ($globalTimeLimitSec !== null && $startedAtMs > 0) {
            $deadlineMs = $startedAtMs + (($globalTimeLimitSec + 60) * 1000);
            if ($nowServerMs > $deadlineMs) {
                throw new RuntimeException('Délai maximal de l\'épreuve dépassé. La copie ne peut plus être soumise.', 403);
            }
        } elseif ((int) ($session['is_active'] ?? 1) === 0 && $startedAtMs > 0) {
            if ($nowServerMs > $startedAtMs + (12 * 3600 * 1000)) {
                throw new RuntimeException('Cette session est clôturée et le délai de soumission a expiré.', 403);
            }
        }

        finalizeUnclosedLeaveEvents($pdo, $attemptId, $session, $nowServerMs, false);

        // Charger les questions de la session (respecter le sous-ensemble tiré au sort si défini)
        $qStmt = $pdo->prepare('SELECT * FROM questions WHERE session_id = :sid ORDER BY position ASC');
        $qStmt->execute([':sid' => $sessionId]);
        $allQuestions = $qStmt->fetchAll();

        $drawnIds = json_decode((string) ($freshAttempt['question_order_json'] ?? '[]'), true);
        if (is_array($drawnIds) && count($drawnIds) > 0) {
            $allowedSet = array_fill_keys(array_map('intval', $drawnIds), true);
            $questions = array_values(array_filter(
                $allQuestions,
                static fn($q) => isset($allowedSet[(int) $q['id']])
            ));
            if (count($questions) === 0) {
                $questions = $allQuestions;
            }
        } else {
            $questions = $allQuestions;
        }

        $fStmt = $pdo->prepare(
            'SELECT question_id, event_type, duration_ms, created_at
             FROM focus_events
             WHERE attempt_id = :attempt_id AND is_flagged = 1
             ORDER BY id ASC'
        );
        $fStmt->execute([':attempt_id' => $attemptId]);
        $flaggedRows = $fStmt->fetchAll();

        $flagsByQuestion = [];
        $totalFlaggedEvents = 0;
        foreach ($flaggedRows as $fRow) {
            $totalFlaggedEvents++;
            $qKey = $fRow['question_id'] !== null ? (int) $fRow['question_id'] : 0;
            $flagsByQuestion[$qKey][] = $fRow;
        }

        $pdo->prepare('DELETE FROM attempt_answers WHERE attempt_id = :aid')->execute([':aid' => $attemptId]);
        $insertAns = $pdo->prepare(
            'INSERT INTO attempt_answers (attempt_id, question_id, answer_json, answer_display, is_correct_raw, cheat_flagged, cheat_details, points_earned, points_max, manual_score, manual_comment, needs_manual_grading)
             VALUES (:attempt_id, :question_id, :answer_json, :answer_display, :is_correct_raw, :cheat_flagged, :cheat_details, :points_earned, :points_max, NULL, \'\', :needs_manual)'
        );

        $rawScore = 0.0;
        $rawMaxScore = 0.0;
        $attemptNeedsManual = 0;

        foreach ($questions as $q) {
            $qid = (int) $q['id'];
            $qPoints = (float) $q['points'];
            $rawInput = $submittedAnswers[(string) $qid] ?? ($submittedAnswers[$qid] ?? null);

            $aspectWH = ((string) ($q['type'] ?? '') === 'hotspot')
                ? getSessionImageAspectRatio((string) ($session['code'] ?? ''), $q['image_filename'] ?? null)
                : null;
            $graded = gradeSingleQuestion($q, $rawInput, $aspectWH);

            $qFlags = $flagsByQuestion[$qid] ?? [];
            $allowLeave = (int) ($q['allow_focus_loss'] ?? 0) === 1;
            $cheatFlagged = ($penaltyMode !== 'none' && !$allowLeave && count($qFlags) > 0) ? 1 : 0;

            $detailParts = [];
            foreach ($qFlags as $ev) {
                $durTxt = $ev['duration_ms'] !== null ? number_format(((int) $ev['duration_ms']) / 1000, 1, ',', '') . ' s' : 'non refermé';
                $timeOnly = substr((string) $ev['created_at'], 11, 8);
                $detailParts[] = "{$timeOnly} {$ev['event_type']} ({$durTxt})";
            }
            $cheatDetails = implode(' ; ', $detailParts);

            // Application de la règle de sortie d'écran
            $pointsEarned = $graded['score'];
            if ($cheatFlagged === 1 && $penaltyMode === 'question_zero') {
                $pointsEarned = 0.0;
            }

            if ($graded['needs_manual_grading'] === 1) {
                $attemptNeedsManual = 1;
            }

            $rawScore += $pointsEarned;
            $rawMaxScore += $qPoints;

            $insertAns->execute([
                ':attempt_id' => $attemptId,
                ':question_id' => $qid,
                ':answer_json' => $graded['answer_json'],
                ':answer_display' => $graded['answer_display'],
                ':is_correct_raw' => $graded['is_correct_raw'],
                ':cheat_flagged' => $cheatFlagged,
                ':cheat_details' => $cheatDetails,
                ':points_earned' => $pointsEarned,
                ':points_max' => $qPoints,
                ':needs_manual' => $graded['needs_manual_grading'],
            ]);
        }

        $rawScore = round($rawScore, 2);
        $rawMaxScore = round($rawMaxScore, 2);
        $scaledScore = ($targetScale !== null && $rawMaxScore > 0)
            ? round(($rawScore / $rawMaxScore) * $targetScale, 2)
            : null;
        $passed = $attemptNeedsManual === 1
            ? null
            : (($rawMaxScore > 0 && (($rawScore / $rawMaxScore) * 100.0) + 1e-9 >= $passThresholdPct) ? 1 : 0);

        $upd = $pdo->prepare(
            "UPDATE attempts
             SET status = 'submitted',
                 raw_score = :raw_score,
                 raw_max_score = :raw_max_score,
                 scaled_score = :scaled_score,
                 target_scale = :target_scale,
                 focus_loss_count = :focus_loss_count,
                 passed = :passed,
                 needs_manual_grading = :needs_manual,
                 submitted_at = :submitted_at
             WHERE id = :id"
        );
        $upd->execute([
            ':raw_score' => $rawScore,
            ':raw_max_score' => $rawMaxScore,
            ':scaled_score' => $scaledScore,
            ':target_scale' => $targetScale,
            ':focus_loss_count' => $totalFlaggedEvents,
            ':passed' => $passed,
            ':needs_manual' => $attemptNeedsManual,
            ':submitted_at' => nowIso(),
            ':id' => $attemptId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'already_submitted' => false,
            'raw_score' => $rawScore,
            'raw_max_score' => $rawMaxScore,
            'scaled_score' => $scaledScore,
            'target_scale' => $targetScale,
            'focus_loss_count' => $totalFlaggedEvents,
            'passed' => $passed,
            'needs_manual_grading' => $attemptNeedsManual,
        ];
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

/**
 * Enregistre des notes manuelles (questions 'open' ou ajustement formateur) et recalcule le total de la copie.
 *
 * @param array<int|string, array{score:float|int|string,comment?:string}> $grades Map question_id => {score, comment}
 * @return array{raw_score:float,raw_max_score:float,scaled_score:?float,passed:?int,needs_manual_grading:int}
 */
function saveManualGrades(PDO $pdo, int $attemptId, array $grades): array
{
    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        $aStmt = $pdo->prepare(
            'SELECT a.id, a.session_id, a.target_scale, s.pass_threshold_pct
             FROM attempts a
             INNER JOIN sessions s ON s.id = a.session_id
             WHERE a.id = :id LIMIT 1'
        );
        $aStmt->execute([':id' => $attemptId]);
        $attempt = $aStmt->fetch();
        if ($attempt === false) {
            throw new RuntimeException('Tentative introuvable.', 404);
        }

        $ansStmt = $pdo->prepare(
            'SELECT aa.id, aa.question_id, aa.points_max, aa.manual_score, aa.manual_comment,
                    aa.points_earned, aa.needs_manual_grading, q.type
             FROM attempt_answers aa
             INNER JOIN questions q ON q.id = aa.question_id
             WHERE aa.attempt_id = :aid'
        );
        $ansStmt->execute([':aid' => $attemptId]);
        $answersByQ = [];
        foreach ($ansStmt->fetchAll() as $row) {
            $answersByQ[(int) $row['question_id']] = $row;
        }

        $updAns = $pdo->prepare(
            'UPDATE attempt_answers
             SET manual_score = :manual_score,
                 manual_comment = :manual_comment,
                 points_earned = :points_earned,
                 is_correct_raw = :is_correct_raw,
                 needs_manual_grading = 0
             WHERE id = :id'
        );

        foreach ($grades as $qidKey => $entry) {
            $qid = (int) $qidKey;
            if (!isset($answersByQ[$qid]) || !is_array($entry)) {
                continue;
            }
            $row = $answersByQ[$qid];
            $maxPts = (float) $row['points_max'];
            $rawScoreInput = trim((string) ($entry['score'] ?? ''));

            // Sur une question ouverte encore en attente de notation, un champ vide conserve l'état « en attente »
            if (
                (string) ($row['type'] ?? '') === 'open'
                && (int) ($row['needs_manual_grading'] ?? 0) === 1
                && $row['manual_score'] === null
                && $rawScoreInput === ''
                && empty($entry['force'])
            ) {
                continue;
            }

            $rawScoreStr = str_replace(',', '.', $rawScoreInput !== '' ? $rawScoreInput : '0');
            if (!is_numeric($rawScoreStr)) {
                continue;
            }
            $clamped = round(max(0.0, min($maxPts, (float) $rawScoreStr)), 2);
            $comment = trim((string) ($entry['comment'] ?? ''));

            // Sur une question auto-corrigée non encore forcée, ignorer les lignes inchangées
            if (
                (string) ($row['type'] ?? '') !== 'open'
                && $row['manual_score'] === null
                && empty($entry['force'])
                && abs($clamped - (float) $row['points_earned']) < 0.001
                && $comment === trim((string) ($row['manual_comment'] ?? ''))
            ) {
                continue;
            }

            $isCorrect = ($maxPts > 0 && $clamped >= $maxPts - 0.001) ? 1 : 0;

            $updAns->execute([
                ':manual_score' => $clamped,
                ':manual_comment' => $comment,
                ':points_earned' => $clamped,
                ':is_correct_raw' => $isCorrect,
                ':id' => (int) $row['id'],
            ]);
        }

        // Recalculer les totaux de la tentative
        $sumStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(points_earned), 0) AS total_earned,
                    COALESCE(SUM(points_max), 0) AS total_max,
                    COALESCE(MAX(needs_manual_grading), 0) AS pending
             FROM attempt_answers
             WHERE attempt_id = :aid'
        );
        $sumStmt->execute([':aid' => $attemptId]);
        $totals = $sumStmt->fetch() ?: ['total_earned' => 0, 'total_max' => 0, 'pending' => 0];

        $rawScore = round((float) $totals['total_earned'], 2);
        $rawMaxScore = round((float) $totals['total_max'], 2);
        $pending = (int) $totals['pending'];
        $targetScale = $attempt['target_scale'] !== null ? (float) $attempt['target_scale'] : null;
        $scaledScore = ($targetScale !== null && $rawMaxScore > 0)
            ? round(($rawScore / $rawMaxScore) * $targetScale, 2)
            : null;
        $passThresholdPct = (float) ($attempt['pass_threshold_pct'] ?? 50.0);
        $passed = $pending === 1
            ? null
            : (($rawMaxScore > 0 && (($rawScore / $rawMaxScore) * 100.0) + 1e-9 >= $passThresholdPct) ? 1 : 0);

        $updAttempt = $pdo->prepare(
            'UPDATE attempts
             SET raw_score = :raw_score,
                 raw_max_score = :raw_max_score,
                 scaled_score = :scaled_score,
                 passed = :passed,
                 needs_manual_grading = :pending
             WHERE id = :id'
        );
        $updAttempt->execute([
            ':raw_score' => $rawScore,
            ':raw_max_score' => $rawMaxScore,
            ':scaled_score' => $scaledScore,
            ':passed' => $passed,
            ':pending' => $pending,
            ':id' => $attemptId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'raw_score' => $rawScore,
            'raw_max_score' => $rawMaxScore,
            'scaled_score' => $scaledScore,
            'passed' => $passed,
            'needs_manual_grading' => $pending,
        ];
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

/**
 * Rétablit la notation automatique d'une question précédemment ajustée manuellement
 * et recalcule les totaux de la tentative.
 *
 * @return array{raw_score:float,raw_max_score:float,scaled_score:?float,passed:?int,needs_manual_grading:int}
 */
function resetQuestionToAutoGrade(PDO $pdo, int $attemptId, int $questionId): array
{
    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        $aStmt = $pdo->prepare(
            'SELECT a.id, a.session_id, a.target_scale, s.code AS session_code, s.penalty_mode, s.pass_threshold_pct
             FROM attempts a
             INNER JOIN sessions s ON s.id = a.session_id
             WHERE a.id = :id LIMIT 1'
        );
        $aStmt->execute([':id' => $attemptId]);
        $attempt = $aStmt->fetch();
        if ($attempt === false) {
            throw new RuntimeException('Tentative introuvable.', 404);
        }

        $rowStmt = $pdo->prepare(
            'SELECT aa.id AS aa_id, aa.answer_json, aa.cheat_flagged,
                    q.id, q.type, q.points, q.options_json, q.correct_json, q.config_json, q.image_filename
             FROM attempt_answers aa
             INNER JOIN questions q ON q.id = aa.question_id
             WHERE aa.attempt_id = :aid AND aa.question_id = :qid
             LIMIT 1'
        );
        $rowStmt->execute([':aid' => $attemptId, ':qid' => $questionId]);
        $row = $rowStmt->fetch();
        if ($row === false) {
            throw new RuntimeException('Réponse introuvable pour cette question.', 404);
        }

        $decodedAns = json_decode((string) ($row['answer_json'] ?? 'null'), true);
        // gradeSingleQuestion attend un scalaire pour single/boolean alors que answer_json stocke [idx]
        if (in_array((string) $row['type'], ['single', 'boolean'], true) && is_array($decodedAns)) {
            $inputForGrading = $decodedAns[0] ?? null;
        } else {
            $inputForGrading = $decodedAns;
        }

        $aspectWH = ((string) ($row['type'] ?? '') === 'hotspot')
            ? getSessionImageAspectRatio((string) ($attempt['session_code'] ?? ''), $row['image_filename'] ?? null)
            : null;
        $graded = gradeSingleQuestion($row, $inputForGrading, $aspectWH);
        $penaltyMode = (string) ($attempt['penalty_mode'] ?? 'question_zero');
        $cheatFlagged = (int) ($row['cheat_flagged'] ?? 0);
        $pointsEarned = ($cheatFlagged === 1 && $penaltyMode === 'question_zero')
            ? 0.0
            : $graded['score'];

        $updAns = $pdo->prepare(
            'UPDATE attempt_answers
             SET manual_score = NULL,
                 manual_comment = \'\',
                 points_earned = :points_earned,
                 is_correct_raw = :is_correct_raw,
                 needs_manual_grading = :needs_manual
             WHERE id = :id'
        );
        $updAns->execute([
            ':points_earned' => $pointsEarned,
            ':is_correct_raw' => $graded['is_correct_raw'],
            ':needs_manual' => $graded['needs_manual_grading'],
            ':id' => (int) $row['aa_id'],
        ]);

        // Recalculer les totaux de la tentative
        $sumStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(points_earned), 0) AS total_earned,
                    COALESCE(SUM(points_max), 0) AS total_max,
                    COALESCE(MAX(needs_manual_grading), 0) AS pending
             FROM attempt_answers
             WHERE attempt_id = :aid'
        );
        $sumStmt->execute([':aid' => $attemptId]);
        $totals = $sumStmt->fetch() ?: ['total_earned' => 0, 'total_max' => 0, 'pending' => 0];

        $rawScore = round((float) $totals['total_earned'], 2);
        $rawMaxScore = round((float) $totals['total_max'], 2);
        $pending = (int) $totals['pending'];
        $targetScale = $attempt['target_scale'] !== null ? (float) $attempt['target_scale'] : null;
        $scaledScore = ($targetScale !== null && $rawMaxScore > 0)
            ? round(($rawScore / $rawMaxScore) * $targetScale, 2)
            : null;
        $passThresholdPct = (float) ($attempt['pass_threshold_pct'] ?? 50.0);
        $passed = $pending === 1
            ? null
            : (($rawMaxScore > 0 && ($rawScore / $rawMaxScore) * 100.0 >= $passThresholdPct) ? 1 : 0);

        $updAttempt = $pdo->prepare(
            'UPDATE attempts
             SET raw_score = :raw_score,
                 raw_max_score = :raw_max_score,
                 scaled_score = :scaled_score,
                 passed = :passed,
                 needs_manual_grading = :pending
             WHERE id = :id'
        );
        $updAttempt->execute([
            ':raw_score' => $rawScore,
            ':raw_max_score' => $rawMaxScore,
            ':scaled_score' => $scaledScore,
            ':passed' => $passed,
            ':pending' => $pending,
            ':id' => $attemptId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'raw_score' => $rawScore,
            'raw_max_score' => $rawMaxScore,
            'scaled_score' => $scaledScore,
            'passed' => $passed,
            'needs_manual_grading' => $pending,
        ];
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

/**
 * Construit le payload JSON de retour élève selon session.feedback_mode ('hidden' | 'score_only' | 'detailed').
 *
 * @return array<string, mixed>
 */
function buildStudentFeedbackPayload(PDO $pdo, array $attempt, array $session): array
{
    $mode = (string) ($session['feedback_mode'] ?? 'hidden');
    if (!in_array($mode, ['hidden', 'score_only', 'detailed'], true)) {
        $mode = 'hidden';
    }

    if ($mode === 'hidden') {
        return ['mode' => 'hidden'];
    }

    $rawScore = $attempt['raw_score'] !== null ? round((float) $attempt['raw_score'], 2) : 0.0;
    $rawMaxScore = $attempt['raw_max_score'] !== null ? round((float) $attempt['raw_max_score'], 2) : 0.0;
    $scaledScore = $attempt['scaled_score'] !== null ? round((float) $attempt['scaled_score'], 2) : null;
    $targetScale = $attempt['target_scale'] !== null ? (float) $attempt['target_scale'] : null;
    $pct = $rawMaxScore > 0 ? round(($rawScore / $rawMaxScore) * 100.0, 1) : 0.0;
    $passThresholdPct = (float) ($session['pass_threshold_pct'] ?? 50.0);
    $passed = $attempt['passed'] !== null ? (int) $attempt['passed'] : null;
    $needsManual = (int) ($attempt['needs_manual_grading'] ?? 0);

    $payload = [
        'mode' => $mode,
        'raw_score' => $rawScore,
        'raw_max_score' => $rawMaxScore,
        'scaled_score' => $scaledScore,
        'target_scale' => $targetScale,
        'pct' => $pct,
        'pass_threshold_pct' => $passThresholdPct,
        'passed' => $passed,
        'needs_manual_grading' => $needsManual,
    ];

    if ($mode === 'detailed') {
        $stmt = $pdo->prepare(
            'SELECT q.position, q.type, q.prompt, q.options_json, q.correct_json, q.explanation, q.image_filename,
                    aa.answer_json, aa.answer_display, aa.is_correct_raw, aa.cheat_flagged, aa.points_earned, aa.points_max,
                    aa.manual_score, aa.manual_comment, aa.needs_manual_grading
             FROM attempt_answers aa
             INNER JOIN questions q ON q.id = aa.question_id
             WHERE aa.attempt_id = :aid
             ORDER BY q.position ASC'
        );
        $stmt->execute([':aid' => (int) $attempt['id']]);
        $rows = $stmt->fetchAll();

        $sessionCode = (string) ($session['code'] ?? '');
        $items = [];
        foreach ($rows as $row) {
            $qType = (string) $row['type'];
            $item = [
                'position' => (int) $row['position'],
                'type' => $qType,
                'prompt' => (string) $row['prompt'],
                'answer_display' => (string) $row['answer_display'],
                'correct_display' => formatCorrectDisplay($row),
                'is_correct' => (int) $row['is_correct_raw'] === 1,
                'cheat_flagged' => (int) $row['cheat_flagged'] === 1,
                'points_earned' => round((float) $row['points_earned'], 2),
                'points_max' => round((float) $row['points_max'], 2),
                'explanation' => (string) ($row['explanation'] ?? ''),
                'manual_comment' => (string) ($row['manual_comment'] ?? ''),
                'needs_manual_grading' => (int) $row['needs_manual_grading'] === 1,
                'is_manually_adjusted' => ($row['manual_score'] !== null && $qType !== 'open'),
            ];

            if ($qType === 'hotspot' && !empty($row['image_filename']) && $sessionCode !== '') {
                $decodedCorrect = json_decode((string) ($row['correct_json'] ?? '{}'), true);
                $decodedAns = json_decode((string) ($row['answer_json'] ?? 'null'), true);
                $item['image_url'] = '/image.php?session=' . rawurlencode($sessionCode) . '&file=' . rawurlencode((string) $row['image_filename']);
                $item['hotspot_zones'] = is_array($decodedCorrect) ? extractHotspotZones($decodedCorrect) : [];
                $item['student_click'] = (is_array($decodedAns) && isset($decodedAns['x'], $decodedAns['y']) && is_numeric($decodedAns['x']) && is_numeric($decodedAns['y']))
                    ? ['x' => (float) $decodedAns['x'], 'y' => (float) $decodedAns['y']]
                    : null;
            }

            $items[] = $item;
        }
        $payload['items'] = $items;
    }

    return $payload;
}
