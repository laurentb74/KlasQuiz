<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/backup.php';
require_once dirname(__DIR__, 2) . '/src/image_optimizer.php';

requireAdminAuth();
$pdo = getDb();
$currentTrainer = getCurrentTrainer($pdo);
$actingAdminId = (int) ($currentTrainer['id'] ?? 0);
$csrf = getCsrfToken();

$flashSuccess = '';
$flashError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $flashError = 'Jeton de sécurité CSRF invalide. Rechargez la page.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'update_registration') {
            $allowReg = isset($_POST['allow_registration']) && $_POST['allow_registration'] === '1';
            $inviteCode = (string) ($_POST['invite_code'] ?? '');
            $res = updateRegistrationSettings($pdo, $inviteCode, $allowReg);
            if ($res['ok']) {
                $flashSuccess = 'Paramètres d\'inscription mis à jour.';
            } else {
                $flashError = (string) $res['error'];
            }
        } elseif ($action === 'create_trainer') {
            $res = createTrainerByAdmin(
                $pdo,
                (string) ($_POST['username'] ?? ''),
                (string) ($_POST['display_name'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (string) ($_POST['role'] ?? 'trainer')
            );
            if ($res['ok']) {
                $flashSuccess = 'Compte formateur créé avec succès.';
            } else {
                $flashError = (string) $res['error'];
            }
        } elseif ($action === 'toggle_active') {
            $targetId = (int) ($_POST['trainer_id'] ?? 0);
            $res = toggleTrainerActive($pdo, $targetId, $actingAdminId);
            if ($res['ok']) {
                $flashSuccess = ((int) $res['is_active'] === 1) ? 'Compte réactivé.' : 'Compte désactivé.';
            } else {
                $flashError = (string) $res['error'];
            }
        } elseif ($action === 'reset_password') {
            $targetId = (int) ($_POST['trainer_id'] ?? 0);
            $newPwd = (string) ($_POST['new_password'] ?? '');
            $res = resetTrainerPassword($pdo, $targetId, $newPwd);
            if ($res['ok']) {
                $flashSuccess = 'Mot de passe réinitialisé avec succès.';
            } else {
                $flashError = (string) $res['error'];
            }
        } elseif ($action === 'change_own_password') {
            $res = changeOwnPassword(
                $pdo,
                $actingAdminId,
                (string) ($_POST['current_password'] ?? ''),
                (string) ($_POST['new_password'] ?? '')
            );
            if ($res['ok']) {
                $flashSuccess = 'Votre mot de passe a été modifié.';
            } else {
                $flashError = (string) $res['error'];
            }
        } elseif ($action === 'upload_brand_logo') {
            $file = $_FILES['brand_logo'] ?? null;
            if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $flashError = 'Veuillez sélectionner un fichier image valide (PNG, JPG, WebP ou GIF, max 2 Mo).';
            } elseif ((int) ($file['size'] ?? 0) <= 0 || (int) ($file['size'] ?? 0) > 2097152) {
                $flashError = 'Le logo doit faire au maximum 2 Mo.';
            } else {
                $rawName = basename(str_replace('\\', '/', (string) ($file['name'] ?? '')));
                $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
                $allowedExts = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
                if (!in_array($ext, $allowedExts, true)) {
                    $flashError = 'Format non autorisé. Utilisez PNG, JPG, WebP ou GIF (SVG refusé pour des raisons de sécurité).';
                } else {
                    $tmpPath = (string) ($file['tmp_name'] ?? '');
                    $bytes = $tmpPath !== '' ? @file_get_contents($tmpPath) : false;
                    $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
                    $allowedMimes = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
                    if ($bytes === false || $info === false || !in_array((string) ($info['mime'] ?? ''), $allowedMimes, true)) {
                        $flashError = 'Le fichier envoyé n\'est pas une image valide.';
                    } else {
                        if (!is_dir(BRANDING_DIR) && !mkdir(BRANDING_DIR, 0775, true) && !is_dir(BRANDING_DIR)) {
                            $flashError = 'Impossible de créer le dossier de stockage du logo (data/branding/).';
                        } else {
                            $optLogo = optimizeImageBytesToWebp($bytes, 'logo.' . $ext, 600, 88);
                            deleteCustomBrandLogo();
                            $dest = BRANDING_DIR . '/' . $optLogo['name'];
                            if (file_put_contents($dest, $optLogo['bytes']) === false) {
                                $flashError = 'Impossible d\'enregistrer le fichier logo sur le serveur.';
                            } else {
                                $flashSuccess = $optLogo['converted']
                                    ? 'Logo de l\'établissement mis à jour et optimisé en WebP (' . formatBackupBytes($optLogo['new_bytes']) . ').'
                                    : 'Logo de l\'établissement mis à jour avec succès.';
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'delete_brand_logo') {
            deleteCustomBrandLogo();
            $flashSuccess = 'Logo personnalisé supprimé : retour au badge par défaut « É ».';
        } elseif ($action === 'optimize_existing_images') {
            if (!isWebpOptimizationAvailable()) {
                $flashError = 'L\'extension PHP GD/WebP n\'est pas disponible sur ce serveur.';
            } else {
                $optStats = optimizeExistingStoredImages($pdo);
                $skippedActive = (int) ($optStats['skipped_active_sessions'] ?? 0);
                $activeNote = $skippedActive > 0
                    ? ' (' . $skippedActive . ' session(s) active(s) ignorée(s) par précaution).'
                    : '';
                if ($optStats['converted'] > 0) {
                    $flashSuccess = $optStats['converted'] . ' image(s) optimisée(s) en WebP (' . formatBackupBytes($optStats['saved_bytes']) . ' économisés).';
                    if ($optStats['errors'] > 0) {
                        $flashSuccess .= ' (' . $optStats['errors'] . ' erreur(s) ignorée(s)).';
                    }
                    $flashSuccess .= $activeNote;
                } elseif ($optStats['errors'] > 0) {
                    $flashError = 'Aucune image convertie (' . $optStats['errors'] . ' erreur(s)).' . $activeNote;
                } else {
                    $flashSuccess = 'Toutes les images stockées sont déjà optimisées (aucun gain supplémentaire en WebP).' . $activeNote;
                }
            }
        } elseif ($action === 'update_backup_encryption') {
            $enableEnc = isset($_POST['backup_encrypt_default']) && $_POST['backup_encrypt_default'] === '1';
            setAppSetting($pdo, 'backup_encrypt_default', $enableEnc ? '1' : '0');
            $flashSuccess = $enableEnc
                ? 'Chiffrement par mot de passe (AES-256) activé par défaut pour les sauvegardes.'
                : 'Chiffrement par défaut désactivé (il reste activable ponctuellement à chaque téléchargement).';
        } elseif ($action === 'download_full_backup') {
            try {
                $wantEncrypt = isset($_POST['encrypt_backup']) && $_POST['encrypt_backup'] === '1';
                $encPassword = null;
                if ($wantEncrypt) {
                    $p1 = (string) ($_POST['backup_password'] ?? '');
                    $p2 = (string) ($_POST['backup_password_confirm'] ?? '');
                    if (strlen($p1) < 8 || strlen($p1) > 128) {
                        throw new InvalidArgumentException('Le mot de passe de chiffrement de la sauvegarde doit contenir entre 8 et 128 caractères.');
                    }
                    if (!hash_equals($p1, $p2)) {
                        throw new InvalidArgumentException('Les deux mots de passe de chiffrement de la sauvegarde ne correspondent pas.');
                    }
                    $encPassword = $p1;
                }
                $backup = createEstablishmentBackupZip($pdo, $encPassword);
                try {
                    header('Content-Type: application/zip');
                    header('Content-Disposition: attachment; filename="' . $backup['filename'] . '"');
                    header('Content-Length: ' . (string) filesize($backup['path']));
                    header('X-Content-Type-Options: nosniff');
                    header('Cache-Control: no-store, no-cache, must-revalidate');
                    readfile($backup['path']);
                } finally {
                    if (is_file($backup['path'])) {
                        @unlink($backup['path']);
                    }
                }
                exit;
            } catch (Throwable $e) {
                $flashError = 'Échec de la sauvegarde intégrale : ' . $e->getMessage();
            }
        } elseif ($action === 'restore_full_backup') {
            $confirmWord = strtoupper(trim((string) ($_POST['restore_confirm'] ?? '')));
            $adminPwd = (string) ($_POST['restore_admin_password'] ?? '');
            $restoreBackupPwd = (string) ($_POST['restore_backup_password'] ?? '');
            $pwdStmt = $pdo->prepare('SELECT password_hash FROM trainers WHERE id = :id LIMIT 1');
            $pwdStmt->execute([':id' => $actingAdminId]);
            $currentHash = $pwdStmt->fetchColumn();
            $pwdStmt->closeCursor();
            unset($pwdStmt);

            if (!is_string($currentHash) || !password_verify($adminPwd, $currentHash)) {
                $flashError = 'Mot de passe administrateur actuel incorrect. Restauration annulée.';
            } elseif ($confirmWord !== 'RESTAURER') {
                $flashError = 'Veuillez saisir exactement le mot RESTAURER pour confirmer l\'opération.';
            } elseif (!isset($_FILES['backup_zip']) || !is_array($_FILES['backup_zip']) || (int) ($_FILES['backup_zip']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $flashError = 'Veuillez sélectionner une archive de sauvegarde .zip valide (max 128 Mo).';
            } else {
                $origName = basename((string) ($_FILES['backup_zip']['name'] ?? ''));
                if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'zip') {
                    $flashError = 'Le fichier doit être une archive .zip générée par l\'application.';
                } else {
                    try {
                        $restoreRes = restoreEstablishmentBackupZip(
                            $pdo,
                            (string) $_FILES['backup_zip']['tmp_name'],
                            $restoreBackupPwd !== '' ? $restoreBackupPwd : null
                        );
                        logoutTrainer();
                        header('Location: /trainer/login.php?msg=restored&backup=' . rawurlencode($restoreRes['safety_backup']));
                        exit;
                    } catch (Throwable $e) {
                        $flashError = 'Échec de la restauration : ' . $e->getMessage();
                    }
                }
            }
        }
    }
}

$brandLogoUrl = getCustomBrandLogoUrl();
$backupStats = getEstablishmentBackupStats($pdo);
$backupEncryptionSupported = isBackupEncryptionSupported();
$backupEncryptDefault = $backupEncryptionSupported && getAppSetting($pdo, 'backup_encrypt_default', '0') === '1';

$allowRegistration = getAppSetting($pdo, 'allow_registration', '0') === '1';
$inviteCode = getAppSetting($pdo, 'invite_code', '');
$trainers = listTrainers($pdo);

$activeCount = 0;
$totalQuestionnaires = 0;
$totalSessions = 0;
foreach ($trainers as $t) {
    if ((int) $t['is_active'] === 1) {
        $activeCount++;
    }
    $totalQuestionnaires += (int) $t['questionnaire_count'];
    $totalSessions += (int) $t['session_count'];
}

$navActive = 'admin';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Administration — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
  <style>
    .admin-kpis {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
      gap: 12px;
      margin-bottom: 18px;
    }
    .admin-kpi {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      padding: 14px 16px;
      box-shadow: var(--shadow);
    }
    .admin-kpi-val {
      font-size: 1.55rem;
      font-weight: 800;
      color: var(--text);
      line-height: 1.15;
    }
    .admin-kpi-lbl {
      font-size: 0.82rem;
      color: var(--text-muted);
      margin-top: 2px;
    }
    .inline-reset-form {
      display: flex;
      gap: 6px;
      align-items: center;
      flex-wrap: wrap;
    }
    .inline-reset-form .input {
      min-height: 36px;
      padding: 5px 10px;
      font-size: 0.86rem;
      width: 170px;
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 48px;">
    <div style="margin-bottom: 16px;">
      <h1 style="margin: 0 0 4px; font-size: 1.45rem;">Administration de la plateforme</h1>
      <p class="muted" style="margin: 0;">Gérez les comptes formateurs, le code d'invitation et l'ouverture des auto-inscriptions.</p>
    </div>

    <?php if (isDefaultAdminPassword() || isAdminUsingDefaultPassword($pdo)): ?>
      <div class="alert alert-warning">
        <strong>Alerte sécurité :</strong> le mot de passe administrateur par défaut est encore actif (en base ou dans <code>config.local.yml</code> / <code>ADMIN_PASSWORD</code>). Pensez à changer votre mot de passe ci-dessous et dans la configuration serveur.
      </div>
    <?php endif; ?>

    <?php if ($flashSuccess !== ''): ?>
      <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
      <div class="alert alert-danger" role="alert"><?= e($flashError) ?></div>
    <?php endif; ?>

    <div class="admin-kpis">
      <div class="admin-kpi">
        <div class="admin-kpi-val"><?= count($trainers) ?></div>
        <div class="admin-kpi-lbl">Comptes formateurs</div>
      </div>
      <div class="admin-kpi">
        <div class="admin-kpi-val"><?= $activeCount ?></div>
        <div class="admin-kpi-lbl">Comptes actifs</div>
      </div>
      <div class="admin-kpi">
        <div class="admin-kpi-val"><?= $totalQuestionnaires ?></div>
        <div class="admin-kpi-lbl">Questionnaires (total)</div>
      </div>
      <div class="admin-kpi">
        <div class="admin-kpi-val"><?= $totalSessions ?></div>
        <div class="admin-kpi-lbl">Sessions créées (total)</div>
      </div>
    </div>

    <div class="grid-2">
      <!-- Paramètres d'inscription -->
      <section class="card">
        <h2 class="card-title">Inscriptions &amp; code d'invitation</h2>
        <p class="muted">Contrôlez si de nouveaux formateurs peuvent créer un compte depuis <code>/trainer/register.php</code>.</p>

        <form method="post" action="/trainer/admin.php" style="margin-top: 14px;">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="update_registration">

          <div class="form-group">
            <label class="checkbox-row">
              <input type="checkbox" name="allow_registration" value="1" <?= $allowRegistration ? 'checked' : '' ?>>
              <span>Autoriser l'auto-inscription des formateurs (avec code d'invitation)</span>
            </label>
          </div>

          <div class="form-group">
            <label class="form-label" for="invite_code">Code d'invitation actuel</label>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
              <input class="input" type="text" id="invite_code" name="invite_code" value="<?= e($inviteCode) ?>" style="flex:1; min-width:180px; font-family: ui-monospace, monospace;">
              <button type="button" class="btn btn-secondary btn-sm" id="btn-gen-invite"
                      data-tooltip-title="Générer un code"
                      data-tooltip="Remplit le champ avec un nouveau code d'invitation aléatoire. Pensez à enregistrer les réglages ensuite.">
                <?= trainerSvg('key', 14) ?>
                <span>Générer un code</span>
              </button>
            </div>
            <span class="form-hint">Minimum 8 caractères lorsque les inscriptions sont ouvertes.</span>
          </div>

          <button class="btn btn-primary" type="submit"
                  data-tooltip-title="Enregistrer les réglages"
                  data-tooltip="Applique immédiatement l'état des inscriptions et le nouveau code d'invitation.">
            <?= trainerSvg('save', 15) ?>
            <span>Enregistrer les réglages</span>
          </button>
        </form>
      </section>

      <!-- Créer un formateur -->
      <section class="card">
        <h2 class="card-title">Créer un compte manuellement</h2>
        <form method="post" action="/trainer/admin.php" style="margin-top: 12px;">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="create_trainer">

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="new_username">Identifiant *</label>
              <input class="input" type="text" id="new_username" name="username" required pattern="[a-zA-Z0-9._-]{3,40}" placeholder="ex : m.martin">
            </div>
            <div class="form-group">
              <label class="form-label" for="new_display_name">Nom affiché *</label>
              <input class="input" type="text" id="new_display_name" name="display_name" required placeholder="ex : Marc Martin">
            </div>
          </div>

          <div class="form-grid">
            <div class="form-group">
              <label class="form-label" for="new_password">Mot de passe *</label>
              <input class="input" type="password" id="new_password" name="password" required minlength="8" placeholder="8 caractères min.">
            </div>
            <div class="form-group">
              <label class="form-label" for="new_role">Rôle</label>
              <select class="select" id="new_role" name="role">
                <option value="trainer" selected>Formateur</option>
                <option value="admin">Administrateur</option>
              </select>
            </div>
          </div>

          <button class="btn btn-primary btn-block" type="submit"
                  data-tooltip-title="Créer le compte"
                  data-tooltip="Ajoute immédiatement ce formateur avec un espace privé et isolé.">
            <?= trainerSvg('user-plus', 15) ?>
            <span>Créer le compte</span>
          </button>
        </form>
      </section>
    </div>

    <!-- Liste des comptes formateurs -->
    <section class="card">
      <h2 class="card-title">Comptes formateurs (<?= count($trainers) ?>)</h2>
      <p class="muted" style="margin-top:0;">Chaque formateur ne voit que ses propres questionnaires et sessions.</p>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Identifiant</th>
              <th>Nom affiché</th>
              <th>Rôle</th>
              <th>Statut</th>
              <th>Ressources</th>
              <th>Créé le</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($trainers as $t): ?>
              <?php
                $isSelf = ((int) $t['id'] === $actingAdminId);
                $isActive = ((int) $t['is_active'] === 1);
                $isAdmin = ($t['role'] === 'admin');
              ?>
              <tr>
                <td><strong><?= e($t['username']) ?></strong><?= $isSelf ? ' <span class="badge badge-blue">Vous</span>' : '' ?></td>
                <td><?= e($t['display_name']) ?></td>
                <td>
                  <span class="badge <?= $isAdmin ? 'badge-amber' : 'badge-gray' ?>">
                    <?= $isAdmin ? 'Admin' : 'Formateur' ?>
                  </span>
                </td>
                <td>
                  <span class="badge <?= $isActive ? 'badge-green' : 'badge-red' ?>">
                    <?= $isActive ? 'Actif' : 'Désactivé' ?>
                  </span>
                </td>
                <td class="muted" style="font-size:0.86rem;">
                  <?= (int) $t['questionnaire_count'] ?> quest. &bull; <?= (int) $t['session_count'] ?> sess.
                </td>
                <td class="muted" style="font-size:0.84rem; white-space:nowrap;"><?= e($t['created_at']) ?></td>
                <td>
                  <div class="actions-inline">
                    <?php if (!$isSelf): ?>
                      <form method="post" action="/trainer/admin.php" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="toggle_active">
                        <input type="hidden" name="trainer_id" value="<?= (int) $t['id'] ?>">
                        <button class="btn btn-sm <?= $isActive ? 'btn-danger' : 'btn-success' ?>" type="submit"
                                data-tooltip-title="<?= $isActive ? 'Désactiver le compte' : 'Réactiver le compte' ?>"
                                data-tooltip="<?= $isActive ? 'Bloque la connexion de ce formateur sans supprimer ses questionnaires ni ses sessions.' : 'Autorise à nouveau ce formateur à se connecter à son espace privé.' ?>">
                          <?= trainerSvg($isActive ? 'user-x' : 'user-check', 14) ?>
                          <span><?= $isActive ? 'Désactiver' : 'Réactiver' ?></span>
                        </button>
                      </form>
                    <?php endif; ?>

                    <form method="post" action="/trainer/admin.php" class="inline-reset-form" style="margin:0;">
                      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                      <input type="hidden" name="action" value="reset_password">
                      <input type="hidden" name="trainer_id" value="<?= (int) $t['id'] ?>">
                      <input class="input" type="password" name="new_password" minlength="8" required placeholder="Nouveau mot de passe">
                      <button class="btn btn-secondary btn-sm" type="submit"
                              data-tooltip-title="Changer le mot de passe"
                              data-tooltip="Remplace immédiatement le mot de passe de ce formateur par celui saisi à gauche.">
                        <?= trainerSvg('key', 14) ?>
                        <span>Changer MDP</span>
                      </button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <div class="grid-2">
      <!-- Identité & Logo de l'établissement -->
      <section id="logo-etablissement" class="card">
        <h2 class="card-title">Identité &amp; Logo de l'établissement</h2>
        <p class="muted" style="margin-top:0;">Remplace le badge par défaut « É » sur toutes les pages élèves, formateurs, Quiz en direct et rapports PDF.</p>

        <div class="brand-preview-box">
          <?= renderBrandBadge() ?>
          <div style="display:flex; flex-direction:column; gap:2px;">
            <strong style="font-size:1rem;">site WEB d'éval</strong>
            <span class="muted" style="font-size:0.8rem;">
              <?= $brandLogoUrl !== null ? 'Logo personnalisé actif' : 'Badge par défaut (« É »)' ?>
            </span>
          </div>
        </div>

        <form method="post" action="/trainer/admin.php" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="upload_brand_logo">

          <div class="form-group">
            <label class="form-label" for="brand_logo">Nouveau logo (PNG, JPG, WebP ou GIF)</label>
            <input class="input" type="file" id="brand_logo" name="brand_logo" accept=".png,.jpg,.jpeg,.webp,.gif,image/png,image/jpeg,image/webp,image/gif" required style="padding-top:9px;">
            <span class="form-hint">PNG à fond transparent recommandé (hauteur affichée : 32 px dans la barre, max 2 Mo). Optimisé automatiquement en WebP (max 600 px, GIF animés conservés).</span>
          </div>

          <button class="btn btn-primary" type="submit"
                  data-tooltip-title="Enregistrer le logo"
                  data-tooltip="Remplace immédiatement le logo affiché sur l'ensemble de la plateforme.">
            <?= trainerSvg('upload', 15) ?>
            <span>Enregistrer le logo</span>
          </button>
        </form>

        <?php if ($brandLogoUrl !== null): ?>
          <form method="post" action="/trainer/admin.php" style="margin-top:14px;" onsubmit="return confirm('Supprimer le logo personnalisé et revenir au badge « É » ?');">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="delete_brand_logo">
            <button class="btn btn-danger btn-sm" type="submit"
                    data-tooltip-title="Supprimer le logo"
                    data-tooltip="Efface le logo personnalisé et restaure le badge bleu « É » par défaut.">
              <?= trainerSvg('trash', 14) ?>
              <span>Revenir au badge « É »</span>
            </button>
          </form>
        <?php endif; ?>
      </section>

      <!-- Changer son propre mot de passe -->
      <section id="mon-mot-de-passe" class="card">
        <h2 class="card-title">Changer mon mot de passe administrateur</h2>
        <form method="post" action="/trainer/admin.php">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="change_own_password">

          <div class="form-group">
            <label class="form-label" for="own_current">Mot de passe actuel</label>
            <input class="input" type="password" id="own_current" name="current_password" required autocomplete="current-password">
          </div>
          <div class="form-group">
            <label class="form-label" for="own_new">Nouveau mot de passe (min. 8 car.)</label>
            <input class="input" type="password" id="own_new" name="new_password" required minlength="8" autocomplete="new-password">
          </div>
          <button class="btn btn-secondary" type="submit"
                  data-tooltip-title="Mettre à jour"
                  data-tooltip="Remplace votre mot de passe administrateur actuel après vérification.">
            <?= trainerSvg('key', 15) ?>
            <span>Mettre à jour mon mot de passe</span>
          </button>
        </form>
      </section>
    </div>

    <!-- Sauvegarde intégrale de l'établissement -->
    <section id="sauvegarde-etablissement" class="card" style="margin-top: 18px;">
      <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px;">
        <div>
          <h2 class="card-title" style="margin:0 0 4px;">Sauvegarde intégrale de l'établissement</h2>
          <p class="muted" style="margin:0;">
            Exporte en 1 clic une archive <strong>.zip</strong> cohérente contenant la base SQLite (comptes, réglages, bibliothèque, sessions, copies, Quiz en direct), le logo, les images, les fichiers joints et un manifeste SHA-256.
          </p>
        </div>
      </div>

      <!-- Chiffrement optionnel AES-256 -->
      <div style="margin-top:14px; padding:12px 14px; border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--surface-alt);">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
          <div style="font-size:0.88rem;">
            <strong>Chiffrement des sauvegardes par mot de passe (AES-256) :</strong>
            <?php if (!$backupEncryptionSupported): ?>
              <span style="color:#991b1b;">Indisponible (ZipArchive AES-256 non supporté).</span>
            <?php elseif ($backupEncryptDefault): ?>
              <span class="badge badge-green">Activé par défaut</span>
            <?php else: ?>
              <span class="badge badge-gray">Désactivé par défaut (optionnel)</span>
            <?php endif; ?>
          </div>
          <?php if ($backupEncryptionSupported): ?>
            <form method="post" action="/trainer/admin.php" style="margin:0;">
              <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="update_backup_encryption">
              <input type="hidden" name="backup_encrypt_default" value="<?= $backupEncryptDefault ? '0' : '1' ?>">
              <button class="btn btn-secondary btn-sm" type="submit"
                      data-tooltip-title="Politique de chiffrement"
                      data-tooltip="<?= $backupEncryptDefault ? 'Désactive le cochage automatique du chiffrement AES-256 pour les prochains téléchargements.' : 'Active le cochage automatique du chiffrement AES-256 (mot de passe requis) pour protéger chaque sauvegarde.' ?>">
                <?= trainerSvg($backupEncryptDefault ? 'unlock' : 'lock', 14) ?>
                <span><?= $backupEncryptDefault ? 'Désactiver par défaut' : 'Activer par défaut' ?></span>
              </button>
            </form>
          <?php endif; ?>
        </div>

        <form method="post" action="/trainer/admin.php" id="form-download-backup" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="download_full_backup">

          <?php if ($backupEncryptionSupported): ?>
            <label class="checkbox-row" style="margin-bottom:10px;">
              <input type="checkbox" id="encrypt_backup" name="encrypt_backup" value="1" <?= $backupEncryptDefault ? 'checked' : '' ?>>
              <span>Protéger cette archive avec un mot de passe (AES-256)</span>
            </label>
            <div id="backup-encrypt-fields" class="form-grid<?= $backupEncryptDefault ? '' : ' hidden' ?>" style="margin-bottom:10px;">
              <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" for="backup_password">Mot de passe de l'archive (min. 8 car.)</label>
                <input class="input" type="password" id="backup_password" name="backup_password" minlength="8" maxlength="128" autocomplete="new-password" style="background:#fff;" <?= $backupEncryptDefault ? 'required' : '' ?>>
              </div>
              <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" for="backup_password_confirm">Confirmer le mot de passe</label>
                <input class="input" type="password" id="backup_password_confirm" name="backup_password_confirm" minlength="8" maxlength="128" autocomplete="new-password" style="background:#fff;" <?= $backupEncryptDefault ? 'required' : '' ?>>
              </div>
              <span class="form-hint" style="grid-column:1 / -1; margin-top:2px;">
                Ce mot de passe n'est <strong>jamais stocké</strong> sur le serveur : conservez-le en lieu sûr pour restaurer l'archive (compatible 7-Zip et Windows 11).
              </span>
            </div>
          <?php endif; ?>

          <button class="btn btn-primary" type="submit"
                  data-tooltip-title="Sauvegarde complète (.zip)"
                  data-tooltip="Crée un snapshot cohérent SQLite (VACUUM INTO) et télécharge toutes les données de l'établissement.">
            <?= trainerSvg('download', 15) ?>
            <span>Télécharger la sauvegarde complète (.zip)</span>
          </button>
        </form>
      </div>

      <div class="admin-kpis" style="margin-top: 14px; margin-bottom: 12px;">
        <div class="admin-kpi" style="box-shadow:none; background:var(--surface-alt);">
          <div class="admin-kpi-val" style="font-size:1.15rem;"><?= e(formatBackupBytes((int) $backupStats['db_bytes'])) ?></div>
          <div class="admin-kpi-lbl">Base SQLite (<?= (int) $backupStats['trainers'] ?> comptes, <?= (int) $backupStats['questionnaires'] ?> mod., <?= (int) $backupStats['sessions'] ?> sess.)</div>
        </div>
        <div class="admin-kpi" style="box-shadow:none; background:var(--surface-alt);">
          <div class="admin-kpi-val" style="font-size:1.15rem;"><?= (int) $backupStats['images_count'] ?> image(s)</div>
          <div class="admin-kpi-lbl"><?= e(formatBackupBytes((int) $backupStats['images_bytes'])) ?> (bibliothèque &amp; sessions)</div>
        </div>
        <div class="admin-kpi" style="box-shadow:none; background:var(--surface-alt);">
          <div class="admin-kpi-val" style="font-size:1.15rem;"><?= (int) $backupStats['files_count'] ?> fichier(s) joint(s)</div>
          <div class="admin-kpi-lbl"><?= e(formatBackupBytes((int) $backupStats['files_bytes'])) ?> (Excel, PDF, etc.)</div>
        </div>
        <div class="admin-kpi" style="box-shadow:none; background:var(--surface-alt);">
          <div class="admin-kpi-val" style="font-size:1.15rem;"><?= $backupStats['has_custom_logo'] ? 'Logo perso.' : 'Badge « É »' ?></div>
          <div class="admin-kpi-lbl">Identité visuelle incluse</div>
        </div>
      </div>

      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; padding:12px 14px; border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--surface-alt); margin-bottom:12px;">
        <div style="font-size:0.88rem;">
          <strong>Optimisation automatique des images (WebP) :</strong>
          <?php if (isWebpOptimizationAvailable()): ?>
            <span class="muted">Active sur chaque import et téléversement (max 1600 px, transparence et GIF animés préservés).</span>
          <?php else: ?>
            <span style="color:#991b1b;">Indisponible (extension PHP GD/WebP absente).</span>
          <?php endif; ?>
        </div>
        <form method="post" action="/trainer/admin.php" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="optimize_existing_images">
          <button class="btn btn-secondary btn-sm" type="submit" <?= isWebpOptimizationAvailable() ? '' : 'disabled' ?>
                  data-tooltip-title="Optimiser l'existant"
                  data-tooltip="Convertit les anciennes images PNG/JPG/GIF fixes stockées en WebP (max 1600 px) et met à jour les liens en base automatiquement.">
            <?= trainerSvg('image', 14) ?>
            <span>Optimiser les images existantes en WebP</span>
          </button>
        </form>
      </div>

      <div class="alert alert-info" style="margin:0; font-size:0.88rem;">
        <strong>Reprise sinistre &amp; automatisation :</strong> pour des raisons de sécurité, le téléchargement navigateur n'embarque pas les secrets serveur (<code>config.local.yml</code>, <code>docker-compose.override.yml</code>, <code>.env</code>).
        Pour une sauvegarde complète automatisée (cron), exécutez sur le serveur :
        <code>bash scripts/backup_etablissement.sh --with-config --encrypt</code>
        (restauration CLI : <code>bash scripts/restore_backup.sh &lt;archive.zip&gt;</code>).
      </div>

      <details class="advanced-options" style="margin-top: 14px; margin-bottom: 0; border-color: #fecaca; background: #fff7f7;">
        <summary style="color: #991b1b;">
          <span style="display:inline-flex; align-items:center; gap:8px;">
            <?= trainerSvg('alert-triangle', 15) ?>
            <span>Restaurer depuis une sauvegarde (.zip) — Zone sensible</span>
          </span>
          <?= trainerSvg('chevron-down', 15, 'advanced-chevron') ?>
        </summary>
        <div class="advanced-options-body" style="border-top-color: #fecaca;">
          <p style="margin: 10px 0 12px; font-size: 0.88rem; color: #7f1d1d;">
            <strong>Attention :</strong> cette action remplace la base SQLite, le logo, les images et les fichiers joints par le contenu de l'archive sélectionnée.
            À effectuer <strong>hors épreuve en cours</strong>. Une copie de secours automatique (<code>data/pre_restore_*.zip</code>) est créée avant tout écrasement, et les secrets serveur (<code>config.local.yml</code>) ne sont jamais modifiés.
          </p>
          <form method="post" action="/trainer/admin.php" enctype="multipart/form-data" onsubmit="return confirm('Confirmer le remplacement complet des données par cette sauvegarde ?');">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="restore_full_backup">

            <div class="form-group">
              <label class="form-label" for="backup_zip">Archive de sauvegarde (.zip, max 128 Mo) *</label>
              <input class="input" type="file" id="backup_zip" name="backup_zip" accept=".zip,application/zip" required style="padding-top:9px; background:#fff;">
            </div>

            <div class="form-group">
              <label class="form-label" for="restore_backup_password">Mot de passe de la sauvegarde (uniquement si l'archive est chiffrée AES-256)</label>
              <input class="input" type="password" id="restore_backup_password" name="restore_backup_password" autocomplete="off" placeholder="Laisser vide si sauvegarde non chiffrée" style="background:#fff;">
            </div>

            <div class="form-grid">
              <div class="form-group">
                <label class="form-label" for="restore_admin_password">Votre mot de passe admin actuel *</label>
                <input class="input" type="password" id="restore_admin_password" name="restore_admin_password" required autocomplete="current-password" style="background:#fff;">
              </div>
              <div class="form-group">
                <label class="form-label" for="restore_confirm">Tapez <code>RESTAURER</code> pour confirmer *</label>
                <input class="input" type="text" id="restore_confirm" name="restore_confirm" required autocomplete="off" placeholder="RESTAURER" style="background:#fff; font-family: ui-monospace, monospace;">
              </div>
            </div>

            <button class="btn btn-danger" type="submit"
                    data-tooltip-title="Restaurer la sauvegarde"
                    data-tooltip="Vérifie l'intégrité SQLite et l'empreinte SHA-256, crée un secours automatique, remplace les données puis vous déconnecte.">
              <?= trainerSvg('rotate-ccw', 15) ?>
              <span>Restaurer cette sauvegarde</span>
            </button>
          </form>
        </div>
      </details>
    </section>
  </main>

  <script>
    (function () {
      var btn = document.getElementById('btn-gen-invite');
      var input = document.getElementById('invite_code');
      if (!btn || !input) return;
      btn.addEventListener('click', function () {
        var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        var arr = new Uint8Array(10);
        if (window.crypto && window.crypto.getRandomValues) {
          window.crypto.getRandomValues(arr);
        } else {
          for (var i = 0; i < arr.length; i++) arr[i] = Math.floor(Math.random() * 256);
        }
        var code = 'INV-';
        for (var j = 0; j < arr.length; j++) {
          code += chars[arr[j] % chars.length];
        }
        input.value = code;
      });
    })();

    (function () {
      var cb = document.getElementById('encrypt_backup');
      var fields = document.getElementById('backup-encrypt-fields');
      var p1 = document.getElementById('backup_password');
      var p2 = document.getElementById('backup_password_confirm');
      if (!cb || !fields) return;
      function sync() {
        var on = cb.checked;
        fields.classList.toggle('hidden', !on);
        if (p1) p1.required = on;
        if (p2) p2.required = on;
        if (!on) {
          if (p1) p1.value = '';
          if (p2) p2.value = '';
        }
      }
      cb.addEventListener('change', sync);
      sync();
    })();
  </script>
</body>
</html>
