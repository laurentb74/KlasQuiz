<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/guides_data.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);
$csrf = getCsrfToken();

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

if (($session['session_mode'] ?? 'exam') !== 'live') {
    header('Location: /trainer/import.php?session=' . rawurlencode((string) $session['code']));
    exit;
}

$joinUrl = getBaseUrl() . '/live.php?session=' . rawurlencode((string) $session['code']);
$config = [
    'sessionCode' => (string) $session['code'],
    'sessionTitle' => (string) $session['title'],
    'joinUrl' => $joinUrl,
    'csrfToken' => $csrf,
    'gamified' => (int) ($session['live_gamified'] ?? 0) === 1,
    'timerSec' => $session['live_question_timer_sec'] !== null ? (int) $session['live_question_timer_sec'] : null,
];
$cssVer = (int) @filemtime(dirname(__DIR__) . '/assets/style.css');
$qrVer = (int) @filemtime(dirname(__DIR__) . '/assets/qrcode.min.js');
$jsVer = (int) @filemtime(dirname(__DIR__) . '/assets/live_projector.js');
$livePageGuide = getPageGuide('live');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Quiz en direct — <?= e((string) $session['code']) ?> — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= $cssVer ?>">
</head>
<body class="live-projector-body">
  <header class="live-top-strip no-print">
    <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
      <a class="btn btn-ghost btn-sm" href="/trainer/import.php"
         data-tooltip-title="Retour aux sessions"
         data-tooltip="Quitter l'écran projecteur et revenir à la gestion des sessions.">
        <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
        <span>Sessions</span>
      </a>
      <?= renderBrandBadge() ?>
      <span class="badge badge-live">
        <svg class="btn-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
        <span>Quiz en direct</span>
      </span>
      <strong style="font-size:1.05rem;"><?= e((string) $session['title']) ?></strong>
      <span class="badge badge-blue" style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;"><?= e((string) $session['code']) ?></span>
    </div>

    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
      <button type="button" class="btn btn-ghost btn-sm" id="proj-btn-help"
              aria-haspopup="dialog" aria-controls="proj-help-modal"
              data-tooltip-title="Aide projecteur"
              data-tooltip="Afficher les commandes, raccourcis clavier et conseils pour animer ce Quiz en direct.">
        <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <span>Aide</span>
      </button>
      <span class="badge badge-gray" id="proj-progress-badge">Salle d'attente</span>
      <span class="badge badge-gray" id="proj-participants-badge">0 participant</span>
      <span class="live-timer-pill hidden" id="proj-timer-pill" aria-live="polite">
        <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        <span id="proj-timer-text">00:00</span>
      </span>
    </div>
  </header>

  <main class="live-stage">
    <div id="proj-alert" class="alert alert-danger hidden" role="alert"></div>

    <!-- État 1 : Salle d'attente (Lobby) -->
    <section id="proj-view-lobby" class="live-lobby-grid">
      <div class="card" style="text-align:center; display:flex; flex-direction:column; align-items:center; justify-content:center; padding:28px;">
        <p class="muted" style="margin:0 0 10px; font-size:1rem; font-weight:600;">Scannez pour rejoindre le quiz</p>
        <div class="qr-clickable" id="proj-qr-wrap" tabindex="0" role="button"
             aria-label="Agrandir le QR Code en plein écran"
             data-tooltip-title="Agrandir le QR code"
             data-tooltip="Cliquez pour afficher le QR code en plein écran (scan de loin)."
             style="background:#fff; padding:14px; border-radius:14px; border:1px solid var(--border); box-shadow:var(--shadow);">
          <canvas id="proj-qr-canvas" width="280" height="280" aria-label="QR Code pour rejoindre <?= e((string) $session['code']) ?>"></canvas>
        </div>
        <div class="live-code-giant" style="margin-top:16px;"><?= e((string) $session['code']) ?></div>
        <div class="session-url-box" id="proj-join-url" style="max-width:460px;"><?= e($joinUrl) ?></div>
        <button type="button" class="btn btn-secondary btn-sm" id="proj-btn-copy-url"
                data-tooltip-title="Copier le lien"
                data-tooltip="Copie l'adresse directe pour la coller dans un chat ou sur un ENT.">
          <svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
          <span id="proj-btn-copy-label">Copier le lien</span>
        </button>
      </div>

      <div class="card" style="display:flex; flex-direction:column;">
        <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:12px;">
          <h1 class="card-title" style="margin:0;">Participants connectés</h1>
          <span class="badge badge-blue" id="proj-lobby-count" style="font-size:1rem;">0</span>
        </div>
        <p class="muted" id="proj-lobby-empty" style="margin:10px 0;">
          En attente des premiers pseudonymes… Demandez aux élèves de scanner le QR code ou d'aller sur la page d'accueil et saisir le code ci-contre.
        </p>
        <div class="live-chip-grid" id="proj-lobby-chips"></div>
      </div>
    </section>

    <!-- État 2 & 3 : Question / Révélation -->
    <section id="proj-view-question" class="hidden">
      <div class="live-question-card card">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
          <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <span class="badge badge-blue" id="proj-q-number">Question 1</span>
            <span class="badge badge-gray" id="proj-q-type">QCU</span>
            <span class="badge badge-amber hidden" id="proj-q-attachment-badge">
              <svg class="btn-icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
              <span id="proj-q-attachment-text">Fichier joint disponible sur les téléphones</span>
            </span>
          </div>
          <span class="badge badge-green hidden" id="proj-state-reveal-badge">Révélation</span>
        </div>

        <h2 class="live-question-prompt" id="proj-q-prompt"></h2>

        <div id="proj-q-media-wrap" class="hidden" style="text-align:center; margin:14px 0;">
          <img id="proj-q-image" class="live-question-media" alt="Illustration de la question">
        </div>

        <!-- Compteur temps réel (en mode question) -->
        <div id="proj-counter-section" class="live-counter-bar">
          <div class="live-counter-num" id="proj-counter-text">0 / 0 réponses reçues</div>
          <div class="progress-track" style="flex:1; min-width:140px; height:12px;">
            <div class="progress-fill" id="proj-counter-fill" style="width:0%;"></div>
          </div>
        </div>

        <!-- Grille de pastilles pseudos qui passent au vert dès l'envoi -->
        <div id="proj-q-chips-wrap" style="margin-top:12px;">
          <div class="live-chip-grid" id="proj-q-chips"></div>
        </div>

        <!-- Zone d'agrégation (visible en mode reveal OU pendant question si show_votes_during) -->
        <div id="proj-aggregation-area" class="hidden" style="margin-top:18px;"></div>

        <!-- Réponse attendue + explication (reveal uniquement) -->
        <div id="proj-expected-box" class="live-expected-box hidden" style="margin-top:16px;"></div>
        <div id="proj-explanation-box" class="live-explanation-box hidden" style="margin-top:12px;"></div>
      </div>

      <!-- Top 5 Podium intermédiaire (si ludique et reveal) -->
      <section id="proj-reveal-podium" class="card hidden" style="margin-top:16px;">
        <h3 class="card-title" style="margin:0 0 12px; display:flex; align-items:center; gap:8px;">
          <svg class="btn-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>
          <span>Classement — Top 5</span>
        </h3>
        <div class="live-podium-grid" id="proj-reveal-podium-grid"></div>
      </section>
    </section>

    <!-- État 4 : Fin du quiz -->
    <section id="proj-view-finished" class="hidden">
      <div class="card" style="text-align:center; padding:28px 24px;">
        <h1 class="card-title" style="font-size:1.75rem; margin:0 0 6px;">Quiz en direct terminé</h1>
        <p class="muted" style="margin:0 0 16px;">Voici le bilan collectif de la séance « <?= e((string) $session['title']) ?> ».</p>
        <div id="proj-final-podium-wrap" class="hidden" style="margin: 18px 0 24px; text-align:left;">
          <h2 class="card-title" style="text-align:center; margin-bottom:14px;">Podium final</h2>
          <div class="live-podium-grid" id="proj-final-podium-grid"></div>
        </div>
        <div style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap; margin-top:12px;">
          <button type="button" class="btn btn-primary" id="proj-btn-restart">
            <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>
            <span>Recommencer ce quiz</span>
          </button>
          <a class="btn btn-secondary" href="/trainer/import.php">
            <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
            <span>Retour aux sessions</span>
          </a>
        </div>
      </div>

      <div class="card" style="margin-top:16px;">
        <h2 class="card-title" style="margin-bottom:4px;">Bilan par question</h2>
        <p class="muted" style="margin:0 0 12px; font-size:0.88rem;">Les questions avec un taux de réussite inférieur à 50 % sont surlignées pour reprise immédiate.</p>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>N°</th>
                <th>Type</th>
                <th>Énoncé</th>
                <th style="width:200px;">Taux de réussite</th>
                <th>Réponses</th>
              </tr>
            </thead>
            <tbody id="proj-summary-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>
  </main>

  <!-- Dock fixe de pilotage au tableau -->
  <nav class="live-dock no-print" aria-label="Commandes de pilotage du quiz en direct">
    <div style="max-width:1240px; margin:0 auto; display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
      <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
        <button type="button" class="btn btn-primary" id="dock-btn-start"
                data-tooltip-title="Démarrer le quiz"
                data-tooltip="Affiche la première question sur tous les écrans (raccourci : Espace).">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="6 3 20 12 6 21 6 3"/></svg>
          <span>Démarrer le quiz</span>
          <kbd>Espace</kbd>
        </button>

        <button type="button" class="btn btn-primary hidden" id="dock-btn-reveal"
                data-tooltip-title="Clore et révéler"
                data-tooltip="Ferme les réponses et révèle les résultats collectifs et la bonne réponse (raccourci : Espace).">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
          <span>Clore &amp; Révéler</span>
          <kbd>Espace</kbd>
        </button>

        <button type="button" class="btn btn-secondary hidden" id="dock-btn-add-time"
                data-tooltip-title="Ajouter du temps"
                data-tooltip="Ajoute 15 secondes au compte à rebours de la question courante.">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
          <span>+15 s</span>
        </button>

        <button type="button" class="btn btn-secondary hidden" id="dock-btn-toggle-votes"
                data-tooltip-title="Afficher / masquer les votes"
                data-tooltip="Projette les votes en direct sans révéler la bonne réponse (raccourci : V).">
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg>
          <span id="dock-toggle-votes-label">Voir les votes</span>
          <kbd>V</kbd>
        </button>

        <button type="button" class="btn btn-primary hidden" id="dock-btn-next"
                data-tooltip-title="Question suivante"
                data-tooltip="Passe à la question suivante ou termine le quiz (raccourci : Espace ou →).">
          <span id="dock-next-label">Question suivante</span>
          <svg class="btn-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          <kbd>→</kbd>
        </button>
      </div>

      <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
        <button type="button" class="btn btn-secondary btn-sm hidden" id="dock-btn-finish"
                data-tooltip-title="Terminer la séance"
                data-tooltip="Passe directement à l'écran de bilan final.">
          <span>Terminer</span>
        </button>
        <button type="button" class="btn btn-secondary btn-sm" id="dock-btn-fullscreen"
                data-tooltip-title="Plein écran"
                data-tooltip="Bascule l'affichage en plein écran pour la projection au tableau (raccourci : F).">
          <svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
          <span>Plein écran</span>
          <kbd>F</kbd>
        </button>
      </div>
    </div>
  </nav>

  <div id="proj-qr-lightbox" class="qr-lightbox hidden no-print" role="dialog" aria-modal="true" aria-label="QR code en plein écran">
    <canvas id="proj-qr-lightbox-canvas"></canvas>
    <div class="qr-lightbox-code"><?= e((string) $session['code']) ?></div>
    <div class="qr-lightbox-hint">Cliquez n'importe où ou appuyez sur Échap pour fermer</div>
  </div>

  <!-- Modale d'aide contextuelle projecteur -->
  <div class="app-modal-backdrop hidden no-print" id="proj-help-modal" role="dialog" aria-modal="true" aria-labelledby="proj-help-title">
    <div class="app-modal is-wide">
      <div class="app-modal-header">
        <div style="display:flex; align-items:center; gap:8px;">
          <svg class="btn-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          <h2 id="proj-help-title" style="margin:0; font-size:1.15rem;"><?= e((string) ($livePageGuide['title'] ?? 'Aide — Quiz en direct')) ?></h2>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" id="proj-btn-close-help" aria-label="Fermer l'aide">
          <svg class="btn-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        </button>
      </div>
      <div class="app-modal-body">
        <?php if (!empty($livePageGuide['intro'])): ?>
          <p style="margin:0 0 12px; font-size:0.92rem; line-height:1.5;"><?= e((string) $livePageGuide['intro']) ?></p>
        <?php endif; ?>
        <?php foreach (($livePageGuide['sections'] ?? []) as $sec): ?>
          <div class="help-section">
            <h3 class="help-section-title"><?= e((string) ($sec['title'] ?? '')) ?></h3>
            <ul class="help-list">
              <?php foreach (($sec['items'] ?? []) as $it): ?>
                <li class="help-list-item">
                  <strong><?= e((string) ($it['label'] ?? '')) ?> :</strong>
                  <span><?= e((string) ($it['text'] ?? '')) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
        <?php if (!empty($livePageGuide['quick_tips']) && is_array($livePageGuide['quick_tips'])): ?>
          <div class="page-guide-callout">
            <strong>Conseils rapides :</strong>
            <ul style="margin:5px 0 0; padding-left:18px; font-size:0.85rem; line-height:1.45;">
              <?php foreach ($livePageGuide['quick_tips'] as $tip): ?>
                <li><?= e((string) $tip) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endif; ?>
      </div>
      <div class="app-modal-footer">
        <a class="btn btn-secondary btn-sm" href="/trainer/guide.php#page-live">
          <svg class="btn-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/></svg>
          <span>Guide complet</span>
        </a>
        <button type="button" class="btn btn-primary btn-sm" id="proj-btn-ok-help">Fermer</button>
      </div>
    </div>
  </div>

  <script id="live-projector-config" type="application/json"><?= jsonEncodeForHtml($config) ?></script>
  <script src="/assets/qrcode.min.js?v=<?= $qrVer ?>"></script>
  <script src="/assets/live_projector.js?v=<?= $jsVer ?>"></script>
  <script>
    (function () {
      var modal = document.getElementById('proj-help-modal');
      var openBtn = document.getElementById('proj-btn-help');
      var closeBtn = document.getElementById('proj-btn-close-help');
      var okBtn = document.getElementById('proj-btn-ok-help');
      function close() {
        if (!modal) return;
        modal.classList.add('hidden');
        if (openBtn) openBtn.focus();
      }
      if (openBtn && modal) {
        openBtn.addEventListener('click', function () {
          modal.classList.remove('hidden');
          if (closeBtn) closeBtn.focus();
        });
      }
      if (closeBtn) closeBtn.addEventListener('click', close);
      if (okBtn) okBtn.addEventListener('click', close);
      if (modal) {
        modal.addEventListener('click', function (e) {
          if (e.target === modal) close();
        });
      }
      document.addEventListener('keydown', function (e) {
        if (!modal || modal.classList.contains('hidden')) return;
        if (e.key === 'Escape') {
          close();
          return;
        }
        if (e.key === 'Tab') {
          var focusables = Array.prototype.slice.call(
            modal.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')
          ).filter(function (el) { return el.offsetParent !== null; });
          if (!focusables.length) return;
          var first = focusables[0];
          var last = focusables[focusables.length - 1];
          if (e.shiftKey && document.activeElement === first) {
            e.preventDefault();
            last.focus();
          } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
          } else if (!modal.contains(document.activeElement)) {
            e.preventDefault();
            first.focus();
          }
        }
      });
    })();
  </script>
</body>
</html>
