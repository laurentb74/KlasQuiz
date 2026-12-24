<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit;
}

/**
 * Barre de navigation partagée de l'espace formateur, système d'infobulles riches
 * et modale d'aide rapide (? Aide).
 *
 * Variables attendues (optionnelles) :
 * - string $navActive : 'library' | 'editor' | 'import' | 'admin' | 'grade' | 'report'
 * - string $navSubtitle : sous-titre affiché près du logo (facultatif)
 */

if (!function_exists('getCurrentTrainer')) {
    require_once dirname(__DIR__, 2) . '/src/auth.php';
}
if (!function_exists('getPageGuide')) {
    require_once dirname(__DIR__, 2) . '/src/guides_data.php';
}

if (!function_exists('trainerSvg')) {
    /**
     * Retourne une icône SVG inline propre (style Lucide, 100 % auto-hébergée).
     */
    function trainerSvg(string $name, int $size = 15, string $extraClass = ''): string
    {
        $paths = match ($name) {
            'book' => '<path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>',
            'edit' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
            'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
            'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/>',
            'eye' => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
            'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
            'help' => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
            'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
            'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
            'play' => '<polygon points="6 3 20 12 6 21 6 3"/>',
            'copy' => '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
            'archive' => '<rect x="2" y="4" width="20" height="5" rx="2"/><path d="M4 9v9a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9"/><path d="M10 13h4"/>',
            'pause' => '<rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/>',
            'refresh' => '<path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><polyline points="21 3 21 8 16 8"/>',
            'trash' => '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
            'save' => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2Z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
            'rotate-ccw' => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>',
            'file-text' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/>',
            'file-code' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><polyline points="14 2 14 8 20 8"/><polyline points="10 13 8 15 10 17"/><polyline points="14 13 16 15 14 17"/>',
            'file-spreadsheet' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><polyline points="14 2 14 8 20 8"/><path d="M8 13h2"/><path d="M14 13h2"/><path d="M8 17h2"/><path d="M14 17h2"/>',
            'printer' => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
            'lock' => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
            'unlock' => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
            'qr' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3z"/><path d="M17 17h4v4h-4z"/><path d="M14 20h3"/>',
            'chevron-down' => '<polyline points="6 9 12 15 18 9"/>',
            'arrow-left' => '<line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/>',
            'arrow-up' => '<line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/>',
            'arrow-down' => '<line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/>',
            'x' => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
            'check' => '<polyline points="20 6 9 17 4 12"/>',
            'check-square' => '<polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
            'key' => '<circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/>',
            'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/>',
            'user-x' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" y1="8" x2="22" y2="13"/><line x1="22" y1="8" x2="17" y2="13"/>',
            'user-check' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>',
            'alert-triangle' => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
            'filter' => '<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>',
            'folder' => '<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2Z"/>',
            'inbox' => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11Z"/>',
            'sliders' => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
            'layers' => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
            'image' => '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
            'bar-chart' => '<line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/>',
            'clipboard-check' => '<rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
            'clock' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
            'zap' => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
            'maximize' => '<polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/>',
            'minimize' => '<polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/><line x1="14" y1="10" x2="21" y2="3"/><line x1="3" y1="21" x2="10" y2="14"/>',
            'arrow-right' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
            'award' => '<circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/>',
            'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            default => '<circle cx="12" cy="12" r="9"/>',
        };
        $cls = trim('btn-icon ' . $extraClass);
        return '<svg class="' . $cls . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
    }
}

$_navTrainer = getCurrentTrainer();
$_navCsrf = getCsrfToken();
$_navScript = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$_navPageKey = match ($_navScript) {
    'library.php' => 'library',
    'editor.php' => 'editor',
    'import.php' => 'import',
    'grade.php' => 'grade',
    'report.php' => 'report',
    'admin.php' => 'admin',
    'guide.php' => 'guide',
    default => 'library',
};
$_navActiveKey = $navActive ?? match ($_navScript) {
    'library.php' => 'library',
    'editor.php' => 'editor',
    'import.php', 'grade.php', 'report.php' => 'import',
    'admin.php' => 'admin',
    'guide.php' => 'guide',
    default => '',
};
$_navIsAdmin = isAdminTrainer();
$_navPageGuide = getPageGuide($_navPageKey);
$_navCoreConcepts = getGeneralGuideCoreConcepts();
$_navGeneralFaqPreview = array_slice(getGeneralFaq(), 0, 5);
$_navFormatsGuide = !empty($_navPageGuide['include_formats']) ? getQuestionFormatsGuide() : [];
?>
<style>
  .trainer-topbar {
    position: sticky;
    top: 0;
    z-index: 30;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  }
  .trainer-topbar-inner {
    max-width: 1200px;
    margin: 0 auto;
    padding: 10px 16px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 16px;
  }
  .trainer-nav-links {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }
  .trainer-nav-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 7px 12px;
    border-radius: 9px;
    font-size: 0.9rem;
    font-weight: 600;
    color: var(--text-muted);
    text-decoration: none;
    border: 1px solid transparent;
    transition: background-color 0.15s ease, color 0.15s ease;
  }
  .trainer-nav-link:hover {
    background: var(--surface-alt);
    color: var(--text);
    text-decoration: none;
  }
  .trainer-nav-link.is-active {
    background: var(--primary-soft);
    color: var(--primary);
    border-color: #bfdbfe;
  }
  .trainer-nav-user {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }
  .trainer-user-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 999px;
    background: var(--surface-alt);
    border: 1px solid var(--border);
    font-size: 0.84rem;
    font-weight: 600;
    color: var(--text);
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .trainer-user-badge .role-dot {
    width: 8px;
    height: 8px;
    border-radius: 999px;
    background: var(--primary);
    flex-shrink: 0;
  }
  .trainer-user-badge.is-admin .role-dot {
    background: var(--warning);
  }
  .security-default-pwd-banner {
    background: #fef2f2;
    border-bottom: 2px solid #dc2626;
    color: #991b1b;
    padding: 10px 16px;
    font-size: 0.9rem;
  }
  .security-default-pwd-banner-inner {
    max-width: 1200px;
    margin: 0 auto;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
  }
  @media (max-width: 780px) {
    .trainer-topbar-inner {
      padding: 10px 12px;
    }
    .trainer-nav-links {
      order: 3;
      width: 100%;
    }
    .trainer-nav-link {
      padding: 6px 10px;
      font-size: 0.85rem;
    }
  }
  @media print {
    .trainer-topbar,
    .security-default-pwd-banner {
      display: none !important;
    }
  }
</style>
<header class="trainer-topbar no-print">
  <div class="trainer-topbar-inner">
    <a class="brand" href="/trainer/library.php" style="text-decoration:none;">
      <?= renderBrandBadge() ?>
      <span>site WEB d'éval</span>
    </a>

    <nav class="trainer-nav-links" aria-label="Navigation formateur">
      <a class="trainer-nav-link <?= $_navActiveKey === 'library' ? 'is-active' : '' ?>" href="/trainer/library.php"
         data-tooltip-title="Bibliothèque privée"
         data-tooltip="Retrouvez vos modèles de questionnaires réutilisables, classez-les par dossier et lancez des sessions indépendantes.">
        <?= trainerSvg('book') ?>
        <span>Bibliothèque</span>
      </a>
      <a class="trainer-nav-link <?= $_navActiveKey === 'editor' ? 'is-active' : '' ?>" href="/trainer/editor.php"
         data-tooltip-title="Éditeur de questionnaire"
         data-tooltip="Créez ou modifiez un sujet (10 formats de questions, images, fichiers joints et règle de sortie d'écran).">
        <?= trainerSvg('edit') ?>
        <span>Éditeur</span>
      </a>
      <a class="trainer-nav-link <?= $_navActiveKey === 'import' ? 'is-active' : '' ?>" href="/trainer/import.php"
         data-tooltip-title="Sessions &amp; Suivi en direct"
         data-tooltip="Générez les QR codes de classe, suivez l'avancement en temps réel, corrigez les copies et exportez les résultats.">
        <?= trainerSvg('activity') ?>
        <span>Sessions &amp; Suivi</span>
      </a>
      <?php if ($_navIsAdmin): ?>
        <a class="trainer-nav-link <?= $_navActiveKey === 'admin' ? 'is-active' : '' ?>" href="/trainer/admin.php"
           data-tooltip-title="Administration"
           data-tooltip="Gérez les comptes formateurs, le code d'invitation, les inscriptions, le logo et les sauvegardes AES-256.">
          <?= trainerSvg('shield') ?>
          <span>Admin</span>
        </a>
      <?php endif; ?>
    </nav>

    <div class="trainer-nav-user">
      <button type="button" class="btn btn-ghost btn-sm" id="btn-trainer-help"
              aria-haspopup="dialog" aria-controls="trainer-help-modal"
              data-tooltip-title="Aide rapide"
              data-tooltip="Comprendre le fonctionnement en 30 secondes : modèles vs sessions, statuts, clôture vs purge, sorties d'écran.">
        <?= trainerSvg('help') ?>
        <span>Aide</span>
      </button>
      <?php if ($_navTrainer !== null): ?>
        <span class="trainer-user-badge <?= $_navIsAdmin ? 'is-admin' : '' ?>" title="<?= e($_navTrainer['username']) ?> (<?= e($_navIsAdmin ? 'Administrateur' : 'Formateur') ?>)">
          <span class="role-dot" aria-hidden="true"></span>
          <span><?= e($_navTrainer['display_name']) ?></span>
        </span>
      <?php endif; ?>
      <a class="btn btn-secondary btn-sm" href="/index.php"
         data-tooltip-title="Accueil élève"
         data-tooltip="Ouvre la page d'accueil telle que les apprenants la voient pour saisir leur code session.">
        <?= trainerSvg('eye') ?>
        <span>Vue élève</span>
      </a>
      <form method="post" action="/trainer/logout.php" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= e($_navCsrf) ?>">
        <button class="btn btn-ghost btn-sm" type="submit"
                data-tooltip-title="Déconnexion"
                data-tooltip="Ferme votre session formateur sur cet ordinateur (vos questionnaires et résultats restent enregistrés).">
          <?= trainerSvg('logout') ?>
          <span>Déconnexion</span>
        </button>
      </form>
    </div>
  </div>
</header>

<!-- Modale d'aide contextuelle + guide général (100 % accessible clavier / Escape) -->
<div class="app-modal-backdrop hidden no-print" id="trainer-help-modal" role="dialog" aria-modal="true" aria-labelledby="trainer-help-title">
  <div class="app-modal is-wide">
    <div class="app-modal-header">
      <div style="display:flex; align-items:center; gap:8px;">
        <?= trainerSvg('help', 18) ?>
        <h2 id="trainer-help-title" style="margin:0; font-size:1.15rem;">Aide &amp; Guide — <?= e((string) ($_navPageGuide['title'] ?? 'Espace formateur')) ?></h2>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="btn-close-trainer-help" aria-label="Fermer l'aide">
        <?= trainerSvg('x', 16) ?>
      </button>
    </div>

    <div class="help-tabs" role="tablist" aria-label="Sections d'aide">
      <button type="button" class="help-tab-btn is-active" data-help-tab="page" role="tab" aria-selected="true">
        Aide de cette page
      </button>
      <button type="button" class="help-tab-btn" data-help-tab="general" role="tab" aria-selected="false">
        Guide général
      </button>
    </div>

    <div class="app-modal-body">
      <!-- Onglet 1 : Aide contextuelle de la page courante -->
      <div id="help-tab-panel-page" role="tabpanel">
        <?php if (!empty($_navPageGuide['intro'])): ?>
          <p style="margin:0 0 12px; font-size:0.92rem; line-height:1.5;"><?= e((string) $_navPageGuide['intro']) ?></p>
        <?php endif; ?>

        <?php foreach (($_navPageGuide['sections'] ?? []) as $_pgSec): ?>
          <div class="help-section">
            <h3 class="help-section-title"><?= e((string) ($_pgSec['title'] ?? '')) ?></h3>
            <ul class="help-list">
              <?php foreach (($_pgSec['items'] ?? []) as $_pgItem): ?>
                <li class="help-list-item">
                  <strong><?= e((string) ($_pgItem['label'] ?? '')) ?> :</strong>
                  <span><?= e((string) ($_pgItem['text'] ?? '')) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>

        <?php if (!empty($_navFormatsGuide)): ?>
          <div class="help-section">
            <h3 class="help-section-title">Les 10 formats de questions &amp; formes Hotspot</h3>
            <div class="help-format-grid">
              <?php foreach ($_navFormatsGuide as $_fmt): ?>
                <div class="help-format-card">
                  <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:6px; flex-wrap:wrap;">
                    <strong><?= e((string) ($_fmt['label'] ?? '')) ?></strong>
                    <span class="badge badge-blue"><?= e((string) ($_fmt['badge'] ?? '')) ?></span>
                  </div>
                  <p class="muted" style="margin:5px 0 4px; font-size:0.84rem;"><?= e((string) ($_fmt['summary'] ?? '')) ?></p>
                  <?php if (!empty($_fmt['scoring_modes'])): ?>
                    <p style="margin:3px 0; font-size:0.81rem;"><strong>Notation :</strong> <?= e((string) $_fmt['scoring_modes']) ?></p>
                  <?php endif; ?>
                  <?php if (!empty($_fmt['tip'])): ?>
                    <div class="help-format-tip"><?= e((string) $_fmt['tip']) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($_fmt['shapes']) && is_array($_fmt['shapes'])): ?>
                    <div class="help-shapes-grid" style="margin-top:8px;">
                      <?php foreach ($_fmt['shapes'] as $_sh): ?>
                        <div class="help-shape-box">
                          <strong><?= e((string) ($_sh['label'] ?? '')) ?></strong>
                          <p class="muted" style="margin:2px 0; font-size:0.79rem;"><?= e((string) ($_sh['how_to'] ?? '')) ?></p>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>

        <?php if (!empty($_navPageGuide['quick_tips']) && is_array($_navPageGuide['quick_tips'])): ?>
          <div class="page-guide-callout">
            <strong>Conseils rapides :</strong>
            <ul style="margin:5px 0 0; padding-left:18px; font-size:0.85rem; line-height:1.45;">
              <?php foreach ($_navPageGuide['quick_tips'] as $_tip): ?>
                <li><?= e((string) $_tip) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>

        <?php if (!empty($_navPageGuide['faq']) && is_array($_navPageGuide['faq'])): ?>
          <div class="help-faq-list" style="margin-top:12px;">
            <?php foreach ($_navPageGuide['faq'] as $_fq): ?>
              <details class="help-faq-item">
                <summary><?= e((string) ($_fq['q'] ?? '')) ?></summary>
                <div style="padding:4px 0 6px; font-size:0.85rem; color:var(--text-muted); line-height:1.45;">
                  <?= e((string) ($_fq['a'] ?? '')) ?>
                </div>
              </details>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <!-- Onglet 2 : Guide général -->
      <div id="help-tab-panel-general" class="hidden" role="tabpanel">
        <div class="help-glossary-grid">
          <?php foreach ($_navCoreConcepts as $_cc): ?>
            <div class="help-glossary-item">
              <strong><?= e((string) ($_cc['title'] ?? '')) ?></strong>
              <p class="muted" style="margin:4px 0 0; font-size:0.85rem; line-height:1.45;"><?= e((string) ($_cc['text'] ?? '')) ?></p>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if (!empty($_navGeneralFaqPreview)): ?>
          <div class="help-section" style="margin-top:14px;">
            <h3 class="help-section-title">Questions fréquentes (aperçu)</h3>
            <div class="help-faq-list">
              <?php foreach ($_navGeneralFaqPreview as $_gfq): ?>
                <details class="help-faq-item">
                  <summary><?= e((string) ($_gfq['q'] ?? '')) ?></summary>
                  <div style="padding:4px 0 6px; font-size:0.85rem; color:var(--text-muted); line-height:1.45;">
                    <?= e((string) ($_gfq['a'] ?? '')) ?>
                  </div>
                </details>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="app-modal-footer">
      <a class="btn btn-secondary btn-sm" href="/trainer/guide.php">
        <?= trainerSvg('book', 14) ?>
        <span>Guide complet &amp; recherche</span>
      </a>
      <button type="button" class="btn btn-ghost btn-sm" id="btn-restore-onboarding">
        <?= trainerSvg('refresh', 14) ?>
        <span>Réafficher le guide de démarrage</span>
      </button>
      <button type="button" class="btn btn-primary btn-sm" id="btn-ok-trainer-help">Fermer</button>
    </div>
  </div>
</div>

<?php
$_navShowDefaultPwdAlert = false;
if ($_navIsAdmin && function_exists('isAdminUsingDefaultPassword') && function_exists('getDb')) {
    try {
        $_navShowDefaultPwdAlert = isAdminUsingDefaultPassword(getDb());
    } catch (Throwable) {
        $_navShowDefaultPwdAlert = false;
    }
}
?>
<?php if ($_navShowDefaultPwdAlert): ?>
  <div class="security-default-pwd-banner no-print" role="alert">
    <div class="security-default-pwd-banner-inner">
      <span style="display:inline-flex; align-items:center; gap:8px;">
        <?= trainerSvg('alert-triangle', 16) ?>
        <span>
          <strong>Alerte sécurité :</strong> le compte administrateur utilise encore le mot de passe d'exemple
          (<code><?= e(DEFAULT_ADMIN_PASSWORD) ?></code>). Changez-le immédiatement avant toute mise en production.
        </span>
      </span>
      <a class="btn btn-danger btn-sm" href="/trainer/admin.php#mon-mot-de-passe">Changer mon mot de passe</a>
    </div>
  </div>
<?php endif; ?>
<script>
(function () {
  if (window.__appTooltipInit) return;
  window.__appTooltipInit = true;
  document.body.classList.add('has-js-tooltip');

  var tip = document.createElement('div');
  tip.className = 'app-tooltip';
  tip.setAttribute('role', 'tooltip');
  document.body.appendChild(tip);

  var currentTarget = null;

  function hideTip() {
    currentTarget = null;
    tip.classList.remove('is-visible');
  }

  function showTip(el) {
    var title = el.getAttribute('data-tooltip-title');
    var text = el.getAttribute('data-tooltip');
    if (!text && !title) {
      hideTip();
      return;
    }
    currentTarget = el;
    tip.textContent = '';
    if (title) {
      var titleSpan = document.createElement('span');
      titleSpan.className = 'app-tooltip-title';
      titleSpan.textContent = title;
      tip.appendChild(titleSpan);
    }
    if (text) {
      var bodySpan = document.createElement('span');
      bodySpan.className = 'app-tooltip-body';
      bodySpan.textContent = text;
      tip.appendChild(bodySpan);
    }
    tip.classList.add('is-visible');

    var rect = el.getBoundingClientRect();
    var tipRect = tip.getBoundingClientRect();
    var pad = 8;

    var left = rect.left + (rect.width / 2) - (tipRect.width / 2);
    left = Math.max(pad, Math.min(window.innerWidth - tipRect.width - pad, left));

    var top = rect.top - tipRect.height - 8;
    if (top < pad) {
      top = rect.bottom + 8;
    }
    if (top + tipRect.height > window.innerHeight - pad) {
      top = Math.max(pad, window.innerHeight - tipRect.height - pad);
    }

    tip.style.left = Math.round(left) + 'px';
    tip.style.top = Math.round(top) + 'px';
  }

  document.addEventListener('mouseover', function (e) {
    var el = e.target.closest ? e.target.closest('[data-tooltip], [data-tooltip-title]') : null;
    if (!el) return;
    if (el !== currentTarget) showTip(el);
  });

  document.addEventListener('mouseout', function (e) {
    if (!currentTarget) return;
    var rel = e.relatedTarget;
    if (rel && currentTarget.contains && currentTarget.contains(rel)) return;
    var fromEl = e.target.closest ? e.target.closest('[data-tooltip], [data-tooltip-title]') : null;
    if (fromEl === currentTarget) hideTip();
  });

  document.addEventListener('focusin', function (e) {
    var el = e.target.closest ? e.target.closest('[data-tooltip], [data-tooltip-title]') : null;
    if (el) showTip(el);
  });

  document.addEventListener('focusout', function () {
    hideTip();
  });

  window.addEventListener('scroll', hideTip, true);
  window.addEventListener('resize', hideTip);

  // Modale d'aide formateur (2 onglets : page / general)
  var helpModal = document.getElementById('trainer-help-modal');
  var openHelp = document.getElementById('btn-trainer-help');
  var closeHelp = document.getElementById('btn-close-trainer-help');
  var okHelp = document.getElementById('btn-ok-trainer-help');
  var restoreGuide = document.getElementById('btn-restore-onboarding');
  var helpTabBtns = helpModal ? Array.prototype.slice.call(helpModal.querySelectorAll('[data-help-tab]')) : [];
  var panelPage = document.getElementById('help-tab-panel-page');
  var panelGeneral = document.getElementById('help-tab-panel-general');

  function switchHelpTab(tabName) {
    var target = tabName === 'general' ? 'general' : 'page';
    helpTabBtns.forEach(function (b) {
      var active = b.getAttribute('data-help-tab') === target;
      b.classList.toggle('is-active', active);
      b.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    if (panelPage) panelPage.classList.toggle('hidden', target !== 'page');
    if (panelGeneral) panelGeneral.classList.toggle('hidden', target !== 'general');
  }

  function openHelpModal(tabName) {
    if (!helpModal) return;
    hideTip();
    switchHelpTab(tabName || 'page');
    helpModal.classList.remove('hidden');
    if (closeHelp) closeHelp.focus();
  }

  function closeHelpModal() {
    if (!helpModal) return;
    helpModal.classList.add('hidden');
    if (openHelp) openHelp.focus();
  }

  window.openTrainerHelp = openHelpModal;

  helpTabBtns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      switchHelpTab(btn.getAttribute('data-help-tab'));
    });
  });

  if (openHelp && helpModal) {
    openHelp.addEventListener('click', function () {
      openHelpModal('page');
    });
  }
  if (closeHelp) closeHelp.addEventListener('click', closeHelpModal);
  if (okHelp) okHelp.addEventListener('click', closeHelpModal);
  if (helpModal) {
    helpModal.addEventListener('click', function (e) {
      if (e.target === helpModal) closeHelpModal();
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && helpModal && !helpModal.classList.contains('hidden')) {
      closeHelpModal();
    }
  });
  if (restoreGuide) {
    restoreGuide.addEventListener('click', function () {
      try { localStorage.removeItem('trainer_onboarding_dismissed'); } catch (_) {}
      var onboarding = document.getElementById('trainer-onboarding');
      if (onboarding) {
        onboarding.classList.remove('hidden');
        closeHelpModal();
        onboarding.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      } else {
        window.location.href = '/trainer/library.php';
      }
    });
  }
})();
</script>
