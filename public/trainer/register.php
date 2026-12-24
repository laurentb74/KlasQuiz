<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';

startAppSession();
$pdo = getDb();

if (isTrainerAuthenticated($pdo)) {
    header('Location: /trainer/library.php');
    exit;
}

$allowRegistration = getAppSetting($pdo, 'allow_registration', '0') === '1';

$error = '';
$formUsername = '';
$formDisplayName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $allowRegistration) {
    $formUsername = trim((string) ($_POST['username'] ?? ''));
    $formDisplayName = trim((string) ($_POST['display_name'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');
    $inviteCode = (string) ($_POST['invite_code'] ?? '');

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Jeton de sécurité expiré. Veuillez réessayer.';
    } elseif ($password !== $passwordConfirm) {
        $error = 'Les deux mots de passe ne correspondent pas.';
    } else {
        $res = registerTrainer($pdo, $formUsername, $formDisplayName, $password, $inviteCode);
        if ($res['ok'] && is_array($res['trainer'])) {
            session_regenerate_id(true);
            $_SESSION['trainer_id'] = (int) $res['trainer']['id'];
            $_SESSION['trainer_role'] = (string) $res['trainer']['role'];
            $_SESSION['trainer_auth'] = true;
            $_SESSION['trainer_session_version'] = (int) ($res['trainer']['session_version'] ?? 1);
            header('Location: /trainer/library.php?msg=registered');
            exit;
        }
        $error = (string) ($res['error'] ?? 'Impossible de créer le compte.');
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Inscription formateur — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
</head>
<body>
  <header class="app-header">
    <div class="brand">
      <?= renderBrandBadge() ?>
      <span>site WEB d'éval — Espace formateur</span>
    </div>
    <a class="btn btn-secondary btn-sm" href="/trainer/login.php">
      <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
      <span>Connexion</span>
    </a>
  </header>

  <main class="container" style="margin-top: 28px; max-width: 520px;">
    <section class="card">
      <h1 class="card-title">Créer un compte formateur</h1>

      <?php if (!$allowRegistration): ?>
        <div class="alert alert-warning" role="alert">
          <strong>Inscriptions fermées.</strong> La création de nouveaux comptes formateurs est actuellement désactivée par l'administrateur. Contactez-le pour obtenir un accès.
        </div>
        <a class="btn btn-primary btn-block" href="/trainer/login.php">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
          <span>Retour à la connexion</span>
        </a>
      <?php else: ?>
        <p class="muted">
          Votre espace est strictement privé et isolé : vous seul voyez vos questionnaires, vos sessions et les copies de vos apprenants. Un code d'invitation est requis.
        </p>

        <?php if ($error !== ''): ?>
          <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="/trainer/register.php">
          <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">

          <div class="form-group">
            <label class="form-label" for="invite_code">Code d'invitation *</label>
            <input class="input" type="text" id="invite_code" name="invite_code" required autofocus autocomplete="off" placeholder="Code fourni par l'administrateur">
          </div>

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="username">Identifiant *</label>
              <input class="input" type="text" id="username" name="username" required minlength="3" maxlength="40" pattern="[a-zA-Z0-9._-]{3,40}" autocomplete="username" value="<?= e($formUsername) ?>" placeholder="ex : j.dupont">
              <span class="form-hint">3-40 car. (lettres, chiffres, ., _, -)</span>
            </div>

            <div class="form-group">
              <label class="form-label" for="display_name">Nom affiché *</label>
              <input class="input" type="text" id="display_name" name="display_name" required maxlength="80" autocomplete="name" value="<?= e($formDisplayName) ?>" placeholder="ex : Julie Dupont">
            </div>
          </div>

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="password">Mot de passe *</label>
              <input class="input" type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
              <span class="form-hint">Minimum 8 caractères.</span>
            </div>

            <div class="form-group">
              <label class="form-label" for="password_confirm">Confirmer le mot de passe *</label>
              <input class="input" type="password" id="password_confirm" name="password_confirm" required minlength="8" autocomplete="new-password">
            </div>
          </div>

          <button class="btn btn-primary btn-block" type="submit">
            <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
            <span>Créer mon compte</span>
          </button>
        </form>

        <p class="muted" style="text-align:center; margin: 16px 0 0; font-size:0.9rem;">
          Déjà inscrit ? <a href="/trainer/login.php" style="font-weight:600;">Se connecter</a>
        </p>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
