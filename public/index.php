<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/normalize.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = sanitizeSessionCode((string) ($_POST['session_code'] ?? ''));
    if ($code === '') {
        $error = 'Veuillez saisir le code de la session fourni par votre formateur.';
    } else {
        $pdo = getDb();
        $stmt = $pdo->prepare('SELECT session_mode FROM sessions WHERE code = :code LIMIT 1');
        $stmt->execute([':code' => $code]);
        $mode = $stmt->fetchColumn();
        if ($mode === 'live') {
            header('Location: /live.php?session=' . rawurlencode($code));
        } else {
            header('Location: /exam.php?session=' . rawurlencode($code));
        }
        exit;
    }
}
$cssVersion = (int) @filemtime(__DIR__ . '/assets/style.css');
$a11yJsVersion = (int) @filemtime(__DIR__ . '/assets/accessibility.js');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>site WEB d'éval — Accès évaluation ou quiz en direct</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= $cssVersion ?>">
  <script src="/assets/accessibility.js?v=<?= $a11yJsVersion ?>"></script>
</head>
<body>
  <header class="app-header">
    <a class="brand" href="/index.php" style="text-decoration:none;">
      <?= renderBrandBadge() ?>
      <span>site WEB d'éval</span>
    </a>
    <div class="actions-inline">
      <button type="button" class="btn btn-secondary btn-sm dyslexic-toggle-btn" data-dyslexic-toggle aria-pressed="false" title="Activer ou désactiver la police OpenDyslexic (confort de lecture)">
        <span>OpenDyslexic</span>
      </button>
      <a class="btn btn-secondary btn-sm" href="/trainer/login.php">
        <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        <span>Espace formateur</span>
      </a>
    </div>
  </header>

  <main class="container landing-container">
    <section class="card hero-card">
      <div class="badge badge-blue" style="margin-bottom: 12px;">Plateforme d'évaluation &amp; quiz en direct</div>
      <h1 class="hero-title">Rejoindre une session</h1>
      <p class="muted hero-subtitle">
        Scannez le QR code projeté par votre formateur avec votre smartphone, ou saisissez directement votre code d'évaluation ou de quiz en direct ci-dessous.
      </p>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="/index.php" class="landing-form">
        <div class="form-group">
          <label class="form-label" for="session_code">Code de session</label>
          <input
            class="input code-input-lg"
            type="text"
            id="session_code"
            name="session_code"
            placeholder="EVAL-A7K9M2 ou LIVE-A7K9M2"
            autocomplete="off"
            autocapitalize="characters"
            spellcheck="false"
            maxlength="32"
            required
          >
          <span class="form-hint">Le code figure sur le tableau ou la fiche QR code de la session.</span>
        </div>
        <button class="btn btn-primary btn-block btn-lg" type="submit">
          <span>Rejoindre la session</span>
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
        </button>
        <p class="landing-reassurance">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          <span>Aucun compte à créer : un code session et votre nom suffisent.</span>
        </p>
      </form>
    </section>

    <section class="landing-features" aria-label="Fonctionnement">
      <div class="landing-feature">
        <div class="landing-feature-head">
          <span class="landing-step-num" aria-hidden="true">1</span>
          <strong>Identifiez-vous</strong>
          <svg class="landing-feature-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        </div>
        <span>Renseignez simplement vos nom et prénom (ou un pseudonyme en quiz en direct).</span>
      </div>
      <div class="landing-feature">
        <div class="landing-feature-head">
          <span class="landing-step-num" aria-hidden="true">2</span>
          <strong>Participez facilement</strong>
          <svg class="landing-feature-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
        </div>
        <span>Sauvegarde locale automatique sur votre appareil en cas de coupure.</span>
      </div>
      <div class="landing-feature">
        <div class="landing-feature-head">
          <span class="landing-step-num" aria-hidden="true">3</span>
          <strong>Validez vos réponses</strong>
          <svg class="landing-feature-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/></svg>
        </div>
        <span>Confirmation immédiate et claire à chaque étape.</span>
      </div>
    </section>

    <p class="footer-note">
      Évaluation &amp; quiz en direct &bull;
      <a href="/trainer/login.php">Espace formateur</a>
    </p>
  </main>
</body>
</html>
