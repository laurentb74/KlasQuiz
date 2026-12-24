<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/grading.php';

/**
 * Moteur de Quiz en direct (mode entraînement / animation au tableau).
 * - Aucun suivi de sortie d'écran.
 * - Zéro fuite des réponses attendues, explications ou cibles avant live_state === 'reveal'.
 * - Réutilise gradeSingleQuestion() et formatCorrectDisplay() pour les 10 formats V2.
 */

const LIVE_ONLINE_WINDOW_SEC = 15;

/**
 * Charge une session en base par son code normalisé.
 */
function getLiveSessionByCode(PDO $pdo, string $code): ?array
{
    $clean = sanitizeSessionCode($code);
    if ($clean === '') {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $clean]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Recharge une session fraîche par son identifiant.
 */
function refreshLiveSession(PDO $pdo, int $sessionId): array
{
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $sessionId]);
    $row = $stmt->fetch();
    if ($row === false) {
        throw new RuntimeException('Session introuvable.', 404);
    }
    return $row;
}

/**
 * Retourne toutes les questions d'une session live ordonnées par position.
 *
 * @return array<int, array<string, mixed>>
 */
function getLiveSessionQuestions(PDO $pdo, int $sessionId): array
{
    $stmt = $pdo->prepare('SELECT * FROM questions WHERE session_id = :sid ORDER BY position ASC, id ASC');
    $stmt->execute([':sid' => $sessionId]);
    return $stmt->fetchAll();
}

/**
 * Calcule l'horodatage limite (ms) d'une question live selon live_question_timer_sec :
 *   - null ou 0 : libre (pilotage manuel)
 *   - -1        : chrono propre de la question si défini, sinon libre
 *   - > 0       : durée fixe en secondes
 */
function resolveLiveQuestionDeadlineMs(array $session, array $questionRow, int $openedAtMs): ?int
{
    $setting = $session['live_question_timer_sec'] ?? null;
    if ($setting === null || (int) $setting === 0) {
        return null;
    }
    $sec = (int) $setting;
    if ($sec === -1) {
        $qLimit = $questionRow['time_limit_sec'] ?? null;
        if ($qLimit !== null && (int) $qLimit > 0) {
            return $openedAtMs + ((int) $qLimit * 1000);
        }
        return null;
    }
    if ($sec > 0) {
        return $openedAtMs + ($sec * 1000);
    }
    return null;
}

/**
 * Passe automatiquement une question expirée en état 'reveal' de façon atomique.
 */
function syncLiveTimerExpiration(PDO $pdo, array $session): array
{
    if (($session['live_state'] ?? 'lobby') !== 'question') {
        return $session;
    }
    $deadline = $session['live_question_deadline_ms'] ?? null;
    if ($deadline === null) {
        return $session;
    }
    if (nowMs() >= (int) $deadline) {
        $upd = $pdo->prepare(
            "UPDATE sessions
             SET live_state = 'reveal', live_question_deadline_ms = NULL
             WHERE id = :id AND live_state = 'question'"
        );
        $upd->execute([':id' => (int) $session['id']]);
        return refreshLiveSession($pdo, (int) $session['id']);
    }
    return $session;
}

/**
 * Prépare la représentation publique sécurisée d'une question live
 * (sans correct_json, explanation, ni paramètres sensibles).
 *
 * @return array<string, mixed>
 */
function buildPublicLiveQuestion(array $session, array $questionRow): array
{
    $code = (string) ($session['code'] ?? '');
    $type = (string) ($questionRow['type'] ?? 'single');

    $options = json_decode((string) ($questionRow['options_json'] ?? '[]'), true);
    if (!is_array($options)) {
        $options = [];
    }
    if ($type === 'boolean' && count($options) < 2) {
        $options = ['Vrai', 'Faux'];
    }

    $rawCfg = json_decode((string) ($questionRow['config_json'] ?? '{}'), true);
    if (!is_array($rawCfg)) {
        $rawCfg = [];
    }
    $safeConfig = [];
    if ($type === 'numeric') {
        $safeConfig['unit'] = (string) ($rawCfg['unit'] ?? '');
    } elseif ($type === 'open') {
        $maxChars = isset($rawCfg['max_chars']) ? (int) $rawCfg['max_chars'] : 2000;
        $safeConfig['max_chars'] = max(100, min($maxChars, 20000));
    }

    $img = isset($questionRow['image_filename']) && $questionRow['image_filename'] !== null
        ? (string) $questionRow['image_filename']
        : '';
    $att = isset($questionRow['attachment_filename']) && $questionRow['attachment_filename'] !== null
        ? (string) $questionRow['attachment_filename']
        : '';

    return [
        'id' => (int) $questionRow['id'],
        'position' => (int) $questionRow['position'],
        'type' => $type,
        'prompt' => (string) ($questionRow['prompt'] ?? ''),
        'options' => $options,
        'config' => (object) $safeConfig,
        'points' => (float) ($questionRow['points'] ?? 1.0),
        'image_url' => $img !== ''
            ? '/image.php?session=' . rawurlencode($code) . '&file=' . rawurlencode($img)
            : '',
        'attachment_url' => $att !== ''
            ? '/download.php?session=' . rawurlencode($code) . '&file=' . rawurlencode($att)
            : '',
        'attachment_name' => $att,
    ];
}

/**
 * Inscrit un participant (ou reconnecte une clé existante valide) sur un quiz en direct.
 *
 * @return array{ok:bool,error?:string,kicked?:bool,participant_key?:string,nickname?:string,participant_id?:int}
 */
function joinLiveSession(PDO $pdo, array $session, string $nickname, ?string $existingKey = null): array
{
    if ((string) ($session['session_mode'] ?? 'exam') !== 'live') {
        return ['ok' => false, 'error' => 'Ce code ne correspond pas à un quiz en direct.'];
    }

    $session = syncLiveTimerExpiration($pdo, $session);
    $sessionId = (int) $session['id'];
    $cleanKey = trim((string) ($existingKey ?? ''));

    // Reconnexion si une clé existante est fournie
    if ($cleanKey !== '') {
        $kStmt = $pdo->prepare(
            'SELECT id, participant_key, nickname, is_kicked
             FROM live_participants
             WHERE participant_key = :k AND session_id = :sid
             LIMIT 1'
        );
        $kStmt->execute([':k' => $cleanKey, ':sid' => $sessionId]);
        $existing = $kStmt->fetch();
        if ($existing !== false) {
            if ((int) $existing['is_kicked'] === 1) {
                return [
                    'ok' => false,
                    'kicked' => true,
                    'error' => 'Ce pseudonyme a été retiré de la séance. Choisissez un autre pseudonyme pour revenir.',
                ];
            }
            $upd = $pdo->prepare('UPDATE live_participants SET last_seen_at = :now WHERE id = :id');
            $upd->execute([':now' => nowIso(), ':id' => (int) $existing['id']]);
            return [
                'ok' => true,
                'participant_key' => (string) $existing['participant_key'],
                'nickname' => (string) $existing['nickname'],
                'participant_id' => (int) $existing['id'],
            ];
        }
    }

    if ((int) ($session['is_active'] ?? 0) !== 1) {
        return ['ok' => false, 'error' => 'Cette séance de quiz en direct est clôturée.'];
    }
    if ((string) ($session['live_state'] ?? 'lobby') === 'finished') {
        return ['ok' => false, 'error' => 'Ce quiz en direct est déjà terminé.'];
    }

    $cleanNick = preg_replace('/\s+/u', ' ', trim($nickname)) ?? trim($nickname);
    $len = mb_strlen($cleanNick, 'UTF-8');
    if ($len < 2 || $len > 30) {
        return ['ok' => false, 'error' => 'Veuillez choisir un pseudonyme entre 2 et 30 caractères.'];
    }

    $nickNorm = normalizeTextAnswer($cleanNick);
    if ($nickNorm === '') {
        return ['ok' => false, 'error' => 'Pseudonyme invalide.'];
    }

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        $dupStmt = $pdo->prepare(
            'SELECT id, is_kicked FROM live_participants WHERE session_id = :sid AND nickname_norm = :norm LIMIT 1'
        );
        $dupStmt->execute([':sid' => $sessionId, ':norm' => $nickNorm]);
        $dupRow = $dupStmt->fetch();
        if ($dupRow !== false) {
            $pdo->exec('ROLLBACK');
            $inTx = false;
            if ((int) $dupRow['is_kicked'] === 1) {
                return ['ok' => false, 'error' => 'Ce pseudonyme n\'est plus disponible. Veuillez en choisir un autre.'];
            }
            return ['ok' => false, 'error' => 'Ce pseudonyme est déjà utilisé dans cette séance. Ajoutez une initiale ou un chiffre.'];
        }

        $newKey = bin2hex(random_bytes(16));
        $now = nowIso();
        $ins = $pdo->prepare(
            'INSERT INTO live_participants (session_id, participant_key, nickname, nickname_norm, total_points, correct_count, answered_count, current_streak, is_kicked, last_seen_at, joined_at)
             VALUES (:sid, :pkey, :nick, :norm, 0, 0, 0, 0, 0, :now, :joined)'
        );
        $ins->execute([
            ':sid' => $sessionId,
            ':pkey' => $newKey,
            ':nick' => $cleanNick,
            ':norm' => $nickNorm,
            ':now' => $now,
            ':joined' => $now,
        ]);
        $newPid = (int) $pdo->lastInsertId();
        $pdo->exec('COMMIT');
        $inTx = false;

        return [
            'ok' => true,
            'participant_key' => $newKey,
            'nickname' => $cleanNick,
            'participant_id' => $newPid,
        ];
    } catch (PDOException $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'Ce pseudonyme est déjà utilisé dans cette séance. Ajoutez une initiale ou un chiffre.'];
        }
        throw $e;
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
 * Enregistre et corrige côté serveur la réponse d'un participant sur la question ouverte.
 * Ne renvoie JAMAIS is_correct ni la réponse attendue tant que live_state !== 'reveal'.
 *
 * @return array{ok:bool,error?:string,status?:int,kicked?:bool,answer_display?:string}
 */
function submitLiveAnswer(
    PDO $pdo,
    array $session,
    string $participantKey,
    int $questionId,
    mixed $rawAnswer
): array {
    if ((string) ($session['session_mode'] ?? 'exam') !== 'live') {
        return ['ok' => false, 'status' => 400, 'error' => 'Session invalide pour le mode quiz en direct.'];
    }

    $session = syncLiveTimerExpiration($pdo, $session);
    $sessionId = (int) $session['id'];

    if ((string) ($session['live_state'] ?? 'lobby') !== 'question') {
        return ['ok' => false, 'status' => 409, 'error' => 'Les réponses pour cette question sont fermées.'];
    }

    $questions = getLiveSessionQuestions($pdo, $sessionId);
    $qIndex = (int) ($session['live_question_index'] ?? 0);
    $currentQ = $questions[$qIndex] ?? null;
    if ($currentQ === null || (int) $currentQ['id'] !== $questionId) {
        return ['ok' => false, 'status' => 409, 'error' => 'Cette question n\'est plus active.'];
    }

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        // Re-vérifier sous verrou que l'état est toujours 'question' et la question toujours courante
        $sCheck = $pdo->prepare('SELECT live_state, live_question_index, live_question_opened_at_ms, live_question_deadline_ms, live_gamified FROM sessions WHERE id = :id LIMIT 1');
        $sCheck->execute([':id' => $sessionId]);
        $freshS = $sCheck->fetch();
        if ($freshS === false || (string) $freshS['live_state'] !== 'question' || (int) $freshS['live_question_index'] !== $qIndex) {
            $pdo->exec('ROLLBACK');
            return ['ok' => false, 'status' => 409, 'error' => 'Les réponses pour cette question sont fermées.'];
        }

        $nowServerMs = nowMs();
        if ($freshS['live_question_deadline_ms'] !== null) {
            $deadlineWithGrace = (int) $freshS['live_question_deadline_ms'] + 1500;
            if ($nowServerMs > $deadlineWithGrace) {
                $pdo->prepare(
                    "UPDATE sessions SET live_state = 'reveal', live_question_deadline_ms = NULL WHERE id = :id AND live_state = 'question'"
                )->execute([':id' => $sessionId]);
                $pdo->exec('COMMIT');
                return ['ok' => false, 'status' => 409, 'error' => 'Le temps imparti pour cette question est écoulé.'];
            }
        }

        $pStmt = $pdo->prepare(
            'SELECT id, is_kicked FROM live_participants WHERE participant_key = :k AND session_id = :sid LIMIT 1'
        );
        $pStmt->execute([':k' => $participantKey, ':sid' => $sessionId]);
        $participant = $pStmt->fetch();
        if ($participant === false) {
            $pdo->exec('ROLLBACK');
            return ['ok' => false, 'status' => 404, 'error' => 'Participant introuvable. Veuillez rejoindre à nouveau la séance.'];
        }
        if ((int) $participant['is_kicked'] === 1) {
            $pdo->exec('ROLLBACK');
            return ['ok' => false, 'status' => 403, 'kicked' => true, 'error' => 'Ce pseudonyme a été retiré de la séance.'];
        }
        $participantId = (int) $participant['id'];

        $dupStmt = $pdo->prepare(
            'SELECT 1 FROM live_answers WHERE participant_id = :pid AND question_id = :qid LIMIT 1'
        );
        $dupStmt->execute([':pid' => $participantId, ':qid' => $questionId]);
        if ($dupStmt->fetchColumn() !== false) {
            $pdo->exec('ROLLBACK');
            return ['ok' => false, 'status' => 409, 'error' => 'Vous avez déjà envoyé une réponse pour cette question.'];
        }

        $aspectWH = ((string) ($currentQ['type'] ?? '') === 'hotspot')
            ? getSessionImageAspectRatio((string) ($session['code'] ?? ''), $currentQ['image_filename'] ?? null)
            : null;
        $graded = gradeSingleQuestion($currentQ, $rawAnswer, $aspectWH);
        $openedAtMs = (int) ($freshS['live_question_opened_at_ms'] ?? $nowServerMs);
        $responseTimeMs = max(0, $nowServerMs - $openedAtMs);
        $qType = (string) ($currentQ['type'] ?? '');
        $pointsMax = (float) ($currentQ['points'] ?? 1.0);
        $pointsEarned = (float) $graded['score'];
        $isCorrect = (int) $graded['is_correct_raw'];

        $livePoints = 0;
        if ((int) ($freshS['live_gamified'] ?? 0) === 1 && $qType !== 'open') {
            $deadlineMs = $freshS['live_question_deadline_ms'] !== null ? (int) $freshS['live_question_deadline_ms'] : null;
            if ($deadlineMs !== null) {
                $totalMs = max(1, $deadlineMs - $openedAtMs);
                $factor = max(0.0, min(1.0, 1.0 - ($responseTimeMs / $totalMs)));
            } else {
                $factor = max(0.0, min(1.0, 1.0 - ($responseTimeMs / 60000.0)));
            }

            if ($isCorrect === 1) {
                $livePoints = (int) round(1000.0 * (0.5 + 0.5 * $factor));
            } elseif ($pointsEarned > 0.0 && $pointsMax > 0.0) {
                $livePoints = (int) round(500.0 * ($pointsEarned / $pointsMax));
            }
        }

        $now = nowIso();
        $insAns = $pdo->prepare(
            'INSERT INTO live_answers (session_id, participant_id, question_id, answer_json, answer_display, is_correct, points_earned, points_max, live_points, response_time_ms, answered_at)
             VALUES (:sid, :pid, :qid, :ajson, :adisplay, :ok, :pearn, :pmax, :lpts, :rtms, :now)'
        );
        $insAns->execute([
            ':sid' => $sessionId,
            ':pid' => $participantId,
            ':qid' => $questionId,
            ':ajson' => $graded['answer_json'],
            ':adisplay' => $graded['answer_display'],
            ':ok' => $isCorrect,
            ':pearn' => $pointsEarned,
            ':pmax' => $pointsMax,
            ':lpts' => $livePoints,
            ':rtms' => $responseTimeMs,
            ':now' => $now,
        ]);

        $updP = $pdo->prepare(
            'UPDATE live_participants
             SET total_points = total_points + :lp,
                 correct_count = correct_count + :cc,
                 answered_count = answered_count + 1,
                 current_streak = CASE
                     WHEN :is_open = 1 THEN current_streak
                     WHEN :cc2 = 1 THEN current_streak + 1
                     ELSE 0
                 END,
                 last_seen_at = :now
             WHERE id = :pid'
        );
        $updP->execute([
            ':lp' => $livePoints,
            ':cc' => $isCorrect,
            ':is_open' => $qType === 'open' ? 1 : 0,
            ':cc2' => $isCorrect,
            ':now' => $now,
            ':pid' => $participantId,
        ]);

        $pdo->exec('COMMIT');
        $inTx = false;

        // Zéro fuite de correction tant que le formateur n'a pas révélé
        return [
            'ok' => true,
            'answer_display' => $graded['answer_display'],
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
 * Agrège les réponses d'une question live selon son format.
 * Tant que $revealed === false, aucun indicateur is_correct, target ni taux de réussite n'est exposé.
 *
 * @return array<string, mixed>
 */
function buildLiveQuestionAggregation(PDO $pdo, array $session, array $questionRow, bool $revealed): array
{
    $sessionId = (int) $session['id'];
    $questionId = (int) $questionRow['id'];
    $qType = (string) ($questionRow['type'] ?? 'single');

    $stmt = $pdo->prepare(
        'SELECT la.id, la.answer_json, la.answer_display, la.is_correct, la.points_earned, la.points_max
         FROM live_answers la
         INNER JOIN live_participants lp ON lp.id = la.participant_id
         WHERE la.session_id = :sid AND la.question_id = :qid AND lp.is_kicked = 0
         ORDER BY la.id ASC'
    );
    $stmt->execute([':sid' => $sessionId, ':qid' => $questionId]);
    $rows = $stmt->fetchAll();
    $total = count($rows);

    $options = json_decode((string) ($questionRow['options_json'] ?? '[]'), true);
    if (!is_array($options)) {
        $options = [];
    }
    $correctData = json_decode((string) ($questionRow['correct_json'] ?? '{}'), true);

    // 1. QCU / Vrai-Faux / QCM -> barres horizontales
    if (in_array($qType, ['single', 'boolean', 'multiple'], true)) {
        if ($qType === 'boolean' && count($options) < 2) {
            $options = ['Vrai', 'Faux'];
        }
        $counts = [];
        foreach ($options as $i => $lbl) {
            $counts[$i + 1] = 0;
        }
        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row['answer_json'] ?? '[]'), true);
            if (!is_array($decoded)) {
                continue;
            }
            $unique = array_unique(array_map('intval', $decoded));
            foreach ($unique as $optIdx) {
                if (array_key_exists($optIdx, $counts)) {
                    $counts[$optIdx]++;
                }
            }
        }
        $correctIndices = is_array($correctData) ? array_map('intval', $correctData) : [];
        $bars = [];
        foreach ($options as $i => $lbl) {
            $idx = $i + 1;
            $cnt = $counts[$idx] ?? 0;
            $bars[] = [
                'index' => $idx,
                'label' => (string) $lbl,
                'count' => $cnt,
                'pct' => $total > 0 ? round(($cnt / $total) * 100.0, 1) : 0.0,
                'is_correct' => $revealed ? in_array($idx, $correctIndices, true) : null,
            ];
        }
        return [
            'kind' => 'bars',
            'total' => $total,
            'bars' => $bars,
        ];
    }

    // 2. Question ouverte -> mur de cartes anonymisé (sans pseudonyme)
    if ($qType === 'open') {
        $cards = [];
        foreach ($rows as $row) {
            $text = trim((string) ($row['answer_display'] ?? ''));
            if ($text !== '' && $text !== 'Aucune réponse') {
                $cards[] = [
                    'text' => $text,
                    '_sort' => crc32($sessionId . ':' . $questionId . ':' . $row['id']),
                ];
            }
        }
        usort($cards, static fn($a, $b) => $a['_sort'] <=> $b['_sort']);
        $cleanCards = array_map(static fn($c) => ['text' => $c['text']], $cards);
        return [
            'kind' => 'wall',
            'total' => $total,
            'cards' => $cleanCards,
        ];
    }

    // 3. Hotspot -> nuage de points + cible à la révélation
    if ($qType === 'hotspot') {
        $clicks = [];
        $correctCount = 0;
        foreach ($rows as $row) {
            $decoded = json_decode((string) ($row['answer_json'] ?? 'null'), true);
            if (!is_array($decoded) || !isset($decoded['x'], $decoded['y'])) {
                continue;
            }
            $isOk = (int) ($row['is_correct'] ?? 0) === 1;
            if ($isOk) {
                $correctCount++;
            }
            $clicks[] = [
                'x' => round((float) $decoded['x'], 2),
                'y' => round((float) $decoded['y'], 2),
                'is_correct' => $revealed ? $isOk : null,
            ];
        }
        $target = null;
        if ($revealed && is_array($correctData)) {
            $aspectWH = getSessionImageAspectRatio((string) ($session['code'] ?? ''), $questionRow['image_filename'] ?? null);
            $zones = extractHotspotZones($correctData);
            if ($aspectWH !== null && $aspectWH > 0.0) {
                $zones = array_map(static function (array $z) use ($aspectWH): array {
                    if (strtolower(trim((string) ($z['shape'] ?? 'circle'))) === 'circle') {
                        $z['aspect_ratio'] = round($aspectWH, 4);
                    }
                    return $z;
                }, $zones);
            }
            $target = count($zones) === 1
                ? array_merge($zones[0], ['zones' => $zones])
                : ['zones' => $zones];
        }
        return [
            'kind' => 'hotspot',
            'total' => $total,
            'correct_count' => $revealed ? $correctCount : null,
            'success_rate_pct' => $revealed ? ($total > 0 ? round(($correctCount / $total) * 100.0, 1) : 0.0) : null,
            'clicks' => $clicks,
            'target' => $target,
        ];
    }

    // 4. text, numeric, fill_blanks, ordering, matching -> réponses groupées
    $groups = [];
    $correctCount = 0;
    $partialCount = 0;
    $wrongCount = 0;

    foreach ($rows as $row) {
        $display = trim((string) ($row['answer_display'] ?? ''));
        if ($display === '') {
            $display = 'Aucune réponse';
        }
        $isOk = (int) ($row['is_correct'] ?? 0) === 1;
        $ptsEarned = (float) ($row['points_earned'] ?? 0.0);
        if ($isOk) {
            $correctCount++;
        } elseif ($ptsEarned > 0.0001) {
            $partialCount++;
        } else {
            $wrongCount++;
        }

        $key = normalizeTextAnswer($display);
        if ($key === '') {
            $key = $display;
        }
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'text' => $display,
                'count' => 0,
                'is_correct' => $isOk,
            ];
        }
        $groups[$key]['count']++;
        if ($isOk) {
            $groups[$key]['is_correct'] = true;
        }
    }

    $topList = array_values($groups);
    usort($topList, static function (array $a, array $b): int {
        if ($b['count'] !== $a['count']) {
            return $b['count'] <=> $a['count'];
        }
        return strcasecmp($a['text'], $b['text']);
    });
    $topList = array_slice($topList, 0, 12);

    $formattedTop = [];
    foreach ($topList as $item) {
        $formattedTop[] = [
            'text' => $item['text'],
            'count' => $item['count'],
            'is_correct' => $revealed ? (bool) $item['is_correct'] : null,
        ];
    }

    return [
        'kind' => 'grouped',
        'total' => $total,
        'correct_count' => $revealed ? $correctCount : null,
        'partial_count' => $revealed ? $partialCount : null,
        'wrong_count' => $revealed ? $wrongCount : null,
        'success_rate_pct' => $revealed ? ($total > 0 ? round(($correctCount / $total) * 100.0, 1) : 0.0) : null,
        'top_answers' => $formattedTop,
    ];
}

/**
 * Construit le payload JSON complet pour la vue projecteur / pilotage formateur.
 *
 * @return array<string, mixed>
 */
function buildTrainerLiveState(PDO $pdo, array $session): array
{
    $session = syncLiveTimerExpiration($pdo, $session);
    $sessionId = (int) $session['id'];
    $state = (string) ($session['live_state'] ?? 'lobby');
    $gamified = (int) ($session['live_gamified'] ?? 0) === 1;
    $showVotesDuring = (int) ($session['live_show_votes_during'] ?? 0) === 1;

    $questions = getLiveSessionQuestions($pdo, $sessionId);
    $totalQuestions = count($questions);
    $qIndex = max(0, (int) ($session['live_question_index'] ?? 0));
    if ($totalQuestions > 0 && $qIndex >= $totalQuestions) {
        $qIndex = $totalQuestions - 1;
    }
    $currentQ = ($totalQuestions > 0 && in_array($state, ['question', 'reveal'], true))
        ? ($questions[$qIndex] ?? null)
        : null;
    $currentQid = $currentQ !== null ? (int) $currentQ['id'] : 0;

    // Charger participants actifs (non retirés)
    $pStmt = $pdo->prepare(
        'SELECT id, nickname, total_points, correct_count, answered_count, last_seen_at
         FROM live_participants
         WHERE session_id = :sid AND is_kicked = 0
         ORDER BY id ASC'
    );
    $pStmt->execute([':sid' => $sessionId]);
    $rawParticipants = $pStmt->fetchAll();

    // Qui a répondu à la question courante (sans exposer ses points/justesse avant reveal)
    $answeredSet = [];
    $currentStatsByPid = [];
    if ($currentQid > 0) {
        $aStmt = $pdo->prepare(
            'SELECT participant_id, is_correct, live_points FROM live_answers WHERE session_id = :sid AND question_id = :qid'
        );
        $aStmt->execute([':sid' => $sessionId, ':qid' => $currentQid]);
        foreach ($aStmt->fetchAll() as $aRow) {
            $pid = (int) $aRow['participant_id'];
            $answeredSet[$pid] = true;
            $currentStatsByPid[$pid] = [
                'is_correct' => (int) $aRow['is_correct'],
                'live_points' => (int) $aRow['live_points'],
            ];
        }
    }

    $nowTs = time();
    $participants = [];
    $answeredCount = 0;
    foreach ($rawParticipants as $p) {
        $pid = (int) $p['id'];
        $answeredCurrent = isset($answeredSet[$pid]);
        if ($answeredCurrent) {
            $answeredCount++;
        }
        $shownPoints = (int) $p['total_points'];
        $shownCorrect = (int) $p['correct_count'];
        if ($state === 'question' && isset($currentStatsByPid[$pid])) {
            $shownPoints = max(0, $shownPoints - $currentStatsByPid[$pid]['live_points']);
            $shownCorrect = max(0, $shownCorrect - $currentStatsByPid[$pid]['is_correct']);
        }
        $lastSeenTs = strtotime((string) ($p['last_seen_at'] ?? '')) ?: 0;
        $online = ($nowTs - $lastSeenTs) <= LIVE_ONLINE_WINDOW_SEC;
        $participants[] = [
            'id' => $pid,
            'nickname' => (string) $p['nickname'],
            'answered_current' => $answeredCurrent,
            'online' => $online,
            'total_points' => $shownPoints,
            'correct_count' => $shownCorrect,
        ];
    }

    // Question courante (sans fuite avant reveal)
    $currentQuestionPayload = null;
    $aggregation = null;
    if ($currentQ !== null) {
        $isReveal = ($state === 'reveal');
        $currentQuestionPayload = buildPublicLiveQuestion($session, $currentQ);
        $currentQuestionPayload['correct_display'] = $isReveal ? formatCorrectDisplay($currentQ) : null;
        $currentQuestionPayload['explanation'] = $isReveal ? (string) ($currentQ['explanation'] ?? '') : null;

        if ($isReveal) {
            $aggregation = buildLiveQuestionAggregation($pdo, $session, $currentQ, true);
        } elseif ($state === 'question' && $showVotesDuring) {
            $aggregation = buildLiveQuestionAggregation($pdo, $session, $currentQ, false);
        }
    }

    // Podium Top 5 (uniquement si ludique et état reveal / finished)
    $podium = [];
    if ($gamified && in_array($state, ['reveal', 'finished'], true) && count($rawParticipants) > 0) {
        $sorted = $rawParticipants;
        usort($sorted, static function (array $a, array $b): int {
            if ((int) $b['total_points'] !== (int) $a['total_points']) {
                return (int) $b['total_points'] <=> (int) $a['total_points'];
            }
            if ((int) $b['correct_count'] !== (int) $a['correct_count']) {
                return (int) $b['correct_count'] <=> (int) $a['correct_count'];
            }
            return (int) $a['id'] <=> (int) $b['id'];
        });
        $top5 = array_slice($sorted, 0, 5);
        foreach ($top5 as $idx => $p) {
            $podium[] = [
                'rank' => $idx + 1,
                'nickname' => (string) $p['nickname'],
                'total_points' => (int) $p['total_points'],
                'correct_count' => (int) $p['correct_count'],
            ];
        }
    }

    // Synthèse analytics par question à la fin de la séance
    $summaryAnalytics = [];
    if ($state === 'finished' && $totalQuestions > 0) {
        $statStmt = $pdo->prepare(
            'SELECT la.question_id,
                    COUNT(*) AS answered,
                    COALESCE(SUM(CASE WHEN la.is_correct = 1 THEN 1 ELSE 0 END), 0) AS correct_count
             FROM live_answers la
             INNER JOIN live_participants lp ON lp.id = la.participant_id
             WHERE la.session_id = :sid AND lp.is_kicked = 0
             GROUP BY la.question_id'
        );
        $statStmt->execute([':sid' => $sessionId]);
        $statsByQ = [];
        foreach ($statStmt->fetchAll() as $st) {
            $statsByQ[(int) $st['question_id']] = [
                'answered' => (int) $st['answered'],
                'correct_count' => (int) $st['correct_count'],
            ];
        }
        foreach ($questions as $q) {
            $qid = (int) $q['id'];
            $qType = (string) $q['type'];
            $isOpen = ($qType === 'open');
            $ans = $statsByQ[$qid]['answered'] ?? 0;
            $ok = $statsByQ[$qid]['correct_count'] ?? 0;
            $pct = (!$isOpen && $ans > 0) ? round(($ok / $ans) * 100.0, 1) : ($isOpen ? null : 0.0);
            $summaryAnalytics[] = [
                'position' => (int) $q['position'],
                'type' => $qType,
                'prompt' => (string) $q['prompt'],
                'answered' => $ans,
                'correct_count' => $isOpen ? null : $ok,
                'is_open' => $isOpen,
                'success_pct' => $pct,
                'success_rate_pct' => $pct,
            ];
        }
    }

    return [
        'ok' => true,
        'session' => [
            'code' => (string) $session['code'],
            'title' => (string) $session['title'],
            'is_active' => (int) ($session['is_active'] ?? 1) === 1,
            'gamified' => $gamified,
            'timer_sec' => $session['live_question_timer_sec'] !== null ? (int) $session['live_question_timer_sec'] : null,
        ],
        'state' => $state,
        'question_index' => $qIndex,
        'total_questions' => $totalQuestions,
        'server_now_ms' => nowMs(),
        'deadline_ms' => $session['live_question_deadline_ms'] !== null ? (int) $session['live_question_deadline_ms'] : null,
        'show_votes_during' => $showVotesDuring,
        'participant_count' => count($participants),
        'answered_count' => $answeredCount,
        'participants' => $participants,
        'current_question' => $currentQuestionPayload,
        'aggregation' => $aggregation,
        'podium' => $podium,
        'summary_analytics' => $summaryAnalytics,
    ];
}

/**
 * Construit le payload JSON synchronisé pour un élève participant au quiz en direct.
 * Zéro fuite de correction tant que live_state !== 'reveal'.
 *
 * @return array<string, mixed>
 */
function buildStudentLiveState(PDO $pdo, array $session, string $participantKey): array
{
    $session = syncLiveTimerExpiration($pdo, $session);
    $sessionId = (int) $session['id'];
    $state = (string) ($session['live_state'] ?? 'lobby');
    $gamified = (int) ($session['live_gamified'] ?? 0) === 1;

    $questions = getLiveSessionQuestions($pdo, $sessionId);
    $totalQuestions = count($questions);
    $qIndex = max(0, (int) ($session['live_question_index'] ?? 0));
    if ($totalQuestions > 0 && $qIndex >= $totalQuestions) {
        $qIndex = $totalQuestions - 1;
    }

    $participantRow = null;
    if ($participantKey !== '') {
        $pStmt = $pdo->prepare(
            'SELECT id, nickname, total_points, correct_count, answered_count, current_streak, is_kicked
             FROM live_participants
             WHERE participant_key = :k AND session_id = :sid
             LIMIT 1'
        );
        $pStmt->execute([':k' => $participantKey, ':sid' => $sessionId]);
        $found = $pStmt->fetch();
        if ($found !== false) {
            $participantRow = $found;
            $upd = $pdo->prepare('UPDATE live_participants SET last_seen_at = :now WHERE id = :id');
            $upd->execute([':now' => nowIso(), ':id' => (int) $found['id']]);
        }
    }

    $baseSession = [
        'code' => (string) $session['code'],
        'title' => (string) $session['title'],
        'is_active' => (int) ($session['is_active'] ?? 1) === 1,
        'gamified' => $gamified,
    ];

    if ($participantRow !== null && (int) $participantRow['is_kicked'] === 1) {
        return [
            'ok' => true,
            'session' => $baseSession,
            'state' => $state,
            'kicked' => true,
            'participant' => null,
            'question_index' => $qIndex,
            'total_questions' => $totalQuestions,
            'server_now_ms' => nowMs(),
            'deadline_ms' => null,
            'current_question' => null,
            'my_answer' => null,
            'reveal' => null,
            'my_summary' => null,
        ];
    }

    $currentQ = ($totalQuestions > 0 && in_array($state, ['question', 'reveal'], true))
        ? ($questions[$qIndex] ?? null)
        : null;
    $currentQuestionPayload = $currentQ !== null ? buildPublicLiveQuestion($session, $currentQ) : null;

    $myAnswerPayload = null;
    $myAnsRow = null;
    if ($currentQ !== null && $participantRow !== null) {
        $aStmt = $pdo->prepare(
            'SELECT answer_display, is_correct, points_earned, points_max, live_points
             FROM live_answers
             WHERE participant_id = :pid AND question_id = :qid
             LIMIT 1'
        );
        $aStmt->execute([':pid' => (int) $participantRow['id'], ':qid' => (int) $currentQ['id']]);
        $foundAns = $aStmt->fetch();
        if ($foundAns !== false) {
            $myAnsRow = $foundAns;
            $myAnswerPayload = [
                'submitted' => true,
                'answer_display' => (string) $foundAns['answer_display'],
            ];
        }
    }

    // Masquer les points/justesse/série de la question courante tant que state === 'question'
    $participantPayload = null;
    if ($participantRow !== null) {
        $shownTotalPoints = (int) $participantRow['total_points'];
        $shownCorrectCount = (int) $participantRow['correct_count'];
        $shownStreak = (int) $participantRow['current_streak'];
        if ($state === 'question' && $myAnsRow !== null) {
            $shownTotalPoints = max(0, $shownTotalPoints - (int) $myAnsRow['live_points']);
            $shownCorrectCount = max(0, $shownCorrectCount - (int) $myAnsRow['is_correct']);
            $shownStreak = 0;
        }
        $participantPayload = [
            'id' => (int) $participantRow['id'],
            'nickname' => (string) $participantRow['nickname'],
            'total_points' => $shownTotalPoints,
            'correct_count' => $shownCorrectCount,
            'answered_count' => (int) $participantRow['answered_count'],
            'current_streak' => $shownStreak,
        ];
    }

    // Bloc reveal strictement réservé à state === 'reveal'
    $revealPayload = null;
    if ($state === 'reveal' && $currentQ !== null) {
        $qType = (string) ($currentQ['type'] ?? 'single');
        $correctDecoded = json_decode((string) ($currentQ['correct_json'] ?? '{}'), true);

        $correctIndices = [];
        if (in_array($qType, ['single', 'boolean', 'multiple', 'ordering'], true) && is_array($correctDecoded)) {
            $correctIndices = array_values(array_map('intval', $correctDecoded));
        }
        $target = null;
        if ($qType === 'hotspot' && is_array($correctDecoded)) {
            $zones = extractHotspotZones($correctDecoded);
            $target = count($zones) === 1
                ? array_merge($zones[0], ['zones' => $zones])
                : ['zones' => $zones];
        }

        $myResult = null;
        if ($participantRow !== null) {
            if ($myAnsRow !== false && $myAnsRow !== null) {
                $isOk = (int) $myAnsRow['is_correct'] === 1;
                $ptsEarned = (float) $myAnsRow['points_earned'];
                $ptsMax = (float) $myAnsRow['points_max'];
                $needsManual = ($qType === 'open');
                $myResult = [
                    'answered' => true,
                    'is_correct' => $isOk,
                    'is_partial' => (!$isOk && !$needsManual && $ptsEarned > 0.0001),
                    'needs_manual' => $needsManual,
                    'points_earned' => round($ptsEarned, 2),
                    'points_max' => round($ptsMax, 2),
                    'live_points' => (int) $myAnsRow['live_points'],
                    'answer_display' => (string) $myAnsRow['answer_display'],
                ];
            } else {
                $myResult = [
                    'answered' => false,
                    'is_correct' => false,
                    'is_partial' => false,
                    'needs_manual' => ($qType === 'open'),
                    'points_earned' => 0.0,
                    'points_max' => round((float) ($currentQ['points'] ?? 1.0), 2),
                    'live_points' => 0,
                    'answer_display' => '',
                ];
            }
        }

        $revealPayload = [
            'correct_display' => formatCorrectDisplay($currentQ),
            'explanation' => (string) ($currentQ['explanation'] ?? ''),
            'correct_indices' => $correctIndices,
            'target' => $target,
            'my_result' => $myResult,
        ];
    }

    // Résumé personnel à la fin du quiz
    $mySummary = null;
    if ($state === 'finished' && $participantRow !== null) {
        $allStmt = $pdo->prepare(
            'SELECT id, total_points, correct_count
             FROM live_participants
             WHERE session_id = :sid AND is_kicked = 0
             ORDER BY total_points DESC, correct_count DESC, id ASC'
        );
        $allStmt->execute([':sid' => $sessionId]);
        $allRows = $allStmt->fetchAll();
        $rank = null;
        foreach ($allRows as $idx => $r) {
            if ((int) $r['id'] === (int) $participantRow['id']) {
                $rank = $idx + 1;
                break;
            }
        }
        $mySummary = [
            'answered_count' => (int) $participantRow['answered_count'],
            'correct_count' => (int) $participantRow['correct_count'],
            'total_questions' => $totalQuestions,
            'total_points' => (int) $participantRow['total_points'],
            'rank' => $rank,
            'total_participants' => count($allRows),
        ];
    }

    return [
        'ok' => true,
        'session' => $baseSession,
        'state' => $state,
        'kicked' => false,
        'participant' => $participantPayload,
        'question_index' => $qIndex,
        'total_questions' => $totalQuestions,
        'server_now_ms' => nowMs(),
        'deadline_ms' => $session['live_question_deadline_ms'] !== null ? (int) $session['live_question_deadline_ms'] : null,
        'current_question' => $currentQuestionPayload,
        'my_answer' => $myAnswerPayload,
        'reveal' => $revealPayload,
        'my_summary' => $mySummary,
    ];
}

/**
 * Exécute une commande de pilotage formateur sur un quiz en direct et retourne le nouvel état.
 *
 * @return array<string, mixed>
 */
function controlLiveSession(PDO $pdo, array $session, string $command, ?int $participantId = null): array
{
    if ((string) ($session['session_mode'] ?? 'exam') !== 'live') {
        throw new RuntimeException('Cette session n\'est pas un quiz en direct.', 400);
    }

    $session = syncLiveTimerExpiration($pdo, $session);
    $sessionId = (int) $session['id'];
    $questions = getLiveSessionQuestions($pdo, $sessionId);
    $totalQuestions = count($questions);
    $state = (string) ($session['live_state'] ?? 'lobby');
    $qIndex = (int) ($session['live_question_index'] ?? 0);
    $now = nowMs();

    switch ($command) {
        case 'start':
            if ($totalQuestions === 0) {
                throw new RuntimeException('Ce quiz ne contient aucune question.', 400);
            }
            $deadline = resolveLiveQuestionDeadlineMs($session, $questions[0], $now);
            $stmt = $pdo->prepare(
                "UPDATE sessions
                 SET live_state = 'question',
                     live_question_index = 0,
                     live_show_votes_during = 0,
                     live_question_opened_at_ms = :opened,
                     live_question_deadline_ms = :deadline,
                     is_active = 1
                 WHERE id = :id"
            );
            $stmt->execute([
                ':opened' => $now,
                ':deadline' => $deadline,
                ':id' => $sessionId,
            ]);
            break;

        case 'reveal':
            if ($state === 'question') {
                $stmt = $pdo->prepare(
                    "UPDATE sessions
                     SET live_state = 'reveal',
                         live_question_deadline_ms = NULL
                     WHERE id = :id"
                );
                $stmt->execute([':id' => $sessionId]);
            }
            break;

        case 'next':
            if ($state === 'lobby') {
                if ($totalQuestions === 0) {
                    throw new RuntimeException('Ce quiz ne contient aucune question.', 400);
                }
                $deadline = resolveLiveQuestionDeadlineMs($session, $questions[0], $now);
                $stmt = $pdo->prepare(
                    "UPDATE sessions
                     SET live_state = 'question',
                         live_question_index = 0,
                         live_show_votes_during = 0,
                         live_question_opened_at_ms = :opened,
                         live_question_deadline_ms = :deadline,
                         is_active = 1
                     WHERE id = :id"
                );
                $stmt->execute([
                    ':opened' => $now,
                    ':deadline' => $deadline,
                    ':id' => $sessionId,
                ]);
                break;
            }
            $nextIdx = $qIndex + 1;
            if (in_array($state, ['question', 'reveal'], true) && $nextIdx < $totalQuestions) {
                $deadline = resolveLiveQuestionDeadlineMs($session, $questions[$nextIdx], $now);
                $stmt = $pdo->prepare(
                    "UPDATE sessions
                     SET live_state = 'question',
                         live_question_index = :idx,
                         live_show_votes_during = 0,
                         live_question_opened_at_ms = :opened,
                         live_question_deadline_ms = :deadline
                     WHERE id = :id"
                );
                $stmt->execute([
                    ':idx' => $nextIdx,
                    ':opened' => $now,
                    ':deadline' => $deadline,
                    ':id' => $sessionId,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE sessions
                     SET live_state = 'finished',
                         live_question_deadline_ms = NULL,
                         live_show_votes_during = 0
                     WHERE id = :id"
                );
                $stmt->execute([':id' => $sessionId]);
            }
            break;

        case 'add_time':
            if ($state === 'question' && $session['live_question_deadline_ms'] !== null) {
                $currentDeadline = (int) $session['live_question_deadline_ms'];
                $newDeadline = max($now, $currentDeadline) + 15000;
                $stmt = $pdo->prepare(
                    'UPDATE sessions SET live_question_deadline_ms = :deadline WHERE id = :id'
                );
                $stmt->execute([':deadline' => $newDeadline, ':id' => $sessionId]);
            }
            break;

        case 'toggle_votes':
            $stmt = $pdo->prepare(
                'UPDATE sessions SET live_show_votes_during = CASE WHEN live_show_votes_during = 1 THEN 0 ELSE 1 END WHERE id = :id'
            );
            $stmt->execute([':id' => $sessionId]);
            break;

        case 'kick':
            if ($participantId === null || $participantId <= 0) {
                throw new RuntimeException('Identifiant participant manquant.', 400);
            }
            $stmt = $pdo->prepare(
                'UPDATE live_participants SET is_kicked = 1 WHERE id = :pid AND session_id = :sid'
            );
            $stmt->execute([':pid' => $participantId, ':sid' => $sessionId]);
            break;

        case 'finish':
            $stmt = $pdo->prepare(
                "UPDATE sessions
                 SET live_state = 'finished',
                     live_question_deadline_ms = NULL,
                     live_show_votes_during = 0
                 WHERE id = :id"
            );
            $stmt->execute([':id' => $sessionId]);
            break;

        case 'restart':
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $pdo->prepare('DELETE FROM live_answers WHERE session_id = :sid')
                    ->execute([':sid' => $sessionId]);
                $pdo->prepare(
                    'UPDATE live_participants
                     SET total_points = 0,
                         correct_count = 0,
                         answered_count = 0,
                         current_streak = 0
                     WHERE session_id = :sid'
                )->execute([':sid' => $sessionId]);
                $pdo->prepare(
                    "UPDATE sessions
                     SET live_state = 'lobby',
                         live_question_index = 0,
                         live_show_votes_during = 0,
                         live_question_opened_at_ms = NULL,
                         live_question_deadline_ms = NULL,
                         is_active = 1
                     WHERE id = :id"
                )->execute([':id' => $sessionId]);
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable) {
                }
                throw $e;
            }
            break;

        default:
            throw new RuntimeException('Commande de pilotage inconnue.', 400);
    }

    $fresh = refreshLiveSession($pdo, $sessionId);
    return buildTrainerLiveState($pdo, $fresh);
}
