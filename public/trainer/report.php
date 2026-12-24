<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/grading.php';
require_once dirname(__DIR__, 2) . '/src/report_render.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
if ($sessionCode === '') {
    http_response_code(400);
    exit('Paramètre session manquant.');
}

try {
    $session = assertSessionOwnership($pdo, $sessionCode, $trainerId);
} catch (RuntimeException $e) {
    $httpCode = ($e->getCode() === 403 || $e->getCode() === 404) ? $e->getCode() : 403;
    http_response_code($httpCode);
    exit(e($e->getMessage()));
}

$sessionId = (int) $session['id'];
$attemptId = isset($_GET['attempt']) ? (int) $_GET['attempt'] : 0;
$isIndividual = $attemptId > 0;
$isAllCopies = (!$isIndividual && (string) ($_GET['all'] ?? '') === '1');

$attempt = null;
$answers = [];
$focusEvents = [];
$allCopies = [];
$classAttempts = [];
$classKpis = [];
$questionAnalytics = [];

if ($isIndividual) {
    $aStmt = $pdo->prepare('SELECT * FROM attempts WHERE id = :aid AND session_id = :sid LIMIT 1');
    $aStmt->execute([':aid' => $attemptId, ':sid' => $sessionId]);
    $attempt = $aStmt->fetch();
    if ($attempt === false) {
        http_response_code(404);
        exit('Copie élève introuvable dans cette session.');
    }

    $aaStmt = $pdo->prepare(
        'SELECT q.position, q.type, q.prompt, q.options_json, q.correct_json, q.explanation, q.image_filename,
                aa.answer_json, aa.answer_display, aa.is_correct_raw, aa.cheat_flagged, aa.cheat_details,
                aa.points_earned, aa.points_max, aa.manual_score, aa.manual_comment, aa.needs_manual_grading
         FROM attempt_answers aa
         INNER JOIN questions q ON q.id = aa.question_id
         WHERE aa.attempt_id = :aid
         ORDER BY q.position ASC'
    );
    $aaStmt->execute([':aid' => $attemptId]);
    $answers = $aaStmt->fetchAll();

    $fStmt = $pdo->prepare(
        'SELECT fe.*, q.position AS q_pos
         FROM focus_events fe
         LEFT JOIN questions q ON q.id = fe.question_id
         WHERE fe.attempt_id = :aid AND fe.is_flagged = 1
         ORDER BY fe.id ASC'
    );
    $fStmt->execute([':aid' => $attemptId]);
    $focusEvents = $fStmt->fetchAll();
} elseif ($isAllCopies) {
    $allCopies = loadAllSubmittedAttemptsForReport($pdo, $sessionId);
} else {
    $classData = loadClassReportData($pdo, $sessionId);
    $classAttempts = $classData['class_attempts'];
    $classKpis = $classData['class_kpis'];
    $questionAnalytics = $classData['question_analytics'];
}

$brandLogoUrl = getCustomBrandLogoUrl();
$imageResolver = static fn(string $file): string => '/image.php?session=' . rawurlencode($sessionCode) . '&file=' . rawurlencode($file);

$navActive = 'import';
if ($isIndividual) {
    $pageTitle = 'Bilan ' . $attempt['last_name'] . ' ' . $attempt['first_name'] . ' — ' . $session['code'];
} elseif ($isAllCopies) {
    $pageTitle = 'Toutes les copies (' . count($allCopies) . ') — ' . $session['code'];
} else {
    $pageTitle = 'Rapport de classe — ' . $session['code'];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
  <style><?= getReportInlineCss() ?></style>
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">
    <div class="no-print" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
      <div class="actions-inline">
        <a class="btn btn-secondary btn-sm" href="/trainer/import.php?session=<?= e(rawurlencode($sessionCode)) ?>"
           data-tooltip-title="Retour à la session"
           data-tooltip="Revenir au QR code et au suivi en direct de cette session.">
          <?= trainerSvg('arrow-left', 14) ?>
          <span>Retour à la session</span>
        </a>
        <?php if ($isIndividual): ?>
          <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode($sessionCode)) ?>"
             data-tooltip-title="Rapport de classe"
             data-tooltip="Afficher la synthèse imprimable de toute la classe.">
            <?= trainerSvg('bar-chart', 14) ?>
            <span>Rapport de classe</span>
          </a>
          <a class="btn btn-secondary btn-sm" href="/trainer/grade.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;attempt=<?= (int) $attempt['id'] ?>"
             data-tooltip-title="Correction manuelle"
             data-tooltip="Noter ou ajuster les questions de cette copie.">
            <?= trainerSvg('edit', 14) ?>
            <span>Corriger manuellement</span>
          </a>
        <?php elseif ($isAllCopies): ?>
          <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode($sessionCode)) ?>"
             data-tooltip-title="Rapport de classe"
             data-tooltip="Afficher la synthèse du classement et des statistiques par question.">
            <?= trainerSvg('bar-chart', 14) ?>
            <span>Rapport de classe</span>
          </a>
          <?php if (count($allCopies) > 0): ?>
            <a class="btn btn-success btn-sm" href="/trainer/report_zip.php?session=<?= e(rawurlencode($sessionCode)) ?>"
               data-tooltip-title="Pack copies (.zip)"
               data-tooltip="Télécharge une archive ZIP contenant 1 fichier HTML autonome par élève (CSS, logo et images Hotspot inclus) + la synthèse de classe.">
              <?= trainerSvg('archive', 14) ?>
              <span>Télécharger en ZIP (1 fichier / élève)</span>
            </a>
          <?php endif; ?>
        <?php else: ?>
          <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode($sessionCode)) ?>&amp;all=1"
             data-tooltip-title="Toutes les copies (PDF)"
             data-tooltip="Prépare un seul document imprimable regroupant toutes les copies soumises (1 élève par page A4).">
            <?= trainerSvg('layers', 14) ?>
            <span>Toutes les copies (PDF)</span>
          </a>
          <a class="btn btn-secondary btn-sm" href="/trainer/report_zip.php?session=<?= e(rawurlencode($sessionCode)) ?>"
             data-tooltip-title="Pack copies (.zip)"
             data-tooltip="Télécharge une archive ZIP avec 1 fichier HTML autonome par élève (idéal pour dépôt sur ENT / Pronote) + la synthèse de classe.">
            <?= trainerSvg('archive', 14) ?>
            <span>Pack copies (.zip)</span>
          </a>
          <a class="btn btn-success btn-sm" href="/trainer/export.php?session=<?= e(rawurlencode($sessionCode)) ?>"
             data-tooltip-title="Exporter CSV"
             data-tooltip="Télécharge le bilan complet au format CSV compatible Microsoft Excel (point-virgule, UTF-8).">
            <?= trainerSvg('file-spreadsheet', 14) ?>
            <span>Exporter CSV</span>
          </a>
        <?php endif; ?>
      </div>
      <button type="button" class="btn btn-primary" onclick="window.print()"
              data-tooltip-title="Imprimer ou PDF"
              data-tooltip="Ouvre la fenêtre d'impression du navigateur (choisissez « Enregistrer au format PDF » pour archiver le document).">
        <?= trainerSvg('printer', 15) ?>
        <span><?= $isAllCopies ? 'Imprimer / Enregistrer tout en PDF' : 'Imprimer / Enregistrer en PDF' ?></span>
      </button>
    </div>

    <?php if ($isIndividual): ?>
      <article class="report-sheet">
        <?= renderIndividualAttemptReportInner($session, $attempt, $answers, $focusEvents, $imageResolver, $brandLogoUrl) ?>
      </article>
    <?php elseif ($isAllCopies): ?>
      <?php if (count($allCopies) === 0): ?>
        <section class="card empty-state-card">
          <div class="empty-state-icon" aria-hidden="true"><?= trainerSvg('inbox', 24) ?></div>
          <h2 class="card-title" style="margin:0 0 6px;">Aucune copie soumise</h2>
          <p class="muted" style="margin:0 0 14px;">Les copies apparaîtront ici dès que les élèves auront envoyé leur évaluation.</p>
          <a class="btn btn-secondary btn-sm" href="/trainer/import.php?session=<?= e(rawurlencode($sessionCode)) ?>">Retour à la session</a>
        </section>
      <?php else: ?>
        <div class="alert alert-info no-print" role="status" style="margin-bottom:14px;">
          <strong><?= count($allCopies) ?> copie(s) soumise(s)</strong> (ordre alphabétique) — un saut de page automatique est inséré entre chaque élève lors de l'impression ou de l'enregistrement en PDF.
        </div>
        <?php foreach ($allCopies as $entry): ?>
          <article class="report-sheet report-sheet-page">
            <?= renderIndividualAttemptReportInner($session, $entry['attempt'], $entry['answers'], $entry['focus_events'], $imageResolver, $brandLogoUrl) ?>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    <?php else: ?>
      <article class="report-sheet">
        <?= renderClassReportInner($session, $classAttempts, $classKpis, $questionAnalytics, $brandLogoUrl, true, $sessionCode) ?>
      </article>
    <?php endif; ?>
  </main>
</body>
</html>
