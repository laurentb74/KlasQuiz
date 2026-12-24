<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/zip_package.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/library.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);
$csrf = getCsrfToken();

$flashSuccess = '';
$flashError = '';

if (isset($_GET['msg']) && is_string($_GET['msg'])) {
    $msgMap = [
        'created' => 'Session créée avec succès. Le QR code et le tableau de bord en direct sont prêts.',
        'toggled' => 'Statut d\'ouverture de la session mis à jour.',
        'attempt_deleted' => 'La copie a été supprimée (l\'élève peut repasser l\'évaluation si la session est ouverte).',
        'session_purged' => 'Session et données élèves associées supprimées définitivement (purge RGPD).',
    ];
    $flashSuccess = $msgMap[$_GET['msg']] ?? '';
}

function parseSessionParamsFromPost(): array
{
    $penaltyMode = (string) ($_POST['penalty_mode'] ?? 'question_zero');
    if (!in_array($penaltyMode, ['question_zero', 'log_only', 'none'], true)) {
        $penaltyMode = 'question_zero';
    }

    $feedbackMode = (string) ($_POST['feedback_mode'] ?? 'hidden');
    if (!in_array($feedbackMode, ['hidden', 'score_only', 'detailed'], true)) {
        $feedbackMode = 'hidden';
    }

    $rawScale = str_replace(',', '.', trim((string) ($_POST['target_scale'] ?? '')));
    $targetScale = null;
    if ($rawScale !== '') {
        if (!is_numeric($rawScale) || (float) $rawScale <= 0 || (float) $rawScale > 1000) {
            throw new InvalidArgumentException('Le barème cible doit être un nombre positif (ex : 20).');
        }
        $targetScale = round((float) $rawScale, 2);
    }

    $rawPass = str_replace(',', '.', trim((string) ($_POST['pass_threshold_pct'] ?? '50')));
    $passThresholdPct = is_numeric($rawPass) ? max(0.0, min(100.0, round((float) $rawPass, 2))) : 50.0;

    $rawGraceMs = trim((string) ($_POST['grace_ms'] ?? (string) defaultGraceMs()));
    $graceMs = ctype_digit($rawGraceMs) ? max(0, min((int) $rawGraceMs, 30000)) : defaultGraceMs();

    $rawGlobalMin = str_replace(',', '.', trim((string) ($_POST['global_time_limit_min'] ?? '')));
    $globalTimeLimitSec = null;
    if ($rawGlobalMin !== '' && $rawGlobalMin !== '0') {
        if (!is_numeric($rawGlobalMin) || (float) $rawGlobalMin <= 0 || (float) $rawGlobalMin > 1440) {
            throw new InvalidArgumentException('La durée globale doit être un nombre de minutes positif (max 1440 min).');
        }
        $globalTimeLimitSec = (int) round((float) $rawGlobalMin * 60);
    }

    $rawDraw = trim((string) ($_POST['question_draw_count'] ?? ''));
    $drawCount = ($rawDraw !== '' && ctype_digit($rawDraw) && (int) $rawDraw > 0) ? (int) $rawDraw : null;

    return [
        'title' => trim((string) ($_POST['title'] ?? '')),
        'code' => trim((string) ($_POST['code'] ?? '')),
        'penalty_mode' => $penaltyMode,
        'target_scale' => $targetScale,
        'pass_threshold_pct' => $passThresholdPct,
        'feedback_mode' => $feedbackMode,
        'grace_ms' => $graceMs,
        'global_time_limit_sec' => $globalTimeLimitSec,
        'question_draw_count' => $drawCount,
        'shuffle_questions' => isset($_POST['shuffle_questions']) ? 1 : 0,
        'shuffle_options' => isset($_POST['shuffle_options']) ? 1 : 0,
    ];
}

function parseLiveTimerFromPost(): ?int
{
    $raw = trim((string) ($_POST['live_question_timer_sec'] ?? ''));
    if ($raw === '' || $raw === '0') {
        return null;
    }
    if ($raw === '-1') {
        return -1;
    }
    if (ctype_digit($raw)) {
        $sec = (int) $raw;
        return ($sec >= 5 && $sec <= 3600) ? $sec : null;
    }
    return null;
}

// Traitement des actions POST du formateur
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $flashError = 'Jeton de sécurité CSRF invalide. Rechargez la page et réessayez.';
    } else {
        $action = (string) ($_POST['action'] ?? 'create_session');

        try {
            if ($action === 'launch_live_library') {
                $qid = (int) ($_POST['questionnaire_id'] ?? 0);
                if ($qid <= 0) {
                    throw new InvalidArgumentException('Veuillez sélectionner un questionnaire dans votre bibliothèque.');
                }
                $opts = [
                    'title' => trim((string) ($_POST['title'] ?? '')),
                    'code' => trim((string) ($_POST['code'] ?? '')),
                    'penalty_mode' => 'none',
                    'feedback_mode' => 'detailed',
                    'shuffle_questions' => 0,
                    'shuffle_options' => isset($_POST['shuffle_options']) ? 1 : 0,
                    'session_mode' => 'live',
                    'live_gamified' => isset($_POST['live_gamified']) ? 1 : 0,
                    'live_question_timer_sec' => parseLiveTimerFromPost(),
                ];
                $code = createSessionFromQuestionnaire($pdo, $qid, $trainerId, $opts);
                header('Location: /trainer/live.php?session=' . rawurlencode($code));
                exit;
            }

            if ($action === 'create_live_session') {
                $title = trim((string) ($_POST['title'] ?? ''));
                if ($title === '') {
                    throw new InvalidArgumentException('Veuillez indiquer un titre pour le quiz en direct.');
                }
                if (!isset($_FILES['questions_file']) || !is_array($_FILES['questions_file']) || $_FILES['questions_file']['error'] !== UPLOAD_ERR_OK) {
                    throw new InvalidArgumentException('Veuillez sélectionner un fichier CSV (;), JSON ou ZIP All-in-One valide.');
                }

                $origFilename = basename((string) $_FILES['questions_file']['name']);
                $tmpPath = (string) $_FILES['questions_file']['tmp_name'];
                $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));

                $uploadedImages = collectUploadedImages($_FILES['question_images'] ?? null);
                $uploadedFiles = collectUploadedAttachments($_FILES['question_files'] ?? null);
                if ($ext === 'zip') {
                    $zipPkg = extractZipPackage($tmpPath);
                    $parsedQuestions = $zipPkg['questions'];
                    $archiveSourceName = $zipPkg['source_filename'];
                    $rawContent = $zipPkg['raw_content'];
                    $imagesMap = array_merge($zipPkg['images'], $uploadedImages);
                    $attachmentsMap = array_merge($zipPkg['attachments'] ?? [], $uploadedFiles);
                } else {
                    $rawContent = file_get_contents($tmpPath);
                    if ($rawContent === false || trim($rawContent) === '') {
                        throw new InvalidArgumentException('Le fichier envoyé est vide ou illisible.');
                    }
                    $package = parseQuestionsPackage($rawContent, $origFilename);
                    $parsedQuestions = $package['questions'];
                    $archiveSourceName = $origFilename;
                    $imagesMap = $uploadedImages;
                    $attachmentsMap = $uploadedFiles;
                }

                $code = persistNewSession(
                    $pdo,
                    $title,
                    trim((string) ($_POST['code'] ?? '')),
                    'none',
                    null,
                    defaultGraceMs(),
                    0,
                    isset($_POST['shuffle_options']) ? 1 : 0,
                    null,
                    $archiveSourceName,
                    $rawContent,
                    $parsedQuestions,
                    $imagesMap,
                    $trainerId,
                    null,
                    50.0,
                    'detailed',
                    null,
                    $attachmentsMap,
                    'live',
                    isset($_POST['live_gamified']) ? 1 : 0,
                    parseLiveTimerFromPost()
                );

                header('Location: /trainer/live.php?session=' . rawurlencode($code));
                exit;
            }

            if ($action === 'launch_from_library') {
                $qid = (int) ($_POST['questionnaire_id'] ?? 0);
                if ($qid <= 0) {
                    throw new InvalidArgumentException('Veuillez sélectionner un questionnaire dans votre bibliothèque.');
                }
                $opts = parseSessionParamsFromPost();
                if ($opts['global_time_limit_sec'] === null && !isset($_POST['override_global_time'])) {
                    unset($opts['global_time_limit_sec']);
                }
                $code = createSessionFromQuestionnaire($pdo, $qid, $trainerId, $opts);
                header('Location: /trainer/import.php?session=' . rawurlencode($code) . '&msg=created');
                exit;
            }

            if ($action === 'create_session') {
                $opts = parseSessionParamsFromPost();
                if ($opts['title'] === '') {
                    throw new InvalidArgumentException('Veuillez indiquer un titre pour la session d\'évaluation.');
                }
                if (!isset($_FILES['questions_file']) || !is_array($_FILES['questions_file']) || $_FILES['questions_file']['error'] !== UPLOAD_ERR_OK) {
                    throw new InvalidArgumentException('Veuillez sélectionner un fichier CSV (;), JSON ou ZIP All-in-One valide à importer.');
                }

                $origFilename = basename((string) $_FILES['questions_file']['name']);
                $tmpPath = (string) $_FILES['questions_file']['tmp_name'];
                $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));

                $uploadedImages = collectUploadedImages($_FILES['question_images'] ?? null);
                $uploadedFiles = collectUploadedAttachments($_FILES['question_files'] ?? null);
                if ($ext === 'zip') {
                    $zipPkg = extractZipPackage($tmpPath);
                    $parsedQuestions = $zipPkg['questions'];
                    $globalTimeLimitSec = $opts['global_time_limit_sec'] ?? $zipPkg['global_time_limit_sec'];
                    $archiveSourceName = $zipPkg['source_filename'];
                    $rawContent = $zipPkg['raw_content'];
                    $imagesMap = array_merge($zipPkg['images'], $uploadedImages);
                    $attachmentsMap = array_merge($zipPkg['attachments'] ?? [], $uploadedFiles);
                } else {
                    $rawContent = file_get_contents($tmpPath);
                    if ($rawContent === false || trim($rawContent) === '') {
                        throw new InvalidArgumentException('Le fichier envoyé est vide ou illisible.');
                    }
                    $package = parseQuestionsPackage($rawContent, $origFilename);
                    $parsedQuestions = $package['questions'];
                    $globalTimeLimitSec = $opts['global_time_limit_sec'] ?? $package['global_time_limit_sec'];
                    $archiveSourceName = $origFilename;
                    $imagesMap = $uploadedImages;
                    $attachmentsMap = $uploadedFiles;
                }

                $code = persistNewSession(
                    $pdo,
                    $opts['title'],
                    $opts['code'],
                    $opts['penalty_mode'],
                    $opts['target_scale'],
                    $opts['grace_ms'],
                    $opts['shuffle_questions'],
                    $opts['shuffle_options'],
                    $globalTimeLimitSec,
                    $archiveSourceName,
                    $rawContent,
                    $parsedQuestions,
                    $imagesMap,
                    $trainerId,
                    null,
                    $opts['pass_threshold_pct'],
                    $opts['feedback_mode'],
                    $opts['question_draw_count'],
                    $attachmentsMap
                );

                header('Location: /trainer/import.php?session=' . rawurlencode($code) . '&msg=created');
                exit;
            }

            if ($action === 'toggle_session') {
                $sessCode = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
                assertSessionOwnership($pdo, $sessCode, $trainerId);
                $stmt = $pdo->prepare('UPDATE sessions SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE code = :code AND trainer_id = :tid');
                $stmt->execute([':code' => $sessCode, ':tid' => $trainerId]);
                header('Location: /trainer/import.php?session=' . rawurlencode($sessCode) . '&msg=toggled');
                exit;
            }

            if ($action === 'delete_attempt') {
                $sessCode = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
                $sessionOwned = assertSessionOwnership($pdo, $sessCode, $trainerId);
                $attemptId = (int) ($_POST['attempt_id'] ?? 0);
                if ($attemptId > 0) {
                    $del = $pdo->prepare('DELETE FROM attempts WHERE id = :aid AND session_id = :sid');
                    $del->execute([':aid' => $attemptId, ':sid' => (int) $sessionOwned['id']]);
                }
                header('Location: /trainer/import.php?session=' . rawurlencode($sessCode) . '&msg=attempt_deleted');
                exit;
            }

            if ($action === 'purge_session') {
                $sessCode = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
                if ($sessCode !== '') {
                    assertSessionOwnership($pdo, $sessCode, $trainerId);
                    $del = $pdo->prepare('DELETE FROM sessions WHERE code = :code AND trainer_id = :tid');
                    $del->execute([':code' => $sessCode, ':tid' => $trainerId]);
                    deleteSessionImagesDir($sessCode);
                    deleteSessionFilesDir($sessCode);
                    if (function_exists('deleteSessionImportsArchive')) {
                        deleteSessionImportsArchive($sessCode);
                    }
                }
                header('Location: /trainer/import.php?msg=session_purged');
                exit;
            }
        } catch (Throwable $e) {
            $flashError = $e->getMessage();
        }
    }
}

// Questionnaires actifs/en veille du formateur pour lancement rapide
$libraryList = listQuestionnaires($pdo, $trainerId, 'active');
$preselectQid = isset($_GET['from_questionnaire']) && ctype_digit((string) $_GET['from_questionnaire'])
    ? (int) $_GET['from_questionnaire']
    : 0;
$preselectQuestionnaire = null;
if ($preselectQid > 0) {
    foreach ($libraryList as $item) {
        if ((int) $item['id'] === $preselectQid) {
            $preselectQuestionnaire = $item;
            break;
        }
    }
    if ($preselectQuestionnaire === null) {
        $ownedCandidate = getOwnedQuestionnaire($pdo, $preselectQid, $trainerId);
        if ($ownedCandidate !== null) {
            $ownedCandidate['question_count'] = 0;
            $ownedCandidate['total_points'] = 0;
            $cntStmt = $pdo->prepare('SELECT COUNT(*) AS c, COALESCE(SUM(points), 0) AS p FROM questionnaire_questions WHERE questionnaire_id = :qid');
            $cntStmt->execute([':qid' => $preselectQid]);
            $cp = $cntStmt->fetch();
            $ownedCandidate['question_count'] = (int) ($cp['c'] ?? 0);
            $ownedCandidate['total_points'] = (float) ($cp['p'] ?? 0);
            array_unshift($libraryList, $ownedCandidate);
            $preselectQuestionnaire = $ownedCandidate;
        }
    }
}

$activeModeTab = (($_GET['mode'] ?? '') === 'live') ? 'live' : 'exam';
if (isset($_POST['action']) && in_array($_POST['action'], ['launch_live_library', 'create_live_session'], true)) {
    $activeModeTab = 'live';
}

$activeCreateTab = ($preselectQid > 0 || count($libraryList) > 0) ? 'library' : 'direct';
if (isset($_POST['action']) && in_array($_POST['action'], ['create_session', 'create_live_session'], true)) {
    $activeCreateTab = 'direct';
}

// Charger UNIQUEMENT les sessions du formateur connecté
$sStmt = $pdo->prepare(
    "SELECT s.*,
            (SELECT COUNT(*) FROM questions q WHERE q.session_id = s.id) AS question_count,
            (SELECT COALESCE(SUM(q.points), 0) FROM questions q WHERE q.session_id = s.id) AS total_points,
            (SELECT COUNT(*) FROM attempts a WHERE a.session_id = s.id AND a.status = 'submitted') AS submitted_count,
            (SELECT COUNT(*) FROM attempts a WHERE a.session_id = s.id AND a.status = 'in_progress') AS in_progress_count,
            (SELECT COALESCE(SUM(a.focus_loss_count), 0) FROM attempts a WHERE a.session_id = s.id) AS total_alerts,
            (SELECT COUNT(*) FROM attempts a WHERE a.session_id = s.id AND a.needs_manual_grading = 1) AS pending_manual_count,
            (SELECT COUNT(*) FROM live_participants lp WHERE lp.session_id = s.id AND lp.is_kicked = 0) AS live_participant_count
     FROM sessions s
     WHERE s.trainer_id = :tid
     ORDER BY s.id DESC"
);
$sStmt->execute([':tid' => $trainerId]);
$sessions = $sStmt->fetchAll();

// Sélectionner la session demandée ou la plus récente évaluation notée (strictement parmi ses sessions)
$selectedCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
$selectedSession = null;
foreach ($sessions as $s) {
    if ($selectedCode !== '') {
        if ($s['code'] === $selectedCode) {
            $selectedSession = $s;
            break;
        }
    } elseif (($s['session_mode'] ?? 'exam') !== 'live') {
        $selectedSession = $s;
        break;
    }
}
$selectedIsLive = $selectedSession !== null && (($selectedSession['session_mode'] ?? 'exam') === 'live');

$examUrl = $selectedSession !== null
    ? getBaseUrl() . '/exam.php?session=' . rawurlencode((string) $selectedSession['code'])
    : '';

function penaltyLabel(string $mode): string
{
    return match ($mode) {
        'question_zero' => '0 pt sur question quittée',
        'log_only' => 'Journalisation seule',
        'none' => 'Désactivé',
        default => $mode,
    };
}

function feedbackLabel(string $mode): string
{
    return match ($mode) {
        'detailed' => 'Corrigé détaillé',
        'score_only' => 'Score seul',
        default => 'Masqué',
    };
}

function liveStateLabel(string $state): string
{
    return match ($state) {
        'lobby' => 'Salle d\'attente',
        'question' => 'Question en cours',
        'reveal' => 'Correction affichée',
        'finished' => 'Terminé',
        default => $state,
    };
}

function formatDurationLabel(?int $seconds): string
{
    if ($seconds === null || $seconds <= 0) {
        return 'Sans limite';
    }
    $mins = intdiv($seconds, 60);
    $secs = $seconds % 60;
    if ($mins > 0 && $secs > 0) {
        return $mins . ' min ' . $secs . ' s';
    }
    return $mins > 0 ? $mins . ' min' : $secs . ' s';
}

$navActive = 'import';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Sessions &amp; Suivi en direct — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
  <style>
    .mode-switch {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 8px;
      margin-bottom: 14px;
      padding: 4px;
      background: var(--surface-alt);
      border: 1px solid var(--border);
      border-radius: 11px;
    }
    .mode-switch-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      padding: 9px 12px;
      border-radius: 8px;
      border: 1px solid transparent;
      background: transparent;
      color: var(--text-muted);
      font-weight: 700;
      font-size: 0.88rem;
      cursor: pointer;
    }
    .mode-switch-btn.is-active {
      background: #fff;
      color: var(--primary);
      border-color: var(--border);
      box-shadow: 0 2px 6px rgba(15, 23, 42, 0.06);
    }
    .mode-switch-btn.is-active[data-mode="live"] {
      color: #4338ca;
      border-color: #c7d2fe;
      background: #eef2ff;
    }
    .sessions-filter-bar {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      margin-bottom: 12px;
    }
    .sessions-filter-btn {
      padding: 5px 12px;
      border-radius: 999px;
      border: 1px solid var(--border);
      background: var(--surface-alt);
      color: var(--text-muted);
      font-weight: 600;
      font-size: 0.82rem;
      cursor: pointer;
    }
    .sessions-filter-btn.is-active {
      background: var(--primary);
      border-color: var(--primary);
      color: #fff;
    }
    .create-tabs {
      display: flex;
      gap: 6px;
      margin-bottom: 14px;
      border-bottom: 1px solid var(--border);
      padding-bottom: 10px;
    }
    .create-tab-btn {
      padding: 8px 14px;
      border-radius: 9px;
      border: 1px solid var(--border);
      background: var(--surface-alt);
      color: var(--text-muted);
      font-weight: 600;
      font-size: 0.88rem;
      cursor: pointer;
    }
    .create-tab-btn.is-active {
      background: var(--primary);
      border-color: var(--primary);
      color: #fff;
    }
    .live-kpis {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(125px, 1fr));
      gap: 10px;
      margin-bottom: 16px;
    }
    .live-kpi {
      background: var(--surface-alt);
      border: 1px solid var(--border);
      border-radius: var(--radius-sm);
      padding: 10px 12px;
    }
    .live-kpi-val {
      font-size: 1.35rem;
      font-weight: 800;
      color: var(--text);
      line-height: 1.2;
    }
    .live-kpi-lbl {
      font-size: 0.78rem;
      color: var(--text-muted);
    }
    .live-dot {
      display: inline-block;
      width: 9px;
      height: 9px;
      border-radius: 50%;
      background: #94a3b8;
      margin-right: 5px;
    }
    .live-dot.is-online {
      background: #16a34a;
      box-shadow: 0 0 0 3px rgba(22, 163, 74, 0.2);
    }
    .live-dot.is-idle {
      background: #d97706;
    }
    .mini-progress {
      width: 110px;
      height: 8px;
      background: #e2e8f0;
      border-radius: 999px;
      overflow: hidden;
      display: inline-block;
      vertical-align: middle;
    }
    .mini-progress > span {
      display: block;
      height: 100%;
      background: var(--primary);
      transition: width 0.25s ease;
    }
    .analytics-row {
      display: grid;
      grid-template-columns: 52px 1fr 180px 90px 70px;
      gap: 10px;
      align-items: center;
      padding: 9px 12px;
      border-bottom: 1px solid var(--border);
      font-size: 0.88rem;
    }
    .analytics-row:last-child {
      border-bottom: none;
    }
    .analytics-row.is-tricky {
      background: #fef2f2;
    }
    .analytics-bar-track {
      width: 100%;
      height: 12px;
      background: #e2e8f0;
      border-radius: 999px;
      overflow: hidden;
    }
    .analytics-bar-fill {
      height: 100%;
      border-radius: 999px;
      transition: width 0.3s ease;
    }
    @media (max-width: 720px) {
      .analytics-row {
        grid-template-columns: 44px 1fr;
        gap: 6px;
      }
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">
    <div style="margin-bottom: 16px;">
      <h1 style="margin: 0 0 4px; font-size: 1.45rem;">Sessions &amp; Suivi en direct</h1>
      <p class="muted" style="margin: 0;">Lancez une session depuis votre bibliothèque ou un fichier, projetez le QR code et suivez l'avancement de vos apprenants.</p>
    </div>

    <?php if ($flashSuccess !== ''): ?>
      <div class="alert alert-success no-print" role="status"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
      <div class="alert alert-danger no-print" role="alert"><?= e($flashError) ?></div>
    <?php endif; ?>

    <div class="grid-2">
      <!-- Création de session : Bibliothèque ou Import direct -->
      <section class="card no-print">
        <h2 class="card-title">Lancer une nouvelle session</h2>

        <div class="mode-switch" role="tablist" aria-label="Mode de session">
          <button type="button" class="mode-switch-btn <?= $activeModeTab === 'exam' ? 'is-active' : '' ?>" data-mode="exam" role="tab" aria-selected="<?= $activeModeTab === 'exam' ? 'true' : 'false' ?>"
                  data-tooltip-title="Évaluation notée"
                  data-tooltip="Session individuelle avec nom/prénom, suivi de sortie d'écran configurable, correction et exports CSV/PDF.">
            <?= trainerSvg('clipboard-check', 15) ?>
            <span>Évaluation notée</span>
          </button>
          <button type="button" class="mode-switch-btn <?= $activeModeTab === 'live' ? 'is-active' : '' ?>" data-mode="live" role="tab" aria-selected="<?= $activeModeTab === 'live' ? 'true' : 'false' ?>"
                  data-tooltip-title="Quiz en direct (Entraînement)"
                  data-tooltip="Animation collective au tableau avec pseudo, votes anonymisés et zéro note officielle ni suivi de sortie d'écran.">
            <?= trainerSvg('zap', 15) ?>
            <span>Quiz en direct (Entraînement)</span>
          </button>
        </div>

        <div id="mode-live-hint" class="alert alert-info <?= $activeModeTab === 'live' ? '' : 'hidden' ?>" style="background:#eef2ff; border-color:#c7d2fe; color:#312e81; padding:10px 12px; font-size:0.86rem;">
          <strong>Séance collective au tableau :</strong> code <code>LIVE-...</code>, pilotage question par question, votes anonymisés, <strong>zéro note officielle ni suivi de sortie d'écran</strong>.
        </div>

        <div class="create-tabs" role="tablist">
          <button type="button" class="create-tab-btn <?= $activeCreateTab === 'library' ? 'is-active' : '' ?>" data-tab-target="panel-library"
                  data-tooltip-title="Depuis ma Bibliothèque"
                  data-tooltip="Réutilise un modèle privé déjà enregistré pour créer une nouvelle session indépendante.">
            Depuis ma Bibliothèque (<?= count($libraryList) ?>)
          </button>
          <button type="button" class="create-tab-btn <?= $activeCreateTab === 'direct' ? 'is-active' : '' ?>" data-tab-target="panel-direct"
                  data-tooltip-title="Import direct"
                  data-tooltip="Importe un fichier CSV, JSON ou ZIP uniquement pour cette session, sans l'ajouter à la bibliothèque.">
            Import direct CSV / JSON / ZIP
          </button>
        </div>

        <!-- Chemin 1 : Depuis la bibliothèque -->
        <div id="panel-library" class="<?= $activeCreateTab === 'library' ? '' : 'hidden' ?>">
          <?php if (count($libraryList) === 0): ?>
            <div class="alert alert-info">
              Vous n'avez encore aucun questionnaire actif dans votre bibliothèque.
              <a href="/trainer/editor.php" style="font-weight:700;">Créer un questionnaire</a> ou utilisez l'onglet <strong>Import direct</strong>.
            </div>
          <?php else: ?>
            <form method="post" action="/trainer/import.php" id="form-lib-launch">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" id="lib-action-input" value="<?= $activeModeTab === 'live' ? 'launch_live_library' : 'launch_from_library' ?>">

              <div class="form-group">
                <label class="form-label" for="lib-qid">Questionnaire source *</label>
                <select class="select" id="lib-qid" name="questionnaire_id" required>
                  <?php foreach ($libraryList as $lq): ?>
                    <option value="<?= (int) $lq['id'] ?>"
                            data-title="<?= e($lq['title']) ?>"
                            data-pass="<?= e((string) ($lq['pass_threshold_pct'] ?? 50)) ?>"
                            data-gmin="<?= $lq['global_time_limit_sec'] !== null ? e((string) round(((int) $lq['global_time_limit_sec']) / 60, 2)) : '' ?>"
                            <?= $preselectQid === (int) $lq['id'] ? 'selected' : '' ?>>
                      <?= e($lq['title']) ?> (<?= (int) $lq['question_count'] ?> Q, <?= e(formatScore((float) $lq['total_points'])) ?> pts)
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group">
                <label class="form-label" for="lib-title">Titre de la session (optionnel — reprend le titre du questionnaire)</label>
                <input class="input" type="text" id="lib-title" name="title" placeholder="Ex : Évaluation Chap. 3 — Groupe B" value="<?= e($preselectQuestionnaire['title'] ?? '') ?>">
              </div>

              <!-- Champs spécifiques Quiz en direct -->
              <div class="live-only-fields <?= $activeModeTab === 'live' ? '' : 'hidden' ?>">
                <div class="form-group">
                  <label class="form-label" for="lib-live-timer">Chrono par question</label>
                  <select class="select" id="lib-live-timer" name="live_question_timer_sec">
                    <option value="" selected>Libre — pilotage manuel au tableau</option>
                    <option value="20">20 secondes par question</option>
                    <option value="30">30 secondes par question</option>
                    <option value="45">45 secondes par question</option>
                    <option value="60">60 secondes par question</option>
                    <option value="-1">Chrono défini sur chaque question du modèle</option>
                  </select>
                </div>
                <div class="form-group">
                  <label class="checkbox-row">
                    <input type="checkbox" name="live_gamified" value="1">
                    <span><strong>Activer le mode ludique</strong> (points rapidité + podium Top 5)</span>
                  </label>
                  <label class="checkbox-row">
                    <input type="checkbox" name="shuffle_options" value="1" class="live-shuffle-opt">
                    <span>Mélanger l'ordre des choix QCM</span>
                  </label>
                </div>
              </div>

              <!-- Champs spécifiques Évaluation notée -->
              <div class="exam-only-fields <?= $activeModeTab === 'live' ? 'hidden' : '' ?>">
                <div class="form-grid">
                  <div class="form-group">
                    <label class="form-label" for="lib-gmin">Durée globale (min, optionnel)</label>
                    <input class="input" type="text" id="lib-gmin" name="global_time_limit_min" placeholder="Défaut du questionnaire">
                  </div>
                  <div class="form-group">
                    <label class="form-label" for="lib-feedback">Feedback élève</label>
                    <select class="select" id="lib-feedback" name="feedback_mode">
                      <option value="hidden" selected>Masqué (copie enregistrée)</option>
                      <option value="score_only">Score uniquement</option>
                      <option value="detailed">Corrigé détaillé + explications</option>
                    </select>
                  </div>
                </div>

                <div class="form-group">
                  <label class="form-label" for="lib-penalty">Gestion des sorties d'écran</label>
                  <select class="select" id="lib-penalty" name="penalty_mode">
                    <option value="question_zero" selected>0 pt sur la question quittée (recommandé)</option>
                    <option value="log_only">Journalisation seule (sans pénalité)</option>
                    <option value="none">Désactivé</option>
                  </select>
                </div>

                <details class="advanced-options">
                  <summary>
                    <span style="display:inline-flex; align-items:center; gap:7px;">
                      <?= trainerSvg('sliders', 15) ?>
                      <span>Options avancées (code, barème, seuil, tirage, tolérance, mélange)</span>
                    </span>
                    <?= trainerSvg('chevron-down', 16, 'advanced-chevron') ?>
                  </summary>
                  <div class="advanced-options-body">
                    <div class="form-grid" style="margin-top:10px;">
                      <div class="form-group">
                        <label class="form-label" for="lib-code">Code session (optionnel)</label>
                        <input class="input" type="text" id="lib-code" name="code" placeholder="Auto (ex : EVAL-A7K9M2)">
                      </div>
                      <div class="form-group">
                        <label class="form-label" for="lib-scale">Barème cible (optionnel)</label>
                        <input class="input" type="text" id="lib-scale" name="target_scale" placeholder="Ex : 20">
                      </div>
                    </div>

                    <div class="form-grid">
                      <div class="form-group">
                        <label class="form-label" for="lib-pass">Seuil d'acquisition (%)</label>
                        <input class="input" type="number" id="lib-pass" name="pass_threshold_pct" min="0" max="100" step="1" value="<?= e((string) ($preselectQuestionnaire['pass_threshold_pct'] ?? 50)) ?>">
                      </div>
                      <div class="form-group">
                        <label class="form-label" for="lib-draw">Tirage aléatoire (nb questions)</label>
                        <input class="input" type="number" id="lib-draw" name="question_draw_count" min="1" placeholder="Vide = toutes">
                      </div>
                    </div>

                    <div class="form-group">
                      <label class="form-label" for="lib-grace">Tolérance focus (ms)</label>
                      <input class="input" type="number" id="lib-grace" name="grace_ms" min="0" max="30000" step="100" value="<?= (int) defaultGraceMs() ?>">
                      <span class="form-hint">Délai ignoré avant de signaler une sortie d'écran (1000 ms = 1 s).</span>
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                      <label class="checkbox-row">
                        <input type="checkbox" name="shuffle_questions" value="1">
                        <span>Mélanger l'ordre des questions</span>
                      </label>
                      <label class="checkbox-row">
                        <input type="checkbox" name="shuffle_options" value="1" class="exam-shuffle-opt">
                        <span>Mélanger l'ordre des choix QCM</span>
                      </label>
                    </div>
                  </div>
                </details>
              </div>

              <button class="btn btn-primary btn-block" type="submit" id="lib-submit-btn"
                      data-tooltip-title="Lancer la session"
                      data-tooltip="Crée une session indépendante à partir du modèle sélectionné et génère son QR code.">
                <?= trainerSvg($activeModeTab === 'live' ? 'zap' : 'play', 15) ?>
                <span><?= $activeModeTab === 'live' ? 'Ouvrir le Quiz en direct au tableau' : 'Lancer la session &amp; générer le QR code' ?></span>
              </button>
            </form>
          <?php endif; ?>
        </div>

        <!-- Chemin 2 : Import direct -->
        <div id="panel-direct" class="<?= $activeCreateTab === 'direct' ? '' : 'hidden' ?>">
          <p class="muted" style="margin-top:0;">Importez directement un fichier <strong>CSV</strong> (<code>;</code>, UTF-8), <strong>JSON</strong> ou <strong>ZIP All-in-One</strong>.</p>
          <form method="post" action="/trainer/import.php" enctype="multipart/form-data" id="form-direct-launch">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" id="direct-action-input" value="<?= $activeModeTab === 'live' ? 'create_live_session' : 'create_session' ?>">

            <div class="form-group">
              <label class="form-label" for="questions_file">Fichier (.csv, .json ou .zip) *</label>
              <input class="input" type="file" id="questions_file" name="questions_file" accept=".csv,.json,.txt,.zip" required style="padding-top: 9px;">
            </div>

            <div class="form-group">
              <label class="form-label" for="question_images">Images associées (optionnel)</label>
              <input class="input" type="file" id="question_images" name="question_images[]" multiple accept="image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp" style="padding-top: 9px;">
            </div>

            <div class="form-group">
              <label class="form-label" for="question_files">Fichiers à télécharger (optionnel — Excel, PDF, CSV, ZIP…)</label>
              <input class="input" type="file" id="question_files" name="question_files[]" multiple style="padding-top: 9px;">
            </div>

            <div class="form-group">
              <label class="form-label" for="title">Titre de la session *</label>
              <input class="input" type="text" id="title" name="title" required placeholder="Ex : Évaluation TIM — Tableur" value="<?= e($_POST['title'] ?? '') ?>">
            </div>

            <!-- Champs spécifiques Quiz en direct -->
            <div class="live-only-fields <?= $activeModeTab === 'live' ? '' : 'hidden' ?>">
              <div class="form-group">
                <label class="form-label" for="direct-live-timer">Chrono par question</label>
                <select class="select" id="direct-live-timer" name="live_question_timer_sec">
                  <option value="" selected>Libre — pilotage manuel au tableau</option>
                  <option value="20">20 secondes par question</option>
                  <option value="30">30 secondes par question</option>
                  <option value="45">45 secondes par question</option>
                  <option value="60">60 secondes par question</option>
                  <option value="-1">Chrono défini sur chaque question du fichier</option>
                </select>
              </div>
              <div class="form-group">
                <label class="checkbox-row">
                  <input type="checkbox" name="live_gamified" value="1">
                  <span><strong>Activer le mode ludique</strong> (points rapidité + podium Top 5)</span>
                </label>
                <label class="checkbox-row">
                  <input type="checkbox" name="shuffle_options" value="1" class="live-shuffle-opt">
                  <span>Mélanger l'ordre des choix QCM</span>
                </label>
              </div>
            </div>

            <!-- Champs spécifiques Évaluation notée -->
            <div class="exam-only-fields <?= $activeModeTab === 'live' ? 'hidden' : '' ?>">
              <div class="form-grid">
                <div class="form-group">
                  <label class="form-label" for="global_time_limit_min">Durée globale (min)</label>
                  <input class="input" type="text" id="global_time_limit_min" name="global_time_limit_min" placeholder="Vide = sans limite" value="<?= e($_POST['global_time_limit_min'] ?? '') ?>">
                </div>
                <div class="form-group">
                  <label class="form-label" for="feedback_mode">Feedback élève</label>
                  <select class="select" id="feedback_mode" name="feedback_mode">
                    <option value="hidden" selected>Masqué</option>
                    <option value="score_only">Score uniquement</option>
                    <option value="detailed">Corrigé détaillé + explications</option>
                  </select>
                </div>
              </div>

              <div class="form-group">
                <label class="form-label" for="penalty_mode">Gestion des sorties d'écran</label>
                <select class="select" id="penalty_mode" name="penalty_mode">
                  <option value="question_zero" <?= (($_POST['penalty_mode'] ?? 'question_zero') === 'question_zero') ? 'selected' : '' ?>>0 pt sur la question quittée (recommandé)</option>
                  <option value="log_only" <?= (($_POST['penalty_mode'] ?? '') === 'log_only') ? 'selected' : '' ?>>Journalisation seule (sans pénalité)</option>
                  <option value="none" <?= (($_POST['penalty_mode'] ?? '') === 'none') ? 'selected' : '' ?>>Désactivé</option>
                </select>
              </div>

              <details class="advanced-options">
                <summary>
                  <span style="display:inline-flex; align-items:center; gap:7px;">
                    <?= trainerSvg('sliders', 15) ?>
                    <span>Options avancées (code, barème, seuil, tirage, tolérance, mélange)</span>
                  </span>
                  <?= trainerSvg('chevron-down', 16, 'advanced-chevron') ?>
                </summary>
                <div class="advanced-options-body">
                  <div class="form-grid" style="margin-top:10px;">
                    <div class="form-group">
                      <label class="form-label" for="code">Code session (optionnel)</label>
                      <input class="input" type="text" id="code" name="code" placeholder="Auto (ex : EVAL-A7K9M2)" value="<?= e($_POST['code'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                      <label class="form-label" for="target_scale">Barème cible (optionnel)</label>
                      <input class="input" type="text" id="target_scale" name="target_scale" placeholder="Ex : 20" value="<?= e($_POST['target_scale'] ?? '') ?>">
                    </div>
                  </div>

                  <div class="form-grid">
                    <div class="form-group">
                      <label class="form-label" for="pass_threshold_pct">Seuil d'acquisition (%)</label>
                      <input class="input" type="number" id="pass_threshold_pct" name="pass_threshold_pct" min="0" max="100" step="1" value="<?= e($_POST['pass_threshold_pct'] ?? '50') ?>">
                    </div>
                    <div class="form-group">
                      <label class="form-label" for="question_draw_count">Tirage aléatoire (nb questions)</label>
                      <input class="input" type="number" id="question_draw_count" name="question_draw_count" min="1" placeholder="Vide = toutes">
                    </div>
                  </div>

                  <div class="form-group">
                    <label class="form-label" for="grace_ms">Tolérance focus (ms)</label>
                    <input class="input" type="number" id="grace_ms" name="grace_ms" min="0" max="30000" step="100" value="<?= e($_POST['grace_ms'] ?? (string) defaultGraceMs()) ?>">
                    <span class="form-hint">Délai ignoré avant de signaler une sortie d'écran (1000 ms = 1 s).</span>
                  </div>

                  <div class="form-group" style="margin-bottom:0;">
                    <label class="checkbox-row">
                      <input type="checkbox" name="shuffle_questions" value="1" <?= isset($_POST['shuffle_questions']) ? 'checked' : '' ?>>
                      <span>Mélanger l'ordre des questions</span>
                    </label>
                    <label class="checkbox-row">
                      <input type="checkbox" name="shuffle_options" value="1" class="exam-shuffle-opt" <?= isset($_POST['shuffle_options']) ? 'checked' : '' ?>>
                      <span>Mélanger l'ordre des choix QCM</span>
                    </label>
                  </div>
                </div>
              </details>
            </div>

            <button class="btn btn-primary btn-block" type="submit" id="direct-submit-btn"
                    data-tooltip-title="Créer la session"
                    data-tooltip="Importe le fichier, crée une nouvelle session et génère le QR code.">
              <?= trainerSvg($activeModeTab === 'live' ? 'zap' : 'qr', 15) ?>
              <span><?= $activeModeTab === 'live' ? 'Importer &amp; ouvrir au tableau' : 'Créer la session et générer le QR code' ?></span>
            </button>
          </form>
        </div>
      </section>

      <!-- Affichage et téléchargement du QR Code -->
      <section class="card print-qr-only">
        <?php if ($selectedIsLive && $selectedSession !== null): ?>
          <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:10px;">
            <div>
              <span class="badge badge-live"><?= trainerSvg('zap', 12) ?> Quiz en direct</span>
              <h2 class="card-title" style="margin-top:6px;"><?= e($selectedSession['title']) ?></h2>
            </div>
            <span class="badge badge-blue" style="font-size:0.95rem;"><?= e($selectedSession['code']) ?></span>
          </div>
          <div class="empty-state-card" style="padding:26px 18px;">
            <div class="empty-state-icon" aria-hidden="true" style="background:#eef2ff; color:#4338ca;">
              <?= trainerSvg('zap', 26) ?>
            </div>
            <p style="margin:0 0 8px; font-weight:700;">Cette session est un Quiz en direct (Entraînement)</p>
            <p class="muted" style="margin:0 0 16px; font-size:0.9rem;">
              Ouvrez l'écran projecteur pour afficher le QR code, piloter les questions en direct et révéler les résultats collectifs.
            </p>
            <a class="btn btn-primary" href="/trainer/live.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>">
              <?= trainerSvg('play', 15) ?>
              <span>Ouvrir au tableau</span>
            </a>
          </div>
        <?php elseif ($selectedSession !== null): ?>
          <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:10px;">
            <div>
              <span class="badge <?= (int) $selectedSession['is_active'] === 1 ? 'badge-green' : 'badge-amber' ?>">
                <?= (int) $selectedSession['is_active'] === 1 ? 'Session ouverte' : 'Session clôturée' ?>
              </span>
              <h2 class="card-title" style="margin-top:6px;"><?= e($selectedSession['title']) ?></h2>
            </div>
            <span class="badge badge-blue" style="font-size:0.95rem;"><?= e($selectedSession['code']) ?></span>
          </div>

          <div class="qr-box">
            <canvas id="qr-canvas" class="qr-clickable" tabindex="0" role="button"
                    aria-label="QR Code vers l'évaluation <?= e($selectedSession['code']) ?> — cliquer pour agrandir en plein écran"
                    data-tooltip-title="Agrandir le QR code"
                    data-tooltip="Cliquez pour afficher le QR code en plein écran (scan de loin)."></canvas>
            <p style="margin: 12px 0 4px; font-weight: 700; font-size: 1.05rem;">
              Code session : <?= e($selectedSession['code']) ?>
            </p>
            <p class="muted" style="margin: 0; font-size: 0.85rem;">
              Scannez avec l'appareil photo de votre smartphone pour accéder à l'évaluation.
            </p>
            <div class="session-url-box no-print" id="session-url-text"><?= e($examUrl) ?></div>

            <div class="actions-inline no-print" style="justify-content:center; margin-top: 6px;">
              <button type="button" id="btn-copy-url" class="btn btn-secondary btn-sm"
                      data-tooltip-title="Copier le lien"
                      data-tooltip="Copie l'adresse directe de l'évaluation dans le presse-papiers pour la partager.">
                <?= trainerSvg('copy', 14) ?>
                <span>Copier le lien</span>
              </button>
              <button type="button" id="btn-download-qr" class="btn btn-primary btn-sm"
                      data-tooltip-title="Télécharger PNG"
                      data-tooltip="Enregistre le QR code au format image PNG pour l'insérer dans un diaporama ou un document.">
                <?= trainerSvg('download', 14) ?>
                <span>Télécharger PNG</span>
              </button>
              <button type="button" onclick="window.print()" class="btn btn-secondary btn-sm"
                      data-tooltip-title="Imprimer QR"
                      data-tooltip="Imprime une fiche propre contenant uniquement le QR code et le code session.">
                <?= trainerSvg('printer', 14) ?>
                <span>Imprimer QR</span>
              </button>
              <a class="btn btn-success btn-sm" href="/trainer/export.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>"
                 data-tooltip-title="Export CSV (Excel)"
                 data-tooltip="Télécharge le bilan complet au format CSV compatible Microsoft Excel (point-virgule, UTF-8).">
                <?= trainerSvg('file-spreadsheet', 14) ?>
                <span>CSV (Excel)</span>
              </a>
              <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>"
                 data-tooltip-title="Rapport de classe PDF"
                 data-tooltip="Ouvre la synthèse complète de la classe prête à imprimer ou enregistrer en PDF.">
                <?= trainerSvg('file-text', 14) ?>
                <span>Rapport PDF</span>
              </a>
            </div>
          </div>

          <p class="muted no-print" style="margin-top: 12px; font-size: 0.85rem;">
            <?= (int) $selectedSession['question_count'] ?> Q
            <?php if ($selectedSession['question_draw_count'] !== null): ?>
              (tirage <?= (int) $selectedSession['question_draw_count'] ?>)
            <?php endif; ?>
            &bull; <?= e(formatScore((float) $selectedSession['total_points'])) ?> pts
            <?php if ($selectedSession['target_scale'] !== null): ?>
              (ramené /<?= e(formatScore((float) $selectedSession['target_scale'])) ?>)
            <?php endif; ?>
            &bull; Seuil <?= e(formatScore((float) ($selectedSession['pass_threshold_pct'] ?? 50))) ?> %
            &bull; Feedback : <?= e(feedbackLabel((string) ($selectedSession['feedback_mode'] ?? 'hidden'))) ?>
            &bull; Sorties d'écran : <?= e(penaltyLabel((string) $selectedSession['penalty_mode'])) ?>
            &bull; Durée : <?= e(formatDurationLabel($selectedSession['global_time_limit_sec'] !== null ? (int) $selectedSession['global_time_limit_sec'] : null)) ?>
          </p>
        <?php else: ?>
          <h2 class="card-title">QR Code d'évaluation</h2>
          <div class="qr-box">
            <p class="muted">Aucune session créée pour le moment. Lancez un questionnaire depuis votre bibliothèque ou importez un fichier.</p>
          </div>
        <?php endif; ?>
      </section>
    </div>

    <!-- Tableau de bord LIVE pour la session sélectionnée (évaluation notée uniquement) -->
    <?php if ($selectedSession !== null && !$selectedIsLive): ?>
      <section class="card no-print" id="live-dashboard">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
          <div>
            <h2 class="card-title" style="margin:0;">
              Suivi en direct — <?= e($selectedSession['code']) ?>
            </h2>
            <span class="muted" style="font-size:0.83rem;">
              Dernière MAJ : <strong id="live-last-update">Chargement…</strong>
            </span>
          </div>
          <div class="actions-inline">
            <button type="button" class="btn btn-secondary btn-sm" id="btn-live-toggle" aria-pressed="false"
                    data-tooltip-title="Pause du direct"
                    data-tooltip="Met en pause uniquement le rafraîchissement automatique du tableau de bord. L'épreuve des élèves continue normalement.">
              <?= trainerSvg('pause', 14) ?>
              <span>Mettre en pause</span>
            </button>
            <button type="button" class="btn btn-secondary btn-sm" id="btn-live-refresh"
                    data-tooltip-title="Rafraîchir"
                    data-tooltip="Recharge immédiatement les statuts, progressions et scores depuis la base.">
              <?= trainerSvg('refresh', 14) ?>
              <span>Rafraîchir</span>
            </button>
            <a class="btn btn-secondary btn-sm" href="/trainer/grade.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>"
               data-tooltip-title="Correction manuelle"
               data-tooltip="Ouvre la grille de correction manuelle des questions ouvertes (rédigées).">
              <?= trainerSvg('edit', 14) ?>
              <span>Correction manuelle</span>
            </a>
            <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>"
               data-tooltip-title="Rapport de classe PDF"
               data-tooltip="Synthèse imprimable / PDF de toute la classe avec classement et taux de réussite par question.">
              <?= trainerSvg('file-text', 14) ?>
              <span>Rapport de classe PDF</span>
            </a>
            <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>&amp;all=1"
               data-tooltip-title="Toutes les copies (PDF)"
               data-tooltip="Ouvre toutes les copies corrigées dans un seul document imprimable (1 élève par page A4).">
              <?= trainerSvg('layers', 14) ?>
              <span>Toutes les copies (PDF)</span>
            </a>
            <a class="btn btn-secondary btn-sm" href="/trainer/report_zip.php?session=<?= e(rawurlencode((string) $selectedSession['code'])) ?>"
               data-tooltip-title="Pack copies (.zip)"
               data-tooltip="Télécharge une archive ZIP contenant 1 fichier HTML autonome par élève (images et clics Hotspot inclus) + la synthèse de classe.">
              <?= trainerSvg('archive', 14) ?>
              <span>Copies (.zip)</span>
            </a>
          </div>
        </div>

        <div class="live-kpis">
          <div class="live-kpi"><div class="live-kpi-val" id="kpi-total">—</div><div class="live-kpi-lbl">Participants</div></div>
          <div class="live-kpi"><div class="live-kpi-val" style="color:var(--success);" id="kpi-online">—</div><div class="live-kpi-lbl">En ligne (&lt;20 s)</div></div>
          <div class="live-kpi"><div class="live-kpi-val" style="color:var(--primary);" id="kpi-in-progress">—</div><div class="live-kpi-lbl">En cours</div></div>
          <div class="live-kpi"><div class="live-kpi-val" id="kpi-submitted">—</div><div class="live-kpi-lbl">Soumises</div></div>
          <div class="live-kpi"><div class="live-kpi-val" id="kpi-avg">—</div><div class="live-kpi-lbl">Moyenne (%)</div></div>
          <div class="live-kpi"><div class="live-kpi-val" style="color:var(--success);" id="kpi-passed">—</div><div class="live-kpi-lbl">Acquis</div></div>
          <div class="live-kpi"><div class="live-kpi-val" style="color:var(--warning);" id="kpi-manual">—</div><div class="live-kpi-lbl">À corriger</div></div>
          <div class="live-kpi"><div class="live-kpi-val" style="color:var(--danger);" id="kpi-flags">—</div><div class="live-kpi-lbl">Alertes focus</div></div>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Élève</th>
                <th>Présence / Statut</th>
                <th>Progression</th>
                <th>Note / Acquisition</th>
                <th>Focus</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="live-attempts-body">
              <tr><td colspan="6" class="muted">Chargement des copies en cours…</td></tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- Analytics par question -->
      <section class="card no-print">
        <h2 class="card-title" style="margin-bottom:4px;">Analytics par question</h2>
        <p class="muted" style="margin:0 0 12px; font-size:0.86rem;">
          Les questions avec un taux de réussite inférieur à <strong>50 %</strong> sont surlignées en rouge.
        </p>
        <div class="table-wrap" id="live-analytics-body">
          <div style="padding:14px;" class="muted">Chargement des statistiques par question…</div>
        </div>
      </section>
    <?php endif; ?>

    <!-- Liste de mes sessions -->
    <section class="card no-print">
      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
        <h2 class="card-title" style="margin:0;">Mes sessions &amp; Quiz en direct (<?= count($sessions) ?>)</h2>
        <a class="btn btn-secondary btn-sm" href="/trainer/import.php<?= $selectedSession ? '?session=' . e(rawurlencode((string) $selectedSession['code'])) : '' ?>"
           data-tooltip-title="Actualiser"
           data-tooltip="Recharge la liste des sessions et leurs compteurs.">
          <?= trainerSvg('refresh', 14) ?>
          <span>Actualiser</span>
        </a>
      </div>

      <?php if (count($sessions) === 0): ?>
        <p class="muted">Aucune session enregistrée pour votre compte.</p>
      <?php else: ?>
        <div class="sessions-filter-bar" role="group" aria-label="Filtrer par type de session">
          <button type="button" class="sessions-filter-btn is-active" data-session-filter="all"
                  data-tooltip-title="Toutes les sessions"
                  data-tooltip="Affiche les évaluations notées et les quiz en direct.">Toutes (<?= count($sessions) ?>)</button>
          <button type="button" class="sessions-filter-btn" data-session-filter="exam"
                  data-tooltip-title="Évaluations notées"
                  data-tooltip="Affiche uniquement les sessions d'évaluation individuelles.">Évaluations notées</button>
          <button type="button" class="sessions-filter-btn" data-session-filter="live"
                  data-tooltip-title="Quiz en direct"
                  data-tooltip="Affiche uniquement les séances d'entraînement collectives au tableau.">Quiz en direct</button>
        </div>

        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Code</th>
                <th>Titre</th>
                <th>Questions / Mode</th>
                <th>Participation</th>
                <th>Statut</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody id="sessions-table-body">
              <?php foreach ($sessions as $s): ?>
                <?php
                  $rowMode = (string) ($s['session_mode'] ?? 'exam');
                  $isRowLive = ($rowMode === 'live');
                  $isSelected = $selectedSession !== null && $selectedSession['code'] === $s['code'];
                ?>
                <tr data-session-mode="<?= e($rowMode) ?>" style="<?= $isSelected ? 'background:#f8fbff;' : '' ?>">
                  <td>
                    <strong><?= e($s['code']) ?></strong>
                    <?php if ($isRowLive): ?>
                      <br><span class="badge badge-live" style="margin-top:3px;"><?= trainerSvg('zap', 11) ?> Quiz en direct</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?= e($s['title']) ?><br>
                    <span class="muted" style="font-size:0.8rem;">Créée le <?= e($s['created_at']) ?></span>
                  </td>
                  <td>
                    <?php if ($isRowLive): ?>
                      <?= (int) $s['question_count'] ?> Q
                      <?php if ((int) ($s['live_gamified'] ?? 0) === 1): ?>
                        <br><span class="muted" style="font-size:0.8rem;">Mode ludique (podium)</span>
                      <?php else: ?>
                        <br><span class="muted" style="font-size:0.8rem;">Entraînement pédagogique</span>
                      <?php endif; ?>
                    <?php else: ?>
                      <?= (int) $s['question_count'] ?> Q / <?= e(formatScore((float) $s['total_points'])) ?> pts
                      <?php if ($s['target_scale'] !== null): ?>
                        <br><span class="muted" style="font-size:0.8rem;">Sur /<?= e(formatScore((float) $s['target_scale'])) ?></span>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($isRowLive): ?>
                      <strong><?= (int) ($s['live_participant_count'] ?? 0) ?></strong> participant(s)
                      <br><span class="muted" style="font-size:0.8rem;">État : <?= e(liveStateLabel((string) ($s['live_state'] ?? 'lobby'))) ?></span>
                    <?php else: ?>
                      <strong><?= (int) $s['submitted_count'] ?></strong> soumise(s)
                      <?php if ((int) $s['in_progress_count'] > 0): ?>
                        <br><span class="muted" style="font-size:0.8rem;"><?= (int) $s['in_progress_count'] ?> en cours</span>
                      <?php endif; ?>
                      <?php if ((int) $s['pending_manual_count'] > 0): ?>
                        <br><span class="badge badge-amber"><?= (int) $s['pending_manual_count'] ?> à corriger</span>
                      <?php endif; ?>
                      <?php if ((int) $s['total_alerts'] > 0): ?>
                        <br><span class="badge badge-red"><?= (int) $s['total_alerts'] ?> alerte(s)</span>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ((int) $s['is_active'] === 1): ?>
                      <span class="badge badge-green">Ouverte</span>
                    <?php else: ?>
                      <span class="badge badge-amber">Clôturée</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div class="actions-inline">
                      <?php if ($isRowLive): ?>
                        <a class="btn btn-primary btn-sm" href="/trainer/live.php?session=<?= e(rawurlencode((string) $s['code'])) ?>"
                           data-tooltip-title="Ouvrir au tableau"
                           data-tooltip="Lance l'interface projecteur grand format avec QR code et pilotage question par question.">
                          <?= trainerSvg('play', 14) ?>
                          <span>Ouvrir au tableau</span>
                        </a>
                      <?php else: ?>
                        <a class="btn btn-secondary btn-sm" href="/trainer/import.php?session=<?= e(rawurlencode((string) $s['code'])) ?>"
                           data-tooltip-title="Suivi &amp; QR"
                           data-tooltip="Ouvre le QR code, le lien élève, le suivi en direct et les statistiques de cette session.">
                          <?= trainerSvg('qr', 14) ?>
                          <span>Suivi &amp; QR</span>
                        </a>
                        <a class="btn btn-success btn-sm" href="/trainer/export.php?session=<?= e(rawurlencode((string) $s['code'])) ?>"
                           data-tooltip-title="Export CSV"
                           data-tooltip="Télécharge le bilan complet au format CSV compatible Microsoft Excel (point-virgule, UTF-8).">
                          <?= trainerSvg('file-spreadsheet', 14) ?>
                          <span>CSV</span>
                        </a>
                        <a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=<?= e(rawurlencode((string) $s['code'])) ?>"
                           data-tooltip-title="Rapport PDF"
                           data-tooltip="Ouvre la synthèse de classe prête à imprimer ou enregistrer en PDF.">
                          <?= trainerSvg('file-text', 14) ?>
                          <span>PDF</span>
                        </a>
                      <?php endif; ?>

                      <form method="post" action="/trainer/import.php" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="toggle_session">
                        <input type="hidden" name="session_code" value="<?= e($s['code']) ?>">
                        <button class="btn btn-secondary btn-sm" type="submit"
                                data-tooltip-title="<?= (int) $s['is_active'] === 1 ? 'Clôturer la session' : 'Rouvrir la session' ?>"
                                data-tooltip="<?= (int) $s['is_active'] === 1 ? 'Ferme l\'accès aux nouveaux participants tout en conservant les données. Vous pourrez rouvrir à tout moment.' : 'Rouvre l\'accès à cette session.' ?>">
                          <?= trainerSvg((int) $s['is_active'] === 1 ? 'lock' : 'unlock', 14) ?>
                          <span><?= (int) $s['is_active'] === 1 ? 'Clôturer' : 'Rouvrir' ?></span>
                        </button>
                      </form>

                      <form method="post" action="/trainer/import.php" style="margin:0;" onsubmit="return confirm('Purge RGPD : supprimer définitivement cette session et toutes les données associées ?');">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="purge_session">
                        <input type="hidden" name="session_code" value="<?= e($s['code']) ?>">
                        <button class="btn btn-danger btn-sm" type="submit"
                                data-tooltip-title="Purger (RGPD)"
                                data-tooltip="Suppression définitive : efface cette session et toutes ses données élèves. Le modèle en bibliothèque reste intact.">
                          <?= trainerSvg('trash', 14) ?>
                          <span>Purger</span>
                        </button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr id="sessions-filter-empty" class="hidden">
                <td colspan="6" class="muted" style="text-align:center; padding:16px;">Aucune session de ce type pour le moment.</td>
              </tr>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </main>

  <script>
    // Onglets Mode (Évaluation notée / Quiz en direct), Source (Bibliothèque / Import direct) & Filtres tableau
    (function () {
      var modeBtns = document.querySelectorAll('.mode-switch-btn');
      var libAction = document.getElementById('lib-action-input');
      var directAction = document.getElementById('direct-action-input');
      var libSubmit = document.getElementById('lib-submit-btn');
      var directSubmit = document.getElementById('direct-submit-btn');
      var liveHint = document.getElementById('mode-live-hint');

      function applyMode(mode) {
        var isLive = (mode === 'live');
        modeBtns.forEach(function (b) {
          var active = b.dataset.mode === mode;
          b.classList.toggle('is-active', active);
          b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        if (liveHint) liveHint.classList.toggle('hidden', !isLive);
        document.querySelectorAll('.live-only-fields').forEach(function (el) {
          el.classList.toggle('hidden', !isLive);
          el.querySelectorAll('input, select').forEach(function (ctrl) { ctrl.disabled = !isLive; });
        });
        document.querySelectorAll('.exam-only-fields').forEach(function (el) {
          el.classList.toggle('hidden', isLive);
          el.querySelectorAll('input, select').forEach(function (ctrl) { ctrl.disabled = isLive; });
        });
        if (libAction) libAction.value = isLive ? 'launch_live_library' : 'launch_from_library';
        if (directAction) directAction.value = isLive ? 'create_live_session' : 'create_session';
        if (libSubmit) {
          var ls = libSubmit.querySelector('span');
          if (ls) ls.textContent = isLive ? 'Ouvrir le Quiz en direct au tableau' : 'Lancer la session & générer le QR code';
        }
        if (directSubmit) {
          var ds = directSubmit.querySelector('span');
          if (ds) ds.textContent = isLive ? 'Importer & ouvrir au tableau' : 'Créer la session et générer le QR code';
        }
      }

      modeBtns.forEach(function (btn) {
        btn.addEventListener('click', function () { applyMode(btn.dataset.mode); });
      });
      applyMode(<?= jsonEncodeForHtml($activeModeTab) ?>);

      var tabBtns = document.querySelectorAll('.create-tab-btn');
      tabBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
          var targetId = btn.dataset.tabTarget;
          tabBtns.forEach(function (b) { b.classList.remove('is-active'); });
          btn.classList.add('is-active');
          ['panel-library', 'panel-direct'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.classList.toggle('hidden', id !== targetId);
          });
        });
      });

      var libSelect = document.getElementById('lib-qid');
      var libTitle = document.getElementById('lib-title');
      var libPass = document.getElementById('lib-pass');
      if (libSelect) {
        libSelect.addEventListener('change', function () {
          var opt = libSelect.options[libSelect.selectedIndex];
          if (!opt) return;
          if (libTitle) libTitle.value = opt.dataset.title || '';
          if (libPass && opt.dataset.pass) libPass.value = opt.dataset.pass;
        });
      }

      var filterBtns = document.querySelectorAll('.sessions-filter-btn');
      var rows = document.querySelectorAll('#sessions-table-body tr[data-session-mode]');
      var emptyFilterRow = document.getElementById('sessions-filter-empty');
      filterBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
          var f = btn.dataset.sessionFilter;
          var visibleCount = 0;
          filterBtns.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
          rows.forEach(function (tr) {
            var m = tr.dataset.sessionMode || 'exam';
            var hide = (f !== 'all' && m !== f);
            tr.classList.toggle('hidden', hide);
            if (!hide) visibleCount++;
          });
          if (emptyFilterRow) {
            emptyFilterRow.classList.toggle('hidden', visibleCount > 0);
          }
        });
      });
    })();
  </script>

  <?php if ($selectedSession !== null && !$selectedIsLive): ?>
    <div id="qr-lightbox" class="qr-lightbox hidden no-print" role="dialog" aria-modal="true" aria-label="QR code en plein écran">
      <canvas id="qr-lightbox-canvas"></canvas>
      <div class="qr-lightbox-code"><?= e($selectedSession['code']) ?></div>
      <div class="qr-lightbox-hint">Cliquez n'importe où ou appuyez sur Échap pour fermer</div>
    </div>
    <script src="/assets/qrcode.min.js"></script>
    <script>
      (function () {
        var examUrl = <?= jsonEncodeForHtml($examUrl) ?>;
        var sessionCode = <?= jsonEncodeForHtml((string) $selectedSession['code']) ?>;
        var csrfToken = <?= jsonEncodeForHtml($csrf) ?>;

        // QR Code local
        var canvas = document.getElementById('qr-canvas');
        if (canvas && window.LocalQRCode) {
          try {
            window.LocalQRCode.renderToCanvas(canvas, examUrl, { size: 260, quietZone: 4 });
          } catch (err) {
            var qrErrP = document.createElement('p');
            qrErrP.className = 'alert alert-danger';
            qrErrP.textContent = 'Erreur QR Code : ' + (err && err.message ? err.message : String(err));
            canvas.insertAdjacentElement('afterend', qrErrP);
          }
          var qrLb = document.getElementById('qr-lightbox');
          var qrLbCanvas = document.getElementById('qr-lightbox-canvas');
          function openQrLightbox() {
            if (!qrLb || !qrLbCanvas) return;
            var size = Math.max(300, Math.min(window.innerWidth - 64, window.innerHeight - 170, 720));
            window.LocalQRCode.renderToCanvas(qrLbCanvas, examUrl, { size: size, quietZone: 4 });
            qrLb.classList.remove('hidden');
          }
          function closeQrLightbox() {
            if (qrLb) qrLb.classList.add('hidden');
          }
          canvas.addEventListener('click', openQrLightbox);
          canvas.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') {
              e.preventDefault();
              openQrLightbox();
            }
          });
          if (qrLb) {
            qrLb.addEventListener('click', closeQrLightbox);
            document.addEventListener('keydown', function (e) {
              if (e.key === 'Escape' && !qrLb.classList.contains('hidden')) {
                closeQrLightbox();
              }
            });
          }
        }
        var copyBtn = document.getElementById('btn-copy-url');
        var copyLabel = copyBtn ? copyBtn.querySelector('span') : null;
        function showToast(msg) {
          var t = document.createElement('div');
          t.className = 'app-toast';
          t.setAttribute('role', 'status');
          t.textContent = msg;
          document.body.appendChild(t);
          setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 2000);
        }
        function fallbackCopyText(text) {
          var ta = document.createElement('textarea');
          ta.value = text;
          ta.setAttribute('readonly', '');
          ta.style.position = 'fixed';
          ta.style.left = '-9999px';
          document.body.appendChild(ta);
          ta.select();
          var ok = false;
          try { ok = document.execCommand('copy'); } catch (_) { ok = false; }
          ta.remove();
          return ok;
        }
        function markCopied(ok) {
          if (!ok) {
            showToast('Copie impossible : sélectionnez le lien manuellement.');
            return;
          }
          if (copyLabel) copyLabel.textContent = 'Lien copié !';
          else if (copyBtn) copyBtn.textContent = 'Lien copié !';
          showToast('Lien copié dans le presse-papiers.');
          setTimeout(function () {
            if (copyLabel) copyLabel.textContent = 'Copier le lien';
            else if (copyBtn) copyBtn.textContent = 'Copier le lien';
          }, 1800);
        }
        if (copyBtn) {
          copyBtn.addEventListener('click', function () {
            if (navigator.clipboard && navigator.clipboard.writeText) {
              navigator.clipboard.writeText(examUrl).then(function () {
                markCopied(true);
              }).catch(function () {
                markCopied(fallbackCopyText(examUrl));
              });
            } else {
              markCopied(fallbackCopyText(examUrl));
            }
          });
        }
        var dlBtn = document.getElementById('btn-download-qr');
        if (dlBtn && canvas) {
          dlBtn.addEventListener('click', function () {
            var link = document.createElement('a');
            link.download = 'qrcode_' + sessionCode + '.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
          });
        }

        // Live Dashboard Polling
        function esc(s) {
          return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }
        function fmtNum(n) {
          if (n == null || Number.isNaN(Number(n))) return '—';
          return String(Math.round(Number(n) * 100) / 100).replace('.', ',');
        }
        function typeLabel(t) {
          var map = {
            single: 'QCU', multiple: 'QCM', text: 'Texte', boolean: 'V/F',
            numeric: 'Num.', ordering: 'Ordre', matching: 'Assoc.',
            fill_blanks: 'Trous', open: 'Ouverte', hotspot: 'Hotspot'
          };
          return map[t] || t;
        }

        var paused = false;
        var timerId = null;
        var toggleBtn = document.getElementById('btn-live-toggle');
        var refreshBtn = document.getElementById('btn-live-refresh');
        var lastUpdEl = document.getElementById('live-last-update');
        var tbody = document.getElementById('live-attempts-body');
        var analyticsEl = document.getElementById('live-analytics-body');

        function renderLive(data) {
          var k = data.kpis || {};
          var sessMeta = data.session || {};
          var baseGlobalSec = Number(sessMeta.global_time_limit_sec || 0);
          document.getElementById('kpi-total').textContent = String(k.total ?? 0);
          document.getElementById('kpi-online').textContent = String(k.online ?? 0);
          document.getElementById('kpi-in-progress').textContent = String(k.in_progress ?? 0);
          document.getElementById('kpi-submitted').textContent = String(k.submitted ?? 0);
          document.getElementById('kpi-avg').textContent = k.avg_pct != null ? fmtNum(k.avg_pct) + ' %' : '—';
          document.getElementById('kpi-passed').textContent = String(k.passed_count ?? 0);
          document.getElementById('kpi-manual').textContent = String(k.pending_manual ?? 0);
          document.getElementById('kpi-flags').textContent = String(k.cheat_flags ?? 0);
          if (lastUpdEl) lastUpdEl.textContent = (data.server_time || '').slice(11, 19) || new Date().toLocaleTimeString('fr-FR');

          var attempts = data.attempts || [];
          if (attempts.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="muted">Aucun élève n\'a encore rejoint cette session.</td></tr>';
          } else {
            tbody.innerHTML = attempts.map(function (a) {
              var statusHtml = '';
              if (a.status === 'submitted') {
                statusHtml = '<span class="badge badge-green">Soumise</span>';
              } else if (a.online) {
                statusHtml = '<span class="live-dot is-online"></span><strong style="color:var(--success);">En ligne</strong>';
              } else {
                statusHtml = '<span class="live-dot is-idle"></span><span class="muted">Inactif</span>';
              }

              var totalQ = Math.max(1, a.total_questions || 1);
              var ansC = a.status === 'submitted' ? totalQ : Math.min(totalQ, a.answered_count || 0);
              var pctProg = Math.round((ansC / totalQ) * 100);
              var qInfo = a.status === 'in_progress'
                ? ' &bull; Q' + (Math.min(totalQ, (a.current_question_index || 0) + 1))
                : '';
              var progHtml = '<div class="mini-progress"><span style="width:' + pctProg + '%;"></span></div>' +
                '<div class="muted" style="font-size:0.78rem; margin-top:2px;">' + ansC + '/' + totalQ + ' rép.' + qInfo + '</div>';

              var scoreHtml = '<span class="muted">—</span>';
              if (a.status === 'submitted') {
                var mainScore = fmtNum(a.raw_score) + ' / ' + fmtNum(a.raw_max_score);
                var scaledPart = (a.scaled_score != null && a.target_scale != null)
                  ? ' <span class="muted" style="font-size:0.8rem;">(' + fmtNum(a.scaled_score) + '/' + fmtNum(a.target_scale) + ')</span>'
                  : '';
                var badgeHtml = '';
                if (a.needs_manual_grading === 1) {
                  badgeHtml = '<br><a class="badge badge-amber" href="/trainer/grade.php?session=' + encodeURIComponent(sessionCode) + '&amp;attempt=' + a.id + '">À corriger</a>';
                } else if (a.passed === 1) {
                  badgeHtml = '<br><span class="badge badge-green">Acquis</span>';
                } else if (a.passed === 0) {
                  badgeHtml = '<br><span class="badge badge-red">Non acquis</span>';
                }
                scoreHtml = '<strong>' + mainScore + '</strong>' + scaledPart + badgeHtml;
              }

              var focusHtml = a.focus_loss_count > 0
                ? '<span class="badge badge-red">' + a.focus_loss_count + ' alerte(s)</span>'
                : '<span class="badge badge-gray">0</span>';

              var iconDoc = '<svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>';
              var iconEdit = '<svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>';
              var iconReset = '<svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>';
              var actionsHtml = '<div class="actions-inline">' +
                '<a class="btn btn-secondary btn-sm" href="/trainer/report.php?session=' + encodeURIComponent(sessionCode) + '&amp;attempt=' + a.id + '" data-tooltip-title="Bilan élève PDF" data-tooltip="Fiche individuelle corrigée prête à imprimer ou enregistrer en PDF.">' + iconDoc + '<span>Bilan PDF</span></a>' +
                (a.status === 'submitted'
                  ? '<a class="btn btn-secondary btn-sm" href="/trainer/grade.php?session=' + encodeURIComponent(sessionCode) + '&amp;attempt=' + a.id + '" data-tooltip-title="Corriger la copie" data-tooltip="Ouvre la copie pour noter ou ajuster manuellement les questions ouvertes.">' + iconEdit + '<span>Corriger</span></a>'
                  : '') +
                '<form method="post" action="/trainer/import.php" style="margin:0;" onsubmit="return confirm(\'Supprimer cette copie ? L\\\'élève pourra recommencer.\');">' +
                '<input type="hidden" name="csrf_token" value="' + esc(csrfToken) + '">' +
                '<input type="hidden" name="action" value="delete_attempt">' +
                '<input type="hidden" name="session_code" value="' + esc(sessionCode) + '">' +
                '<input type="hidden" name="attempt_id" value="' + a.id + '">' +
                '<button class="btn btn-danger btn-sm" type="submit" data-tooltip-title="Réinitialiser la copie" data-tooltip="Supprime uniquement la copie de cet élève (utile s\'il doit changer d\'appareil ou repasser l\'épreuve).">' + iconReset + '<span>Réinit. copie</span></button>' +
                '</form></div>';

              var extraPct = Number(a.extra_time_pct || 0);
              var isExtra = extraPct > 0;
              var extraTip = baseGlobalSec > 0
                ? ('Ajoute +1/3 de temps (' + Math.round(baseGlobalSec / 60) + ' min → ' + Math.round((baseGlobalSec + Math.round(baseGlobalSec / 3)) / 60) + ' min). Le téléphone de l\'élève s\'adapte sous 6 s.')
                : 'Active l\'aménagement 1/3 temps sur cette copie (affiché sur le bilan PDF/CSV ; adapte aussi les chronos par question si actifs).';
              var extraHtml = '';
              if (a.status === 'in_progress') {
                extraHtml = '<br><label class="extra-time-toggle' + (isExtra ? ' is-enabled' : '') + '" data-tooltip-title="Aménagement 1/3 temps" data-tooltip="' + esc(extraTip) + '">' +
                  '<input type="checkbox" class="js-extra-time-toggle" data-attempt-id="' + a.id + '"' + (isExtra ? ' checked' : '') + '>' +
                  '<span>1/3 temps</span></label>';
              } else if (isExtra) {
                extraHtml = '<br><span class="badge extra-time-badge" style="margin-top:4px;">' + (extraPct === 33 ? '1/3 temps' : ('+' + extraPct + ' % temps')) + '</span>';
              }

              return '<tr>' +
                '<td><strong>' + esc(a.last_name + ' ' + a.first_name) + '</strong>' + extraHtml + '</td>' +
                '<td>' + statusHtml + '</td>' +
                '<td>' + progHtml + '</td>' +
                '<td>' + scoreHtml + '</td>' +
                '<td>' + focusHtml + '</td>' +
                '<td>' + actionsHtml + '</td>' +
                '</tr>';
            }).join('');
          }

          var analytics = data.analytics || [];
          if (analytics.length === 0) {
            analyticsEl.innerHTML = '<div style="padding:14px;" class="muted">Aucune question dans cette session.</div>';
          } else {
            analyticsEl.innerHTML = analytics.map(function (q) {
              var rate = q.success_rate_pct;
              var isTricky = rate != null && rate < 50;
              var color = rate == null ? '#94a3b8' : (rate < 50 ? '#dc2626' : (rate < 75 ? '#d97706' : '#16a34a'));
              var barHtml = rate == null
                ? '<span class="muted" style="font-size:0.82rem;">' + (q.pending_manual_count > 0 ? 'Correction manuelle' : 'En attente de copies') + '</span>'
                : '<div style="display:flex; align-items:center; gap:8px;">' +
                    '<div class="analytics-bar-track"><div class="analytics-bar-fill" style="width:' + rate + '%; background:' + color + ';"></div></div>' +
                    '<strong style="font-size:0.84rem; color:' + color + '; min-width:44px; text-align:right;">' + fmtNum(rate) + ' %</strong>' +
                  '</div>';
              var alertSvg = '<svg class="btn-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
              var cheatBadge = q.cheat_count > 0
                ? ' <span class="badge badge-red" data-tooltip-title="Sorties d\'écran" data-tooltip="Nombre d\'élèves ayant quitté l\'écran sur cette question.">' + alertSvg + '<span>' + q.cheat_count + '</span></span>'
                : '';
              return '<div class="analytics-row ' + (isTricky ? 'is-tricky' : '') + '">' +
                '<div><strong>Q' + q.position + '</strong></div>' +
                '<div><span class="badge badge-gray" style="margin-right:6px;">' + esc(typeLabel(q.type)) + '</span>' +
                  esc(q.prompt.length > 90 ? q.prompt.slice(0, 90) + '…' : q.prompt) + cheatBadge + '</div>' +
                '<div>' + barHtml + '</div>' +
                '<div class="muted" style="font-size:0.82rem;">Moy : ' + fmtNum(q.avg_points) + '/' + fmtNum(q.points) + '</div>' +
                '<div class="muted" style="font-size:0.82rem;">' + q.answered + ' rép.</div>' +
                '</div>';
            }).join('');
          }
        }

        async function fetchLive() {
          try {
            var res = await fetch('/trainer/api/live_status.php?session=' + encodeURIComponent(sessionCode), {
              cache: 'no-store'
            });
            if (!res.ok) {
              if (lastUpdEl) lastUpdEl.textContent = res.status === 401 || res.status === 403 ? 'Session expirée (reconnectez-vous)' : 'Erreur serveur (HTTP ' + res.status + ')';
              return;
            }
            var data = await res.json();
            if (data && data.ok) {
              renderLive(data);
            } else if (lastUpdEl) {
              lastUpdEl.textContent = (data && data.error) ? String(data.error) : 'Réponse invalide';
            }
          } catch (_) {
            if (lastUpdEl) lastUpdEl.textContent = 'Erreur réseau';
          }
        }

        function startPolling() {
          if (timerId) clearInterval(timerId);
          timerId = setInterval(function () {
            if (!paused && !document.hidden) fetchLive();
          }, 4000);
        }

        document.addEventListener('visibilitychange', function () {
          if (!document.hidden && !paused) {
            fetchLive();
          }
        });

        if (toggleBtn) {
          var iconPauseHtml = '<svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg>';
          var iconPlayHtml = '<svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="6 3 20 12 6 21 6 3"/></svg>';
          toggleBtn.addEventListener('click', function () {
            paused = !paused;
            toggleBtn.setAttribute('aria-pressed', paused ? 'true' : 'false');
            toggleBtn.innerHTML = paused
              ? iconPlayHtml + '<span>Reprendre le direct</span>'
              : iconPauseHtml + '<span>Mettre en pause</span>';
          });
        }
        if (refreshBtn) {
          refreshBtn.addEventListener('click', fetchLive);
        }

        if (tbody) {
          tbody.addEventListener('change', async function (ev) {
            var cb = ev.target;
            if (!cb || !cb.classList || !cb.classList.contains('js-extra-time-toggle')) {
              return;
            }
            var attemptId = Number(cb.getAttribute('data-attempt-id') || 0);
            if (!attemptId) return;
            var wantEnabled = cb.checked;
            var labelEl = cb.closest('.extra-time-toggle');
            cb.disabled = true;
            try {
              var resp = await fetch('/trainer/api/toggle_extra_time.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                  csrf_token: csrfToken,
                  session_code: sessionCode,
                  attempt_id: attemptId,
                  enabled: wantEnabled
                })
              });
              var json = await resp.json().catch(function () { return null; });
              if (!resp.ok || !json || !json.ok) {
                cb.checked = !wantEnabled;
                showToast((json && json.error) ? String(json.error) : 'Erreur lors de la mise à jour du 1/3 temps.');
              } else {
                if (labelEl) labelEl.classList.toggle('is-enabled', wantEnabled);
                if (wantEnabled) {
                  var effSec = json.effective_global_time_limit_sec;
                  showToast(effSec
                    ? ('1/3 temps activé (' + Math.round(effSec / 60) + ' min au total).')
                    : 'Aménagement 1/3 temps activé.');
                } else {
                  showToast('Temps standard rétabli pour cet élève.');
                }
              }
            } catch (_) {
              cb.checked = !wantEnabled;
              showToast('Erreur réseau : impossible de modifier le 1/3 temps.');
            } finally {
              cb.disabled = false;
            }
          });
        }

        fetchLive();
        startPolling();
      })();
    </script>
  <?php endif; ?>
</body>
</html>
