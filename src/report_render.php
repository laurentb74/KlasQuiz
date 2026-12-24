<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/grading.php';

/**
 * Libellé court français pour un type de question dans les bilans/exports.
 */
function reportTypeLabel(string $type): string
{
    return match ($type) {
        'single' => 'QCU',
        'multiple' => 'QCM',
        'text' => 'Texte court',
        'boolean' => 'Vrai / Faux',
        'numeric' => 'Numérique',
        'ordering' => 'Classement',
        'matching' => 'Appariement',
        'fill_blanks' => 'Texte à trous',
        'open' => 'Ouverte',
        'hotspot' => 'Hotspot',
        default => $type,
    };
}

/**
 * Nettoie un segment de nom de fichier (nom/prénom élève) pour l'archive ZIP.
 */
function sanitizeReportFilenamePart(string $text): string
{
    $norm = normalizeTextAnswer($text);
    $clean = preg_replace('/[^a-z0-9]+/i', '_', $norm) ?? '';
    $clean = trim($clean, '_');
    return $clean !== '' ? substr($clean, 0, 32) : 'eleve';
}

/**
 * Convertit un fichier image local en data-URI base64 pour les rapports HTML autonomes.
 */
function buildFileDataUri(string $filePath): ?string
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        return null;
    }
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $mimeMap = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];
    if (!isset($mimeMap[$ext])) {
        return null;
    }
    $bytes = @file_get_contents($filePath);
    if (!is_string($bytes) || $bytes === '') {
        return null;
    }
    return 'data:' . $mimeMap[$ext] . ';base64,' . base64_encode($bytes);
}

/**
 * Charge en 3 requêtes groupées (zéro N+1) toutes les copies soumises d'une session,
 * triées par ordre alphabétique (nom, prénom).
 *
 * @return array<int, array{attempt:array<string,mixed>,answers:array<int,array<string,mixed>>,focus_events:array<int,array<string,mixed>>}>
 */
function loadAllSubmittedAttemptsForReport(PDO $pdo, int $sessionId): array
{
    $aStmt = $pdo->prepare(
        "SELECT * FROM attempts
         WHERE session_id = :sid AND status = 'submitted'
         ORDER BY last_name COLLATE NOCASE ASC, first_name COLLATE NOCASE ASC, id ASC"
    );
    $aStmt->execute([':sid' => $sessionId]);
    $attempts = $aStmt->fetchAll();
    if (count($attempts) === 0) {
        return [];
    }

    $answersByAttempt = [];
    $aaStmt = $pdo->prepare(
        'SELECT aa.attempt_id,
                q.position, q.type, q.prompt, q.options_json, q.correct_json, q.explanation, q.image_filename,
                aa.answer_json, aa.answer_display, aa.is_correct_raw, aa.cheat_flagged, aa.cheat_details,
                aa.points_earned, aa.points_max, aa.manual_score, aa.manual_comment, aa.needs_manual_grading
         FROM attempt_answers aa
         INNER JOIN questions q ON q.id = aa.question_id
         INNER JOIN attempts a ON a.id = aa.attempt_id
         WHERE a.session_id = :sid AND a.status = \'submitted\'
         ORDER BY aa.attempt_id ASC, q.position ASC'
    );
    $aaStmt->execute([':sid' => $sessionId]);
    foreach ($aaStmt->fetchAll() as $row) {
        $answersByAttempt[(int) $row['attempt_id']][] = $row;
    }

    $focusByAttempt = [];
    $fStmt = $pdo->prepare(
        'SELECT fe.*, q.position AS q_pos
         FROM focus_events fe
         INNER JOIN attempts a ON a.id = fe.attempt_id
         LEFT JOIN questions q ON q.id = fe.question_id
         WHERE a.session_id = :sid AND a.status = \'submitted\' AND fe.is_flagged = 1
         ORDER BY fe.attempt_id ASC, fe.id ASC'
    );
    $fStmt->execute([':sid' => $sessionId]);
    foreach ($fStmt->fetchAll() as $row) {
        $focusByAttempt[(int) $row['attempt_id']][] = $row;
    }

    $result = [];
    foreach ($attempts as $attempt) {
        $aid = (int) $attempt['id'];
        $result[] = [
            'attempt' => $attempt,
            'answers' => $answersByAttempt[$aid] ?? [],
            'focus_events' => $focusByAttempt[$aid] ?? [],
        ];
    }
    return $result;
}

/**
 * Calcule les KPIs et statistiques par question pour un rapport de classe.
 *
 * @return array{class_attempts:array<int,array<string,mixed>>,class_kpis:array<string,mixed>,question_analytics:array<int,array<string,mixed>>}
 */
function loadClassReportData(PDO $pdo, int $sessionId): array
{
    $aStmt = $pdo->prepare(
        "SELECT * FROM attempts
         WHERE session_id = :sid
         ORDER BY CASE WHEN status = 'submitted' THEN 0 ELSE 1 END,
                  COALESCE(raw_score / NULLIF(raw_max_score, 0), -1) DESC,
                  COALESCE(raw_score, -1) DESC,
                  last_name COLLATE NOCASE ASC, first_name COLLATE NOCASE ASC"
    );
    $aStmt->execute([':sid' => $sessionId]);
    $classAttempts = $aStmt->fetchAll();

    $classKpis = [
        'total' => 0,
        'submitted' => 0,
        'passed' => 0,
        'failed' => 0,
        'pending' => 0,
        'avg_pct' => null,
        'avg_scaled' => null,
        'cheat_flags' => 0,
    ];

    $pctSum = 0.0;
    $pctCount = 0;
    $scaledSum = 0.0;
    $scaledCount = 0;
    foreach ($classAttempts as $ca) {
        $classKpis['total']++;
        $classKpis['cheat_flags'] += (int) $ca['focus_loss_count'];
        if ($ca['status'] === 'submitted') {
            $classKpis['submitted']++;
            if ((int) $ca['needs_manual_grading'] === 1) {
                $classKpis['pending']++;
            } else {
                if ((int) ($ca['passed'] ?? 0) === 1) {
                    $classKpis['passed']++;
                } else {
                    $classKpis['failed']++;
                }
                if ($ca['raw_score'] !== null && $ca['raw_max_score'] !== null && (float) $ca['raw_max_score'] > 0) {
                    $pctSum += ((float) $ca['raw_score'] / (float) $ca['raw_max_score']) * 100.0;
                    $pctCount++;
                }
                if ($ca['scaled_score'] !== null) {
                    $scaledSum += (float) $ca['scaled_score'];
                    $scaledCount++;
                }
            }
        }
    }
    if ($pctCount > 0) {
        $classKpis['avg_pct'] = round($pctSum / $pctCount, 1);
    }
    if ($scaledCount > 0) {
        $classKpis['avg_scaled'] = round($scaledSum / $scaledCount, 2);
    }

    $qStmt = $pdo->prepare('SELECT id, position, type, prompt, points FROM questions WHERE session_id = :sid ORDER BY position ASC');
    $qStmt->execute([':sid' => $sessionId]);
    $qs = $qStmt->fetchAll();

    $aggStmt = $pdo->prepare(
        "SELECT aa.question_id,
                COUNT(*) AS answered,
                SUM(CASE WHEN aa.is_correct_raw = 1 THEN 1 ELSE 0 END) AS correct_count,
                SUM(CASE WHEN aa.needs_manual_grading = 1 THEN 1 ELSE 0 END) AS pending_count,
                AVG(CASE WHEN aa.needs_manual_grading = 0 THEN aa.points_earned END) AS avg_points
         FROM attempt_answers aa
         INNER JOIN attempts a ON a.id = aa.attempt_id
         WHERE a.session_id = :sid AND a.status = 'submitted'
         GROUP BY aa.question_id"
    );
    $aggStmt->execute([':sid' => $sessionId]);
    $aggByQ = [];
    foreach ($aggStmt->fetchAll() as $row) {
        $aggByQ[(int) $row['question_id']] = $row;
    }

    $questionAnalytics = [];
    foreach ($qs as $q) {
        $qid = (int) $q['id'];
        $agg = $aggByQ[$qid] ?? null;
        $answered = $agg !== null ? (int) $agg['answered'] : 0;
        $correctCnt = $agg !== null ? (int) $agg['correct_count'] : 0;
        $pendingCnt = $agg !== null ? (int) $agg['pending_count'] : 0;
        $graded = max(0, $answered - $pendingCnt);
        $rate = $graded > 0 ? round(($correctCnt / $graded) * 100.0, 1) : null;
        $questionAnalytics[] = [
            'position' => (int) $q['position'],
            'type' => (string) $q['type'],
            'prompt' => (string) $q['prompt'],
            'points' => (float) $q['points'],
            'answered' => $answered,
            'correct_count' => $correctCnt,
            'avg_points' => ($agg !== null && $agg['avg_points'] !== null) ? round((float) $agg['avg_points'], 2) : 0.0,
            'rate' => $rate,
        ];
    }

    return [
        'class_attempts' => $classAttempts,
        'class_kpis' => $classKpis,
        'question_analytics' => $questionAnalytics,
    ];
}

/**
 * Feuille CSS spécifique aux rapports (partagée entre report.php et les exports HTML autonomes du ZIP).
 */
function getReportInlineCss(): string
{
    return <<<'CSS'
.report-sheet {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius);
  box-shadow: var(--shadow);
  padding: 28px;
}
.report-sheet-page + .report-sheet-page {
  margin-top: 22px;
}
.report-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 14px;
  padding-bottom: 16px;
  border-bottom: 2px solid var(--border);
  margin-bottom: 18px;
}
.report-kpis {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: 10px;
  margin-bottom: 20px;
}
.report-kpi {
  background: var(--surface-alt);
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  padding: 12px 14px;
}
.report-kpi-val {
  font-size: 1.35rem;
  font-weight: 800;
  color: var(--text);
}
.report-kpi-lbl {
  font-size: 0.79rem;
  color: var(--text-muted);
}
.report-q-item {
  border: 1px solid var(--border);
  border-left: 4px solid var(--border);
  border-radius: var(--radius-sm);
  padding: 14px 16px;
  margin-bottom: 12px;
  page-break-inside: avoid;
  break-inside: avoid;
}
.report-q-item.is-ok { border-left-color: var(--success); }
.report-q-item.is-ko { border-left-color: var(--danger); }
.report-q-item.is-pending { border-left-color: var(--warning); }
.report-explanation {
  margin-top: 8px;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--primary-soft);
  color: #1e3a8a;
  font-size: 0.88rem;
}
.report-bar-track {
  width: 100%;
  height: 10px;
  background: #e2e8f0;
  border-radius: 999px;
  overflow: hidden;
}
.report-bar-fill {
  height: 100%;
  border-radius: 999px;
}
@media print {
  body {
    background: #fff;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .container, .container-wide {
    max-width: 100%;
    padding: 0;
    margin: 0;
  }
  .report-sheet {
    box-shadow: none;
    border: none;
    padding: 0;
  }
  .report-sheet-page + .report-sheet-page {
    margin-top: 0;
    break-before: page;
    page-break-before: always;
  }
  .table-wrap {
    border: none;
    overflow: visible;
  }
}
CSS;
}

/**
 * Génère le HTML interne d'une copie individuelle corrigée (réutilisé par report.php, ?all=1 et report_zip.php).
 *
 * @param array<int, array<string, mixed>> $answers
 * @param array<int, array<string, mixed>> $focusEvents
 * @param callable(string): ?string $imageUrlResolver
 */
function renderIndividualAttemptReportInner(
    array $session,
    array $attempt,
    array $answers,
    array $focusEvents,
    callable $imageUrlResolver,
    ?string $brandLogoSrc
): string {
    $rawScore = $attempt['raw_score'] !== null ? (float) $attempt['raw_score'] : 0.0;
    $rawMax = $attempt['raw_max_score'] !== null ? (float) $attempt['raw_max_score'] : 0.0;
    $pct = $rawMax > 0 ? round(($rawScore / $rawMax) * 100.0, 1) : 0.0;
    $isPending = (int) $attempt['needs_manual_grading'] === 1;
    $isPassed = $attempt['passed'] !== null && (int) $attempt['passed'] === 1;

    ob_start();
    ?>
    <header class="report-head">
      <div>
        <?php if ($brandLogoSrc !== null && $brandLogoSrc !== ''): ?>
          <img src="<?= e($brandLogoSrc) ?>" alt="Logo de l'établissement" class="report-brand-logo">
        <?php endif; ?>
        <div class="muted" style="font-size:0.84rem; font-weight:600; text-transform:uppercase; letter-spacing:0.04em;">Copie corrigée individuelle</div>
        <h1 style="margin:4px 0; font-size:1.55rem;"><?= e($attempt['last_name'] . ' ' . $attempt['first_name']) ?></h1>
        <div class="muted">
          <?= e($session['title']) ?> &bull; Code : <strong><?= e($session['code']) ?></strong>
          <?php if ((int) ($attempt['extra_time_pct'] ?? 0) > 0): ?>
            &nbsp;<span class="badge badge-blue">Aménagement : <?= (int) $attempt['extra_time_pct'] === 33 ? '1/3 temps' : '+' . (int) $attempt['extra_time_pct'] . ' % temps' ?></span>
          <?php endif; ?>
        </div>
      </div>
      <div style="text-align:right;">
        <?php if ($attempt['status'] !== 'submitted'): ?>
          <span class="badge badge-blue" style="font-size:0.95rem;">En cours (non soumise)</span>
        <?php elseif ($isPending): ?>
          <span class="badge badge-amber" style="font-size:0.95rem;">En attente de correction</span>
        <?php elseif ($isPassed): ?>
          <span class="badge badge-green" style="font-size:0.95rem;">Acquis</span>
        <?php else: ?>
          <span class="badge badge-red" style="font-size:0.95rem;">Non acquis</span>
        <?php endif; ?>
        <div class="muted" style="font-size:0.82rem; margin-top:6px;">
          Début : <?= e((string) $attempt['started_at']) ?><br>
          <?php if ($attempt['submitted_at']): ?>
            Fin : <?= e((string) $attempt['submitted_at']) ?>
          <?php endif; ?>
        </div>
      </div>
    </header>

    <div class="report-kpis">
      <div class="report-kpi">
        <div class="report-kpi-val"><?= e(formatScore($rawScore)) ?> / <?= e(formatScore($rawMax)) ?></div>
        <div class="report-kpi-lbl">Score brut</div>
      </div>
      <?php if ($attempt['scaled_score'] !== null && $attempt['target_scale'] !== null): ?>
        <div class="report-kpi">
          <div class="report-kpi-val"><?= e(formatScore((float) $attempt['scaled_score'])) ?> / <?= e(formatScore((float) $attempt['target_scale'])) ?></div>
          <div class="report-kpi-lbl">Note ramenée</div>
        </div>
      <?php endif; ?>
      <div class="report-kpi">
        <div class="report-kpi-val"><?= e(formatScore($pct)) ?> %</div>
        <div class="report-kpi-lbl">Réussite (seuil <?= e(formatScore((float) ($session['pass_threshold_pct'] ?? 50))) ?> %)</div>
      </div>
      <div class="report-kpi">
        <div class="report-kpi-val" style="color:<?= (int) $attempt['focus_loss_count'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;">
          <?= (int) $attempt['focus_loss_count'] ?>
        </div>
        <div class="report-kpi-lbl">Sortie(s) d'écran détectée(s)</div>
      </div>
    </div>

    <?php if (count($focusEvents) > 0): ?>
      <section class="alert alert-danger" style="margin-bottom:18px;">
        <strong>Journal des sorties d'écran (<?= count($focusEvents) ?> sortie(s) de focus détectée(s)) :</strong>
        <ul style="margin:6px 0 0; padding-left:20px; font-size:0.88rem;">
          <?php foreach ($focusEvents as $fe): ?>
            <li>
              <?= e((string) $fe['created_at']) ?> —
              <?= $fe['q_pos'] !== null ? 'Question #' . (int) $fe['q_pos'] : 'Navigation générale' ?> :
              <?= e((string) $fe['event_type']) ?>
              (<?= $fe['duration_ms'] !== null ? e(formatScore(round(((int) $fe['duration_ms']) / 1000, 1))) . ' s' : 'non refermé' ?>)
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <h2 style="font-size:1.15rem; margin: 16px 0 10px;">Détail des réponses</h2>
    <?php if (count($answers) === 0): ?>
      <p class="muted">Aucune réponse enregistrée pour cette copie.</p>
    <?php else: ?>
      <?php foreach ($answers as $ans): ?>
        <?php
          $qPending = (int) $ans['needs_manual_grading'] === 1;
          $qOk = (int) $ans['is_correct_raw'] === 1;
          $isManuallyAdjusted = ($ans['manual_score'] !== null && (string) $ans['type'] !== 'open');
          $cls = $qPending ? 'is-pending' : ($qOk ? 'is-ok' : 'is-ko');
          $expected = formatCorrectDisplay($ans);
          $repHotspotZones = [];
          $repStudentClick = null;
          $resolvedImgUrl = null;
          if ((string) $ans['type'] === 'hotspot' && !empty($ans['image_filename'])) {
              $resolvedImgUrl = $imageUrlResolver((string) $ans['image_filename']);
              $dc = json_decode((string) ($ans['correct_json'] ?? '{}'), true);
              if (is_array($dc)) {
                  $repHotspotZones = extractHotspotZones($dc);
              }
              $da = json_decode((string) ($ans['answer_json'] ?? 'null'), true);
              if (is_array($da) && isset($da['x'], $da['y']) && is_numeric($da['x']) && is_numeric($da['y'])) {
                  $repStudentClick = ['x' => (float) $da['x'], 'y' => (float) $da['y']];
              }
          }
        ?>
        <div class="report-q-item <?= $cls ?>">
          <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px;">
            <div class="actions-inline">
              <span class="badge badge-blue">Q<?= (int) $ans['position'] ?></span>
              <span class="badge badge-gray"><?= e(reportTypeLabel((string) $ans['type'])) ?></span>
              <?php if ($isManuallyAdjusted): ?>
                <span class="badge badge-live">Ajustée manuellement</span>
              <?php endif; ?>
              <?php if ((int) $ans['cheat_flagged'] === 1): ?>
                <span class="badge badge-red">Perte de focus</span>
              <?php endif; ?>
            </div>
            <span class="badge <?= $qPending ? 'badge-amber' : ($qOk ? 'badge-green' : 'badge-red') ?>">
              <?= $qPending ? 'En attente' : e(formatScore((float) $ans['points_earned'])) ?> / <?= e(formatScore((float) $ans['points_max'])) ?> pt(s)
            </span>
          </div>

          <div style="font-weight:650; margin:8px 0 6px; white-space:pre-line;"><?= e($ans['prompt']) ?></div>
          <?php if ((string) $ans['type'] === 'hotspot' && $resolvedImgUrl !== null && count($repHotspotZones) > 0): ?>
            <div style="margin:8px 0 10px;">
              <?= renderHotspotReviewHtml(
                  $resolvedImgUrl,
                  $repHotspotZones,
                  $repStudentClick,
                  $qOk
              ) ?>
            </div>
          <?php endif; ?>
          <div style="font-size:0.92rem; margin-bottom:4px;"><strong>Réponse de l'élève :</strong> <span style="white-space:pre-wrap;"><?= e((string) $ans['answer_display']) ?></span></div>
          <div style="font-size:0.9rem; color:var(--text-muted);"><strong>Réponse attendue :</strong> <?= e($expected) ?></div>

          <?php if ((int) $ans['cheat_flagged'] === 1 && trim((string) $ans['cheat_details']) !== ''): ?>
            <div style="font-size:0.84rem; color:var(--danger); margin-top:4px;">
              <strong>Détails sortie d'écran :</strong> <?= e((string) $ans['cheat_details']) ?>
            </div>
          <?php endif; ?>

          <?php if (trim((string) $ans['manual_comment']) !== ''): ?>
            <div style="margin-top:6px; padding:8px 12px; border-radius:8px; background:var(--warning-soft); color:#78350f; font-size:0.88rem;">
              <strong>Commentaire formateur :</strong> <?= e((string) $ans['manual_comment']) ?>
            </div>
          <?php endif; ?>

          <?php if (trim((string) $ans['explanation']) !== ''): ?>
            <div class="report-explanation">
              <strong>Explication pédagogique :</strong> <?= e((string) $ans['explanation']) ?>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
    <?php
    return (string) ob_get_clean();
}

/**
 * Génère le HTML interne du rapport de classe (utilisé pour 00_synthese_classe.html dans le ZIP).
 *
 * @param array<int, array<string, mixed>> $classAttempts
 * @param array<string, mixed> $classKpis
 * @param array<int, array<string, mixed>> $questionAnalytics
 */
function renderClassReportInner(
    array $session,
    array $classAttempts,
    array $classKpis,
    array $questionAnalytics,
    ?string $brandLogoSrc,
    bool $includeDetailLinks = true,
    string $sessionCode = ''
): string {
    ob_start();
    ?>
    <header class="report-head">
      <div>
        <?php if ($brandLogoSrc !== null && $brandLogoSrc !== ''): ?>
          <img src="<?= e($brandLogoSrc) ?>" alt="Logo de l'établissement" class="report-brand-logo">
        <?php endif; ?>
        <div class="muted" style="font-size:0.84rem; font-weight:600; text-transform:uppercase; letter-spacing:0.04em;">Rapport de classe</div>
        <h1 style="margin:4px 0; font-size:1.55rem;"><?= e($session['title']) ?></h1>
        <div class="muted">Code session : <strong><?= e($session['code']) ?></strong> &bull; Seuil d'acquisition : <?= e(formatScore((float) ($session['pass_threshold_pct'] ?? 50))) ?> %</div>
      </div>
      <div style="text-align:right;" class="muted">
        Généré le <?= e(nowIso()) ?><br>
        Statut : <strong><?= (int) $session['is_active'] === 1 ? 'Ouverte' : 'Clôturée' ?></strong>
      </div>
    </header>

    <div class="report-kpis">
      <div class="report-kpi">
        <div class="report-kpi-val"><?= (int) $classKpis['submitted'] ?> / <?= (int) $classKpis['total'] ?></div>
        <div class="report-kpi-lbl">Copies soumises</div>
      </div>
      <div class="report-kpi">
        <div class="report-kpi-val"><?= $classKpis['avg_pct'] !== null ? e(formatScore((float) $classKpis['avg_pct'])) . ' %' : '—' ?></div>
        <div class="report-kpi-lbl">Moyenne (%)</div>
      </div>
      <?php if ($session['target_scale'] !== null): ?>
        <div class="report-kpi">
          <div class="report-kpi-val"><?= $classKpis['avg_scaled'] !== null ? e(formatScore((float) $classKpis['avg_scaled'])) . ' / ' . e(formatScore((float) $session['target_scale'])) : '—' ?></div>
          <div class="report-kpi-lbl">Moyenne ramenée</div>
        </div>
      <?php endif; ?>
      <div class="report-kpi">
        <div class="report-kpi-val" style="color:var(--success);"><?= (int) $classKpis['passed'] ?></div>
        <div class="report-kpi-lbl">Acquis</div>
      </div>
      <div class="report-kpi">
        <div class="report-kpi-val" style="color:var(--danger);"><?= (int) $classKpis['failed'] ?></div>
        <div class="report-kpi-lbl">Non acquis</div>
      </div>
      <div class="report-kpi">
        <div class="report-kpi-val" style="color:var(--danger);"><?= (int) $classKpis['cheat_flags'] ?></div>
        <div class="report-kpi-lbl">Alertes focus</div>
      </div>
    </div>

    <h2 style="font-size:1.15rem; margin: 16px 0 10px;">Classement des élèves</h2>
    <?php if (count($classAttempts) === 0): ?>
      <p class="muted">Aucune copie dans cette session.</p>
    <?php else: ?>
      <div class="table-wrap" style="margin-bottom:24px;">
        <table>
          <thead>
            <tr>
              <th>#</th>
              <th>Élève</th>
              <th>Score brut</th>
              <?php if ($session['target_scale'] !== null): ?>
                <th>Note /<?= e(formatScore((float) $session['target_scale'])) ?></th>
              <?php endif; ?>
              <th>%</th>
              <th>Résultat</th>
              <th>Alertes</th>
              <?php if ($includeDetailLinks): ?>
                <th class="no-print">Détail</th>
              <?php endif; ?>
            </tr>
          </thead>
          <tbody>
            <?php $rank = 1; foreach ($classAttempts as $ca): ?>
              <?php
                $isSub = ($ca['status'] === 'submitted');
                $caPct = ($isSub && $ca['raw_max_score'] > 0)
                    ? round(((float) $ca['raw_score'] / (float) $ca['raw_max_score']) * 100.0, 1)
                    : null;
              ?>
              <tr>
                <td><?= $isSub ? $rank++ : '—' ?></td>
                <td><strong><?= e($ca['last_name'] . ' ' . $ca['first_name']) ?></strong></td>
                <td>
                  <?= $isSub ? e(formatScore((float) $ca['raw_score'])) . ' / ' . e(formatScore((float) $ca['raw_max_score'])) : '—' ?>
                </td>
                <?php if ($session['target_scale'] !== null): ?>
                  <td><?= ($isSub && $ca['scaled_score'] !== null) ? e(formatScore((float) $ca['scaled_score'])) : '—' ?></td>
                <?php endif; ?>
                <td><?= $caPct !== null ? e(formatScore($caPct)) . ' %' : '—' ?></td>
                <td>
                  <?php if (!$isSub): ?>
                    <span class="badge badge-blue">En cours</span>
                  <?php elseif ((int) $ca['needs_manual_grading'] === 1): ?>
                    <span class="badge badge-amber">À corriger</span>
                  <?php elseif ((int) ($ca['passed'] ?? 0) === 1): ?>
                    <span class="badge badge-green">Acquis</span>
                  <?php else: ?>
                    <span class="badge badge-red">Non acquis</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ((int) $ca['focus_loss_count'] > 0): ?>
                    <span class="badge badge-red"><?= (int) $ca['focus_loss_count'] ?></span>
                  <?php else: ?>
                    0
                  <?php endif; ?>
                </td>
                <?php if ($includeDetailLinks): ?>
                  <td class="no-print">
                    <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;attempt=<?= (int) $ca['id'] ?>"
                       data-tooltip-title="Copie individuelle"
                       data-tooltip="Ouvre le détail corrigé imprimable de cet élève.">
                      <?= function_exists('trainerSvg') ? trainerSvg('file-text', 14) : '' ?>
                      <span>Copie</span>
                    </a>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <h2 style="font-size:1.15rem; margin: 16px 0 10px;">Analyse de réussite par question</h2>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>N°</th>
            <th>Type</th>
            <th>Intitulé</th>
            <th style="width:190px;">Taux de réussite</th>
            <th>Score moyen</th>
            <th>Copies</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($questionAnalytics as $qa): ?>
            <?php
              $rate = $qa['rate'];
              $barColor = $rate === null ? '#94a3b8' : ($rate < 50 ? '#dc2626' : ($rate < 75 ? '#d97706' : '#16a34a'));
            ?>
            <tr>
              <td><strong>Q<?= (int) $qa['position'] ?></strong></td>
              <td><span class="badge badge-gray"><?= e(reportTypeLabel($qa['type'])) ?></span></td>
              <td><?= e(mb_strimwidth($qa['prompt'], 0, 120, '…', 'UTF-8')) ?></td>
              <td>
                <?php if ($rate === null): ?>
                  <span class="muted">En attente / N/A</span>
                <?php else: ?>
                  <div style="display:flex; align-items:center; gap:8px;">
                    <div class="report-bar-track" style="flex:1;">
                      <div class="report-bar-fill" style="width:<?= e((string) $rate) ?>%; background:<?= $barColor ?>;"></div>
                    </div>
                    <strong style="font-size:0.84rem; color:<?= $barColor ?>; min-width:44px; text-align:right;"><?= e(formatScore($rate)) ?> %</strong>
                  </div>
                <?php endif; ?>
              </td>
              <td><?= e(formatScore($qa['avg_points'])) ?> / <?= e(formatScore($qa['points'])) ?></td>
              <td><?= (int) $qa['answered'] ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    return (string) ob_get_clean();
}

/**
 * Enveloppe un rapport HTML dans une page 100 % autonome (styles & bouton Imprimer/PDF intégrés, zéro CDN).
 */
function buildStandaloneReportHtml(string $docTitle, string $articleInnerHtml, string $embeddedCss): string
{
    $reportCss = getReportInlineCss();
    return '<!DOCTYPE html>' . "\n"
        . '<html lang="fr">' . "\n"
        . '<head>' . "\n"
        . '  <meta charset="UTF-8">' . "\n"
        . '  <meta name="viewport" content="width=device-width, initial-scale=1.0">' . "\n"
        . '  <title>' . e($docTitle) . '</title>' . "\n"
        . '  <style>' . $embeddedCss . "\n" . $reportCss . '</style>' . "\n"
        . '</head>' . "\n"
        . '<body>' . "\n"
        . '  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">' . "\n"
        . '    <div class="no-print" style="display:flex; justify-content:flex-end; margin-bottom:14px;">' . "\n"
        . '      <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">Imprimer / Enregistrer en PDF</button>' . "\n"
        . '    </div>' . "\n"
        . '    <article class="report-sheet">' . "\n"
        . $articleInnerHtml . "\n"
        . '    </article>' . "\n"
        . '  </main>' . "\n"
        . '</body>' . "\n"
        . '</html>';
}
