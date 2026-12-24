<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';

startAppSession();
$pdo = getDb();

/**
 * Valide la destination de redirection post-connexion (uniquement sous /trainer/).
 */
function safeTrainerRedirect(string $candidate): string
{
    $candidate = trim($candidate);
    if ($candidate === '' || !str_starts_with($candidate, '/trainer/')) {
        return '/trainer/library.php';
    }
    if (str_contains($candidate, "\r") || str_contains($candidate, "\n") || str_starts_with($candidate, '//')) {
        return '/trainer/library.php';
    }
    $path = parse_url($candidate, PHP_URL_PATH);
    if (!is_string($path) || !str_starts_with($path, '/trainer/')) {
        return '/trainer/library.php';
    }
    if (in_array($path, ['/trainer/', '/trainer/index.php', '/trainer/login.php', '/trainer/register.php', '/trainer/logout.php'], true)) {
        return '/trainer/library.php';
    }
    return $candidate;
}

if (isTrainerAuthenticated($pdo)) {
    header('Location: /trainer/library.php');
    exit;
}

$next = safeTrainerRedirect((string) ($_GET['next'] ?? ($_POST['next'] ?? '/trainer/library.php')));
$allowRegistration = getAppSetting($pdo, 'allow_registration', '0') === '1';

$error = '';
$lastUsername = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lastUsername = trim((string) ($_POST['username'] ?? ''));
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Jeton de sécurité expiré. Veuillez réessayer.';
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $res = attemptTrainerLogin($pdo, $lastUsername, $password);
        if ($res['ok']) {
            header('Location: ' . $next);
            exit;
        }
        $error = (string) $res['error'];
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Connexion formateur — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
</head>
<body>
  <header class="app-header">
    <div class="brand">
      <?= renderBrandBadge() ?>
      <span>site WEB d'éval — Espace formateur</span>
    </div>
    <a class="btn btn-secondary btn-sm" href="/index.php">
      <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
      <span>Accueil élève</span>
    </a>
  </header>

  <main class="container" style="margin-top: 28px; max-width: 480px;">
    <section class="card">
      <h1 class="card-title">Connexion formateur</h1>
      <p class="muted">
        Accédez à votre bibliothèque privée de questionnaires, lancez vos sessions par QR code et suivez vos apprenants en direct.
      </p>

      <?php if (isDefaultAdminPassword()): ?>
        <div class="alert alert-warning">
          <strong>Sécurité :</strong> le mot de passe administrateur d'exemple est encore configuré (<code>config.local.yml</code> / <code>ADMIN_PASSWORD</code>). Pensez à le modifier avant mise en production.
        </div>
      <?php endif; ?>

      <?php if (isset($_GET['msg']) && $_GET['msg'] === 'logout'): ?>
        <div class="alert alert-info" role="status">Vous avez été déconnecté avec succès. Vos données restent enregistrées.</div>
      <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'restored'): ?>
        <div class="alert alert-success" role="status">
          <strong>Sauvegarde restaurée avec succès.</strong> Reconnectez-vous avec un compte administrateur issu de la sauvegarde.
          <?php if (!empty($_GET['backup']) && is_string($_GET['backup'])): ?>
            <br><span style="font-size:0.85rem;">Copie de secours créée : <code>data/<?= e(basename($_GET['backup'])) ?></code></span>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="/trainer/login.php">
        <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
        <input type="hidden" name="next" value="<?= e($next) ?>">

        <div class="form-group">
          <label class="form-label" for="username">Identifiant</label>
          <input class="input" type="text" id="username" name="username" required autofocus autocomplete="username" value="<?= e($lastUsername) ?>" placeholder="Ex : admin">
        </div>

        <div class="form-group">
          <label class="form-label" for="password">Mot de passe</label>
          <input class="input" type="password" id="password" name="password" required autocomplete="current-password">
        </div>

        <button class="btn btn-primary btn-block" type="submit">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
          <span>Se connecter</span>
        </button>
      </form>

      <?php if ($allowRegistration): ?>
        <p class="muted" style="text-align:center; margin: 16px 0 0; font-size:0.9rem;">
          Nouveau formateur ?
          <a href="/trainer/register.php" style="font-weight:600;">Créer un compte avec un code d'invitation</a>
        </p>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
