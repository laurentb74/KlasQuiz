<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/normalize.php';

$pdo = getDb();
$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ''));
$session = null;

if ($sessionCode !== '') {
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $sessionCode]);
    $row = $stmt->fetch();
    if ($row !== false) {
        $session = $row;
    }
}

if ($session !== null && (string) ($session['session_mode'] ?? 'exam') !== 'live') {
    header('Location: /exam.php?session=' . rawurlencode((string) $session['code']));
    exit;
}

$cssVersion = (int) @filemtime(__DIR__ . '/assets/style.css');
$jsVersion = (int) @filemtime(__DIR__ . '/assets/live_student.js');
$a11yJsVersion = (int) @filemtime(__DIR__ . '/assets/accessibility.js');
$isClosed = $session !== null && (int) ($session['is_active'] ?? 0) !== 1;
$initialLiveState = $session !== null ? (string) ($session['live_state'] ?? 'lobby') : 'lobby';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $session ? e($session['title']) . ' — Quiz en direct' : 'Quiz en direct — site WEB d\'éval' ?></title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= $cssVersion ?>">
  <script src="/assets/accessibility.js?v=<?= $a11yJsVersion ?>"></script>
</head>
<body>
<?php if ($session === null): ?>
  <header class="app-header">
    <a class="brand" href="/index.php" style="text-decoration:none;">
      <?= renderBrandBadge() ?>
      <span>site WEB d'éval</span>
    </a>
  </header>
  <main class="live-student-shell" style="margin-top: 24px;">
    <section class="card">
      <h1 class="card-title">Quiz introuvable</h1>
      <p class="alert alert-danger">
        <?= $sessionCode === '' ? 'Aucun code de session indiqué.' : 'Le code de session « ' . e($sessionCode) . ' » n\'existe pas ou a été supprimé.' ?>
      </p>
      <a class="btn btn-primary" href="/index.php">
        <span>Saisir un autre code</span>
        <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
      </a>
    </section>
  </main>
<?php else: ?>
  <header class="app-header">
    <div class="brand">
      <?= renderBrandBadge() ?>
      <span><?= e($session['title']) ?></span>
    </div>
    <div class="actions-inline">
      <button type="button" class="btn btn-secondary btn-sm dyslexic-toggle-btn" data-dyslexic-toggle aria-pressed="false" title="Activer ou désactiver la police OpenDyslexic (confort de lecture)">
        <span>OpenDyslexic</span>
      </button>
      <span class="badge badge-live">
        <svg class="btn-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="2"/><path d="M16.24 7.76a6 6 0 0 1 0 8.49m-8.48-.01a6 6 0 0 1 0-8.49m11.31-2.82a10 10 0 0 1 0 14.14m-14.14 0a10 10 0 0 1 0-14.14"/></svg>
        <span>Quiz en direct</span>
      </span>
      <span id="live-student-nick" class="badge badge-gray hidden"></span>
      <span id="live-student-reconnect" class="badge live-reconnect-badge hidden" role="status" aria-live="polite">Reconnexion en cours…</span>
      <span id="live-student-timer" class="live-timer-pill hidden" aria-live="polite"></span>
    </div>
  </header>

  <main class="live-student-shell">
    <div id="live-student-root">
      <?php if ($isClosed || $initialLiveState === 'finished'): ?>
        <section id="live-closed-fallback" class="card confirm-hero is-review">
          <div class="confirm-hero-icon" aria-hidden="true">
            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          </div>
          <h1 class="confirm-hero-title">
            <?= $isClosed ? 'Session clôturée' : 'Ce quiz en direct est terminé' ?>
          </h1>
          <p class="confirm-hero-subtitle">
            <?= $isClosed
                ? 'Cette séance d\'entraînement n\'est plus ouverte aux nouvelles participations.'
                : 'Le formateur a terminé cette séance d\'entraînement. Merci de votre intérêt !' ?>
          </p>
          <div class="confirm-actions">
            <a class="btn btn-primary btn-sm" href="/index.php">
              <span>Rejoindre une autre session</span>
              <svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
            </a>
          </div>
        </section>
      <?php else: ?>
        <section class="card live-wait-card">
          <p class="muted" style="margin:0;">Chargement du quiz en direct...</p>
        </section>
      <?php endif; ?>
    </div>
  </main>

  <div id="image-lightbox" class="image-lightbox hidden" role="dialog" aria-modal="true" aria-label="Image agrandie">
    <button type="button" id="image-lightbox-close" class="image-lightbox-close" aria-label="Fermer l'image agrandie">
      <svg class="btn-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      <span>Fermer</span>
    </button>
    <img id="image-lightbox-img" src="" alt="Illustration agrandie">
    <span class="image-lightbox-hint">Touchez ou cliquez sur l'image pour réduire et revenir à la question</span>
  </div>

  <script id="live-student-config" type="application/json"><?= jsonEncodeForHtml([
      'sessionCode' => (string) $session['code'],
      'sessionTitle' => (string) $session['title'],
      'isActive' => (int) ($session['is_active'] ?? 0) === 1,
      'initialState' => $initialLiveState,
      'gamified' => (int) ($session['live_gamified'] ?? 0) === 1,
      'joinUrl' => '/api/live_join.php',
      'pollUrl' => '/api/live_poll.php',
      'answerUrl' => '/api/live_answer.php',
  ]) ?></script>
  <script src="/assets/live_student.js?v=<?= $jsVersion ?>" defer></script>
<?php endif; ?>
</body>
</html>
