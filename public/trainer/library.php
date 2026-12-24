<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/zip_package.php';
require_once dirname(__DIR__, 2) . '/src/library.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);
$csrf = getCsrfToken();

$flashSuccess = '';
$flashError = '';

if (isset($_GET['msg']) && is_string($_GET['msg'])) {
    $msgMap = [
        'registered' => 'Bienvenue ! Votre compte formateur est prêt. Créez ou importez votre premier questionnaire.',
        'saved' => 'Questionnaire enregistré dans votre bibliothèque.',
        'duplicated' => 'Questionnaire dupliqué (en veille).',
        'status_updated' => 'Statut du questionnaire mis à jour.',
        'deleted' => 'Questionnaire supprimé définitivement.',
        'imported' => 'Questionnaire importé dans votre bibliothèque.',
    ];
    $flashSuccess = $msgMap[$_GET['msg']] ?? '';
}

function libSlugify(string $title, string $fallback = 'questionnaire'): string
{
    $norm = normalizeTextAnswer($title);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $norm) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 48) : $fallback;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    try {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Jeton de sécurité CSRF invalide. Rechargez la page.');
        }

        if ($action === 'duplicate') {
            $qid = (int) ($_POST['questionnaire_id'] ?? 0);
            duplicateQuestionnaire($pdo, $qid, $trainerId);
            header('Location: /trainer/library.php?status=all&msg=duplicated');
            exit;
        }

        if ($action === 'set_status') {
            $qid = (int) ($_POST['questionnaire_id'] ?? 0);
            $newStatus = (string) ($_POST['new_status'] ?? 'active');
            setQuestionnaireStatus($pdo, $qid, $trainerId, $newStatus);
            $retStatus = (string) ($_POST['return_status'] ?? 'active');
            header('Location: /trainer/library.php?status=' . rawurlencode($retStatus) . '&msg=status_updated');
            exit;
        }

        if ($action === 'delete') {
            $qid = (int) ($_POST['questionnaire_id'] ?? 0);
            deleteQuestionnaire($pdo, $qid, $trainerId);
            $retStatus = (string) ($_POST['return_status'] ?? 'active');
            header('Location: /trainer/library.php?status=' . rawurlencode($retStatus) . '&msg=deleted');
            exit;
        }

        if ($action === 'export_zip') {
            $qid = (int) ($_POST['questionnaire_id'] ?? 0);
            $owned = assertQuestionnaireOwnership($pdo, $qid, $trainerId);
            $tmpZip = exportQuestionnaireZip($pdo, $qid, $trainerId);
            $slug = libSlugify((string) $owned['title']);

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="questionnaire_' . $slug . '.zip"');
            header('Content-Length: ' . (string) filesize($tmpZip));
            header('Cache-Control: no-store');
            readfile($tmpZip);
            @unlink($tmpZip);
            exit;
        }

        if ($action === 'import_questionnaire') {
            if (!isset($_FILES['questions_file']) || !is_array($_FILES['questions_file']) || $_FILES['questions_file']['error'] !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Veuillez sélectionner un fichier .csv, .json ou .zip valide.');
            }
            $origFilename = basename((string) $_FILES['questions_file']['name']);
            $tmpPath = (string) $_FILES['questions_file']['tmp_name'];
            $ext = strtolower(pathinfo($origFilename, PATHINFO_EXTENSION));

            $uploadedImages = collectUploadedImages($_FILES['question_images'] ?? null);
            $uploadedFiles = collectUploadedAttachments($_FILES['question_files'] ?? null);
            $pkgTitle = '';
            $pkgDesc = '';
            $pkgPassPct = 50.0;

            if ($ext === 'zip') {
                $zipPkg = extractZipPackage($tmpPath);
                $parsedQuestions = $zipPkg['questions'];
                $globalSec = $zipPkg['global_time_limit_sec'];
                $pkgTitle = (string) ($zipPkg['title'] ?? '');
                $pkgDesc = (string) ($zipPkg['description'] ?? '');
                $pkgPassPct = isset($zipPkg['pass_threshold_pct']) ? (float) $zipPkg['pass_threshold_pct'] : 50.0;
                $imagesMap = array_merge($zipPkg['images'], $uploadedImages);
                $attachmentsMap = array_merge($zipPkg['attachments'] ?? [], $uploadedFiles);
            } else {
                $rawContent = file_get_contents($tmpPath);
                if ($rawContent === false || trim($rawContent) === '') {
                    throw new InvalidArgumentException('Le fichier envoyé est vide ou illisible.');
                }
                $pkg = parseQuestionsPackage($rawContent, $origFilename);
                $parsedQuestions = $pkg['questions'];
                $globalSec = $pkg['global_time_limit_sec'];
                $pkgTitle = (string) ($pkg['title'] ?? '');
                $pkgDesc = (string) ($pkg['description'] ?? '');
                $pkgPassPct = isset($pkg['pass_threshold_pct']) ? (float) $pkg['pass_threshold_pct'] : 50.0;
                $imagesMap = $uploadedImages;
                $attachmentsMap = $uploadedFiles;
            }

            $title = trim((string) ($_POST['title'] ?? ''));
            if ($title === '') {
                $title = $pkgTitle !== '' ? $pkgTitle : pathinfo($origFilename, PATHINFO_FILENAME);
            }
            $status = (string) ($_POST['status'] ?? 'active');
            if (!in_array($status, ['active', 'standby'], true)) {
                $status = 'active';
            }
            $rawPass = str_replace(',', '.', trim((string) ($_POST['pass_threshold_pct'] ?? '')));
            $passPct = ($rawPass !== '' && is_numeric($rawPass)) ? (float) $rawPass : $pkgPassPct;

            saveQuestionnaire(
                $pdo,
                $trainerId,
                null,
                [
                    'title' => $title,
                    'description' => trim((string) ($_POST['description'] ?? $pkgDesc)),
                    'folder' => trim((string) ($_POST['folder'] ?? '')),
                    'tags' => (string) ($_POST['tags'] ?? ''),
                    'status' => $status,
                    'global_time_limit_sec' => $globalSec,
                    'pass_threshold_pct' => $passPct,
                    'source_filename' => $origFilename,
                ],
                $parsedQuestions,
                $imagesMap,
                false,
                $attachmentsMap
            );

            header('Location: /trainer/library.php?status=' . rawurlencode($status) . '&msg=imported');
            exit;
        }

        throw new InvalidArgumentException('Action non reconnue.');
    } catch (Throwable $e) {
        $flashError = $e->getMessage();
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'active');
if (!in_array($statusFilter, ['active', 'standby', 'archived', 'all'], true)) {
    $statusFilter = 'active';
}
$folderFilter = trim((string) ($_GET['folder'] ?? ''));
$search = trim((string) ($_GET['q'] ?? ''));

$countsStmt = $pdo->prepare(
    'SELECT status, COUNT(*) AS cnt FROM questionnaires WHERE trainer_id = :tid GROUP BY status'
);
$countsStmt->execute([':tid' => $trainerId]);
$counts = ['active' => 0, 'standby' => 0, 'archived' => 0, 'all' => 0];
foreach ($countsStmt->fetchAll() as $row) {
    $st = (string) $row['status'];
    $c = (int) $row['cnt'];
    if (isset($counts[$st])) {
        $counts[$st] = $c;
    }
    $counts['all'] += $c;
}

$folders = listQuestionnaireFolders($pdo, $trainerId);
$questionnaires = listQuestionnaires(
    $pdo,
    $trainerId,
    $statusFilter,
    $folderFilter !== '' ? $folderFilter : null,
    $search
);

function formatLibDuration(?int $seconds): string
{
    if ($seconds === null || $seconds <= 0) {
        return 'Sans limite';
    }
    $m = intdiv($seconds, 60);
    $s = $seconds % 60;
    if ($m > 0 && $s > 0) {
        return $m . ' min ' . $s . ' s';
    }
    return $m > 0 ? $m . ' min' : $s . ' s';
}

function statusBadgeInfo(string $status): array
{
    return match ($status) {
        'active' => ['label' => 'Actif', 'class' => 'badge-green'],
        'standby' => ['label' => 'En veille', 'class' => 'badge-amber'],
        'archived' => ['label' => 'Archivé', 'class' => 'badge-gray'],
        default => ['label' => $status, 'class' => 'badge-gray'],
    };
}

$navActive = 'library';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Bibliothèque de questionnaires — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
  <style>
    .lib-header {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      flex-wrap: wrap;
      gap: 12px;
      margin-bottom: 16px;
    }
    .lib-tabs {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      margin-bottom: 14px;
    }
    .lib-tab {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 7px 14px;
      border-radius: 999px;
      border: 1px solid var(--border);
      background: var(--surface);
      color: var(--text-muted);
      font-weight: 600;
      font-size: 0.88rem;
      text-decoration: none;
    }
    .lib-tab:hover {
      background: var(--surface-alt);
      text-decoration: none;
    }
    .lib-tab.is-active {
      background: var(--primary);
      border-color: var(--primary);
      color: #fff;
    }
    .lib-tab .cnt {
      padding: 1px 7px;
      border-radius: 999px;
      font-size: 0.78rem;
      background: rgba(15, 23, 42, 0.08);
    }
    .lib-tab.is-active .cnt {
      background: rgba(255, 255, 255, 0.25);
    }
    .lib-filters {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      align-items: center;
      margin-bottom: 18px;
    }
    .lib-filters .input,
    .lib-filters .select {
      min-height: 40px;
      font-size: 0.92rem;
    }
    .lib-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(min(100%, 320px), 1fr));
      gap: 16px;
    }
    .lib-card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      box-shadow: var(--shadow);
      padding: 18px;
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .lib-card-top {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 10px;
    }
    .lib-card-title {
      margin: 0;
      font-size: 1.08rem;
      font-weight: 700;
      line-height: 1.3;
    }
    .lib-card-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      font-size: 0.82rem;
    }
    .lib-card-desc {
      margin: 0;
      font-size: 0.9rem;
      color: var(--text-muted);
      display: -webkit-box;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
    }
    .lib-card-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
      margin-top: auto;
      padding-top: 12px;
      border-top: 1px solid var(--border);
    }
    .lib-tags {
      display: flex;
      flex-wrap: wrap;
      gap: 5px;
    }
    .lib-tag {
      font-size: 0.76rem;
      padding: 2px 8px;
      border-radius: 6px;
      background: var(--surface-alt);
      border: 1px solid var(--border);
      color: var(--text-muted);
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">
    <div class="lib-header">
      <div>
        <h1 style="margin:0 0 4px; font-size:1.45rem;">Ma bibliothèque de questionnaires</h1>
        <p class="muted" style="margin:0;">Créez, organisez et réutilisez vos sujets privés pour lancer des sessions indépendantes.</p>
      </div>
      <div class="actions-inline">
        <button type="button" class="btn btn-secondary" id="btn-toggle-import"
                data-tooltip-title="Importer un questionnaire"
                data-tooltip="Ajoutez un modèle existant (.csv, .json ou pack .zip avec images et fichiers joints) dans votre bibliothèque.">
          <?= trainerSvg('upload', 15) ?>
          <span>Importer CSV / JSON / ZIP</span>
        </button>
        <a class="btn btn-primary" href="/trainer/editor.php"
           data-tooltip-title="Nouveau questionnaire"
           data-tooltip="Ouvre l'éditeur visuel pour construire un modèle réutilisable (10 formats de questions).">
          <?= trainerSvg('plus', 15) ?>
          <span>Nouveau questionnaire</span>
        </a>
      </div>
    </div>

    <!-- Guide de démarrage en 3 étapes (toujours affiché si la bibliothèque est vide) -->
    <section class="onboarding-guide no-print <?= $counts['all'] === 0 ? '' : 'hidden' ?>" id="trainer-onboarding" data-force-show="<?= $counts['all'] === 0 ? '1' : '0' ?>" aria-label="Guide de démarrage rapide">
      <div class="onboarding-guide-head">
        <div>
          <h2 style="margin:0; font-size:1.05rem;">Bien démarrer en 3 étapes</h2>
          <p class="muted" style="margin:2px 0 0; font-size:0.86rem;">Votre espace est privé : préparez vos modèles une fois, puis lancez autant de sessions indépendantes que nécessaire.</p>
        </div>
        <?php if ($counts['all'] > 0): ?>
          <button type="button" class="btn btn-ghost btn-sm" id="btn-dismiss-onboarding">
            <?= trainerSvg('x', 14) ?>
            <span>Masquer ce guide</span>
          </button>
        <?php endif; ?>
      </div>
      <div class="onboarding-steps">
        <div class="onboarding-step">
          <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
            <span class="onboarding-step-num" aria-hidden="true">1</span>
            <span class="onboarding-step-title">Créer ou importer un modèle</span>
          </div>
          <p class="onboarding-step-desc">Construisez votre sujet dans l'éditeur (10 formats, images, fichiers joints) ou importez un ZIP / JSON / CSV.</p>
          <a class="onboarding-step-link" href="/trainer/editor.php">Ouvrir l'éditeur &rarr;</a>
        </div>
        <div class="onboarding-step">
          <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
            <span class="onboarding-step-num" aria-hidden="true">2</span>
            <span class="onboarding-step-title">Lancer une session &amp; QR code</span>
          </div>
          <p class="onboarding-step-desc">Depuis une carte ci-dessous, cliquez sur « Lancer une session » pour créer un code unique et projeter le QR code.</p>
          <a class="onboarding-step-link" href="/trainer/import.php">Voir mes sessions &rarr;</a>
        </div>
        <div class="onboarding-step">
          <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
            <span class="onboarding-step-num" aria-hidden="true">3</span>
            <span class="onboarding-step-title">Suivre en direct &amp; exporter</span>
          </div>
          <p class="onboarding-step-desc">Observez la progression de la classe en temps réel, corrigez les questions ouvertes et exportez en CSV Excel ou PDF.</p>
          <a class="onboarding-step-link" href="/trainer/import.php">Ouvrir le suivi en direct &rarr;</a>
        </div>
      </div>
    </section>

    <?php if ($flashSuccess !== ''): ?>
      <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
      <div class="alert alert-danger" role="alert"><?= e($flashError) ?></div>
    <?php endif; ?>

    <!-- Panneau d'import direct dans la bibliothèque -->
    <section class="card <?= isset($_POST['action']) && $_POST['action'] === 'import_questionnaire' ? '' : 'hidden' ?>" id="lib-import-panel">
      <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:10px;">
        <h2 class="card-title" style="margin:0;">Importer un fichier dans la bibliothèque</h2>
        <button type="button" class="btn btn-ghost btn-sm" id="btn-close-import" aria-label="Fermer le panneau d'import">
          <?= trainerSvg('x', 15) ?>
          <span>Fermer</span>
        </button>
      </div>
      <form method="post" action="/trainer/library.php" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="import_questionnaire">

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="imp-title">Titre (optionnel si présent dans le JSON)</label>
            <input class="input" type="text" id="imp-title" name="title" placeholder="Ex : Réseau &amp; Cybersécurité — Niveau 1">
          </div>
          <div class="form-group">
            <label class="form-label" for="imp-folder">Dossier</label>
            <input class="input" type="text" id="imp-folder" name="folder" list="folder-suggestions" placeholder="Ex : 2026 - Bac Pro">
            <datalist id="folder-suggestions">
              <?php foreach ($folders as $f): ?>
                <option value="<?= e($f) ?>">
              <?php endforeach; ?>
            </datalist>
          </div>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="imp-tags">Tags (séparés par virgules)</label>
            <input class="input" type="text" id="imp-tags" name="tags" placeholder="ex : tableur, linux, eval">
          </div>
          <div class="form-group">
            <label class="form-label" for="imp-status">Statut initial</label>
            <select class="select" id="imp-status" name="status">
              <option value="active" selected>Actif</option>
              <option value="standby">En veille (brouillon)</option>
            </select>
          </div>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="imp-file">Fichier (.csv, .json ou .zip) *</label>
            <input class="input" type="file" id="imp-file" name="questions_file" accept=".csv,.json,.txt,.zip" required style="padding-top:9px;">
          </div>
          <div class="form-group">
            <label class="form-label" for="imp-images">Images associées (optionnel)</label>
            <input class="input" type="file" id="imp-images" name="question_images[]" multiple accept="image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp" style="padding-top:9px;">
          </div>
          <div class="form-group">
            <label class="form-label" for="imp-files">Fichiers à télécharger (optionnel — Excel, PDF, CSV, ZIP…)</label>
            <input class="input" type="file" id="imp-files" name="question_files[]" multiple style="padding-top:9px;">
          </div>
        </div>

        <button class="btn btn-primary" type="submit">
          <?= trainerSvg('upload', 15) ?>
          <span>Importer dans ma bibliothèque</span>
        </button>
      </form>
    </section>

    <!-- Onglets statut -->
    <?php
      $tabs = [
          'active' => 'Actifs',
          'standby' => 'En veille',
          'archived' => 'Archivés',
          'all' => 'Tous',
      ];
      $statusTooltipTitles = [
          'active' => 'Questionnaires actifs',
          'standby' => 'En veille (pause)',
          'archived' => 'Archives longue durée',
          'all' => 'Tous les statuts',
      ];
      $statusIcons = [
          'active' => 'check-square',
          'standby' => 'pause',
          'archived' => 'archive',
          'all' => 'layers',
      ];
      $statusTooltips = [
          'active' => 'Prêt à l\'emploi : questionnaires disponibles pour lancer de nouvelles sessions d\'évaluation.',
          'standby' => 'Pause temporaire : masque le questionnaire des Actifs (préparation ou hors période de cours), réactivable en 1 clic.',
          'archived' => 'Rangement longue durée : classe un ancien questionnaire (promo ou année terminée) sans supprimer le modèle ni ses sessions passées.',
          'all' => 'Affiche tous les questionnaires (actifs, en veille et archivés).',
      ];
      $actionTooltips = [
          'standby' => 'Pause temporaire : masque le questionnaire des Actifs (ex. en préparation ou hors période de cours), tout en le gardant réactivable en 1 clic.',
          'archived' => 'Rangement longue durée : classe un ancien questionnaire (ex. promo/année terminée) dans les Archives sans supprimer son modèle ni ses sessions passées.',
          'active' => 'Remet ce questionnaire dans les Actifs pour pouvoir lancer de nouvelles sessions.',
      ];
    ?>
    <nav class="lib-tabs" aria-label="Filtrer par statut">
      <?php foreach ($tabs as $key => $label): ?>
        <?php
          $qs = http_build_query(array_filter([
              'status' => $key,
              'folder' => $folderFilter !== '' ? $folderFilter : null,
              'q' => $search !== '' ? $search : null,
          ]));
          $tabTip = $statusTooltips[$key] ?? '';
          $tabTipTitle = $statusTooltipTitles[$key] ?? $label;
        ?>
        <a class="lib-tab <?= $statusFilter === $key ? 'is-active' : '' ?>" href="/trainer/library.php?<?= e($qs) ?>"<?= $statusFilter === $key ? ' aria-current="page"' : '' ?> data-tooltip-title="<?= e($tabTipTitle) ?>" data-tooltip="<?= e($tabTip) ?>">
          <?= trainerSvg($statusIcons[$key] ?? 'layers', 14) ?>
          <span><?= e($label) ?></span>
          <span class="cnt"><?= (int) $counts[$key] ?></span>
        </a>
      <?php endforeach; ?>
    </nav>

    <!-- Filtres dossier & recherche -->
    <form class="lib-filters" method="get" action="/trainer/library.php">
      <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
      <input class="input" type="search" name="q" value="<?= e($search) ?>" aria-label="Rechercher un questionnaire par titre, description ou tag" placeholder="Rechercher par titre, description ou tag…" style="flex:1; min-width:220px;">
      <select class="select" name="folder" aria-label="Filtrer par dossier" style="width:auto; min-width:190px;" onchange="this.form.submit()">
        <option value="">Tous les dossiers</option>
        <option value="__none__" <?= $folderFilter === '__none__' ? 'selected' : '' ?>>Sans dossier</option>
        <?php foreach ($folders as $f): ?>
          <option value="<?= e($f) ?>" <?= $folderFilter === $f ? 'selected' : '' ?>><?= e($f) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-secondary btn-sm" type="submit" style="min-height:40px;"
              data-tooltip-title="Filtrer"
              data-tooltip="Applique la recherche texte et le filtre de dossier sur l'onglet actif.">
        <?= trainerSvg('filter', 14) ?>
        <span>Filtrer</span>
      </button>
      <?php if ($search !== '' || $folderFilter !== ''): ?>
        <a class="btn btn-ghost btn-sm" href="/trainer/library.php?status=<?= e(rawurlencode($statusFilter)) ?>" style="min-height:40px;"
           data-tooltip-title="Réinitialiser les filtres"
           data-tooltip="Efface le mot-clé et le dossier sélectionnés.">
          <?= trainerSvg('rotate-ccw', 14) ?>
          <span>Réinitialiser</span>
        </a>
      <?php endif; ?>
    </form>

    <?php if (count($questionnaires) === 0): ?>
      <div class="empty-state-card">
        <div class="empty-state-icon" aria-hidden="true">
          <?= trainerSvg($counts['all'] === 0 ? 'book' : 'inbox', 28) ?>
        </div>
        <h2 style="font-size:1.15rem; margin:0 0 6px;">
          <?= $counts['all'] === 0 ? 'Votre bibliothèque est prête à accueillir son premier sujet' : 'Aucun questionnaire trouvé' ?>
        </h2>
        <p class="muted" style="margin:0 auto 18px; max-width:480px;">
          <?php if ($counts['all'] === 0): ?>
            Créez un questionnaire pas à pas dans l'éditeur (10 formats de questions) ou importez directement un fichier CSV, JSON ou ZIP.
          <?php else: ?>
            Aucun modèle ne correspond à vos filtres dans cet onglet. Essayez de modifier la recherche ou consultez l'onglet « Tous ».
          <?php endif; ?>
        </p>
        <div class="actions-inline" style="justify-content:center;">
          <a class="btn btn-primary" href="/trainer/editor.php">
            <?= trainerSvg('plus', 15) ?>
            <span><?= $counts['all'] === 0 ? 'Créer mon premier questionnaire' : 'Nouveau questionnaire' ?></span>
          </a>
          <button type="button" class="btn btn-secondary" id="btn-empty-import">
            <?= trainerSvg('upload', 15) ?>
            <span>Importer un fichier</span>
          </button>
        </div>
      </div>
    <?php else: ?>
      <div class="lib-grid">
        <?php foreach ($questionnaires as $q): ?>
          <?php
            $qid = (int) $q['id'];
            $st = (string) $q['status'];
            $stInfo = statusBadgeInfo($st);
            $tags = is_array($q['tags'] ?? null) ? $q['tags'] : [];
          ?>
          <article class="lib-card">
            <div class="lib-card-top">
              <div>
                <h2 class="lib-card-title"><?= e($q['title']) ?></h2>
                <?php if (trim((string) $q['folder']) !== ''): ?>
                  <span class="muted" style="font-size:0.82rem;">Dossier : <strong><?= e($q['folder']) ?></strong></span>
                <?php endif; ?>
              </div>
              <span class="badge <?= e($stInfo['class']) ?>" data-tooltip-title="<?= e($statusTooltipTitles[$st] ?? $stInfo['label']) ?>" data-tooltip="<?= e($statusTooltips[$st] ?? '') ?>"><?= e($stInfo['label']) ?></span>
            </div>

            <?php if (trim((string) $q['description']) !== ''): ?>
              <p class="lib-card-desc"><?= e($q['description']) ?></p>
            <?php endif; ?>

            <div class="lib-card-meta">
              <span class="badge badge-blue"><?= (int) $q['question_count'] ?> question(s)</span>
              <span class="badge badge-green"><?= e(formatScore((float) $q['total_points'])) ?> pt(s)</span>
              <span class="badge badge-gray">Seuil : <?= e(formatScore((float) $q['pass_threshold_pct'])) ?> %</span>
              <span class="badge badge-gray"><?= e(formatLibDuration($q['global_time_limit_sec'] !== null ? (int) $q['global_time_limit_sec'] : null)) ?></span>
            </div>

            <?php if (count($tags) > 0): ?>
              <div class="lib-tags">
                <?php foreach ($tags as $tag): ?>
                  <span class="lib-tag">#<?= e($tag) ?></span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

            <div class="muted" style="font-size:0.79rem;">
              Modifié le <?= e($q['updated_at']) ?>
              <?php if ((int) $q['session_count'] > 0): ?>
                &bull; <?= (int) $q['session_count'] ?> session(s) lancée(s)
              <?php endif; ?>
            </div>

            <div class="lib-card-actions">
              <div class="lib-card-actions-primary">
                <?php if ($st !== 'archived'): ?>
                  <a class="btn btn-primary btn-sm" href="/trainer/import.php?from_questionnaire=<?= $qid ?>"
                     data-tooltip-title="Lancer une session"
                     data-tooltip="Crée une nouvelle session indépendante (code unique et QR code) à partir de ce modèle.">
                    <?= trainerSvg('play', 14) ?>
                    <span>Lancer une session</span>
                  </a>
                  <a class="btn btn-secondary btn-sm" href="/trainer/import.php?from_questionnaire=<?= $qid ?>&amp;mode=live"
                     style="background:#eef2ff; color:#4338ca; border-color:#c7d2fe;"
                     data-tooltip-title="Quiz en direct (Entraînement)"
                     data-tooltip="Lance une séance interactive question par question au tableau (sans note ni suivi de sortie d'écran).">
                    <?= trainerSvg('zap', 14) ?>
                    <span>Quiz en direct</span>
                  </a>
                <?php endif; ?>
                <a class="btn btn-subtle btn-sm" href="/trainer/editor.php?questionnaire=<?= $qid ?>"
                   data-tooltip-title="Éditer le modèle"
                   data-tooltip="Ouvre ce questionnaire dans l'éditeur pour modifier ses questions, médias ou barème. Les sessions déjà lancées ne sont pas affectées.">
                  <?= trainerSvg('edit', 14) ?>
                  <span>Éditer</span>
                </a>
              </div>

              <div class="lib-card-actions-secondary">
                <form method="post" action="/trainer/library.php" style="margin:0;">
                  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="duplicate">
                  <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                  <button class="btn btn-ghost btn-sm" type="submit"
                          data-tooltip-title="Dupliquer"
                          data-tooltip="Crée une copie indépendante de ce questionnaire (avec ses images) pour en faire une variante.">
                    <?= trainerSvg('copy', 14) ?>
                    <span>Dupliquer</span>
                  </button>
                </form>

                <form method="post" action="/trainer/library.php" style="margin:0;">
                  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="export_zip">
                  <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                  <button class="btn btn-ghost btn-sm" type="submit"
                          data-tooltip-title="Exporter ZIP"
                          data-tooltip="Télécharge un pack ZIP complet (questions.json + images et fichiers joints) réimportable sans perte.">
                    <?= trainerSvg('download', 14) ?>
                    <span>Exporter ZIP</span>
                  </button>
                </form>

                <?php if ($st === 'active'): ?>
                  <form method="post" action="/trainer/library.php" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                    <input type="hidden" name="new_status" value="standby">
                    <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                    <button class="btn btn-ghost btn-sm" type="submit"
                            data-tooltip-title="Mettre en veille"
                            data-tooltip="<?= e($actionTooltips['standby']) ?>">
                      <?= trainerSvg('pause', 14) ?>
                      <span>Mettre en veille</span>
                    </button>
                  </form>
                  <form method="post" action="/trainer/library.php" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                    <input type="hidden" name="new_status" value="archived">
                    <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                    <button class="btn btn-ghost btn-sm" type="submit"
                            data-tooltip-title="Archiver"
                            data-tooltip="<?= e($actionTooltips['archived']) ?>">
                      <?= trainerSvg('archive', 14) ?>
                      <span>Archiver</span>
                    </button>
                  </form>
                <?php elseif ($st === 'standby'): ?>
                  <form method="post" action="/trainer/library.php" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                    <input type="hidden" name="new_status" value="active">
                    <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                    <button class="btn btn-success btn-sm" type="submit"
                            data-tooltip-title="Réactiver"
                            data-tooltip="<?= e($actionTooltips['active']) ?>">
                      <?= trainerSvg('refresh', 14) ?>
                      <span>Réactiver</span>
                    </button>
                  </form>
                  <form method="post" action="/trainer/library.php" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                    <input type="hidden" name="new_status" value="archived">
                    <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                    <button class="btn btn-ghost btn-sm" type="submit"
                            data-tooltip-title="Archiver"
                            data-tooltip="<?= e($actionTooltips['archived']) ?>">
                      <?= trainerSvg('archive', 14) ?>
                      <span>Archiver</span>
                    </button>
                  </form>
                <?php else: ?>
                  <form method="post" action="/trainer/library.php" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="set_status">
                    <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                    <input type="hidden" name="new_status" value="active">
                    <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                    <button class="btn btn-success btn-sm" type="submit"
                            data-tooltip-title="Réactiver"
                            data-tooltip="<?= e($actionTooltips['active']) ?>">
                      <?= trainerSvg('refresh', 14) ?>
                      <span>Réactiver</span>
                    </button>
                  </form>
                <?php endif; ?>

                <form method="post" action="/trainer/library.php" style="margin:0;" onsubmit="return confirm('Supprimer définitivement ce questionnaire et ses images ? Les sessions déjà lancées resteront intactes.');">
                  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="questionnaire_id" value="<?= $qid ?>">
                  <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                  <button class="btn btn-danger btn-sm" type="submit"
                          data-tooltip-title="Supprimer le modèle"
                          data-tooltip="Supprime définitivement ce modèle et ses images de la bibliothèque. Les sessions déjà lancées restent intactes.">
                    <?= trainerSvg('trash', 14) ?>
                    <span>Supprimer</span>
                  </button>
                </form>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </main>

  <script>
    (function () {
      var panel = document.getElementById('lib-import-panel');
      var openBtn = document.getElementById('btn-toggle-import');
      var emptyOpenBtn = document.getElementById('btn-empty-import');
      var closeBtn = document.getElementById('btn-close-import');
      function openImportPanel() {
        if (!panel) return;
        panel.classList.remove('hidden');
        panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
      if (openBtn && panel) {
        openBtn.addEventListener('click', function () {
          panel.classList.toggle('hidden');
        });
      }
      if (emptyOpenBtn) {
        emptyOpenBtn.addEventListener('click', openImportPanel);
      }
      if (closeBtn && panel) {
        closeBtn.addEventListener('click', function () {
          panel.classList.add('hidden');
        });
      }

      // Guide de démarrage (toujours visible si la bibliothèque est vide)
      var guide = document.getElementById('trainer-onboarding');
      var dismissBtn = document.getElementById('btn-dismiss-onboarding');
      if (guide) {
        var forceShow = guide.getAttribute('data-force-show') === '1';
        if (!forceShow) {
          var dismissed = false;
          try { dismissed = localStorage.getItem('trainer_onboarding_dismissed') === '1'; } catch (_) {}
          if (!dismissed) guide.classList.remove('hidden');
        }
        if (dismissBtn) {
          dismissBtn.addEventListener('click', function () {
            guide.classList.add('hidden');
            try { localStorage.setItem('trainer_onboarding_dismissed', '1'); } catch (_) {}
          });
        }
      }
    })();
  </script>
</body>
</html>
