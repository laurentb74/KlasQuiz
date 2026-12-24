<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/normalize.php';
require_once dirname(__DIR__) . '/src/grading.php';

startAppSession();
$pdo = getDb();

$sessionCode = sanitizeSessionCode((string) ($_GET['session'] ?? ($_POST['session'] ?? '')));
$session = null;
if ($sessionCode !== '') {
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $sessionCode]);
    $row = $stmt->fetch();
    if ($row !== false) {
        $session = $row;
        if ((string) ($session['session_mode'] ?? 'exam') === 'live') {
            header('Location: /live.php?session=' . rawurlencode((string) $session['code']));
            exit;
        }
    }
}

$pageError = '';
$attempt = null;

function getStoredAttemptKey(string $code): string
{
    $sessKey = $_SESSION['attempt_keys'][$code] ?? '';
    if (is_string($sessKey) && $sessKey !== '') {
        return $sessKey;
    }
    $cookieName = 'eval_attempt_' . preg_replace('/[^A-Za-z0-9_]/', '_', $code);
    $cookieVal = $_COOKIE[$cookieName] ?? '';
    return is_string($cookieVal) ? trim($cookieVal) : '';
}

function storeAttemptKey(string $code, string $studentKey): void
{
    $_SESSION['attempt_keys'][$code] = $studentKey;
    $cookieName = 'eval_attempt_' . preg_replace('/[^A-Za-z0-9_]/', '_', $code);
    setcookie($cookieName, $studentKey, [
        'expires' => time() + 43200,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function questionTypeHint(string $type): string
{
    return match ($type) {
        'single' => '1 réponse attendue',
        'multiple' => 'Plusieurs réponses possibles',
        'text' => 'Réponse texte courte',
        'boolean' => 'Vrai ou Faux',
        'numeric' => 'Réponse numérique',
        'ordering' => 'Remettre dans l\'ordre',
        'matching' => 'Associer les paires',
        'fill_blanks' => 'Texte à trous',
        'open' => 'Réponse rédigée',
        'hotspot' => 'Cliquer sur l\'image',
        default => 'Réponse attendue',
    };
}

function formatPointsChip(float $pts): string
{
    $txt = formatScore($pts);
    return $txt . ($pts > 1 ? ' pts' : ' pt');
}

function formatExamDateFr(?string $iso): string
{
    $raw = trim((string) ($iso ?? ''));
    if ($raw === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($raw);
        return $dt->format('d/m/Y \à H\hi');
    } catch (Throwable) {
        return $raw;
    }
}

function renderExamSvg(string $name, string $class = 'btn-icon', int $size = 15): string
{
    $paths = match ($name) {
        'check' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'hash' => '<line x1="4" y1="9" x2="20" y2="9"/><line x1="4" y1="15" x2="20" y2="15"/><line x1="10" y1="3" x2="8" y2="21"/><line x1="16" y1="3" x2="14" y2="21"/>',
        'arrow-right' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'x' => '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
        default => '',
    };
    if ($paths === '') {
        return '';
    }
    return '<svg class="' . e($class) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
}

if ($session !== null) {
    $storedKey = getStoredAttemptKey($session['code']);
    if ($storedKey !== '') {
        $aStmt = $pdo->prepare(
            'SELECT * FROM attempts WHERE session_id = :sid AND student_key = :skey LIMIT 1'
        );
        $aStmt->execute([':sid' => (int) $session['id'], ':skey' => $storedKey]);
        $existingAttempt = $aStmt->fetch();
        if ($existingAttempt !== false) {
            $attempt = $existingAttempt;
        }
    }

    // Traitement du formulaire d'identification Nom + Prénom
    if ($attempt === null && $_SERVER['REQUEST_METHOD'] === 'POST' && (int) $session['is_active'] === 1) {
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $firstName = trim((string) ($_POST['first_name'] ?? ''));

        if ($lastName === '' || $firstName === '') {
            $pageError = 'Veuillez saisir obligatoirement votre Nom et votre Prénom.';
        } elseif (mb_strlen($lastName, 'UTF-8') > 80 || mb_strlen($firstName, 'UTF-8') > 80) {
            $pageError = 'Le nom et le prénom ne doivent pas dépasser 80 caractères.';
        } else {
            $identityHash = normalizeIdentityPart($lastName) . '|' . normalizeIdentityPart($firstName);
            if ($identityHash === '|') {
                $pageError = 'Nom et prénom invalides.';
            } else {
                $checkStmt = $pdo->prepare(
                    'SELECT * FROM attempts WHERE session_id = :sid AND identity_hash = :ihash LIMIT 1'
                );
                $checkStmt->execute([
                    ':sid' => (int) $session['id'],
                    ':ihash' => $identityHash,
                ]);
                $dup = $checkStmt->fetch();

                if ($dup !== false) {
                    if ($dup['status'] === 'submitted') {
                        $pageError = 'Une copie a déjà été soumise au nom de ' . $firstName . ' ' . $lastName . ' pour cette session. Double soumission impossible.';
                    } else {
                        $pageError = 'Une évaluation est déjà ouverte à ce nom sur un autre navigateur/appareil. Si vous devez reprendre, demandez au formateur de réinitialiser votre tentative.';
                    }
                } else {
                    $qStmt = $pdo->prepare(
                        'SELECT id, type, options_json FROM questions WHERE session_id = :sid ORDER BY position ASC'
                    );
                    $qStmt->execute([':sid' => (int) $session['id']]);
                    $qRows = $qStmt->fetchAll();

                    $questionOrder = array_map(static fn($r) => (int) $r['id'], $qRows);
                    $drawCount = $session['question_draw_count'] !== null ? (int) $session['question_draw_count'] : 0;

                    if ($drawCount > 0 && $drawCount < count($questionOrder)) {
                        // Tirage aléatoire d'un sous-ensemble de questions
                        $origPositions = array_flip($questionOrder);
                        shuffle($questionOrder);
                        $questionOrder = array_slice($questionOrder, 0, $drawCount);
                        if ((int) $session['shuffle_questions'] !== 1) {
                            usort(
                                $questionOrder,
                                static fn(int $a, int $b): int => $origPositions[$a] <=> $origPositions[$b]
                            );
                        }
                    } elseif ((int) $session['shuffle_questions'] === 1 && count($questionOrder) > 1) {
                        shuffle($questionOrder);
                    }

                    $optionOrders = [];
                    foreach ($qRows as $qr) {
                        $qType = (string) $qr['type'];
                        $opts = json_decode((string) $qr['options_json'], true);
                        if (!is_array($opts)) {
                            continue;
                        }

                        if ($qType === 'single' || $qType === 'multiple') {
                            $cnt = count($opts);
                            if ($cnt > 0) {
                                $indices = range(1, $cnt);
                                if ((int) $session['shuffle_options'] === 1 && $cnt > 1) {
                                    shuffle($indices);
                                }
                                $optionOrders[(string) $qr['id']] = $indices;
                            }
                        } elseif ($qType === 'ordering') {
                            // Toujours mélanger pour ne pas afficher l'ordre correct
                            $cnt = count($opts);
                            if ($cnt > 0) {
                                $indices = range(1, $cnt);
                                if ($cnt > 1) {
                                    shuffle($indices);
                                    if ($indices === range(1, $cnt)) {
                                        $tmp = $indices[0];
                                        $indices[0] = $indices[1];
                                        $indices[1] = $tmp;
                                    }
                                }
                                $optionOrders[(string) $qr['id']] = $indices;
                            }
                        } elseif ($qType === 'matching') {
                            // Toujours mélanger la colonne de droite pour ne jamais fuiter le mapping
                            $right = is_array($opts['right'] ?? null) ? $opts['right'] : [];
                            $cnt = count($right);
                            if ($cnt > 0) {
                                $indices = range(1, $cnt);
                                if ($cnt > 1) {
                                    shuffle($indices);
                                }
                                $optionOrders[(string) $qr['id']] = $indices;
                            }
                        }
                    }

                    $studentKey = bin2hex(random_bytes(16));
                    $startedAtMs = nowMs();
                    $ins = $pdo->prepare(
                        "INSERT INTO attempts (session_id, student_key, identity_hash, last_name, first_name, question_order_json, option_orders_json, status, started_at, started_at_ms, last_heartbeat_at)
                         VALUES (:sid, :skey, :ihash, :lname, :fname, :qorder, :oorder, 'in_progress', :started, :started_ms, :hb)"
                    );
                    $now = nowIso();
                    $ins->execute([
                        ':sid' => (int) $session['id'],
                        ':skey' => $studentKey,
                        ':ihash' => $identityHash,
                        ':lname' => $lastName,
                        ':fname' => $firstName,
                        ':qorder' => json_encode($questionOrder),
                        ':oorder' => json_encode($optionOrders),
                        ':started' => $now,
                        ':started_ms' => $startedAtMs,
                        ':hb' => $now,
                    ]);

                    storeAttemptKey($session['code'], $studentKey);
                    header('Location: /exam.php?session=' . rawurlencode($session['code']));
                    exit;
                }
            }
        }
    }
}

$orderedQuestions = [];
$optionOrders = [];
$initialFlaggedQids = [];
$submittedFeedback = null;

if ($session !== null && $attempt !== null && $attempt['status'] === 'submitted') {
    $submittedFeedback = buildStudentFeedbackPayload($pdo, $attempt, $session);
} elseif ($session !== null && $attempt !== null && $attempt['status'] === 'in_progress') {
    finalizeUnclosedLeaveEvents($pdo, (int) $attempt['id'], $session, nowMs());

    // SÉCURITÉ CRITIQUE : ne JAMAIS sélectionner correct_json ni explanation pendant l'épreuve
    $qStmt = $pdo->prepare(
        'SELECT id, position, type, prompt, options_json, config_json, points, image_filename, attachment_filename, allow_focus_loss, time_limit_sec
         FROM questions
         WHERE session_id = :sid'
    );
    $qStmt->execute([':sid' => (int) $session['id']]);
    $allQuestions = $qStmt->fetchAll();

    $byId = [];
    foreach ($allQuestions as $q) {
        $byId[(int) $q['id']] = $q;
    }

    $qOrder = json_decode((string) $attempt['question_order_json'], true);
    if (is_array($qOrder)) {
        foreach ($qOrder as $qid) {
            if (isset($byId[(int) $qid])) {
                $orderedQuestions[] = $byId[(int) $qid];
            }
        }
    }
    if (count($orderedQuestions) === 0) {
        $orderedQuestions = array_values($byId);
    }

    $decodedOptOrders = json_decode((string) $attempt['option_orders_json'], true);
    if (is_array($decodedOptOrders)) {
        $optionOrders = $decodedOptOrders;
    }

    $fStmt = $pdo->prepare(
        'SELECT DISTINCT question_id FROM focus_events WHERE attempt_id = :aid AND is_flagged = 1 AND question_id IS NOT NULL'
    );
    $fStmt->execute([':aid' => (int) $attempt['id']]);
    $initialFlaggedQids = array_map('intval', $fStmt->fetchAll(PDO::FETCH_COLUMN));
}

$penaltyMode = $session !== null ? (string) $session['penalty_mode'] : 'question_zero';
$cssVersion = (int) @filemtime(__DIR__ . '/assets/style.css');
$jsVersion = (int) @filemtime(__DIR__ . '/assets/exam.js');
$a11yJsVersion = (int) @filemtime(__DIR__ . '/assets/accessibility.js');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $session ? e($session['title']) . ' — site WEB d\'éval' : 'Évaluation — site WEB d\'éval' ?></title>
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
  <main class="container" style="margin-top: 24px;">
    <section class="card">
      <h1 class="card-title">Session introuvable</h1>
      <p class="alert alert-danger">
        <?= $sessionCode === '' ? 'Aucun code de session indiqué.' : 'Le code de session « ' . e($sessionCode) . ' » n\'existe pas ou a été supprimé.' ?>
      </p>
      <a class="btn btn-primary" href="/index.php">Saisir un autre code</a>
    </section>
  </main>

<?php elseif ($attempt !== null && $attempt['status'] === 'submitted'): ?>
  <?php
    $fb = is_array($submittedFeedback) ? $submittedFeedback : ['mode' => 'hidden'];
    $fbMode = (string) ($fb['mode'] ?? 'hidden');
    $needsManual = (int) ($fb['needs_manual_grading'] ?? 0) === 1;
    $passed = $fb['passed'] ?? null;
    $studentFirstName = trim((string) ($attempt['first_name'] ?? ''));
    $sessionTitle = (string) ($session['title'] ?? '');
    $submittedAtFr = formatExamDateFr((string) ($attempt['submitted_at'] ?? ''));

    $heroVariant = '';
    $heroIcon = 'check';
    if ($fbMode === 'hidden') {
        $heroTitle = 'Bravo ' . $studentFirstName . ', votre copie est bien enregistrée !';
        $heroSubtitle = 'Vos réponses pour « ' . $sessionTitle . ' » ont bien été transmises à votre formateur. Aucune autre action n\'est nécessaire : vous pouvez fermer cette page en toute sérénité.';
    } elseif ($needsManual) {
        $heroVariant = ' is-pending';
        $heroIcon = 'clock';
        $heroTitle = 'Merci ' . $studentFirstName . ', votre copie est bien transmise !';
        $heroSubtitle = 'Les questions à correction automatique sont déjà notées ci-dessous. Votre formateur corrigera prochainement vos réponses rédigées pour établir votre résultat définitif.';
    } elseif ($passed === 1) {
        $heroTitle = 'Félicitations ' . $studentFirstName . ', évaluation réussie !';
        $heroSubtitle = 'Votre copie pour « ' . $sessionTitle . ' » est enregistrée et vous avez atteint le seuil d\'acquisition.';
    } else {
        $heroVariant = ' is-review';
        $heroTitle = 'Merci ' . $studentFirstName . ', votre copie est enregistrée';
        $heroSubtitle = 'Vos réponses pour « ' . $sessionTitle . ' » ont bien été transmises. Consultez votre bilan ci-dessous pour repérer les notions à consolider.';
    }
  ?>
  <header class="app-header">
    <div class="brand">
      <?= renderBrandBadge() ?>
      <span><?= e($session['title']) ?></span>
    </div>
    <span class="badge badge-gray"><?= e($session['code']) ?></span>
  </header>
  <main class="container" style="margin-top: 24px;">
    <section class="card confirm-hero<?= $heroVariant ?>">
      <div class="confirm-hero-icon" aria-hidden="true">
        <?= renderExamSvg($heroIcon, '', 34) ?>
      </div>
      <h1 class="confirm-hero-title"><?= e($heroTitle) ?></h1>
      <p class="confirm-hero-subtitle"><?= e($heroSubtitle) ?></p>

      <div class="confirm-meta-pills">
        <?php if ($submittedAtFr !== ''): ?>
          <span class="confirm-pill">
            <?= renderExamSvg('calendar', 'btn-icon', 14) ?>
            <span>Transmise le <?= e($submittedAtFr) ?></span>
          </span>
        <?php endif; ?>
        <span class="confirm-pill">
          <?= renderExamSvg('hash', 'btn-icon', 14) ?>
          <span>Session <?= e($session['code']) ?></span>
        </span>
      </div>

      <?php if ($fbMode === 'hidden'): ?>
        <div class="confirm-next-box">
          Votre copie est sauvegardée en sécurité. Votre formateur vous communiquera votre résultat selon les modalités prévues pour cette session.
        </div>
      <?php endif; ?>

      <div class="confirm-actions">
        <a class="btn btn-secondary btn-sm" href="/index.php">
          <span>Rejoindre une autre évaluation</span>
          <?= renderExamSvg('arrow-right', 'btn-icon', 14) ?>
        </a>
      </div>
    </section>

    <?php if ($fbMode === 'score_only' || $fbMode === 'detailed'): ?>
      <section class="card feedback-score-card">
        <div class="feedback-score-header">
          <div>
            <div class="muted" style="font-size:0.86rem;">Résultat</div>
            <div class="feedback-score-main">
              <?= e(formatScore((float) ($fb['raw_score'] ?? 0))) ?>
              <span class="feedback-score-denom">/ <?= e(formatScore((float) ($fb['raw_max_score'] ?? 0))) ?> pts</span>
            </div>
            <?php if (($fb['scaled_score'] ?? null) !== null && ($fb['target_scale'] ?? null) !== null): ?>
              <div class="feedback-score-scaled">
                Note ramenée : <strong><?= e(formatScore((float) $fb['scaled_score'])) ?> / <?= e(formatScore((float) $fb['target_scale'])) ?></strong>
              </div>
            <?php endif; ?>
          </div>
          <div class="feedback-score-side">
            <div class="feedback-score-pct"><?= e(formatScore((float) ($fb['pct'] ?? 0))) ?> %</div>
            <?php if ($needsManual): ?>
              <span class="badge badge-pending">En attente de correction</span>
            <?php elseif ($passed === 1): ?>
              <span class="badge badge-passed">Acquis</span>
            <?php elseif ($passed === 0): ?>
              <span class="badge badge-failed">Non acquis</span>
            <?php endif; ?>
          </div>
        </div>
        <div class="progress-bar" style="margin-top: 12px;">
          <?php
            $pctVal = max(0.0, min(100.0, (float) ($fb['pct'] ?? 0)));
            $fillClass = $needsManual ? '' : ($passed === 1 ? 'is-good' : 'is-low');
          ?>
          <div class="progress-fill <?= $fillClass ?>" style="width: <?= $pctVal ?>%;"></div>
        </div>
        <p class="form-hint" style="margin-top: 8px;">
          <?php if ($needsManual): ?>
            Certaines réponses rédigées nécessitent une correction manuelle du formateur. Votre note finale pourra être mise à jour.
          <?php else: ?>
            Seuil d'acquisition : <?= e(formatScore((float) ($fb['pass_threshold_pct'] ?? 50))) ?> %.
          <?php endif; ?>
        </p>
      </section>
    <?php endif; ?>

    <?php if ($fbMode === 'detailed' && !empty($fb['items']) && is_array($fb['items'])): ?>
      <section class="feedback-section">
        <h2 class="section-heading">Correction détaillée</h2>
        <div class="feedback-list">
          <?php foreach ($fb['items'] as $idx => $item): ?>
            <?php
              $itemPending = !empty($item['needs_manual_grading']);
              $itemCorrect = !empty($item['is_correct']);
              $itemCheat = !empty($item['cheat_flagged']);
              $pEarned = (float) ($item['points_earned'] ?? 0);
              $pMax = (float) ($item['points_max'] ?? 0);
              $isPartial = !$itemPending && !$itemCorrect && $pEarned > 0;
              $cardClass = $itemPending ? 'is-pending' : ($itemCorrect ? 'is-correct' : ($isPartial ? 'is-partial' : 'is-wrong'));
              if ($itemCheat) {
                  $cardClass .= ' is-cheat';
              }
            ?>
            <article class="card feedback-card <?= $cardClass ?>">
              <div class="feedback-meta-row">
                <div class="actions-inline">
                  <span class="badge badge-gray">Q<?= $idx + 1 ?></span>
                  <?php if ($itemPending): ?>
                    <span class="badge badge-pending">En attente de correction</span>
                  <?php elseif ($itemCorrect): ?>
                    <span class="badge badge-passed">Correct</span>
                  <?php elseif ($isPartial): ?>
                    <span class="badge badge-amber">Partiel</span>
                  <?php else: ?>
                    <span class="badge badge-failed">Incorrect</span>
                  <?php endif; ?>
                  <?php if ($itemCheat): ?>
                    <span class="badge badge-cheat">Sortie d'écran détectée</span>
                  <?php endif; ?>
                  <?php if (!empty($item['is_manually_adjusted'])): ?>
                    <span class="badge badge-live">Ajustée par le formateur</span>
                  <?php endif; ?>
                </div>
                <span class="points-chip">
                  <?= e(formatScore($pEarned)) ?> / <?= e(formatScore($pMax)) ?> pt<?= $pMax > 1 ? 's' : '' ?>
                </span>
              </div>

              <div class="feedback-prompt"><?= e((string) ($item['prompt'] ?? '')) ?></div>

              <?php if (($item['type'] ?? '') === 'hotspot' && !empty($item['image_url'])): ?>
                <?= renderHotspotReviewHtml(
                    (string) $item['image_url'],
                    is_array($item['hotspot_zones'] ?? null) ? $item['hotspot_zones'] : [],
                    is_array($item['student_click'] ?? null) ? $item['student_click'] : null,
                    $itemCorrect
                ) ?>
              <?php endif; ?>

              <div class="feedback-answer-grid">
                <div class="feedback-answer-box">
                  <span class="feedback-label">Votre réponse</span>
                  <div><?= e((string) ($item['answer_display'] ?? 'Aucune réponse')) ?></div>
                </div>
                <?php if (!$itemCorrect && trim((string) ($item['correct_display'] ?? '')) !== ''): ?>
                  <div class="feedback-answer-box is-expected">
                    <span class="feedback-label">Réponse attendue</span>
                    <div><?= e((string) $item['correct_display']) ?></div>
                  </div>
                <?php endif; ?>
              </div>

              <?php if (trim((string) ($item['explanation'] ?? '')) !== ''): ?>
                <div class="feedback-explanation">
                  <strong>Explication :</strong> <?= e((string) $item['explanation']) ?>
                </div>
              <?php endif; ?>

              <?php if (trim((string) ($item['manual_comment'] ?? '')) !== ''): ?>
                <div class="feedback-comment">
                  <strong>Commentaire du formateur :</strong> <?= e((string) $item['manual_comment']) ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>
  </main>

<?php elseif ((int) $session['is_active'] !== 1 && $attempt === null): ?>
  <header class="app-header">
    <div class="brand">
      <?= renderBrandBadge() ?>
      <span><?= e($session['title']) ?></span>
    </div>
  </header>
  <main class="container" style="margin-top: 24px;">
    <section class="card">
      <h1 class="card-title">Session clôturée</h1>
      <p class="alert alert-warning">
        Cette session d'évaluation (<strong><?= e($session['code']) ?></strong>) est actuellement fermée par le formateur.
      </p>
      <a class="btn btn-secondary" href="/index.php">Retour à l'accueil</a>
    </section>
  </main>

<?php elseif ($attempt === null): ?>
  <header class="app-header">
    <a class="brand" href="/index.php" style="text-decoration:none;">
      <?= renderBrandBadge() ?>
      <span>site WEB d'éval</span>
    </a>
    <div class="actions-inline">
      <button type="button" class="btn btn-secondary btn-sm dyslexic-toggle-btn" data-dyslexic-toggle aria-pressed="false" title="Activer ou désactiver la police OpenDyslexic (confort de lecture)">
        <span>OpenDyslexic</span>
      </button>
      <span class="badge badge-blue"><?= e($session['code']) ?></span>
    </div>
  </header>
  <main class="container" style="margin-top: 20px;">
    <section class="card">
      <h1 class="card-title"><?= e($session['title']) ?></h1>
      <p class="muted">Renseignez votre identité pour démarrer l'évaluation.</p>

      <?php if ($penaltyMode === 'question_zero'): ?>
        <div class="alert alert-info">
          <strong>Consigne de sortie d'écran :</strong> restez sur cette page pendant toute l'épreuve. Tout changement d'onglet ou sortie d'application sur une question entraîne automatiquement <strong>0 point</strong> sur la question concernée <em>(sauf sur les questions indiquant explicitement « Sortie d'écran autorisée »)</em>.
        </div>
      <?php elseif ($penaltyMode === 'log_only'): ?>
        <div class="alert alert-info">
          <strong>Information :</strong> les changements d'onglet et pertes de focus sont détectés et transmis au formateur dans le bilan de session <em>(sauf sur les questions indiquant explicitement « Sortie d'écran autorisée »)</em>.
        </div>
      <?php endif; ?>

      <?php if ($session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0): ?>
        <?php
          $gSec = (int) $session['global_time_limit_sec'];
          $gMin = intdiv($gSec, 60);
          $gRem = $gSec % 60;
          $gLabel = $gMin > 0 ? ($gRem > 0 ? "{$gMin} min {$gRem} s" : "{$gMin} min") : "{$gSec} s";
        ?>
        <div class="alert alert-info">
          <strong>Durée limitée :</strong> vous disposez de <strong><?= e($gLabel) ?></strong> pour réaliser l'ensemble de l'évaluation.
        </div>
      <?php endif; ?>

      <?php if ($session['question_draw_count'] !== null && (int) $session['question_draw_count'] > 0): ?>
        <div class="alert alert-info">
          <strong>Tirage aléatoire :</strong> cette épreuve comporte <strong><?= (int) $session['question_draw_count'] ?></strong> questions tirées au sort pour votre copie.
        </div>
      <?php endif; ?>

      <?php if ($pageError !== ''): ?>
        <div class="alert alert-danger" role="alert"><?= e($pageError) ?></div>
      <?php endif; ?>

      <form method="post" action="/exam.php?session=<?= e(rawurlencode($session['code'])) ?>">
        <div class="form-group">
          <label class="form-label" for="last_name">Nom *</label>
          <input class="input" type="text" id="last_name" name="last_name" required maxlength="80" autocomplete="family-name" value="<?= e($_POST['last_name'] ?? '') ?>">
        </div>
        <div class="form-group">
          <label class="form-label" for="first_name">Prénom *</label>
          <input class="input" type="text" id="first_name" name="first_name" required maxlength="80" autocomplete="given-name" value="<?= e($_POST['first_name'] ?? '') ?>">
        </div>
        <button class="btn btn-primary btn-block btn-lg" type="submit">Commencer l'évaluation</button>
      </form>

      <p class="form-hint" style="margin-top: 14px;">
        Vos nom, prénom et réponses sont enregistrés uniquement pour la correction de cette évaluation.
      </p>
    </section>
  </main>

<?php else: ?>
  <?php
    $attemptExtraPct = max(0, min(100, (int) ($attempt['extra_time_pct'] ?? 0)));
    $baseGlobalSec = ($session['global_time_limit_sec'] !== null && (int) $session['global_time_limit_sec'] > 0)
        ? (int) $session['global_time_limit_sec']
        : null;
    $effectiveGlobalSec = computeEffectiveTimeLimitSec($baseGlobalSec, $attemptExtraPct);
  ?>
  <div id="exam-topbar" class="exam-topbar">
    <div class="exam-topbar-inner">
      <div class="exam-meta-row">
        <strong><?= e($attempt['first_name'] . ' ' . $attempt['last_name']) ?></strong>
        <div class="exam-badges-row">
          <button type="button" class="btn btn-secondary btn-sm dyslexic-toggle-btn" data-dyslexic-toggle aria-pressed="false" title="Activer ou désactiver la police OpenDyslexic (confort de lecture)">
            <span>OpenDyslexic</span>
          </button>
          <span id="extra-time-badge" class="badge extra-time-badge<?= $attemptExtraPct > 0 ? '' : ' hidden' ?>" title="Aménagement tiers-temps actif">
            <?= $attemptExtraPct === 33 ? '+1/3 temps' : ($attemptExtraPct > 0 ? '+' . $attemptExtraPct . ' % temps' : '+1/3 temps') ?>
          </span>
          <?php if ($baseGlobalSec !== null): ?>
            <span id="global-timer-badge" class="badge badge-blue timer-badge" aria-live="polite">--:--</span>
          <?php endif; ?>
          <span id="progress-text" class="badge badge-blue">Question 1 / <?= count($orderedQuestions) ?></span>
        </div>
      </div>
      <div class="progress-track" aria-hidden="true">
        <div id="progress-fill" class="progress-fill"></div>
      </div>
    </div>
  </div>

  <main class="container" style="margin-top: 14px;">
    <?php if ($penaltyMode !== 'none'): ?>
      <div id="cheat-alert-banner" class="cheat-status-bar is-clean" role="status" aria-live="polite"></div>
    <?php endif; ?>

    <div id="quiz-screen">
      <div class="question-dots" aria-label="Navigation entre les questions">
        <?php foreach ($orderedQuestions as $idx => $q): ?>
          <button type="button" class="q-dot" data-index="<?= $idx ?>"><?= $idx + 1 ?></button>
        <?php endforeach; ?>
      </div>
      <div class="dots-legend" aria-hidden="true">
        <span class="dots-legend-item"><span class="dots-legend-swatch is-active"></span>En cours</span>
        <span class="dots-legend-item"><span class="dots-legend-swatch is-answered"></span>Répondue</span>
        <?php if ($penaltyMode !== 'none'): ?>
          <span class="dots-legend-item"><span class="dots-legend-swatch is-flagged"></span>Sortie d'écran détectée</span>
        <?php endif; ?>
        <span class="dots-legend-item"><span class="dots-legend-swatch is-expired"></span>Temps écoulé</span>
      </div>

      <form id="exam-form" onsubmit="return false;">
        <?php foreach ($orderedQuestions as $idx => $q): ?>
          <?php
            $qid = (int) $q['id'];
            $qType = (string) $q['type'];
            $qPoints = (float) ($q['points'] ?? 1.0);
            $options = json_decode((string) $q['options_json'], true);
            if (!is_array($options)) {
                $options = [];
            }
            // SÉCURITÉ : extraire uniquement les paramètres d'affichage non-sensibles de config_json
            $rawCfg = json_decode((string) ($q['config_json'] ?? '{}'), true);
            if (!is_array($rawCfg)) {
                $rawCfg = [];
            }
            $numericUnit = $qType === 'numeric' ? trim((string) ($rawCfg['unit'] ?? '')) : '';
            $openMaxChars = ($qType === 'open' && isset($rawCfg['max_chars']) && is_numeric($rawCfg['max_chars']) && (int) $rawCfg['max_chars'] > 0)
                ? (int) $rawCfg['max_chars']
                : 0;

            $qTimeLimit = $q['time_limit_sec'] !== null ? (int) $q['time_limit_sec'] : 0;
            $qImage = isset($q['image_filename']) && $q['image_filename'] !== null ? (string) $q['image_filename'] : '';
            $imageUrl = $qImage !== ''
                ? '/image.php?session=' . rawurlencode($session['code']) . '&file=' . rawurlencode($qImage)
                : '';
            $qAttachment = isset($q['attachment_filename']) && $q['attachment_filename'] !== null ? (string) $q['attachment_filename'] : '';
            $attachmentUrl = $qAttachment !== ''
                ? '/download.php?session=' . rawurlencode($session['code']) . '&file=' . rawurlencode($qAttachment)
                : '';
            $qAttachmentExt = $qAttachment !== '' ? strtoupper((string) pathinfo($qAttachment, PATHINFO_EXTENSION)) : '';
            $qAllowFocusLoss = (int) ($q['allow_focus_loss'] ?? 0) === 1;
          ?>
          <section
            class="card question-card<?= $idx === 0 ? ' is-active' : '' ?>"
            data-question-id="<?= $qid ?>"
            data-question-type="<?= e($qType) ?>"
            data-time-limit-sec="<?= $qTimeLimit ?>"
            data-allow-focus-loss="<?= $qAllowFocusLoss ? '1' : '0' ?>"
          >
            <div class="question-meta-header">
              <div class="actions-inline">
                <span class="badge badge-gray">Question <?= $idx + 1 ?> / <?= count($orderedQuestions) ?></span>
                <span class="points-chip"><?= e(formatPointsChip($qPoints)) ?></span>
              </div>
              <div class="actions-inline">
                <?php if ($qTimeLimit > 0): ?>
                  <span class="badge badge-blue timer-badge question-timer-badge" data-qid="<?= $qid ?>" aria-live="polite">--:--</span>
                <?php endif; ?>
                <span class="muted" style="font-size:0.84rem;"><?= e(questionTypeHint($qType)) ?></span>
              </div>
            </div>

            <?php if ($penaltyMode !== 'none'): ?>
              <?php if ($qAllowFocusLoss): ?>
                <div class="screen-policy-banner is-allowed" role="note">
                  <span class="screen-policy-title">Sortie d'écran autorisée sur cette question</span>
                  <span class="screen-policy-sub">Vous pouvez ouvrir le fichier ou un logiciel externe sans pénalité.</span>
                </div>
              <?php else: ?>
                <div class="screen-policy-banner is-forbidden" role="note">
                  <span class="screen-policy-title">Sortie d'écran non autorisée</span>
                  <span class="screen-policy-sub">
                    <?= $penaltyMode === 'question_zero'
                        ? 'Quitter cette fenêtre sur cette question annulera les points de la question.'
                        : 'Quitter cette fenêtre sur cette question sera signalé au formateur.' ?>
                  </span>
                </div>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($qType !== 'fill_blanks'): ?>
              <div class="question-prompt no-select"><?= e($q['prompt']) ?></div>
            <?php endif; ?>

            <?php if ($attachmentUrl !== ''): ?>
              <a class="attachment-download-card" href="<?= e($attachmentUrl) ?>" download="<?= e($qAttachment) ?>">
                <span class="attachment-ext-badge"><?= e($qAttachmentExt !== '' ? $qAttachmentExt : 'FICHIER') ?></span>
                <span class="attachment-download-info">
                  <span class="attachment-download-name"><?= e($qAttachment) ?></span>
                  <span class="attachment-download-hint">Cliquez pour télécharger le fichier</span>
                </span>
                <span class="attachment-download-cta">Télécharger ↓</span>
              </a>
            <?php endif; ?>

            <?php if ($imageUrl !== '' && $qType !== 'hotspot'): ?>
              <div class="question-image-wrap">
                <img
                  src="<?= e($imageUrl) ?>"
                  alt="Illustration de la question <?= $idx + 1 ?>"
                  class="question-image-thumb"
                  loading="lazy"
                >
                <span class="question-image-hint">Cliquez sur l'image pour l'agrandir</span>
              </div>
            <?php endif; ?>

            <?php if ($qType === 'single' || $qType === 'multiple'): ?>
              <?php $orderForQ = $optionOrders[(string) $qid] ?? range(1, count($options)); ?>
              <div class="option-list no-select">
                <?php foreach ($orderForQ as $origIdx): ?>
                  <?php
                    $optText = $options[$origIdx - 1] ?? null;
                    if ($optText === null) {
                        continue;
                    }
                    $inputType = $qType === 'single' ? 'radio' : 'checkbox';
                    $inputName = $qType === 'single' ? 'q_' . $qid : 'q_' . $qid . '[]';
                  ?>
                  <label class="option-item">
                    <input type="<?= $inputType ?>" name="<?= e($inputName) ?>" value="<?= (int) $origIdx ?>">
                    <span><?= e((string) $optText) ?></span>
                  </label>
                <?php endforeach; ?>
              </div>

            <?php elseif ($qType === 'boolean'): ?>
              <?php
                $trueLabel = isset($options[0]) && trim((string) $options[0]) !== '' ? (string) $options[0] : 'Vrai';
                $falseLabel = isset($options[1]) && trim((string) $options[1]) !== '' ? (string) $options[1] : 'Faux';
              ?>
              <div class="boolean-grid no-select">
                <label class="boolean-btn boolean-true">
                  <input type="radio" name="q_<?= $qid ?>" value="1" class="sr-only">
                  <span><?= e($trueLabel) ?></span>
                </label>
                <label class="boolean-btn boolean-false">
                  <input type="radio" name="q_<?= $qid ?>" value="2" class="sr-only">
                  <span><?= e($falseLabel) ?></span>
                </label>
              </div>

            <?php elseif ($qType === 'numeric'): ?>
              <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="num_q_<?= $qid ?>">Votre valeur numérique</label>
                <div class="numeric-row">
                  <input
                    class="input numeric-input"
                    type="text"
                    inputmode="decimal"
                    id="num_q_<?= $qid ?>"
                    name="q_<?= $qid ?>"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="Ex : 42,5"
                  >
                  <?php if ($numericUnit !== ''): ?>
                    <span class="numeric-unit"><?= e($numericUnit) ?></span>
                  <?php endif; ?>
                </div>
                <span class="form-hint">Virgule ou point accepté pour les décimales.</span>
              </div>

            <?php elseif ($qType === 'ordering'): ?>
              <?php
                $orderForQ = $optionOrders[(string) $qid] ?? range(1, count($options));
                if (!is_array($orderForQ) || count($orderForQ) === 0) {
                    $orderForQ = range(1, count($options));
                }
              ?>
              <p class="form-hint" style="margin-bottom: 10px;">
                Utilisez les boutons fléchés ou glissez-déposez les éléments pour les placer dans le bon ordre (du 1<sup>er</sup> au dernier).
              </p>
              <ol class="ordering-list no-select" data-qid="<?= $qid ?>" data-touched="0">
                <?php foreach (array_values($orderForQ) as $pos => $origIdx): ?>
                  <?php
                    $optText = $options[(int) $origIdx - 1] ?? null;
                    if ($optText === null) {
                        continue;
                    }
                  ?>
                  <li class="ordering-item" draggable="true" data-option-index="<?= (int) $origIdx ?>">
                    <span class="ordering-handle" aria-hidden="true">⋮⋮</span>
                    <span class="ordering-pos"><?= $pos + 1 ?></span>
                    <span class="ordering-text"><?= e((string) $optText) ?></span>
                    <div class="ordering-actions">
                      <button type="button" class="btn btn-secondary btn-sm ordering-btn ordering-btn-up" aria-label="Monter l'élément">↑</button>
                      <button type="button" class="btn btn-secondary btn-sm ordering-btn ordering-btn-down" aria-label="Descendre l'élément">↓</button>
                    </div>
                  </li>
                <?php endforeach; ?>
              </ol>

            <?php elseif ($qType === 'matching'): ?>
              <?php
                $leftItems = is_array($options['left'] ?? null) ? array_values($options['left']) : [];
                $rightItems = is_array($options['right'] ?? null) ? array_values($options['right']) : [];
                $rightOrder = $optionOrders[(string) $qid] ?? range(1, count($rightItems));
                if (!is_array($rightOrder) || count($rightOrder) !== count($rightItems)) {
                    $rightOrder = range(1, count($rightItems));
                }
              ?>
              <div class="matching-status-bar">
                <span class="form-hint">Associez chaque élément de gauche à sa correspondance à droite.</span>
                <span class="badge badge-gray matching-counter" data-qid="<?= $qid ?>">0 / <?= count($leftItems) ?> relié<?= count($leftItems) > 1 ? 's' : '' ?></span>
              </div>
              <div class="matching-grid">
                <?php foreach ($leftItems as $lPos => $leftText): ?>
                  <?php $lIdx = $lPos + 1; ?>
                  <div class="matching-row">
                    <div class="matching-left no-select">
                      <span class="matching-index"><?= $lIdx ?></span>
                      <span><?= e((string) $leftText) ?></span>
                    </div>
                    <span class="matching-arrow" aria-hidden="true">→</span>
                    <select
                      class="select matching-select"
                      data-left-index="<?= $lIdx ?>"
                      aria-label="Correspondance pour <?= e((string) $leftText) ?>"
                    >
                      <option value="">— Choisir —</option>
                      <?php foreach ($rightOrder as $rIdx): ?>
                        <?php
                          $rText = $rightItems[(int) $rIdx - 1] ?? null;
                          if ($rText === null) {
                              continue;
                          }
                        ?>
                        <option value="<?= (int) $rIdx ?>"><?= e((string) $rText) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                <?php endforeach; ?>
              </div>

            <?php elseif ($qType === 'fill_blanks'): ?>
              <?php
                $rawPrompt = (string) $q['prompt'];
                $parts = preg_split('/(\{\{blank\}\}|\[\[[^\]]+\]\]|_{3,})/iu', $rawPrompt, -1, PREG_SPLIT_DELIM_CAPTURE);
                $blankIndex = 0;
                $hasInlineMarkers = is_array($parts) && count($parts) > 1;
              ?>
              <?php if ($hasInlineMarkers): ?>
                <p class="form-hint" style="margin-bottom: 10px;">Complétez les champs manquants dans le texte ci-dessous.</p>
                <div class="fill-blanks-prompt"><?php
                  $inlineHtml = '';
                  foreach ($parts as $part) {
                      if (preg_match('/^(\{\{blank\}\}|\[\[[^\]]+\]\]|_{3,})$/iu', $part) === 1) {
                          $hint = isset($options[$blankIndex]) ? trim((string) $options[$blankIndex]) : '';
                          $placeholder = $hint !== '' ? $hint : ('Trou ' . ($blankIndex + 1));
                          $inlineHtml .= '<input type="text" class="blank-input" data-blank-index="' . $blankIndex
                              . '" autocomplete="off" autocorrect="off" spellcheck="false" placeholder="' . e($placeholder)
                              . '" aria-label="Réponse trou ' . ($blankIndex + 1) . '">';
                          $blankIndex++;
                      } elseif ($part !== '') {
                          $inlineHtml .= '<span class="no-select">' . nl2br(e($part), false) . '</span>';
                      }
                  }
                  echo $inlineHtml;
                ?></div>
              <?php else: ?>
                <div class="question-prompt no-select"><?= e($rawPrompt) ?></div>
                <div class="fill-blanks-list">
                  <?php $blankCount = max(1, count($options)); ?>
                  <?php for ($bi = 0; $bi < $blankCount; $bi++): ?>
                    <?php
                      $hint = isset($options[$bi]) ? trim((string) $options[$bi]) : '';
                    ?>
                    <div class="form-group">
                      <label class="form-label" for="blank_<?= $qid ?>_<?= $bi ?>">
                        Réponse #<?= $bi + 1 ?><?= $hint !== '' ? ' (' . e($hint) . ')' : '' ?>
                      </label>
                      <input
                        type="text"
                        class="input blank-input-block"
                        id="blank_<?= $qid ?>_<?= $bi ?>"
                        data-blank-index="<?= $bi ?>"
                        autocomplete="off"
                        autocorrect="off"
                        spellcheck="false"
                        placeholder="Votre réponse..."
                      >
                    </div>
                  <?php endfor; ?>
                </div>
              <?php endif; ?>

            <?php elseif ($qType === 'open'): ?>
              <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="open_q_<?= $qid ?>">Votre réponse rédigée</label>
                <textarea
                  class="textarea open-textarea"
                  id="open_q_<?= $qid ?>"
                  name="q_<?= $qid ?>"
                  rows="6"
                  <?= $openMaxChars > 0 ? 'maxlength="' . $openMaxChars . '"' : '' ?>
                  placeholder="Rédigez votre réponse de manière claire et structurée..."
                ></textarea>
                <div class="open-counter-row">
                  <span class="form-hint">Cette réponse sera corrigée par le formateur.</span>
                  <span
                    class="char-counter"
                    data-qid="<?= $qid ?>"
                    data-max-chars="<?= $openMaxChars ?>"
                  ><?= $openMaxChars > 0 ? ('0 / ' . $openMaxChars) : '0 caractère' ?></span>
                </div>
              </div>

            <?php elseif ($qType === 'hotspot'): ?>
              <?php if ($imageUrl !== ''): ?>
                <div class="hotspot-stage" data-qid="<?= $qid ?>" data-x="" data-y="">
                  <div class="hotspot-toolbar">
                    <span class="form-hint">Touchez ou cliquez sur la zone de l'image correspondant à votre réponse.</span>
                    <div class="actions-inline">
                      <span class="badge badge-gray hotspot-coords hidden"></span>
                      <button type="button" class="btn btn-secondary btn-sm hotspot-zoom-btn" data-src="<?= e($imageUrl) ?>">Agrandir</button>
                      <button type="button" class="btn btn-secondary btn-sm hotspot-clear-btn" disabled>Effacer le point</button>
                    </div>
                  </div>
                  <div class="hotspot-img-outer">
                    <div class="hotspot-img-wrap">
                      <img
                        src="<?= e($imageUrl) ?>"
                        alt="Zone interactive de la question <?= $idx + 1 ?>"
                        class="hotspot-image"
                        draggable="false"
                      >
                      <div class="hotspot-pin hidden" aria-hidden="true"></div>
                    </div>
                  </div>
                </div>
              <?php else: ?>
                <div class="alert alert-warning">Aucune image n'est associée à cette question de zone cliquable.</div>
              <?php endif; ?>

            <?php else: ?>
              <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="text_q_<?= $qid ?>">Votre réponse</label>
                <input
                  class="input"
                  type="text"
                  id="text_q_<?= $qid ?>"
                  name="q_<?= $qid ?>"
                  autocomplete="off"
                  autocorrect="off"
                  spellcheck="false"
                  placeholder="Saisissez votre réponse ici..."
                >
              </div>
            <?php endif; ?>
          </section>
        <?php endforeach; ?>

        <div id="submit-error" class="alert alert-danger hidden" role="alert"></div>

        <div class="exam-nav-actions">
          <button type="button" id="btn-prev" class="btn btn-secondary">Précédent</button>
          <button type="button" id="btn-next" class="btn btn-primary">Suivant</button>
          <button type="button" id="btn-submit" class="btn btn-success hidden">Envoyer ma copie</button>
        </div>
      </form>
    </div>

    <!-- Conteneur affiché immédiatement après soumission (rendu dynamique selon feedback_mode) -->
    <div id="confirmation-screen" class="hidden">
      <section id="confirm-hero-card" class="card confirm-hero">
        <div id="confirm-hero-icon" class="confirm-hero-icon" aria-hidden="true">
          <?= renderExamSvg('check', '', 34) ?>
        </div>
        <h1 id="confirm-hero-title" class="confirm-hero-title">Bravo <?= e($attempt['first_name']) ?>, votre copie est bien enregistrée !</h1>
        <p id="confirm-hero-subtitle" class="confirm-hero-subtitle">
          Vos réponses pour « <?= e($session['title']) ?> » ont bien été transmises à votre formateur. Aucune autre action n'est nécessaire : vous pouvez fermer cette page en toute sérénité.
        </p>
        <div class="confirm-meta-pills">
          <span class="confirm-pill">
            <?= renderExamSvg('calendar', 'btn-icon', 14) ?>
            <span>Transmise le <span id="confirmation-time"></span></span>
          </span>
          <span class="confirm-pill">
            <?= renderExamSvg('hash', 'btn-icon', 14) ?>
            <span>Session <?= e($session['code']) ?></span>
          </span>
          <span id="confirmation-reason" class="confirm-pill is-amber hidden"></span>
        </div>
        <div id="confirm-next-box" class="confirm-next-box">
          Votre copie est sauvegardée en sécurité. Votre formateur vous communiquera votre résultat selon les modalités prévues pour cette session.
        </div>
        <div class="confirm-actions">
          <a class="btn btn-secondary btn-sm" href="/index.php">
            <span>Rejoindre une autre évaluation</span>
            <?= renderExamSvg('arrow-right', 'btn-icon', 14) ?>
          </a>
        </div>
      </section>
      <div id="feedback-container"></div>
    </div>
  </main>

  <div id="submit-confirm-modal" class="app-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="submit-modal-title">
    <div class="app-modal">
      <div class="app-modal-header">
        <h2 id="submit-modal-title" class="app-modal-title">Prêt à envoyer votre copie ?</h2>
        <button type="button" id="submit-modal-close" class="btn btn-ghost btn-sm" aria-label="Fermer la fenêtre">
          <?= renderExamSvg('x', 'btn-icon', 16) ?>
        </button>
      </div>
      <div id="submit-modal-body" class="app-modal-body"></div>
      <div id="submit-modal-footer" class="app-modal-footer"></div>
    </div>
  </div>

  <div id="image-lightbox" class="image-lightbox hidden" role="dialog" aria-modal="true" aria-label="Image agrandie">
    <button type="button" id="image-lightbox-close" class="image-lightbox-close" aria-label="Fermer l'image agrandie">
      <?= renderExamSvg('x', 'btn-icon', 18) ?>
      <span>Fermer</span>
    </button>
    <img id="image-lightbox-img" src="" alt="Illustration agrandie">
    <span class="image-lightbox-hint">Touchez ou cliquez sur l'image pour réduire et revenir à la question</span>
  </div>

  <?php
    $baseQuestionTimeLimits = [];
    $questionTimeLimits = [];
    $allowedFocusLossIds = [];
    foreach ($orderedQuestions as $q) {
        if ($q['time_limit_sec'] !== null && (int) $q['time_limit_sec'] > 0) {
            $bSec = (int) $q['time_limit_sec'];
            $baseQuestionTimeLimits[(string) $q['id']] = $bSec;
            $questionTimeLimits[(string) $q['id']] = computeEffectiveTimeLimitSec($bSec, $attemptExtraPct) ?? $bSec;
        }
        if ((int) ($q['allow_focus_loss'] ?? 0) === 1) {
            $allowedFocusLossIds[] = (int) $q['id'];
        }
    }
    $attemptStartedMs = (int) ($attempt['started_at_ms'] ?? 0);
    if ($attemptStartedMs <= 0) {
        $parsedStart = strtotime((string) $attempt['started_at']);
        $attemptStartedMs = $parsedStart !== false ? $parsedStart * 1000 : nowMs();
    }
  ?>
  <script id="exam-config" type="application/json"><?= jsonEncodeForHtml([
      'sessionCode' => $session['code'],
      'sessionTitle' => (string) $session['title'],
      'studentFirstName' => trim((string) $attempt['first_name']),
      'studentKey' => $attempt['student_key'],
      'penaltyMode' => $penaltyMode,
      'graceMs' => (int) $session['grace_ms'],
      'questionIds' => array_map(static fn($q) => (int) $q['id'], $orderedQuestions),
      'initialFlaggedQuestionIds' => $initialFlaggedQids,
      'allowedFocusLossQuestionIds' => $allowedFocusLossIds,
      'extraTimePct' => $attemptExtraPct,
      'baseGlobalTimeLimitSec' => $baseGlobalSec,
      'globalTimeLimitSec' => $effectiveGlobalSec,
      'startedAtMs' => $attemptStartedMs,
      'serverNowMs' => nowMs(),
      'baseQuestionTimeLimits' => $baseQuestionTimeLimits,
      'questionTimeLimits' => $questionTimeLimits,
      'logUrl' => '/api/log_event.php',
      'heartbeatUrl' => '/api/heartbeat.php',
      'submitUrl' => '/api/submit_exam.php',
  ]) ?></script>
  <script src="/assets/exam.js?v=<?= $jsVersion ?>" defer></script>
<?php endif; ?>
</body>
</html>
