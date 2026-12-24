<?php
declare(strict_types=1);

function makeQuestionRow(string $type, mixed $options, mixed $correct, float $points = 2.0, array $config = [], string $explanation = ''): array
{
    return [
        'id' => 1,
        'type' => $type,
        'prompt' => 'Test ' . $type,
        'options_json' => json_encode($options, JSON_UNESCAPED_UNICODE),
        'correct_json' => json_encode($correct, JSON_UNESCAPED_UNICODE),
        'config_json' => json_encode($config, JSON_UNESCAPED_UNICODE),
        'explanation' => $explanation,
        'points' => $points,
    ];
}

runTest('grading: boolean accepts string "0" as Faux (2)', function (): void {
    $q = makeQuestionRow('boolean', ['Vrai', 'Faux'], [2], 1.0);
    $res = gradeSingleQuestion($q, '0');
    assertSameValue(1, $res['is_correct_raw']);
    assertFloatEquals(1.0, (float) $res['score']);
});

runTest('grading: multiple all_or_nothing, partial, negative', function (): void {
    $qAll = makeQuestionRow('multiple', ['A', 'B', 'C', 'D'], [1, 3], 2.0, ['scoring_mode' => 'all_or_nothing']);
    assertFloatEquals(0.0, (float) gradeSingleQuestion($qAll, [1])['score']);
    assertFloatEquals(2.0, (float) gradeSingleQuestion($qAll, [1, 3])['score']);

    $qPart = makeQuestionRow('multiple', ['A', 'B', 'C', 'D'], [1, 3], 2.0, ['scoring_mode' => 'partial']);
    // 1 good, 0 wrong => 1/2 * 2 = 1.0
    assertFloatEquals(1.0, (float) gradeSingleQuestion($qPart, [1])['score']);
    // 1 good, 1 wrong => (1 - 0.5)/2 * 2 = 0.5
    assertFloatEquals(0.5, (float) gradeSingleQuestion($qPart, [1, 2])['score']);
    // 0 good, 2 wrong => floored at 0
    assertFloatEquals(0.0, (float) gradeSingleQuestion($qPart, [2, 4])['score']);

    $qNeg = makeQuestionRow('multiple', ['A', 'B', 'C', 'D'], [1, 3], 2.0, ['scoring_mode' => 'negative']);
    assertFloatEquals(0.0, (float) gradeSingleQuestion($qNeg, [1, 2])['score']);
    assertFloatEquals(2.0, (float) gradeSingleQuestion($qNeg, [1, 3])['score']);
});

runTest('grading: numeric tolerance abs, pct, interval, comma', function (): void {
    $qAbs = makeQuestionRow('numeric', [], ['value' => 10, 'tolerance' => 0.5, 'tolerance_type' => 'abs'], 2.0);
    assertSameValue(1, gradeSingleQuestion($qAbs, '10,4')['is_correct_raw']);
    assertSameValue(0, gradeSingleQuestion($qAbs, '10.6')['is_correct_raw']);

    $qPct = makeQuestionRow('numeric', [], ['value' => 200, 'tolerance' => 10, 'tolerance_type' => 'pct'], 2.0);
    assertSameValue(1, gradeSingleQuestion($qPct, '220')['is_correct_raw']);
    assertSameValue(0, gradeSingleQuestion($qPct, '221')['is_correct_raw']);

    $qRange = makeQuestionRow('numeric', [], ['min' => 1.5, 'max' => 3.5], 2.0);
    assertSameValue(1, gradeSingleQuestion($qRange, '1,5')['is_correct_raw']);
    assertSameValue(1, gradeSingleQuestion($qRange, '3.5')['is_correct_raw']);
    assertSameValue(0, gradeSingleQuestion($qRange, '4')['is_correct_raw']);
});

runTest('grading: ordering, matching, fill_blanks, text, open', function (): void {
    $qOrd = makeQuestionRow('ordering', ['A', 'B', 'C', 'D'], [1, 2, 3, 4], 4.0, ['scoring_mode' => 'partial']);
    assertFloatEquals(2.0, (float) gradeSingleQuestion($qOrd, [1, 2, 4, 3])['score']);

    $qMatch = makeQuestionRow('matching', ['left' => ['L1', 'L2'], 'right' => ['R1', 'R2']], ['1' => 1, '2' => 2], 2.0, ['scoring_mode' => 'partial']);
    assertFloatEquals(1.0, (float) gradeSingleQuestion($qMatch, ['1' => 1, '2' => 1])['score']);

    $qFill = makeQuestionRow('fill_blanks', [], [
        ['raw' => ['DNS'], 'normalized' => ['dns']],
        ['raw' => ['IP', 'adresse IP'], 'normalized' => ['ip', 'adresse ip']],
    ], 2.0, ['scoring_mode' => 'partial']);
    assertFloatEquals(1.0, (float) gradeSingleQuestion($qFill, ['DNS', 'inconnu'])['score']);

    $qText = makeQuestionRow('text', [], ['raw' => ['Le monde'], 'normalized' => ['le monde']], 1.0);
    assertSameValue(1, gradeSingleQuestion($qText, '  LÉ   monde ')['is_correct_raw']);

    $qOpen = makeQuestionRow('open', [], ['rubric' => 'Barème'], 3.0, ['rubric' => 'Barème', 'max_chars' => 600]);
    $resOpen = gradeSingleQuestion($qOpen, 'Ma réponse');
    assertSameValue(1, $resOpen['needs_manual_grading']);
});

runTest('grading: hotspot circle aspect ratio on 16:9 vs 1:1', function (): void {
    $zone = ['shape' => 'circle', 'x' => 50.0, 'y' => 50.0, 'radius' => 10.0];
    // On 1:1 image, point (50, 60) is exactly at distance 10 => inside
    assertTrue(isPointInHotspotZone(50.0, 60.0, $zone, 1.0), '1:1 vertical edge inside');
    // On 16:9 image (aspectWH = 16/9 ≈ 1.778), dy=10% of height = 10/1.778 ≈ 5.625% of width -> INSIDE
    assertTrue(isPointInHotspotZone(50.0, 60.0, $zone, 16.0 / 9.0), '16:9 vertical 10% inside');
    // dy=15% on 16:9 is 15/1.778 = 8.4375% of width -> STILL inside circle of radius 10% of width
    assertTrue(isPointInHotspotZone(50.0, 65.0, $zone, 16.0 / 9.0), '16:9 vertical 15% inside');
    // dy=20% on 16:9 is 20/1.778 = 11.25% of width -> OUTSIDE
    assertFalse(isPointInHotspotZone(50.0, 70.0, $zone, 16.0 / 9.0), '16:9 vertical 20% outside');
});

runTest('grading: hotspot polygon and multi-zone OR', function (): void {
    $poly = ['shape' => 'polygon', 'points' => [['x' => 10, 'y' => 10], ['x' => 40, 'y' => 10], ['x' => 25, 'y' => 40]]];
    assertTrue(isPointInHotspotZone(25.0, 20.0, $poly));
    assertFalse(isPointInHotspotZone(5.0, 5.0, $poly));

    $qMulti = makeQuestionRow('hotspot', [], [
        'zones' => [
            ['shape' => 'rect', 'x' => 5, 'y' => 5, 'width' => 15, 'height' => 15],
            ['shape' => 'circle', 'x' => 80, 'y' => 80, 'radius' => 10],
        ],
    ], 2.0);
    assertSameValue(1, gradeSingleQuestion($qMulti, ['x' => 10, 'y' => 10], 1.0)['is_correct_raw']);
    assertSameValue(1, gradeSingleQuestion($qMulti, ['x' => 82, 'y' => 82], 1.0)['is_correct_raw']);
    assertSameValue(0, gradeSingleQuestion($qMulti, ['x' => 50, 'y' => 50], 1.0)['is_correct_raw']);
});

runTest('grading: floating point threshold 1.2 / 1.6 = 75% passes', function (): void {
    $pdo = createInMemoryTestDb();
    $trainerId = (int) $pdo->query('SELECT id FROM trainers LIMIT 1')->fetchColumn();
    $pdo->prepare(
        "INSERT INTO sessions (code, title, session_mode, trainer_id, pass_threshold_pct, penalty_mode, feedback_mode, created_at)
         VALUES ('TEST-FLT', 'Float test', 'exam', :tid, 75.0, 'none', 'score_only', '2026-01-01 00:00:00')"
    )->execute([':tid' => $trainerId]);
    $sid = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO questions (session_id, position, type, prompt, options_json, correct_json, config_json, points)
         VALUES (:sid, 1, 'single', 'Q1', '[\"A\",\"B\"]', '[1]', '{}', 1.2),
                (:sid, 2, 'single', 'Q2', '[\"A\",\"B\"]', '[1]', '{}', 0.4)"
    )->execute([':sid' => $sid]);
    $qIds = $pdo->query("SELECT id FROM questions WHERE session_id = {$sid} ORDER BY position")->fetchAll(PDO::FETCH_COLUMN);

    $pdo->prepare(
        "INSERT INTO attempts (session_id, student_key, identity_hash, last_name, first_name, question_order_json, status, started_at, started_at_ms)
         VALUES (:sid, 'k-flt-1', 'h-flt-1', 'DUPONT', 'Jean', :ord, 'in_progress', '2026-01-01 00:00:00', :ms)"
    )->execute([':sid' => $sid, ':ord' => json_encode(array_map('intval', $qIds)), ':ms' => nowMs()]);
    $aid = (int) $pdo->lastInsertId();

    $session = $pdo->query("SELECT * FROM sessions WHERE id = {$sid}")->fetch();
    $attempt = $pdo->query("SELECT * FROM attempts WHERE id = {$aid}")->fetch();
    $res = gradeAndSubmitAttempt($pdo, $attempt, $session, [
        (string) $qIds[0] => 1,
        (string) $qIds[1] => 2,
    ]);
    assertFloatEquals(1.2, (float) $res['raw_score']);
    assertFloatEquals(1.6, (float) $res['raw_max_score']);
    assertSameValue(1, (int) $res['passed'], '1.2/1.6 = 75% must pass 75% threshold');
});

runTest('grading: deadline enforcement rejects late submit_exam', function (): void {
    $pdo = createInMemoryTestDb();
    $trainerId = (int) $pdo->query('SELECT id FROM trainers LIMIT 1')->fetchColumn();
    $pdo->prepare(
        "INSERT INTO sessions (code, title, session_mode, trainer_id, global_time_limit_sec, penalty_mode, created_at)
         VALUES ('TEST-DL', 'Deadline test', 'exam', :tid, 60, 'none', '2026-01-01 00:00:00')"
    )->execute([':tid' => $trainerId]);
    $sid = (int) $pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO questions (session_id, position, type, prompt, options_json, correct_json, config_json, points)
         VALUES (:sid, 1, 'single', 'Q1', '[\"A\",\"B\"]', '[1]', '{}', 1.0)"
    )->execute([':sid' => $sid]);
    $qId = (int) $pdo->lastInsertId();
    $startedMs = nowMs() - (300 * 1000); // 5 minutes ago for a 60 s exam
    $pdo->prepare(
        "INSERT INTO attempts (session_id, student_key, identity_hash, last_name, first_name, question_order_json, status, started_at, started_at_ms)
         VALUES (:sid, 'k-dl-1', 'h-dl-1', 'LATE', 'User', :ord, 'in_progress', '2026-01-01 00:00:00', :ms)"
    )->execute([':sid' => $sid, ':ord' => json_encode([$qId]), ':ms' => $startedMs]);
    $aid = (int) $pdo->lastInsertId();
    $session = $pdo->query("SELECT * FROM sessions WHERE id = {$sid}")->fetch();
    $attempt = $pdo->query("SELECT * FROM attempts WHERE id = {$aid}")->fetch();

    assertThrows(
        RuntimeException::class,
        fn() => gradeAndSubmitAttempt($pdo, $attempt, $session, []),
        'Submission past global deadline + grace must fail'
    );
});

runTest('grading: saveManualGrades keeps blank open Q pending, resetQuestionToAutoGrade, zero feedback leak', function (): void {
    $pdo = createInMemoryTestDb();
    $trainerId = (int) $pdo->query('SELECT id FROM trainers LIMIT 1')->fetchColumn();
    $pdo->prepare(
        "INSERT INTO sessions (code, title, session_mode, trainer_id, pass_threshold_pct, penalty_mode, feedback_mode, created_at)
         VALUES ('TEST-MAN', 'Manual test', 'exam', :tid, 50.0, 'none', 'hidden', '2026-01-01 00:00:00')"
    )->execute([':tid' => $trainerId]);
    $sid = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO questions (session_id, position, type, prompt, options_json, correct_json, config_json, explanation, points)
         VALUES (:sid, 1, 'single', 'Q1', '[\"A\",\"B\"]', '[1]', '{}', 'SECRET_EXPL', 2.0),
                (:sid, 2, 'open', 'Q2', '[]', '{\"rubric\":\"SECRET_RUBRIC\"}', '{\"max_chars\":500}', 'EXPL2', 3.0),
                (:sid, 3, 'open', 'Q3', '[]', '{\"rubric\":\"R3\"}', '{\"max_chars\":500}', 'EXPL3', 3.0)"
    )->execute([':sid' => $sid]);
    $qIds = $pdo->query("SELECT id FROM questions WHERE session_id = {$sid} ORDER BY position")->fetchAll(PDO::FETCH_COLUMN);

    $pdo->prepare(
        "INSERT INTO attempts (session_id, student_key, identity_hash, last_name, first_name, question_order_json, status, started_at, started_at_ms)
         VALUES (:sid, 'k-man-1', 'h-man-1', 'MARTIN', 'Claire', :ord, 'in_progress', '2026-01-01 00:00:00', :ms)"
    )->execute([':sid' => $sid, ':ord' => json_encode(array_map('intval', $qIds)), ':ms' => nowMs()]);
    $aid = (int) $pdo->lastInsertId();
    $session = $pdo->query("SELECT * FROM sessions WHERE id = {$sid}")->fetch();
    $attempt = $pdo->query("SELECT * FROM attempts WHERE id = {$aid}")->fetch();

    gradeAndSubmitAttempt($pdo, $attempt, $session, [
        (string) $qIds[0] => 2, // wrong auto
        (string) $qIds[1] => 'Answer 2',
        (string) $qIds[2] => 'Answer 3',
    ]);

    // Check hidden feedback leaks nothing
    $attemptAfter = $pdo->query("SELECT * FROM attempts WHERE id = {$aid}")->fetch();
    $fbHidden = buildStudentFeedbackPayload($pdo, $attemptAfter, $session);
    $encodedHidden = (string) json_encode($fbHidden);
    assertFalse(str_contains($encodedHidden, 'SECRET_EXPL'), 'hidden mode must not leak explanation');
    assertFalse(str_contains($encodedHidden, 'SECRET_RUBRIC'), 'hidden mode must not leak rubric');

    // Check score_only leaks no question details
    $sessionScoreOnly = $session;
    $sessionScoreOnly['feedback_mode'] = 'score_only';
    $fbScore = buildStudentFeedbackPayload($pdo, $attemptAfter, $sessionScoreOnly);
    $encodedScore = (string) json_encode($fbScore);
    assertFalse(str_contains($encodedScore, 'SECRET_EXPL'), 'score_only must not leak explanation');
    assertFalse(str_contains($encodedScore, 'SECRET_RUBRIC'), 'score_only must not leak rubric');

    // Grade Q2 only, leaving Q3 blank -> Q3 must stay pending!
    $man = saveManualGrades($pdo, $aid, [
        (int) $qIds[1] => ['score' => '2.5', 'comment' => 'Bien'],
        (int) $qIds[2] => ['score' => '', 'comment' => ''],
    ]);
    assertSameValue(1, (int) $man['needs_manual_grading'], 'Blank open Q3 must keep attempt pending');

    // Manual override on auto Q1 then reset back to auto (0)
    saveManualGrades($pdo, $aid, [
        (int) $qIds[0] => ['score' => '2', 'comment' => 'Ajusté'],
        (int) $qIds[2] => ['score' => '3', 'comment' => 'Parfait'],
    ]);
    $reset = resetQuestionToAutoGrade($pdo, $aid, (int) $qIds[0]);
    assertFloatEquals(5.5, (float) $reset['raw_score'], 0.01, 'After reset Q1->0, total should be 0 + 2.5 + 3 = 5.5');
});

runTest('grading: extra_time_pct=33 (1/3 temps) adapts effective deadline', function (): void {
    assertSameValue(1200, computeEffectiveTimeLimitSec(900, 33), '15 min + 1/3 temps = 20 min');
    assertSameValue(4800, computeEffectiveTimeLimitSec(3600, 33), '60 min + 1/3 temps = 80 min');
    assertSameValue(null, computeEffectiveTimeLimitSec(null, 33));
    assertSameValue(900, computeEffectiveTimeLimitSec(900, 0));

    $pdo = createInMemoryTestDb();
    $trainerId = (int) $pdo->query('SELECT id FROM trainers LIMIT 1')->fetchColumn();
    $pdo->prepare(
        "INSERT INTO sessions (code, title, session_mode, trainer_id, global_time_limit_sec, penalty_mode, created_at)
         VALUES ('TEST-TT', 'Tiers-temps test', 'exam', :tid, 60, 'none', '2026-01-01 00:00:00')"
    )->execute([':tid' => $trainerId]);
    $sid = (int) $pdo->lastInsertId();
    $pdo->prepare(
        "INSERT INTO questions (session_id, position, type, prompt, options_json, correct_json, config_json, points)
         VALUES (:sid, 1, 'single', 'Q1', '[\"A\",\"B\"]', '[1]', '{}', 1.0)"
    )->execute([':sid' => $sid]);
    $qId = (int) $pdo->lastInsertId();

    // Started 75 s ago on a 60 s exam -> expired with standard time (even without grace? No, grace is 60s),
    // so test 135 s ago: > 60+60=120 s (standard rejected), <= 80+60=140 s (1/3 temps accepted!).
    $startedMs = nowMs() - (135 * 1000);
    $pdo->prepare(
        "INSERT INTO attempts (session_id, student_key, identity_hash, last_name, first_name, question_order_json, status, extra_time_pct, started_at, started_at_ms)
         VALUES (:sid, 'k-tt-std', 'h-tt-std', 'STD', 'User', :ord, 'in_progress', 0, '2026-01-01 00:00:00', :ms),
                (:sid, 'k-tt-33', 'h-tt-33', 'TT', 'User', :ord, 'in_progress', 33, '2026-01-01 00:00:00', :ms)"
    )->execute([':sid' => $sid, ':ord' => json_encode([$qId]), ':ms' => $startedMs]);

    $session = $pdo->query("SELECT * FROM sessions WHERE id = {$sid}")->fetch();
    $attemptStd = $pdo->query("SELECT * FROM attempts WHERE student_key = 'k-tt-std'")->fetch();
    $attemptTt = $pdo->query("SELECT * FROM attempts WHERE student_key = 'k-tt-33'")->fetch();

    assertThrows(
        RuntimeException::class,
        fn() => gradeAndSubmitAttempt($pdo, $attemptStd, $session, [(string) $qId => 1]),
        'Standard attempt at 135s (>60+60) must be rejected'
    );

    $resTt = gradeAndSubmitAttempt($pdo, $attemptTt, $session, [(string) $qId => 1]);
    assertFloatEquals(1.0, (float) $resTt['raw_score'], 0.01, '1/3 temps attempt at 135s (<=80+60) must be accepted');
});
