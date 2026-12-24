<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/guides_data.php';

requireTrainerAuth();

$coreConcepts = getGeneralGuideCoreConcepts();
$formatsGuide = getQuestionFormatsGuide();
$allPageGuides = getAllPageGuides();
$generalFaq = getGeneralFaq();

// Grouper la FAQ par thème en conservant l'ordre d'apparition
$faqByTheme = [];
foreach ($generalFaq as $item) {
    $theme = (string) ($item['theme'] ?? 'Général');
    $faqByTheme[$theme][] = $item;
}

$navActive = 'guide';
$cssVer = (int) @filemtime(dirname(__DIR__) . '/assets/style.css');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Guide complet — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= $cssVer ?>">
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 18px; padding-bottom: 60px;">
    <!-- En-tête héro + recherche instantanée -->
    <section class="guide-hero">
      <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:6px;">
        <span class="badge badge-blue">
          <?= trainerSvg('book', 13) ?>
          <span>Documentation intégrée</span>
        </span>
      </div>
      <h1 style="margin:0 0 6px; font-size:1.65rem;">Guide complet — site WEB d'éval</h1>
      <p class="muted" style="margin:0 0 16px; max-width:740px;">
        Tout comprendre rapidement : concepts clés, les 10 formats de questions (avec les 3 formes Hotspot et le multi-zones OU), le mode d'emploi détaillé de chaque écran et les réponses aux questions fréquentes.
      </p>

      <div class="guide-search-bar">
        <input class="input" type="search" id="guide-search-input"
               placeholder="Rechercher un format, une règle (ex : polygone, Excel, 1/3 temps, OpenDyslexic, chiffrement, live, PDF)…"
               aria-label="Rechercher dans le guide">
        <button type="button" class="btn btn-secondary btn-sm hidden" id="guide-search-clear">
          <?= trainerSvg('x', 14) ?>
          <span>Effacer</span>
        </button>
      </div>
      <div class="muted" id="guide-search-status" style="font-size:0.84rem; margin-top:8px;" aria-live="polite"></div>
    </section>

    <div class="guide-layout">
      <!-- Sommaire latéral sticky -->
      <aside class="guide-toc no-print" aria-label="Sommaire du guide">
        <div style="font-weight:700; font-size:0.85rem; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted); margin-bottom:8px;">
          Sommaire
        </div>
        <a class="guide-toc-link is-active" href="#vue-ensemble">Vue d'ensemble</a>
        <a class="guide-toc-link" href="#formats-questions">Les 10 formats &amp; Hotspot</a>
        <a class="guide-toc-link" href="#guides-pages">Guide de chaque page</a>
        <div style="display:flex; flex-direction:column; gap:2px; padding-left:12px; margin:2px 0 6px; border-left:2px solid var(--border);">
          <?php foreach ($allPageGuides as $pg): ?>
            <?php $pgKey = (string) ($pg['key'] ?? ''); ?>
            <?php if ($pgKey === '' || $pgKey === 'guide') continue; ?>
            <a class="guide-toc-link" href="#page-<?= e($pgKey) ?>" style="font-size:0.83rem; padding:4px 8px;">
              <?= e((string) ($pg['title'] ?? $pgKey)) ?>
            </a>
          <?php endforeach; ?>
        </div>
        <a class="guide-toc-link" href="#faq">Questions fréquentes (<?= count($generalFaq) ?>)</a>
      </aside>

      <!-- Contenu principal -->
      <div style="min-width:0; display:flex; flex-direction:column; gap:22px;">
        <!-- Message si recherche vide -->
        <div id="guide-no-results" class="empty-state-card hidden">
          <div class="empty-state-icon" aria-hidden="true">
            <?= trainerSvg('inbox', 26) ?>
          </div>
          <h2 style="margin:0 0 6px; font-size:1.1rem;">Aucun résultat pour cette recherche</h2>
          <p class="muted" style="margin:0 0 14px;">Essayez un mot plus court (ex. « hotspot », « 1/3 temps », « dyslexic », « chiffrement », « csv », « logo »).</p>
          <button type="button" class="btn btn-secondary btn-sm" id="guide-no-results-reset">
            <?= trainerSvg('rotate-ccw', 14) ?>
            <span>Réinitialiser la recherche</span>
          </button>
        </div>

        <!-- 1. Concepts essentiels -->
        <section class="card" id="vue-ensemble" data-guide-section="concepts">
          <h2 class="card-title" style="display:flex; align-items:center; gap:8px; margin-bottom:6px;">
            <?= trainerSvg('layers', 18) ?>
            <span>Vue d'ensemble &amp; concepts essentiels</span>
          </h2>
          <p class="muted" style="margin:0 0 14px;">Les bases indispensables pour prendre en main la plateforme sereinement.</p>
          <div class="help-glossary-grid">
            <?php foreach ($coreConcepts as $c): ?>
              <?php
                $kw = is_array($c['keywords'] ?? null) ? implode(' ', $c['keywords']) : (string) ($c['keywords'] ?? '');
              ?>
              <article class="help-glossary-item" data-searchable="1" data-search-text="<?= e(mb_strtolower(($c['title'] ?? '') . ' ' . ($c['text'] ?? '') . ' ' . $kw, 'UTF-8')) ?>">
                <strong><?= e((string) ($c['title'] ?? '')) ?></strong>
                <p class="muted" style="margin:5px 0 0; font-size:0.88rem; line-height:1.5;"><?= e((string) ($c['text'] ?? '')) ?></p>
              </article>
            <?php endforeach; ?>
          </div>
        </section>

        <!-- 2. Les 10 formats de questions + formes Hotspot -->
        <section class="card" id="formats-questions" data-guide-section="formats">
          <h2 class="card-title" style="display:flex; align-items:center; gap:8px; margin-bottom:6px;">
            <?= trainerSvg('check-square', 18) ?>
            <span>Les 10 formats de questions &amp; formes Hotspot</span>
          </h2>
          <p class="muted" style="margin:0 0 14px;">
            Chaque format indique quand l'utiliser, comment le configurer dans l'éditeur, les modes de notation compatibles et un exemple concret.
          </p>

          <div class="help-format-grid">
            <?php foreach ($formatsGuide as $fmt): ?>
              <?php
                $howTo = is_array($fmt['how_to_configure'] ?? null) ? $fmt['how_to_configure'] : [];
                $shapes = is_array($fmt['shapes'] ?? null) ? $fmt['shapes'] : [];
                $searchBlob = implode(' ', [
                    (string) ($fmt['key'] ?? ''),
                    (string) ($fmt['label'] ?? ''),
                    (string) ($fmt['badge'] ?? ''),
                    (string) ($fmt['summary'] ?? ''),
                    (string) ($fmt['when_to_use'] ?? ''),
                    implode(' ', $howTo),
                    (string) ($fmt['scoring_modes'] ?? ''),
                    (string) ($fmt['example'] ?? ''),
                    (string) ($fmt['tip'] ?? ''),
                ]);
                if ($shapes) {
                    foreach ($shapes as $sh) {
                        $searchBlob .= ' ' . ($sh['label'] ?? '') . ' ' . ($sh['usage'] ?? '') . ' ' . ($sh['how_to'] ?? '');
                    }
                }
              ?>
              <article class="help-format-card" id="format-<?= e((string) ($fmt['key'] ?? '')) ?>" data-searchable="1" data-search-text="<?= e(mb_strtolower($searchBlob, 'UTF-8')) ?>">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; flex-wrap:wrap;">
                  <div>
                    <h3 style="margin:0; font-size:1.05rem;"><?= e((string) ($fmt['label'] ?? '')) ?></h3>
                    <code style="font-size:0.78rem; color:var(--text-muted);"><?= e((string) ($fmt['key'] ?? '')) ?></code>
                  </div>
                  <span class="badge badge-blue"><?= e((string) ($fmt['badge'] ?? '')) ?></span>
                </div>

                <p style="margin:8px 0 6px; font-size:0.9rem;"><?= e((string) ($fmt['summary'] ?? '')) ?></p>
                <p class="muted" style="margin:0 0 8px; font-size:0.85rem;"><strong>Quand l'utiliser :</strong> <?= e((string) ($fmt['when_to_use'] ?? '')) ?></p>

                <?php if (count($howTo) > 0): ?>
                  <div style="margin-bottom:8px;">
                    <div style="font-size:0.83rem; font-weight:700; margin-bottom:4px;">Comment configurer :</div>
                    <ul style="margin:0; padding-left:18px; font-size:0.84rem; color:var(--text-muted); line-height:1.45;">
                      <?php foreach ($howTo as $step): ?>
                        <li><?= e((string) $step) ?></li>
                      <?php endforeach; ?>
                    </ul>
                  </div>
                <?php endif; ?>

                <?php if (!empty($fmt['scoring_modes'])): ?>
                  <p style="margin:6px 0; font-size:0.84rem;"><strong>Notation :</strong> <?= e((string) $fmt['scoring_modes']) ?></p>
                <?php endif; ?>

                <?php if (!empty($fmt['example'])): ?>
                  <div class="help-format-example"><strong>Exemple :</strong> <?= e((string) $fmt['example']) ?></div>
                <?php endif; ?>

                <?php if (!empty($fmt['tip'])): ?>
                  <div class="help-format-tip"><strong>Astuce :</strong> <?= e((string) $fmt['tip']) ?></div>
                <?php endif; ?>

                <?php if (count($shapes) > 0): ?>
                  <div style="margin-top:12px;">
                    <div style="font-size:0.85rem; font-weight:700; margin-bottom:6px;">Formes disponibles &amp; Multi-zones (OU) :</div>
                    <div class="help-shapes-grid">
                      <?php foreach ($shapes as $sh): ?>
                        <div class="help-shape-box">
                          <strong><?= e((string) ($sh['label'] ?? '')) ?></strong>
                          <p class="muted" style="margin:3px 0; font-size:0.81rem;"><?= e((string) ($sh['usage'] ?? '')) ?></p>
                          <p style="margin:3px 0 0; font-size:0.81rem; line-height:1.4;"><?= e((string) ($sh['how_to'] ?? '')) ?></p>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          </div>
        </section>

        <!-- 3. Guides détaillés page par page -->
        <section id="guides-pages" style="display:flex; flex-direction:column; gap:16px;" data-guide-section="pages">
          <?php foreach ($allPageGuides as $pg): ?>
            <?php
              $pgKey = (string) ($pg['key'] ?? '');
              if ($pgKey === '' || $pgKey === 'guide') continue;
              $pgSections = is_array($pg['sections'] ?? null) ? $pg['sections'] : [];
              $pgTips = is_array($pg['quick_tips'] ?? null) ? $pg['quick_tips'] : [];
              $pgFaq = is_array($pg['faq'] ?? null) ? $pg['faq'] : [];
              $pgSearchParts = [
                  (string) ($pg['title'] ?? ''),
                  (string) ($pg['subtitle'] ?? ''),
                  (string) ($pg['intro'] ?? ''),
              ];
              foreach ($pgSections as $sec) {
                  $pgSearchParts[] = (string) ($sec['title'] ?? '');
                  foreach (($sec['items'] ?? []) as $it) {
                      $pgSearchParts[] = (string) ($it['label'] ?? '') . ' ' . (string) ($it['text'] ?? '');
                  }
              }
              foreach ($pgTips as $tip) {
                  $pgSearchParts[] = (string) $tip;
              }
              foreach ($pgFaq as $fq) {
                  $pgSearchParts[] = (string) ($fq['q'] ?? '') . ' ' . (string) ($fq['a'] ?? '');
              }
            ?>
            <article class="card" id="page-<?= e($pgKey) ?>" data-searchable="1" data-search-text="<?= e(mb_strtolower(implode(' ', $pgSearchParts), 'UTF-8')) ?>">
              <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; margin-bottom:8px;">
                <div>
                  <h2 class="card-title" style="margin:0 0 2px;"><?= e((string) ($pg['title'] ?? '')) ?></h2>
                  <p class="muted" style="margin:0; font-size:0.88rem;"><?= e((string) ($pg['subtitle'] ?? '')) ?></p>
                </div>
                <?php if (!empty($pg['url'])): ?>
                  <a class="btn btn-secondary btn-sm" href="<?= e((string) $pg['url']) ?>">
                    <?= trainerSvg('arrow-right', 14) ?>
                    <span>Ouvrir la page</span>
                  </a>
                <?php endif; ?>
              </div>

              <p style="margin:6px 0 14px; font-size:0.92rem; line-height:1.5;"><?= e((string) ($pg['intro'] ?? '')) ?></p>

              <?php foreach ($pgSections as $sec): ?>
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

              <?php if (count($pgTips) > 0): ?>
                <div class="page-guide-callout" style="margin-top:12px;">
                  <strong>Conseils rapides :</strong>
                  <ul style="margin:6px 0 0; padding-left:18px; font-size:0.86rem; line-height:1.45;">
                    <?php foreach ($pgTips as $tip): ?>
                      <li><?= e((string) $tip) ?></li>
                    <?php endforeach; ?>
                  </ul>
                </div>
              <?php endif; ?>

              <?php if (count($pgFaq) > 0): ?>
                <div class="help-faq-list" style="margin-top:12px;">
                  <?php foreach ($pgFaq as $fq): ?>
                    <details class="help-faq-item">
                      <summary><?= e((string) ($fq['q'] ?? '')) ?></summary>
                      <div style="padding:4px 0 6px; font-size:0.88rem; color:var(--text-muted); line-height:1.5;">
                        <?= e((string) ($fq['a'] ?? '')) ?>
                      </div>
                    </details>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </section>

        <!-- 4. FAQ générale par thème -->
        <section class="card" id="faq" data-guide-section="faq">
          <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
            <div>
              <h2 class="card-title" style="margin:0 0 2px; display:flex; align-items:center; gap:8px;">
                <?= trainerSvg('help', 18) ?>
                <span>Questions fréquentes (<?= count($generalFaq) ?>)</span>
              </h2>
              <p class="muted" style="margin:0; font-size:0.86rem;">Réponses concrètes aux situations les plus courantes en salle ou en préparation.</p>
            </div>
            <div class="actions-inline">
              <button type="button" class="btn btn-ghost btn-sm" id="faq-expand-all">Tout ouvrir</button>
              <button type="button" class="btn btn-ghost btn-sm" id="faq-collapse-all">Tout replier</button>
            </div>
          </div>

          <?php foreach ($faqByTheme as $theme => $items): ?>
            <div class="help-section" data-faq-theme-group="1">
              <h3 class="help-section-title"><?= e($theme) ?></h3>
              <div class="help-faq-list">
                <?php foreach ($items as $item): ?>
                  <?php
                    $kw = is_array($item['keywords'] ?? null) ? implode(' ', $item['keywords']) : (string) ($item['keywords'] ?? '');
                    $blob = mb_strtolower($theme . ' ' . ($item['q'] ?? '') . ' ' . ($item['a'] ?? '') . ' ' . $kw, 'UTF-8');
                  ?>
                  <details class="help-faq-item" data-searchable="1" data-search-text="<?= e($blob) ?>">
                    <summary><?= e((string) ($item['q'] ?? '')) ?></summary>
                    <div style="padding:4px 0 8px; font-size:0.9rem; color:var(--text-muted); line-height:1.55;">
                      <?= e((string) ($item['a'] ?? '')) ?>
                    </div>
                  </details>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </section>
      </div>
    </div>
  </main>

  <script>
    (function () {
      var input = document.getElementById('guide-search-input');
      var clearBtn = document.getElementById('guide-search-clear');
      var statusEl = document.getElementById('guide-search-status');
      var noResultsEl = document.getElementById('guide-no-results');
      var noResultsReset = document.getElementById('guide-no-results-reset');
      var expandBtn = document.getElementById('faq-expand-all');
      var collapseBtn = document.getElementById('faq-collapse-all');

      var searchableItems = Array.prototype.slice.call(document.querySelectorAll('[data-searchable="1"]'));
      var sectionWraps = Array.prototype.slice.call(document.querySelectorAll('[data-guide-section]'));
      var themeGroups = Array.prototype.slice.call(document.querySelectorAll('[data-faq-theme-group="1"]'));

      function norm(str) {
        return String(str || '')
          .toLowerCase()
          .normalize('NFD')
          .replace(/[\u0300-\u036f]/g, '')
          .replace(/\s+/g, ' ')
          .trim();
      }

      // Pré-normalisation unique
      searchableItems.forEach(function (el) {
        el._normText = norm(el.getAttribute('data-search-text') || el.textContent);
      });

      function applySearch() {
        var q = norm(input ? input.value : '');
        var tokens = q ? q.split(' ').filter(Boolean) : [];
        if (clearBtn) clearBtn.classList.toggle('hidden', tokens.length === 0);

        if (tokens.length === 0) {
          searchableItems.forEach(function (el) { el.classList.remove('hidden'); });
          sectionWraps.forEach(function (sec) { sec.classList.remove('hidden'); });
          themeGroups.forEach(function (grp) { grp.classList.remove('hidden'); });
          if (noResultsEl) noResultsEl.classList.add('hidden');
          if (statusEl) statusEl.textContent = '';
          return;
        }

        var matches = 0;
        searchableItems.forEach(function (el) {
          var hay = el._normText || '';
          var hit = tokens.every(function (tok) { return hay.indexOf(tok) !== -1; });
          el.classList.toggle('hidden', !hit);
          if (hit) {
            matches++;
            if (el.tagName && el.tagName.toLowerCase() === 'details') {
              el.open = true;
            }
          }
        });

        themeGroups.forEach(function (grp) {
          var any = grp.querySelector('[data-searchable="1"]:not(.hidden)');
          grp.classList.toggle('hidden', !any);
        });
        sectionWraps.forEach(function (sec) {
          var any = sec.querySelector('[data-searchable="1"]:not(.hidden)');
          sec.classList.toggle('hidden', !any);
        });

        if (noResultsEl) noResultsEl.classList.toggle('hidden', matches > 0);
        if (statusEl) {
          statusEl.textContent = matches + (matches > 1 ? ' éléments trouvés' : ' élément trouvé') + ' pour « ' + input.value.trim() + ' »';
        }
      }

      if (input) input.addEventListener('input', applySearch);
      if (clearBtn) {
        clearBtn.addEventListener('click', function () {
          input.value = '';
          applySearch();
          input.focus();
        });
      }
      if (noResultsReset) {
        noResultsReset.addEventListener('click', function () {
          input.value = '';
          applySearch();
          input.focus();
        });
      }
      if (expandBtn) {
        expandBtn.addEventListener('click', function () {
          document.querySelectorAll('#faq details.help-faq-item:not(.hidden)').forEach(function (d) { d.open = true; });
        });
      }
      if (collapseBtn) {
        collapseBtn.addEventListener('click', function () {
          document.querySelectorAll('#faq details.help-faq-item').forEach(function (d) { d.open = false; });
        });
      }

      // Mise en surbrillance du sommaire actif au clic / défilement
      var tocLinks = Array.prototype.slice.call(document.querySelectorAll('.guide-toc-link[href^="#"]'));
      function setActiveToc(hash) {
        tocLinks.forEach(function (a) {
          a.classList.toggle('is-active', a.getAttribute('href') === hash);
        });
      }
      tocLinks.forEach(function (a) {
        a.addEventListener('click', function () {
          setActiveToc(a.getAttribute('href'));
        });
      });
      if (window.location.hash) {
        setActiveToc(window.location.hash);
      }
    })();
  </script>
</body>
</html>
