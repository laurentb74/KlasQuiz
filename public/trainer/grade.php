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
$csrf = getCsrfToken();

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ($_POST['session_code'] ?? '')));
if ($sessionCode === '') {
    http_response_code(400);
    exit('Paramètre session manquant.');
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $code = ($e->getCode() === 403 || $e->getCode() === 404) ? $e->getCode() : 403;
    http_response_code($code);
    exit(e($e->getMessage()));
}

$sessionId = (int) $session['id'];
$attemptId = (int) ($_GET['attempt'] ?? ($_POST['attempt_id'] ?? 0));

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $flashError = 'Jeton de sécurité CSRF invalide. Rechargez la page.';
    } else {
        try {
            if ($attemptId <= 0) {
                throw new InvalidArgumentException('Tentative invalide.');
            }
            $chk = $pdo->prepare('SELECT id FROM attempts WHERE id = :aid AND session_id = :sid LIMIT 1');
            $chk->execute([':aid' => $attemptId, ':sid' => $sessionId]);
            if ($chk->fetchColumn() === false) {
                throw new RuntimeException('Copie introuvable dans cette session.', 404);
            }

            $postAction = (string) ($_POST['action'] ?? 'save_all');

            if ($postAction === 'override_single') {
                $targetQid = (int) ($_POST['question_id'] ?? 0);
                if ($targetQid <= 0) {
                    throw new InvalidArgumentException('Question invalide.');
                }
                $scoreVal = (string) ($_POST['score'] ?? '0');
                $commentVal = (string) ($_POST['comment'] ?? '');
                $res = saveManualGrades($pdo, $attemptId, [
                    $targetQid => [
                        'score' => $scoreVal,
                        'comment' => $commentVal,
                        'force' => true,
                    ],
                ]);
                $scoreSummary = formatScore($res['raw_score']) . ' / ' . formatScore($res['raw_max_score']);
                if ($res['scaled_score'] !== null && $session['target_scale'] !== null) {
                    $scoreSummary .= ' (' . formatScore($res['scaled_score']) . ' / ' . formatScore((float) $session['target_scale']) . ')';
                }
                $flashSuccess = 'Note de la question mise à jour manuellement ! Nouveau total : ' . $scoreSummary . '.';
            } elseif ($postAction === 'reset_auto') {
                $targetQid = (int) ($_POST['question_id'] ?? 0);
                if ($targetQid <= 0) {
                    throw new InvalidArgumentException('Question invalide.');
                }
                $res = resetQuestionToAutoGrade($pdo, $attemptId, $targetQid);
                $scoreSummary = formatScore($res['raw_score']) . ' / ' . formatScore($res['raw_max_score']);
                if ($res['scaled_score'] !== null && $session['target_scale'] !== null) {
                    $scoreSummary .= ' (' . formatScore($res['scaled_score']) . ' / ' . formatScore((float) $session['target_scale']) . ')';
                }
                $flashSuccess = 'Note automatique rétablie ! Nouveau total : ' . $scoreSummary . '.';
            } else {
                $rawGrades = $_POST['grades'] ?? [];
                if (!is_array($rawGrades) || count($rawGrades) === 0) {
                    throw new InvalidArgumentException('Aucune note reçue.');
                }

                $res = saveManualGrades($pdo, $attemptId, $rawGrades);
                $scoreSummary = formatScore($res['raw_score']) . ' / ' . formatScore($res['raw_max_score']);
                if ($res['scaled_score'] !== null && $session['target_scale'] !== null) {
                    $scoreSummary .= ' (' . formatScore($res['scaled_score']) . ' / ' . formatScore((float) $session['target_scale']) . ')';
                }
                $flashSuccess = 'Notes enregistrées ! Nouveau total de la copie : ' . $scoreSummary . '.';
            }
        } catch (Throwable $e) {
            $flashError = $e->getMessage();
        }
    }
}

function gradeTypeLabel(string $type): string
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
        'open' => 'Question ouverte',
        'hotspot' => 'Zone cliquable',
        default => $type,
    };
}

$selectedAttempt = null;
$attemptAnswers = [];
if ($attemptId > 0) {
    $aStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = :aid AND session_id = :sid LIMIT 1');
    $aStmt->execute([':aid' => $attemptId, ':sid' => $sessionId]);
    $row = $aStmt->fetch();
    if ($row !== false) {
        $selectedAttempt = $row;
        $aaStmt = $pdo->prepare(
            'SELECT q.id AS question_id, q.position, q.type, q.prompt, q.options_json, q.correct_json, q.config_json, q.explanation, q.image_filename,
                    aa.answer_json, aa.answer_display, aa.is_correct_raw, aa.cheat_flagged, aa.cheat_details,
                    aa.points_earned, aa.points_max, aa.manual_score, aa.manual_comment, aa.needs_manual_grading
             FROM attempt_answers aa
             INNER JOIN questions q ON q.id = aa.question_id
             WHERE aa.attempt_id = :aid
             ORDER BY q.position ASC'
        );
        $aaStmt->execute([':aid' => $attemptId]);
        $attemptAnswers = $aaStmt->fetchAll();
    } else {
        $flashError = 'Copie introuvable dans cette session.';
    }
}

// Liste des copies soumises (pour navigation rapide ou sélection)
$listStmt = $pdo->prepare(
    "SELECT id, last_name, first_name, raw_score, raw_max_score, scaled_score, target_scale, passed, needs_manual_grading, submitted_at
     FROM attempts
     WHERE session_id = :sid AND status = 'submitted'
     ORDER BY needs_manual_grading DESC, last_name COLLATE NOCASE ASC, first_name COLLATE NOCASE ASC"
);
$listStmt->execute([':sid' => $sessionId]);
$allSubmitted = $listStmt->fetchAll();

$openAnswers = array_values(array_filter($attemptAnswers, static fn($r) => (string) $r['type'] === 'open'));
$otherAnswers = array_values(array_filter($attemptAnswers, static fn($r) => (string) $r['type'] !== 'open'));

$navActive = 'import';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Correction manuelle — <?= e($session['code']) ?> — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
  <style>
    .grade-card {
      border-left: 4px solid var(--warning);
    }
    .grade-card.is-graded {
      border-left-color: var(--success);
    }
    .grade-student-answer {
      background: var(--surface-alt);
      border: 1px solid var(--border);
      border-radius: var(--radius-sm);
      padding: 14px;
      white-space: pre-wrap;
      line-height: 1.55;
      margin: 10px 0;
    }
    .grade-rubric {
      background: var(--primary-soft);
      border: 1px solid #bfdbfe;
      color: #1e3a8a;
      border-radius: var(--radius-sm);
      padding: 10px 14px;
      font-size: 0.9rem;
      margin: 10px 0;
      white-space: pre-wrap;
    }
    .grade-score-row {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }
    .grade-score-input {
      width: 110px;
      font-size: 1.05rem;
      font-weight: 700;
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
      <div>
        <h1 style="margin:0; font-size:1.4rem;">Correction manuelle — <?= e($session['code']) ?></h1>
        <p class="muted" style="margin:2px 0 0;"><?= e($session['title']) ?></p>
      </div>
      <div class="actions-inline">
        <?php if ($selectedAttempt !== null): ?>
          <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;attempt=<?= (int) $selectedAttempt['id'] ?>"
             data-tooltip-title="Bilan élève PDF"
             data-tooltip="Ouvre la copie corrigée individuelle prête à imprimer ou enregistrer en PDF.">
            <?= trainerSvg('file-text', 14) ?>
            <span>Bilan élève PDF</span>
          </a>
          <a class="btn btn-secondary btn-sm" href="/trainer/grade.php?session=<?= e(rawurlencode($sessionCode)) ?>"
             data-tooltip-title="Toutes les copies"
             data-tooltip="Revenir à la liste des copies soumises de cette session.">
            <?= trainerSvg('layers', 14) ?>
            <span>Toutes les copies</span>
          </a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/trainer/import.php?session=<?= e(rawurlencode($sessionCode)) ?>"
           data-tooltip-title="Tableau de bord"
           data-tooltip="Retour au suivi en direct et aux statistiques de la session.">
          <?= trainerSvg('arrow-left', 14) ?>
          <span>Retour au tableau de bord</span>
        </a>
      </div>
    </div>

    <?php if ($flashSuccess !== ''): ?>
      <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
      <div class="alert alert-danger" role="alert"><?= e($flashError) ?></div>
    <?php endif; ?>

    <?php if ($selectedAttempt === null): ?>
      <section class="card">
        <h2 class="card-title">Copies soumises (<?= count($allSubmitted) ?>)</h2>
        <?php if (count($allSubmitted) === 0): ?>
          <p class="muted">Aucune copie soumise pour le moment dans cette session.</p>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Élève</th>
                  <th>Note actuelle</th>
                  <th>Statut</th>
                  <th>Soumise le</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($allSubmitted as $st): ?>
                  <tr>
                    <td><strong><?= e($st['last_name'] . ' ' . $st['first_name']) ?></strong></td>
                    <td>
                      <?= e(formatScore((float) ($st['raw_score'] ?? 0))) ?> / <?= e(formatScore((float) ($st['raw_max_score'] ?? 0))) ?>
                      <?php if ($st['scaled_score'] !== null && $st['target_scale'] !== null): ?>
                        <span class="muted">(<?= e(formatScore((float) $st['scaled_score'])) ?> / <?= e(formatScore((float) $st['target_scale'])) ?>)</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ((int) $st['needs_manual_grading'] === 1): ?>
                        <span class="badge badge-amber">À corriger</span>
                      <?php elseif ((int) ($st['passed'] ?? 0) === 1): ?>
                        <span class="badge badge-green">Acquis</span>
                      <?php else: ?>
                        <span class="badge badge-red">Non acquis</span>
                      <?php endif; ?>
                    </td>
                    <td class="muted" style="font-size:0.86rem;"><?= e((string) ($st['submitted_at'] ?? '')) ?></td>
                    <td>
                      <a class="btn btn-sm <?= (int) $st['needs_manual_grading'] === 1 ? 'btn-primary' : 'btn-secondary' ?>" href="/trainer/grade.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;attempt=<?= (int) $st['id'] ?>"
                         data-tooltip-title="<?= (int) $st['needs_manual_grading'] === 1 ? 'Corriger la copie' : 'Consulter / ajuster' ?>"
                         data-tooltip="<?= (int) $st['needs_manual_grading'] === 1 ? 'Ouvre la grille de correction pour noter les questions ouvertes de cet élève.' : 'Permet de revoir les réponses et modifier une note manuelle.' ?>">
                        <?= trainerSvg((int) $st['needs_manual_grading'] === 1 ? 'edit' : 'eye', 14) ?>
                        <span><?= (int) $st['needs_manual_grading'] === 1 ? 'Corriger' : 'Voir / modifier' ?></span>
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php else: ?>
      <!-- En-tête de la copie sélectionnée -->
      <section class="card" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
        <div>
          <h2 class="card-title" style="margin:0 0 4px;">
            <?= e($selectedAttempt['last_name'] . ' ' . $selectedAttempt['first_name']) ?>
          </h2>
          <p class="muted" style="margin:0; font-size:0.88rem;">
            Soumise le <?= e((string) ($selectedAttempt['submitted_at'] ?? 'Non soumise')) ?>
            <?php if ((int) $selectedAttempt['focus_loss_count'] > 0): ?>
              &bull; <span class="badge badge-red"><?= (int) $selectedAttempt['focus_loss_count'] ?> alerte(s) focus</span>
            <?php endif; ?>
          </p>
        </div>
        <div class="actions-inline">
          <?php if ((int) $selectedAttempt['needs_manual_grading'] === 1): ?>
            <span class="badge badge-amber" style="font-size:0.9rem;">En attente de correction</span>
          <?php elseif ((int) ($selectedAttempt['passed'] ?? 0) === 1): ?>
            <span class="badge badge-green" style="font-size:0.9rem;">Acquis</span>
          <?php else: ?>
            <span class="badge badge-red" style="font-size:0.9rem;">Non acquis</span>
          <?php endif; ?>
          <span class="badge badge-blue" style="font-size:0.95rem;">
            <?= e(formatScore((float) ($selectedAttempt['raw_score'] ?? 0))) ?> / <?= e(formatScore((float) ($selectedAttempt['raw_max_score'] ?? 0))) ?>
            <?php if ($selectedAttempt['scaled_score'] !== null && $selectedAttempt['target_scale'] !== null): ?>
              (<?= e(formatScore((float) $selectedAttempt['scaled_score'])) ?> / <?= e(formatScore((float) $selectedAttempt['target_scale'])) ?>)
            <?php endif; ?>
          </span>
        </div>
      </section>

      <form method="post" action="/trainer/grade.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;attempt=<?= (int) $selectedAttempt['id'] ?>">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="session_code" value="<?= e($sessionCode) ?>">
        <input type="hidden" name="attempt_id" value="<?= (int) $selectedAttempt['id'] ?>">

        <?php if (count($openAnswers) > 0): ?>
          <h2 style="font-size:1.15rem; margin: 18px 0 10px;">Questions ouvertes à évaluer (<?= count($openAnswers) ?>)</h2>
          <?php foreach ($openAnswers as $row): ?>
            <?php
              $qid = (int) $row['question_id'];
              $correctArr = json_decode((string) ($row['correct_json'] ?? '{}'), true);
              $configArr = json_decode((string) ($row['config_json'] ?? '{}'), true);
              $rubric = trim((string) ($correctArr['rubric'] ?? ($configArr['rubric'] ?? '')));
              $maxPts = (float) $row['points_max'];
              $pending = (int) $row['needs_manual_grading'] === 1;
              $currentVal = $row['manual_score'] !== null
                  ? (string) $row['manual_score']
                  : ($pending ? '' : (string) $row['points_earned']);
            ?>
            <section class="card grade-card <?= $pending ? '' : 'is-graded' ?>">
              <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <div class="actions-inline">
                  <span class="badge badge-blue">Q<?= (int) $row['position'] ?></span>
                  <span class="badge badge-gray"><?= e(gradeTypeLabel((string) $row['type'])) ?></span>
                  <?php if ($pending): ?>
                    <span class="badge badge-amber">À corriger</span>
                  <?php else: ?>
                    <span class="badge badge-green">Corrigée</span>
                  <?php endif; ?>
                  <?php if ((int) $row['cheat_flagged'] === 1): ?>
                    <span class="badge badge-red">Perte de focus : <?= e((string) $row['cheat_details']) ?></span>
                  <?php endif; ?>
                </div>
                <span class="badge badge-gray">Barème : <?= e(formatScore($maxPts)) ?> pt(s)</span>
              </div>

              <div class="question-prompt" style="margin-bottom:8px;"><?= e($row['prompt']) ?></div>

              <?php if (!empty($row['image_filename'])): ?>
                <img src="/image.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;file=<?= e(rawurlencode((string) $row['image_filename'])) ?>" alt="Illustration question" style="max-height:180px; border-radius:8px; border:1px solid var(--border); margin-bottom:10px;">
              <?php endif; ?>

              <?php if ($rubric !== ''): ?>
                <div class="grade-rubric"><strong>Grille / éléments attendus :</strong><br><?= e($rubric) ?></div>
              <?php endif; ?>

              <div class="form-label" style="margin-top:8px;">Réponse de l'élève :</div>
              <div class="grade-student-answer"><?= e((string) $row['answer_display']) ?></div>

              <div class="form-grid" style="margin-top:12px;">
                <div class="form-group" style="margin-bottom:0;">
                  <label class="form-label" for="score-<?= $qid ?>">Note attribuée (0 à <?= e(formatScore($maxPts)) ?>)</label>
                  <div class="grade-score-row">
                    <input class="input grade-score-input" type="number" step="0.01" min="0" max="<?= e((string) $maxPts) ?>" id="score-<?= $qid ?>" name="grades[<?= $qid ?>][score]" value="<?= e($currentVal) ?>" placeholder="<?= $pending ? 'En attente' : '' ?>">
                    <span class="muted">/ <?= e(formatScore($maxPts)) ?> pt(s)</span>
                    <button type="button" class="btn btn-subtle btn-sm" data-quick-score="0" data-target="score-<?= $qid ?>"
                            data-tooltip-title="Note minimale"
                            data-tooltip="Attribue 0 point à cette réponse.">0 pt</button>
                    <button type="button" class="btn btn-subtle btn-sm" data-quick-score="<?= e((string) $maxPts) ?>" data-target="score-<?= $qid ?>"
                            data-tooltip-title="Note maximale"
                            data-tooltip="Attribue le maximum de points (<?= e(formatScore($maxPts)) ?> pt) à cette réponse.">Max</button>
                  </div>
                </div>
                <div class="form-group" style="margin-bottom:0;">
                  <label class="form-label" for="comment-<?= $qid ?>">Commentaire correcteur (optionnel)</label>
                  <textarea class="textarea" id="comment-<?= $qid ?>" name="grades[<?= $qid ?>][comment]" rows="2" placeholder="Remarque pédagogique affichée à l'élève si feedback détaillé…"><?= e((string) $row['manual_comment']) ?></textarea>
                </div>
              </div>
            </section>
          <?php endforeach; ?>

          <div style="margin: 16px 0 24px;">
            <button class="btn btn-primary" type="submit"
                    data-tooltip-title="Enregistrer les notes"
                    data-tooltip="Sauvegarde toutes les notes (ouvertes et ajustements manuels) et recalcule automatiquement le score total et le statut Acquis / Non acquis.">
              <?= trainerSvg('save', 15) ?>
              <span>Enregistrer les notes et recalculer le total</span>
            </button>
          </div>
        <?php else: ?>
          <div class="alert alert-info">Cette copie ne contient aucune question ouverte à correction manuelle obligatoire. Vous pouvez néanmoins ajuster ci-dessous n'importe quelle réponse corrigée automatiquement.</div>
        <?php endif; ?>

        <?php if (count($otherAnswers) > 0): ?>
          <details class="card" <?= count($openAnswers) === 0 ? 'open' : '' ?>>
            <summary style="cursor:pointer; font-weight:700; font-size:1.05rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
              <span>Autres questions corrigées automatiquement (ajustables — <?= count($otherAnswers) ?>)</span>
              <span class="muted" style="font-size:0.82rem; font-weight:400;">Cliquez pour voir les clics Hotspot ou valider/invalider une réponse</span>
            </summary>
            <div style="margin-top: 14px; display:flex; flex-direction:column; gap:14px;">
              <?php foreach ($otherAnswers as $row): ?>
                <?php
                  $qid = (int) $row['question_id'];
                  $maxPts = (float) $row['points_max'];
                  $isOk = (int) $row['is_correct_raw'] === 1;
                  $isAdjusted = ($row['manual_score'] !== null);
                  $expectedDisp = formatCorrectDisplay($row);
                  $currentVal = (string) $row['points_earned'];
                  $decodedCorrect = json_decode((string) ($row['correct_json'] ?? '{}'), true);
                  $decodedConfig = json_decode((string) ($row['config_json'] ?? '{}'), true);
                  $hotspotSpec = is_array($decodedCorrect) ? array_merge(is_array($decodedConfig) ? $decodedConfig : [], $decodedCorrect) : (is_array($decodedConfig) ? $decodedConfig : []);
                  $hotspotZones = ((string) $row['type'] === 'hotspot') ? extractHotspotZones($hotspotSpec) : [];
                  $decodedAnswer = json_decode((string) ($row['answer_json'] ?? 'null'), true);
                  $studentClick = (is_array($decodedAnswer) && isset($decodedAnswer['x'], $decodedAnswer['y']) && is_numeric($decodedAnswer['x']) && is_numeric($decodedAnswer['y']))
                      ? ['x' => (float) $decodedAnswer['x'], 'y' => (float) $decodedAnswer['y']]
                      : null;
                ?>
                <div style="padding:14px; border:1px solid var(--border); border-left:4px solid <?= $isAdjusted ? '#6366f1' : ($isOk ? 'var(--success)' : 'var(--danger)') ?>; border-radius:10px; background:var(--surface-alt);">
                  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px;">
                    <div class="actions-inline">
                      <span class="badge badge-blue">Q<?= (int) $row['position'] ?></span>
                      <span class="badge badge-gray"><?= e(gradeTypeLabel((string) $row['type'])) ?></span>
                      <span class="badge <?= $isOk ? 'badge-green' : 'badge-red' ?>">
                        <?= e(formatScore((float) $row['points_earned'])) ?> / <?= e(formatScore($maxPts)) ?> pt
                      </span>
                      <?php if ($isAdjusted): ?>
                        <span class="badge badge-live">Ajustée manuellement</span>
                      <?php endif; ?>
                      <?php if ((int) $row['cheat_flagged'] === 1): ?>
                        <span class="badge badge-red" title="La note manuelle prévaut sur la pénalité automatique">Sortie d'écran : <?= e((string) $row['cheat_details']) ?></span>
                      <?php endif; ?>
                    </div>
                  </div>
                  <p style="font-weight:600; margin:8px 0 4px;"><?= e($row['prompt']) ?></p>

                  <?php if ((string) $row['type'] === 'hotspot' && !empty($row['image_filename']) && count($hotspotZones) > 0): ?>
                    <div style="margin:10px 0;">
                      <?= renderHotspotReviewHtml(
                          '/image.php?session=' . rawurlencode($sessionCode) . '&file=' . rawurlencode((string) $row['image_filename']),
                          $hotspotZones,
                          $studentClick,
                          $isOk
                      ) ?>
                    </div>
                  <?php elseif (!empty($row['image_filename'])): ?>
                    <img src="/image.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;file=<?= e(rawurlencode((string) $row['image_filename'])) ?>" alt="Illustration question" style="max-height:150px; border-radius:8px; border:1px solid var(--border); margin:8px 0;">
                  <?php endif; ?>

                  <p style="margin:2px 0; font-size:0.9rem;"><strong>Réponse élève :</strong> <?= e((string) $row['answer_display']) ?></p>
                  <p style="margin:2px 0 10px; font-size:0.9rem; color:var(--text-muted);"><strong>Attendu :</strong> <?= e($expectedDisp) ?></p>

                  <?php if ((int) $row['cheat_flagged'] === 1): ?>
                    <p class="form-hint" style="margin:0 0 8px; color:var(--text-muted);">Note : en cas d'ajustement manuel, votre note prévaut sur la pénalité liée à la sortie d'écran.</p>
                  <?php endif; ?>

                  <div class="form-grid" style="margin-top:8px; align-items:end;">
                    <div class="form-group" style="margin-bottom:0;">
                      <label class="form-label" for="score-<?= $qid ?>" style="font-size:0.86rem;">Note attribuée (0 à <?= e(formatScore($maxPts)) ?>)</label>
                      <div class="grade-score-row">
                        <input class="input grade-score-input" type="number" step="0.01" min="0" max="<?= e((string) $maxPts) ?>" id="score-<?= $qid ?>" name="grades[<?= $qid ?>][score]" value="<?= e($currentVal) ?>" style="min-height:38px; font-size:0.95rem; width:96px;">
                        <span class="muted" style="font-size:0.86rem;">/ <?= e(formatScore($maxPts)) ?> pt</span>
                        <button type="button" class="btn btn-success btn-sm" data-override-qid="<?= $qid ?>" data-override-score="<?= e((string) $maxPts) ?>" data-comment-id="comment-<?= $qid ?>"
                                data-tooltip-title="Valider la réponse"
                                data-tooltip="Attribue immédiatement le maximum de points (<?= e(formatScore($maxPts)) ?> pt) en ajustement manuel.">
                          <?= trainerSvg('check', 14) ?>
                          <span>Valider (Max)</span>
                        </button>
                        <button type="button" class="btn btn-danger btn-sm" data-override-qid="<?= $qid ?>" data-override-score="0" data-comment-id="comment-<?= $qid ?>"
                                data-tooltip-title="Invalider la réponse"
                                data-tooltip="Attribue immédiatement 0 point en ajustement manuel.">
                          <?= trainerSvg('x', 14) ?>
                          <span>Invalider (0)</span>
                        </button>
                        <?php if ($isAdjusted): ?>
                          <button type="button" class="btn btn-ghost btn-sm" data-reset-auto-qid="<?= $qid ?>"
                                  data-tooltip-title="Rétablir note automatique"
                                  data-tooltip="Annule l'ajustement manuel et recalcule cette question selon la correction automatique.">
                            <?= trainerSvg('rotate-ccw', 14) ?>
                            <span>Rétablir note auto</span>
                          </button>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                      <label class="form-label" for="comment-<?= $qid ?>" style="font-size:0.86rem;">Commentaire correcteur (optionnel)</label>
                      <textarea class="textarea" id="comment-<?= $qid ?>" name="grades[<?= $qid ?>][comment]" rows="1" style="min-height:38px; padding:7px 10px; font-size:0.88rem;" placeholder="Justification ou remarque…"><?= e((string) $row['manual_comment']) ?></textarea>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </details>
        <?php endif; ?>

        <?php if (count($openAnswers) === 0 && count($otherAnswers) > 0): ?>
          <div style="margin: 16px 0 24px;">
            <button class="btn btn-primary" type="submit"
                    data-tooltip-title="Enregistrer les notes"
                    data-tooltip="Sauvegarde vos ajustements manuels et recalcule le total et le statut Acquis / Non acquis.">
              <?= trainerSvg('save', 15) ?>
              <span>Enregistrer les notes et recalculer le total</span>
            </button>
          </div>
        <?php endif; ?>
      </form>

      <!-- Formulaire caché dédié pour les actions rapides unitaires (évite les <form> imbriqués) -->
      <form id="grade-single-action-form" method="post" action="/trainer/grade.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;attempt=<?= (int) $selectedAttempt['id'] ?>" class="hidden">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="session_code" value="<?= e($sessionCode) ?>">
        <input type="hidden" name="attempt_id" value="<?= (int) $selectedAttempt['id'] ?>">
        <input type="hidden" name="action" id="single-action-type" value="">
        <input type="hidden" name="question_id" id="single-action-qid" value="">
        <input type="hidden" name="score" id="single-action-score" value="">
        <input type="hidden" name="comment" id="single-action-comment" value="">
      </form>
    <?php endif; ?>
  </main>
  <script>
    (function () {
      document.querySelectorAll('button[data-quick-score][data-target]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var input = document.getElementById(btn.getAttribute('data-target'));
          if (!input) return;
          input.value = btn.getAttribute('data-quick-score');
          input.dispatchEvent(new Event('input', { bubbles: true }));
          input.focus();
        });
      });

      var singleForm = document.getElementById('grade-single-action-form');
      var singleType = document.getElementById('single-action-type');
      var singleQid = document.getElementById('single-action-qid');
      var singleScore = document.getElementById('single-action-score');
      var singleComment = document.getElementById('single-action-comment');

      document.querySelectorAll('button[data-override-qid]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          if (!singleForm) return;
          var commentEl = document.getElementById(btn.getAttribute('data-comment-id') || '');
          singleType.value = 'override_single';
          singleQid.value = btn.getAttribute('data-override-qid') || '';
          singleScore.value = btn.getAttribute('data-override-score') || '0';
          singleComment.value = commentEl ? commentEl.value : '';
          singleForm.submit();
        });
      });

      document.querySelectorAll('button[data-reset-auto-qid]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          if (!singleForm) return;
          if (!window.confirm('Rétablir la correction automatique sur cette question ? L\'ajustement manuel sera annulé.')) {
            return;
          }
          singleType.value = 'reset_auto';
          singleQid.value = btn.getAttribute('data-reset-auto-qid') || '';
          singleScore.value = '';
          singleComment.value = '';
          singleForm.submit();
        });
      });
    })();
  </script>
</body>
</html>
