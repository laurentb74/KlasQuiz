(() => {
  'use strict';

  const DRAFT_KEY = 'site_eval_editor_draft_v2';
  const ALLOWED_IMG_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
  const ALLOWED_FILE_EXT = [
    'pdf', 'xlsx', 'xls', 'xlsm', 'ods', 'csv',
    'docx', 'doc', 'odt', 'pptx', 'ppt', 'odp',
    'txt', 'rtf', 'md', 'json', 'xml', 'yaml', 'yml', 'sql',
    'zip', 'svg', 'dxf', 'dwg', 'step', 'stp', 'stl', 'pkt', 'drawio',
    'py', 'c', 'cpp', 'h', 'java',
    'mp3', 'wav', 'mp4',
    'jpg', 'jpeg', 'png', 'gif', 'webp',
  ];
  const QUESTION_TYPES = [
    { value: 'single', label: 'QCU (1 bonne réponse)' },
    { value: 'multiple', label: 'QCM (plusieurs réponses)' },
    { value: 'text', label: 'Réponse texte courte' },
    { value: 'boolean', label: 'Vrai / Faux' },
    { value: 'numeric', label: 'Numérique (tolérance / intervalle)' },
    { value: 'ordering', label: 'Classement (ordre correct)' },
    { value: 'matching', label: 'Appariement (gauche / droite)' },
    { value: 'fill_blanks', label: 'Texte à trous ({{blank}} / [[mot]])' },
    { value: 'open', label: 'Question ouverte (correction manuelle)' },
    { value: 'hotspot', label: 'Zone cliquable sur image (Hotspot)' },
  ];

  const listEl = document.getElementById('questions-list');
  const alertEl = document.getElementById('editor-alert');
  const infoEl = document.getElementById('editor-info');
  const titleEl = document.getElementById('quiz-title');
  const descEl = document.getElementById('quiz-description');
  const folderEl = document.getElementById('quiz-folder');
  const tagsEl = document.getElementById('quiz-tags');
  const statusEl = document.getElementById('quiz-status');
  const globalMinEl = document.getElementById('sess-global-min');
  const passPctEl = document.getElementById('quiz-pass-pct');
  const statCountEl = document.getElementById('stat-count');
  const statPointsEl = document.getElementById('stat-points');
  const statTimeEl = document.getElementById('stat-time');
  const statModeEl = document.getElementById('stat-mode-badge');
  const statDirtyEl = document.getElementById('stat-dirty-badge');

  let questionnaireId = null;
  let isDirty = false;
  let isNavigatingAfterSave = false;

  function setDirty(dirty) {
    isDirty = Boolean(dirty);
    if (statDirtyEl) {
      statDirtyEl.classList.toggle('hidden', !isDirty);
    }
  }

  function markDirty() {
    if (!isDirty) setDirty(true);
  }

  function revokeAllObjectUrls() {
    objectUrls.forEach((u) => {
      try { URL.revokeObjectURL(u); } catch (_) {}
    });
    objectUrls.clear();
  }

  function pruneUnreferencedMedia() {
    const usedImages = new Set(questions.map((q) => String(q.image || '').toLowerCase()).filter(Boolean));
    for (const k of Array.from(imageFiles.keys())) {
      if (!usedImages.has(k)) imageFiles.delete(k);
    }
    for (const k of Array.from(objectUrls.keys())) {
      if (!usedImages.has(k)) {
        try { URL.revokeObjectURL(objectUrls.get(k)); } catch (_) {}
        objectUrls.delete(k);
      }
    }
    for (const k of Object.keys(inlineImages)) {
      if (!usedImages.has(k.toLowerCase())) delete inlineImages[k];
    }

    const usedFiles = new Set(questions.map((q) => String(q.attachment || '').toLowerCase()).filter(Boolean));
    for (const k of Array.from(attachmentFiles.keys())) {
      if (!usedFiles.has(k)) attachmentFiles.delete(k);
    }
    for (const k of Object.keys(inlineFiles)) {
      if (!usedFiles.has(k.toLowerCase())) delete inlineFiles[k];
    }
  }

  function questionHasCustomContent(q) {
    if (!q) return false;
    if (q.type === 'single' || q.type === 'multiple') {
      return Array.isArray(q.options) && q.options.some((o, i) => o && o !== 'Option ' + (i + 1));
    }
    if (q.type === 'ordering') {
      return Array.isArray(q.options) && q.options.some((o, i) => o && o !== 'Étape ' + (i + 1));
    }
    if (q.type === 'matching') {
      const left = q.options && Array.isArray(q.options.left) ? q.options.left : [];
      const right = q.options && Array.isArray(q.options.right) ? q.options.right : [];
      return left.some((s) => s && !/^Élément [AB\d]+$/.test(s)) || right.some((s) => s && !/^Correspondance [AB\d]+$/.test(s));
    }
    if (q.type === 'text') {
      return Array.isArray(q.correct) && q.correct.some((s) => String(s || '').trim() !== '');
    }
    if (q.type === 'fill_blanks') {
      return Array.isArray(q.correct) && q.correct.some((b) => Array.isArray(b) && b.some((s) => String(s || '').trim() !== ''));
    }
    if (q.type === 'numeric') {
      return String(q.correct?.value ?? '').trim() !== '' || String(q.correct?.min ?? '').trim() !== '' || String(q.correct?.max ?? '').trim() !== '';
    }
    if (q.type === 'open') {
      return String(q.correct?.rubric ?? q.config?.rubric ?? '').trim() !== '';
    }
    return false;
  }

  async function parseJsonResponse(res) {
    const txt = await res.text();
    let data = null;
    if (txt) {
      try {
        data = JSON.parse(txt);
      } catch (_) {
        data = null;
      }
    }
    return { ok: res.ok, status: res.status, data };
  }

  function getStageRect(stage) {
    const img = stage.querySelector('img');
    return (img || stage).getBoundingClientRect();
  }

  window.addEventListener('beforeunload', (ev) => {
    if (isDirty && !isNavigatingAfterSave) {
      ev.preventDefault();
      ev.returnValue = '';
    }
  });
  /** @type {Array<any>} */
  let questions = [];
  /** @type {Map<string, File>} */
  const imageFiles = new Map();
  /** @type {Map<string, string>} */
  const objectUrls = new Map();
  /** @type {Record<string, string>} */
  let inlineImages = {};
  /** @type {Record<string, string>} */
  let serverImages = {};
  /** @type {Map<string, File>} */
  const attachmentFiles = new Map();
  /** @type {Record<string, string>} */
  let inlineFiles = {};
  /** @type {Record<string, string>} */
  let serverFiles = {};
  let nextUid = 1;

  function createEmptyQuestion(type = 'single') {
    const base = {
      uid: nextUid++,
      type,
      question: '',
      options: [],
      correct: [],
      config: {},
      explanation: '',
      points: '1',
      image: '',
      attachment: '',
      allow_focus_loss: false,
      time_limit: '',
    };
    return applyTypeDefaults(base, type);
  }

  function applyTypeDefaults(q, type) {
    q.type = type;
    if (type === 'single') {
      if (!Array.isArray(q.options) || q.options.length < 2) q.options = ['Option 1', 'Option 2'];
      q.correct = [1];
      q.config = {};
    } else if (type === 'multiple') {
      if (!Array.isArray(q.options) || q.options.length < 2) q.options = ['Option 1', 'Option 2'];
      q.correct = [1];
      q.config = { scoring_mode: q.config?.scoring_mode || 'all_or_nothing' };
    } else if (type === 'text') {
      q.options = [];
      q.correct = [''];
      q.config = {};
    } else if (type === 'boolean') {
      q.options = ['Vrai', 'Faux'];
      q.correct = [1];
      q.config = {};
    } else if (type === 'numeric') {
      q.options = [];
      const spec = { value: '', tolerance: 0, tolerance_type: 'abs', min: '', max: '', unit: '' };
      q.correct = { ...spec };
      q.config = { ...spec };
    } else if (type === 'ordering') {
      q.options = ['Étape 1', 'Étape 2', 'Étape 3'];
      q.correct = [1, 2, 3];
      q.config = { scoring_mode: 'all_or_nothing' };
    } else if (type === 'matching') {
      q.options = { left: ['Élément A', 'Élément B'], right: ['Correspondance A', 'Correspondance B'] };
      q.correct = { '1': 1, '2': 2 };
      q.config = { scoring_mode: 'all_or_nothing' };
    } else if (type === 'fill_blanks') {
      q.options = [];
      q.correct = [['']];
      q.config = { scoring_mode: 'all_or_nothing' };
    } else if (type === 'open') {
      q.options = [];
      q.correct = { rubric: '' };
      q.config = { rubric: '', max_chars: 2000 };
    } else if (type === 'hotspot') {
      q.options = [];
      const hs = { x: 50, y: 50, radius: 12, shape: 'circle' };
      q.correct = { ...hs };
      q.config = { ...hs };
    }
    return q;
  }

  function normalizeQuestionShape(raw) {
    const allowed = QUESTION_TYPES.map((t) => t.value);
    const type = allowed.includes(raw.type) ? raw.type : 'single';
    const q = {
      uid: nextUid++,
      type,
      question: String(raw.question ?? ''),
      options: raw.options,
      correct: raw.correct,
      config: raw.config && typeof raw.config === 'object' && !Array.isArray(raw.config) ? { ...raw.config } : {},
      explanation: String(raw.explanation ?? ''),
      points: raw.points != null && String(raw.points) !== '' ? String(raw.points) : '1',
      image: String(raw.image ?? ''),
      attachment: String(raw.attachment ?? ''),
      allow_focus_loss: Boolean(raw.allow_focus_loss),
      time_limit: raw.time_limit != null ? String(raw.time_limit) : '',
    };

    if (type === 'single' || type === 'multiple') {
      q.options = Array.isArray(q.options) ? q.options.map((o) => String(o ?? '')) : ['Option 1', 'Option 2'];
      while (q.options.length < 2) q.options.push('Option ' + (q.options.length + 1));
      let c = Array.isArray(q.correct) ? q.correct : (q.correct != null ? [q.correct] : []);
      c = c.map((x) => parseInt(String(x), 10)).filter((n) => !Number.isNaN(n) && n >= 1 && n <= q.options.length);
      q.correct = type === 'single' ? [c[0] || 1] : c;
      if (type === 'multiple') {
        q.config.scoring_mode = ['all_or_nothing', 'partial', 'negative'].includes(q.config.scoring_mode) ? q.config.scoring_mode : 'all_or_nothing';
      }
    } else if (type === 'text') {
      q.options = [];
      let arr = [];
      if (Array.isArray(q.correct)) arr = q.correct;
      else if (q.correct && Array.isArray(q.correct.raw)) arr = q.correct.raw;
      else if (q.correct != null && String(q.correct) !== '') arr = [q.correct];
      q.correct = arr.map((s) => String(s ?? ''));
      if (q.correct.length === 0) q.correct = [''];
    } else if (type === 'boolean') {
      q.options = Array.isArray(q.options) && q.options.length >= 2 ? [String(q.options[0]), String(q.options[1])] : ['Vrai', 'Faux'];
      const v = Array.isArray(q.correct) ? parseInt(String(q.correct[0]), 10) : parseInt(String(q.correct), 10);
      q.correct = [v === 2 ? 2 : 1];
    } else if (type === 'numeric') {
      q.options = [];
      const src = (q.correct && typeof q.correct === 'object') ? { ...q.config, ...q.correct } : { ...q.config };
      const spec = {
        value: src.value ?? '',
        tolerance: src.tolerance ?? 0,
        tolerance_type: src.tolerance_type === 'pct' ? 'pct' : 'abs',
        min: src.min ?? '',
        max: src.max ?? '',
        unit: String(src.unit ?? ''),
      };
      q.correct = { ...spec };
      q.config = { ...spec };
    } else if (type === 'ordering') {
      q.options = Array.isArray(q.options) ? q.options.map((o) => String(o ?? '')) : ['Étape 1', 'Étape 2'];
      while (q.options.length < 2) q.options.push('Étape ' + (q.options.length + 1));
      q.correct = q.options.map((_, i) => i + 1);
      q.config.scoring_mode = q.config.scoring_mode === 'partial' ? 'partial' : 'all_or_nothing';
    } else if (type === 'matching') {
      const left = q.options && Array.isArray(q.options.left) ? q.options.left.map((s) => String(s ?? '')) : ['Élément A', 'Élément B'];
      const right = q.options && Array.isArray(q.options.right) ? q.options.right.map((s) => String(s ?? '')) : ['Correspondance A', 'Correspondance B'];
      while (left.length < 2) left.push('Élément ' + (left.length + 1));
      while (right.length < left.length) right.push('Correspondance ' + (right.length + 1));
      q.options = { left, right };
      const corr = {};
      for (let i = 1; i <= left.length; i++) {
        const mapped = q.correct && q.correct[String(i)] ? parseInt(String(q.correct[String(i)]), 10) : i;
        corr[String(i)] = (!Number.isNaN(mapped) && mapped >= 1 && mapped <= right.length) ? mapped : Math.min(i, right.length);
      }
      q.correct = corr;
      q.config.scoring_mode = ['all_or_nothing', 'partial', 'negative'].includes(q.config.scoring_mode) ? q.config.scoring_mode : 'all_or_nothing';
    } else if (type === 'fill_blanks') {
      q.options = Array.isArray(q.options) ? q.options.map((s) => String(s ?? '')) : [];
      const blanks = [];
      if (Array.isArray(q.correct)) {
        q.correct.forEach((b) => {
          if (Array.isArray(b)) blanks.push(b.map((v) => String(v ?? '')));
          else if (b && Array.isArray(b.raw)) blanks.push(b.raw.map((v) => String(v ?? '')));
          else blanks.push([String(b ?? '')]);
        });
      }
      if (blanks.length === 0) blanks.push(['']);
      q.correct = blanks;
      q.config.scoring_mode = ['all_or_nothing', 'partial', 'negative'].includes(q.config.scoring_mode) ? q.config.scoring_mode : 'all_or_nothing';
    } else if (type === 'open') {
      q.options = [];
      const rubric = String((q.correct && q.correct.rubric) ?? q.config.rubric ?? '');
      const maxChars = parseInt(String(q.config.max_chars ?? 2000), 10) || 2000;
      q.correct = { rubric };
      q.config = { rubric, max_chars: maxChars };
    } else if (type === 'hotspot') {
      q.options = [];
      const src = (q.correct && typeof q.correct === 'object') ? { ...q.config, ...q.correct } : { ...q.config };
      let rawZones = [];
      if (Array.isArray(src.zones) && src.zones.length > 0) {
        rawZones = src.zones.slice(0, 20);
      } else {
        rawZones = [src];
      }
      const zones = rawZones.map((z) => normalizeSingleHotspotZone(z));
      writeHotspotZones(q, zones, 0);
    }
    return q;
  }

  function normalizeSingleHotspotZone(raw) {
    const src = (raw && typeof raw === 'object') ? raw : {};
    const shape = src.shape === 'rect' ? 'rect' : (src.shape === 'polygon' ? 'polygon' : 'circle');
    if (shape === 'polygon') {
      const rawPts = Array.isArray(src.points) ? src.points : [];
      const pts = rawPts
        .filter((p) => p && typeof p === 'object' && p.x !== undefined && p.y !== undefined)
        .map((p) => ({
          x: Math.round(clampNum(p.x, 50, 0, 100) * 10) / 10,
          y: Math.round(clampNum(p.y, 50, 0, 100) * 10) / 10,
        }));
      return { shape: 'polygon', points: pts };
    }
    if (shape === 'rect') {
      const x = clampNum(src.x, 35, 0, 99);
      const y = clampNum(src.y, 30, 0, 99);
      const width = clampNum(src.width, 30, 1, Math.max(1, 100 - x));
      const height = clampNum(src.height, 40, 1, Math.max(1, 100 - y));
      return {
        shape: 'rect',
        x: Math.round(x * 10) / 10,
        y: Math.round(y * 10) / 10,
        width: Math.round(width * 10) / 10,
        height: Math.round(height * 10) / 10,
      };
    }
    return {
      x: clampNum(src.x, 50, 0, 100),
      y: clampNum(src.y, 50, 0, 100),
      radius: clampNum(src.radius, 12, 1, 100),
      shape: 'circle',
    };
  }

  function cloneHotspotZone(z) {
    if (z && z.shape === 'polygon') {
      return { shape: 'polygon', points: (Array.isArray(z.points) ? z.points : []).map((p) => ({ x: p.x, y: p.y })) };
    }
    return { ...z };
  }

  function getHotspotZones(q) {
    const src = (q && q.correct && typeof q.correct === 'object') ? q.correct : { shape: 'circle', x: 50, y: 50, radius: 12 };
    if (Array.isArray(src.zones) && src.zones.length > 0) {
      return src.zones.map(normalizeSingleHotspotZone);
    }
    return [normalizeSingleHotspotZone(src)];
  }

  function getActiveZoneIndex(q) {
    const zones = getHotspotZones(q);
    const idx = parseInt(String(q._activeZoneIdx ?? 0), 10);
    if (Number.isNaN(idx) || idx < 0) return 0;
    return Math.min(idx, Math.max(0, zones.length - 1));
  }

  function writeHotspotZones(q, zones, activeIdx) {
    const clean = (Array.isArray(zones) && zones.length > 0 ? zones : [{ shape: 'circle', x: 50, y: 50, radius: 12 }])
      .slice(0, 20)
      .map(normalizeSingleHotspotZone);
    if (clean.length === 1) {
      q.correct = cloneHotspotZone(clean[0]);
      q.config = cloneHotspotZone(clean[0]);
    } else {
      q.correct = { zones: clean.map(cloneHotspotZone) };
      q.config = { zones: clean.map(cloneHotspotZone) };
    }
    q._activeZoneIdx = Math.max(0, Math.min(clean.length - 1, activeIdx ?? getActiveZoneIndex(q)));
  }

  function clampNum(val, fallback, min, max) {
    const n = parseFloat(String(val ?? '').replace(',', '.'));
    if (Number.isNaN(n)) return fallback;
    return Math.round(Math.max(min, Math.min(max, n)) * 100) / 100;
  }

  function showError(msg) {
    infoEl.style.display = 'none';
    alertEl.textContent = msg;
    alertEl.style.display = 'block';
    alertEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function showInfo(htmlMsg, isHtml = false) {
    alertEl.style.display = 'none';
    if (isHtml) infoEl.innerHTML = htmlMsg;
    else infoEl.textContent = htmlMsg;
    infoEl.style.display = 'block';
  }

  function clearMessages() {
    alertEl.style.display = 'none';
    infoEl.style.display = 'none';
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function svgIcon(name, size = 14) {
    const paths = {
      star: '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
      up: '<line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/>',
      down: '<line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/>',
      copy: '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
      trash: '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
      x: '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>',
      plus: '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
      undo: '<path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/>',
      image: '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
      paperclip: '<path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
      sparkles: '<path d="M12 3l1.9 5.8a2 2 0 0 0 1.3 1.3L21 12l-5.8 1.9a2 2 0 0 0-1.3 1.3L12 21l-1.9-5.8a2 2 0 0 0-1.3-1.3L3 12l5.8-1.9a2 2 0 0 0 1.3-1.3Z"/>',
      link: '<path d="m18 8 4 4-4 4"/><path d="m6 16-4-4 4-4"/><line x1="2" y1="12" x2="22" y2="12"/>',
    };
    return `<svg class="btn-icon" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths[name] || ''}</svg>`;
  }

  function formatPts(num) {
    const rounded = Math.round(num * 100) / 100;
    return String(rounded).replace('.', ',');
  }

  function getImagePreviewUrl(filename) {
    if (!filename) return null;
    const key = filename.toLowerCase();
    if (objectUrls.has(key)) return objectUrls.get(key);
    for (const [k, url] of Object.entries(inlineImages)) {
      if (k.toLowerCase() === key) return url;
    }
    for (const [k, url] of Object.entries(serverImages)) {
      if (k.toLowerCase() === key) return url;
    }
    return null;
  }

  function getAttachmentUrl(filename) {
    if (!filename) return null;
    const key = filename.toLowerCase();
    for (const [k, url] of Object.entries(serverFiles)) {
      if (k.toLowerCase() === key) return url;
    }
    return null;
  }

  function hasAttachmentLoaded(filename) {
    if (!filename) return false;
    const key = filename.toLowerCase();
    if (attachmentFiles.has(key)) return true;
    for (const k of Object.keys(inlineFiles)) {
      if (k.toLowerCase() === key) return true;
    }
    for (const k of Object.keys(serverFiles)) {
      if (k.toLowerCase() === key) return true;
    }
    return false;
  }

  function updateStats() {
    const count = questions.length;
    statCountEl.textContent = count + (count > 1 ? ' questions' : ' question');

    let totalPts = 0;
    let sumTime = 0;
    let hasTime = false;
    questions.forEach((q) => {
      const p = parseFloat(String(q.points ?? '0').replace(',', '.'));
      if (!Number.isNaN(p) && p > 0) totalPts += p;
      const t = parseInt(String(q.time_limit ?? ''), 10);
      if (!Number.isNaN(t) && t > 0) {
        sumTime += t;
        hasTime = true;
      }
    });
    statPointsEl.textContent = 'Total : ' + formatPts(totalPts) + (totalPts > 1 ? ' pts' : ' pt');

    const gMin = parseFloat(String(globalMinEl.value || '').replace(',', '.'));
    if (!Number.isNaN(gMin) && gMin > 0) {
      statTimeEl.textContent = 'Global : ' + formatPts(gMin) + ' min';
    } else if (hasTime) {
      const m = Math.floor(sumTime / 60);
      const s = sumTime % 60;
      statTimeEl.textContent = 'Cumul Q : ' + (m > 0 ? m + 'm' : '') + (s > 0 ? s + 's' : '');
    } else {
      statTimeEl.textContent = 'Sans limite';
    }

    if (statModeEl) {
      statModeEl.textContent = questionnaireId ? ('Édition #' + questionnaireId) : 'Nouveau';
    }
  }

  function saveDraft() {
    if (questionnaireId !== null) return;
    const basePayload = {
      title: titleEl.value,
      description: descEl.value,
      folder: folderEl.value,
      tags: tagsEl.value,
      status: statusEl.value,
      global_time_limit_min: globalMinEl.value,
      pass_threshold_pct: passPctEl.value,
      questions: questions.map(({ uid, _activeZoneIdx, ...rest }) => rest),
    };
    try {
      localStorage.setItem(DRAFT_KEY, JSON.stringify({
        ...basePayload,
        inline_images: inlineImages,
        inline_files: inlineFiles,
      }));
    } catch (_) {
      // Si les fichiers base64 dépassent le quota localStorage (~5 Mo), sauvegarder les questions en signalant l'omission des médias
      try {
        localStorage.setItem(DRAFT_KEY, JSON.stringify({
          ...basePayload,
          media_omitted: true,
        }));
      } catch (__) {}
    }
  }

  function loadDraft() {
    try {
      const raw = localStorage.getItem(DRAFT_KEY);
      if (!raw) return false;
      const p = JSON.parse(raw);
      if (!p || !Array.isArray(p.questions) || p.questions.length === 0) return false;
      if (typeof p.title === 'string') titleEl.value = p.title;
      if (typeof p.description === 'string') descEl.value = p.description;
      if (typeof p.folder === 'string') folderEl.value = p.folder;
      if (typeof p.tags === 'string') tagsEl.value = p.tags;
      if (typeof p.status === 'string') statusEl.value = p.status;
      if (typeof p.global_time_limit_min === 'string') globalMinEl.value = p.global_time_limit_min;
      if (p.pass_threshold_pct != null) passPctEl.value = String(p.pass_threshold_pct);
      inlineImages = (p.inline_images && typeof p.inline_images === 'object' && !Array.isArray(p.inline_images)) ? { ...p.inline_images } : {};
      inlineFiles = (p.inline_files && typeof p.inline_files === 'object' && !Array.isArray(p.inline_files)) ? { ...p.inline_files } : {};
      questions = p.questions.map(normalizeQuestionShape);
      if (p.media_omitted) {
        showError('Brouillon restauré, mais les images/fichiers étaient trop volumineux pour le stockage local. Rechargez le ZIP ou sélectionnez-les à nouveau avant d\'enregistrer.');
      }
      return true;
    } catch (_) {
      return false;
    }
  }

  function renderScoringModeSelect(q, allowNegative = true) {
    const mode = q.config?.scoring_mode || 'all_or_nothing';
    return `
      <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-top:10px;">
        <label class="form-label" style="margin:0; font-size:0.86rem;">Mode de notation :</label>
        <select class="select" data-role="scoring-mode" style="width:auto; min-height:36px; padding:4px 10px; font-size:0.86rem;">
          <option value="all_or_nothing" ${mode === 'all_or_nothing' ? 'selected' : ''}>Tout ou rien</option>
          <option value="partial" ${mode === 'partial' ? 'selected' : ''}>Partiel (proportionnel)</option>
          ${allowNegative ? `<option value="negative" ${mode === 'negative' ? 'selected' : ''}>Points négatifs (erreurs déduites, min 0)</option>` : ''}
        </select>
      </div>
    `;
  }

  function renderQuestionBody(q, idx) {
    if (q.type === 'single' || q.type === 'multiple') {
      const inputType = q.type === 'single' ? 'radio' : 'checkbox';
      const rows = q.options.map((opt, oIdx) => {
        const num = oIdx + 1;
        const checked = Array.isArray(q.correct) && q.correct.includes(num);
        return `
          <div class="editor-option-row" data-opt-idx="${oIdx}">
            <input type="${inputType}" name="corr_${q.uid}" data-role="opt-correct" data-opt-num="${num}" ${checked ? 'checked' : ''} aria-label="Marquer la proposition ${num} comme bonne réponse" data-tooltip="Cocher si cette proposition est correcte">
            <input type="text" class="input" data-role="opt-text" value="${escapeHtml(opt)}" placeholder="Proposition ${num}">
            ${q.options.length > 2 ? `<button type="button" class="btn btn-danger btn-sm" data-action="remove-opt" aria-label="Supprimer le choix ${num}" data-tooltip="Supprimer ce choix">${svgIcon('x', 14)}</button>` : ''}
          </div>
        `;
      }).join('');
      return `
        <div class="form-group">
          <label class="form-label">Propositions (cochez ${q.type === 'single' ? 'la bonne réponse' : 'les bonnes réponses'})</label>
          <div class="editor-options-wrap">${rows}</div>
          <button type="button" class="btn btn-secondary btn-sm" data-action="add-opt" style="margin-top:8px;" data-tooltip="Ajoute une nouvelle proposition de réponse.">${svgIcon('plus', 14)}<span>Ajouter un choix</span></button>
          ${q.type === 'multiple' ? renderScoringModeSelect(q, true) : ''}
        </div>
      `;
    }

    if (q.type === 'boolean') {
      const isVrai = !(Array.isArray(q.correct) && q.correct[0] === 2);
      return `
        <div class="form-group">
          <label class="form-label">Réponse attendue</label>
          <div class="actions-inline">
            <label class="option-item ${isVrai ? 'is-selected' : ''}" style="min-height:42px; padding:8px 16px; margin:0;">
              <input type="radio" name="bool_${q.uid}" data-role="bool-correct" value="1" ${isVrai ? 'checked' : ''}>
              <span>${escapeHtml(q.options[0] || 'Vrai')}</span>
            </label>
            <label class="option-item ${!isVrai ? 'is-selected' : ''}" style="min-height:42px; padding:8px 16px; margin:0;">
              <input type="radio" name="bool_${q.uid}" data-role="bool-correct" value="2" ${!isVrai ? 'checked' : ''}>
              <span>${escapeHtml(q.options[1] || 'Faux')}</span>
            </label>
          </div>
        </div>
      `;
    }

    if (q.type === 'text') {
      const rows = (q.correct || ['']).map((val, tIdx) => `
        <div class="editor-option-row" data-text-idx="${tIdx}">
          <input type="text" class="input" data-role="text-correct" value="${escapeHtml(val)}" placeholder="Réponse acceptée ${tIdx + 1} (ex : HTTP)">
          ${q.correct.length > 1 ? `<button type="button" class="btn btn-danger btn-sm" data-action="remove-text" aria-label="Supprimer cette variante" data-tooltip="Retirer cette réponse acceptée">${svgIcon('x', 14)}</button>` : ''}
        </div>
      `).join('');
      return `
        <div class="form-group">
          <label class="form-label">Réponses texte acceptées (insensible casse, accents, espaces)</label>
          <div class="editor-options-wrap">${rows}</div>
          <button type="button" class="btn btn-secondary btn-sm" data-action="add-text" style="margin-top:8px;" data-tooltip="Permet d'accepter un synonyme ou une autre formulation.">${svgIcon('plus', 14)}<span>Ajouter une variante acceptée</span></button>
        </div>
      `;
    }

    if (q.type === 'numeric') {
      const spec = q.correct || {};
      return `
        <div class="editor-sub-box">
          <div class="form-grid">
            <div class="form-group" style="margin-bottom:8px;">
              <label class="form-label">Valeur exacte attendue (laisser vide si intervalle)</label>
              <input type="text" class="input" data-role="num-value" value="${escapeHtml(spec.value ?? '')}" placeholder="Ex : 3.14">
            </div>
            <div class="form-group" style="margin-bottom:8px;">
              <label class="form-label">Unité affichée (optionnel)</label>
              <input type="text" class="input" data-role="num-unit" value="${escapeHtml(spec.unit ?? '')}" placeholder="Ex : km, €, Mo, %">
            </div>
          </div>
          <div class="form-grid">
            <div class="form-group" style="margin-bottom:8px;">
              <label class="form-label">Tolérance</label>
              <div style="display:flex; gap:8px;">
                <input type="text" class="input" data-role="num-tol" value="${escapeHtml(spec.tolerance ?? 0)}" placeholder="0" style="flex:1;">
                <select class="select" data-role="num-tol-type" style="width:auto; min-width:130px;">
                  <option value="abs" ${spec.tolerance_type !== 'pct' ? 'selected' : ''}>Absolue (±)</option>
                  <option value="pct" ${spec.tolerance_type === 'pct' ? 'selected' : ''}>Pourcentage (%)</option>
                </select>
              </div>
            </div>
            <div class="form-group" style="margin-bottom:8px;">
              <label class="form-label">Ou intervalle accepté [Min ; Max]</label>
              <div style="display:flex; gap:8px;">
                <input type="text" class="input" data-role="num-min" value="${escapeHtml(spec.min ?? '')}" placeholder="Min">
                <input type="text" class="input" data-role="num-max" value="${escapeHtml(spec.max ?? '')}" placeholder="Max">
              </div>
            </div>
          </div>
        </div>
      `;
    }

    if (q.type === 'ordering') {
      const rows = q.options.map((opt, oIdx) => `
        <div class="editor-option-row" data-opt-idx="${oIdx}">
          <span class="badge badge-blue" style="min-width:28px; justify-content:center;">${oIdx + 1}</span>
          <input type="text" class="input" data-role="opt-text" value="${escapeHtml(opt)}" placeholder="Élément en position ${oIdx + 1}">
          <button type="button" class="btn btn-secondary btn-sm" data-action="opt-up" ${oIdx === 0 ? 'disabled' : ''} aria-label="Monter l'élément ${oIdx + 1}" data-tooltip="Monter d'un rang">${svgIcon('up', 14)}</button>
          <button type="button" class="btn btn-secondary btn-sm" data-action="opt-down" ${oIdx === q.options.length - 1 ? 'disabled' : ''} aria-label="Descendre l'élément ${oIdx + 1}" data-tooltip="Descendre d'un rang">${svgIcon('down', 14)}</button>
          ${q.options.length > 2 ? `<button type="button" class="btn btn-danger btn-sm" data-action="remove-opt" aria-label="Supprimer l'élément ${oIdx + 1}" data-tooltip="Supprimer cet élément">${svgIcon('x', 14)}</button>` : ''}
        </div>
      `).join('');
      return `
        <div class="form-group">
          <label class="form-label">Éléments classés dans l'<strong>ordre correct</strong> (ils seront mélangés pour les élèves)</label>
          <div class="editor-options-wrap">${rows}</div>
          <button type="button" class="btn btn-secondary btn-sm" data-action="add-opt" style="margin-top:8px;" data-tooltip="Ajoute une nouvelle étape à classer.">${svgIcon('plus', 14)}<span>Ajouter un élément</span></button>
          ${renderScoringModeSelect(q, false)}
        </div>
      `;
    }

    if (q.type === 'matching') {
      const left = q.options.left || [];
      const right = q.options.right || [];
      const pairsHtml = left.map((lVal, i) => {
        const key = String(i + 1);
        const mapped = parseInt(String(q.correct[key] || (i + 1)), 10);
        const rightOpts = right.map((rVal, ri) => `<option value="${ri + 1}" ${mapped === (ri + 1) ? 'selected' : ''}>${escapeHtml(rVal || ('Droite ' + (ri + 1)))}</option>`).join('');
        return `
          <div class="editor-pair-row" data-pair-idx="${i}">
            <input type="text" class="input" data-role="match-left" value="${escapeHtml(lVal)}" placeholder="Élément gauche ${i + 1}">
            <span style="display:inline-flex; align-items:center; color:var(--text-muted);" aria-hidden="true">${svgIcon('link', 14)}</span>
            <div style="display:flex; gap:6px; align-items:center;">
              <input type="text" class="input" data-role="match-right" value="${escapeHtml(right[i] ?? '')}" placeholder="Élément droite ${i + 1}">
              <select class="select" data-role="match-map" aria-label="Bonne correspondance pour la paire ${i + 1}" data-tooltip="Bonne correspondance dans la colonne de droite" style="width:auto; min-width:110px; font-size:0.84rem;">${rightOpts}</select>
            </div>
            ${left.length > 2 ? `<button type="button" class="btn btn-danger btn-sm" data-action="remove-pair" aria-label="Supprimer la paire ${i + 1}" data-tooltip="Supprimer cette paire">${svgIcon('x', 14)}</button>` : '<span></span>'}
          </div>
        `;
      }).join('');
      return `
        <div class="form-group">
          <label class="form-label">Paires à associer (gauche / droite) — la liste déroulante indique la bonne association</label>
          <div class="editor-options-wrap">${pairsHtml}</div>
          <button type="button" class="btn btn-secondary btn-sm" data-action="add-pair" style="margin-top:8px;" data-tooltip="Ajoute une nouvelle paire gauche/droite.">${svgIcon('plus', 14)}<span>Ajouter une paire</span></button>
          ${renderScoringModeSelect(q, true)}
        </div>
      `;
    }

    if (q.type === 'fill_blanks') {
      const blanks = Array.isArray(q.correct) ? q.correct : [['']];
      const blankRows = blanks.map((variants, bIdx) => {
        const joined = Array.isArray(variants) ? variants.join(' | ') : String(variants ?? '');
        return `
          <div class="editor-blank-card" data-blank-idx="${bIdx}">
            <span class="badge badge-blue">Trou #${bIdx + 1}</span>
            <input type="text" class="input" data-role="blank-variants" value="${escapeHtml(joined)}" placeholder="Réponse(s) acceptée(s) séparées par |" style="flex:1; min-width:180px;">
            ${blanks.length > 1 ? `<button type="button" class="btn btn-danger btn-sm" data-action="remove-blank" aria-label="Supprimer le trou ${bIdx + 1}" data-tooltip="Supprimer ce trou">${svgIcon('x', 14)}</button>` : ''}
          </div>
        `;
      }).join('');
      return `
        <div class="editor-sub-box">
          <p class="form-hint" style="margin:0 0 8px;">
            Dans l'énoncé ci-dessus, placez des trous avec <code>{{blank}}</code>, <code>___</code> ou directement <code>[[mot attendu]]</code>.
            Séparez plusieurs variantes acceptées d'un même trou par <code>|</code> (ex : <code>Paris | paris</code>).
          </p>
          <div class="editor-options-wrap">${blankRows}</div>
          <div class="actions-inline" style="margin-top:8px;">
            <button type="button" class="btn btn-secondary btn-sm" data-action="add-blank" data-tooltip="Ajoute manuellement une entrée pour un trou supplémentaire.">${svgIcon('plus', 14)}<span>Ajouter un trou</span></button>
            <button type="button" class="btn btn-secondary btn-sm" data-action="detect-blanks" data-tooltip="Analyse l'énoncé pour créer automatiquement les trous {{blank}}, ___ ou [[mot]].">${svgIcon('sparkles', 14)}<span>Auto-détecter depuis l'énoncé</span></button>
          </div>
          ${renderScoringModeSelect(q, true)}
        </div>
      `;
    }

    if (q.type === 'open') {
      const rubric = q.correct?.rubric ?? q.config?.rubric ?? '';
      const maxChars = q.config?.max_chars ?? 2000;
      return `
        <div class="editor-sub-box">
          <div class="form-group" style="margin-bottom:10px;">
            <label class="form-label">Grille / critères de correction (visible par le formateur lors de la notation)</label>
            <textarea class="textarea" data-role="open-rubric" rows="2" placeholder="Ex : 1 pt pour la définition, 2 pts pour l'exemple argumenté…">${escapeHtml(rubric)}</textarea>
          </div>
          <div class="form-group" style="margin-bottom:0; max-width:240px;">
            <label class="form-label">Limite de caractères</label>
            <input type="number" class="input" data-role="open-max-chars" min="100" max="20000" step="100" value="${escapeHtml(maxChars)}">
          </div>
        </div>
      `;
    }

    if (q.type === 'hotspot') {
      const zones = getHotspotZones(q);
      const activeIdx = getActiveZoneIndex(q);
      const hs = zones[activeIdx];
      const shape = hs.shape === 'rect' ? 'rect' : (hs.shape === 'polygon' ? 'polygon' : 'circle');
      const previewUrl = getImagePreviewUrl(q.image);
      let controlsHtml = '';
      let activeOverlayHtml = '';
      let hintHtml = '';
      let stageTitle = 'Cliquez pour positionner la zone circulaire active';

      // Rendu des autres zones (inactives) en bleu pointillé translucide
      const otherOverlayParts = [];
      const otherPolyParts = [];
      zones.forEach((z, zIdx) => {
        if (zIdx === activeIdx) return;
        if (z.shape === 'polygon') {
          const zPts = Array.isArray(z.points) ? z.points : [];
          if (zPts.length >= 3) {
            const pStr = zPts.map((p) => `${p.x},${p.y}`).join(' ');
            otherPolyParts.push(`<polygon class="editor-hotspot-poly-other" points="${pStr}" />`);
          }
        } else if (z.shape === 'rect') {
          otherOverlayParts.push(`<div class="editor-hotspot-rect-other" style="left:${z.x}%; top:${z.y}%; width:${z.width}%; height:${z.height}%;"></div>`);
        } else {
          otherOverlayParts.push(`<div class="editor-hotspot-circle-other" style="left:${z.x}%; top:${z.y}%; width:${z.radius * 2}%; aspect-ratio:1/1;"></div>`);
        }
      });
      const otherOverlayHtml = otherOverlayParts.join('') + (otherPolyParts.length > 0
        ? `<svg class="editor-hotspot-svg" viewBox="0 0 100 100" preserveAspectRatio="none">${otherPolyParts.join('')}</svg>`
        : '');

      if (shape === 'polygon') {
        const pts = Array.isArray(hs.points) ? hs.points : [];
        const selV = (typeof q._selectedVertexIdx === 'number' && q._selectedVertexIdx >= 0 && q._selectedVertexIdx < pts.length)
          ? q._selectedVertexIdx
          : (pts.length > 0 ? pts.length - 1 : -1);
        q._selectedVertexIdx = selV;
        const svgPts = pts.map((p) => `${p.x},${p.y}`).join(' ');
        const badgeCls = pts.length >= 3 ? 'badge-green' : 'badge-amber';
        controlsHtml = `
          <span class="badge ${badgeCls}" data-role="hs-poly-count">${pts.length} point(s) ${pts.length >= 3 ? '— prêt' : '— min. 3'}</span>
          <button type="button" class="btn btn-secondary btn-sm" data-action="hs-poly-undo" ${pts.length === 0 ? 'disabled' : ''} aria-label="Annuler le dernier point du polygone" data-tooltip="Retire le dernier sommet ajouté au tracé.">${svgIcon('undo', 14)}<span>Annuler dernier point</span></button>
          <button type="button" class="btn btn-secondary btn-sm" data-action="hs-poly-del-selected" ${selV < 0 ? 'disabled' : ''} aria-label="Supprimer le point sélectionné" data-tooltip="Supprime le sommet actuellement sélectionné (pratique sur tactile).">${svgIcon('x', 14)}<span>Supprimer le point sélectionné</span></button>
          <button type="button" class="btn btn-danger btn-sm" data-action="hs-poly-clear" ${pts.length === 0 ? 'disabled' : ''} aria-label="Effacer tout le tracé du polygone" data-tooltip="Supprime tous les sommets du polygone.">${svgIcon('trash', 14)}<span>Effacer le tracé</span></button>
          <div class="alert alert-warning ${pts.length >= 3 ? 'hidden' : ''}" data-role="hs-poly-warn" style="width:100%; margin:6px 0 0; padding:6px 10px; font-size:0.84rem;">Polygone incomplet : ajoutez au moins 3 points pour que la zone soit valide.</div>
        `;
        const svgShape = pts.length >= 3
          ? `<polygon class="editor-hotspot-poly" data-role="hs-poly-shape" points="${svgPts}" />`
          : (pts.length === 2 ? `<polyline class="editor-hotspot-line" data-role="hs-poly-line" points="${svgPts}" />` : '');
        const handles = pts.map((p, i) =>
          `<button type="button" class="editor-hotspot-vertex${i === selV ? ' is-selected' : ''}" data-role="hs-vertex" data-vidx="${i}" style="left:${p.x}%; top:${p.y}%;" title="Point ${i + 1} — Glisser pour déplacer, double-clic/clic droit ou bouton pour supprimer" aria-label="Point ${i + 1}${i === selV ? ' (sélectionné)' : ''}"></button>`
        ).join('');
        activeOverlayHtml = `<svg class="editor-hotspot-svg" viewBox="0 0 100 100" preserveAspectRatio="none" data-role="hs-poly-svg">${svgShape}</svg><div data-role="hs-poly-handles">${handles}</div>`;
        hintHtml = `<strong>Cliquez sur l'image</strong> pour ajouter des points et former la zone active (min. 3). <strong>Glissez un point</strong> pour l'ajuster, <strong>touchez un point</strong> pour le sélectionner puis utilisez « Supprimer le point sélectionné » (ou double-clic / clic droit).`;
        stageTitle = 'Cliquez pour ajouter un point au polygone actif';
      } else if (shape === 'rect') {
        controlsHtml = `
          <label style="font-size:0.86rem; font-weight:600;">X (%) : <input type="number" step="0.5" min="0" max="99" data-role="hs-x" value="${escapeHtml(hs.x)}" class="input" style="width:74px; min-height:34px; display:inline-block; padding:4px 6px;"></label>
          <label style="font-size:0.86rem; font-weight:600;">Y (%) : <input type="number" step="0.5" min="0" max="99" data-role="hs-y" value="${escapeHtml(hs.y)}" class="input" style="width:74px; min-height:34px; display:inline-block; padding:4px 6px;"></label>
          <label style="font-size:0.86rem; font-weight:600;">Largeur (%) : <input type="number" step="0.5" min="1" max="100" data-role="hs-width" value="${escapeHtml(hs.width)}" class="input" style="width:74px; min-height:34px; display:inline-block; padding:4px 6px;"></label>
          <label style="font-size:0.86rem; font-weight:600;">Hauteur (%) : <input type="number" step="0.5" min="1" max="100" data-role="hs-height" value="${escapeHtml(hs.height)}" class="input" style="width:74px; min-height:34px; display:inline-block; padding:4px 6px;"></label>
        `;
        activeOverlayHtml = `<div class="editor-hotspot-rect" data-role="hs-rect" style="left:${hs.x}%; top:${hs.y}%; width:${hs.width}%; height:${hs.height}%;"></div>`;
        hintHtml = `Chargez d'abord une image, puis <strong>cliquez-glissez sur l'image</strong> pour tracer le rectangle actif (ou cliquez simplement pour le déplacer).`;
        stageTitle = 'Cliquez-glissez pour tracer la zone rectangulaire active';
      } else {
        controlsHtml = `
          <label style="font-size:0.86rem; font-weight:600;">X (%) : <input type="number" step="0.5" min="0" max="100" data-role="hs-x" value="${escapeHtml(hs.x)}" class="input" style="width:76px; min-height:34px; display:inline-block; padding:4px 6px;"></label>
          <label style="font-size:0.86rem; font-weight:600;">Y (%) : <input type="number" step="0.5" min="0" max="100" data-role="hs-y" value="${escapeHtml(hs.y)}" class="input" style="width:76px; min-height:34px; display:inline-block; padding:4px 6px;"></label>
          <label style="font-size:0.86rem; font-weight:600;">Rayon (%) :
            <input type="range" min="2" max="45" step="0.5" data-role="hs-radius-slider" value="${escapeHtml(hs.radius)}" style="vertical-align:middle; width:120px;">
            <input type="number" step="0.5" min="1" max="100" data-role="hs-radius" value="${escapeHtml(hs.radius)}" class="input" style="width:72px; min-height:34px; display:inline-block; padding:4px 6px;">
          </label>
        `;
        activeOverlayHtml = `<div class="editor-hotspot-circle" data-role="hs-circle" style="left:${hs.x}%; top:${hs.y}%; width:${hs.radius * 2}%; aspect-ratio:1/1;"></div>
           <div class="editor-hotspot-cross" data-role="hs-cross" style="left:${hs.x}%; top:${hs.y}%;"></div>`;
        hintHtml = `Chargez d'abord une image dans la section <strong>Image</strong> ci-dessous, puis <strong>cliquez directement sur l'image</strong> pour placer le centre du cercle actif.`;
      }

      const zoneTabsHtml = zones.map((_, zIdx) =>
        `<button type="button" class="editor-zone-tab ${zIdx === activeIdx ? 'is-active' : ''}" data-action="hs-zone-select" data-zidx="${zIdx}">Zone ${zIdx + 1}</button>`
      ).join('');

      return `
        <div class="editor-sub-box">
          <div class="editor-zone-bar">
            ${zoneTabsHtml}
            <button type="button" class="btn btn-secondary btn-sm" data-action="hs-zone-add" ${zones.length >= 20 ? 'disabled' : ''} data-tooltip="Ajoute une zone valide supplémentaire (logique OU, max 20).">${svgIcon('plus', 14)}<span>Ajouter une zone</span></button>
            ${zones.length > 1 ? `<button type="button" class="btn btn-danger btn-sm" data-action="hs-zone-remove" data-tooltip="Supprime la zone actuellement sélectionnée.">${svgIcon('trash', 14)}<span>Supprimer cette zone</span></button>` : ''}
          </div>
          <p class="form-hint" style="margin:6px 0 8px;"><strong>Logique OU :</strong> l'élève réussit s'il clique dans l'une des zones définies. ${hintHtml}</p>
          <div style="display:flex; flex-wrap:wrap; gap:12px; align-items:center; margin-bottom:8px;">
            <label style="font-size:0.86rem; font-weight:600;">Forme (Zone ${activeIdx + 1}) :
              <select class="select" data-role="hs-shape" style="width:auto; min-height:34px; display:inline-block; padding:4px 8px;">
                <option value="circle" ${shape === 'circle' ? 'selected' : ''}>Cercle</option>
                <option value="rect" ${shape === 'rect' ? 'selected' : ''}>Rectangle</option>
                <option value="polygon" ${shape === 'polygon' ? 'selected' : ''}>Polygone libre (points)</option>
              </select>
            </label>
            ${controlsHtml}
          </div>
          ${previewUrl ? `
            <div class="editor-hotspot-stage" data-role="hs-stage" title="${escapeHtml(stageTitle)}">
              <img src="${escapeHtml(previewUrl)}" alt="Image hotspot">
              ${otherOverlayHtml}
              ${activeOverlayHtml}
            </div>
          ` : `<div class="alert alert-warning" style="margin:8px 0 0;">Ajoutez une image ci-dessous pour activer le sélecteur visuel de zone cliquable.</div>`}
        </div>
      `;
    }

    return '';
  }

  function render() {
    updateStats();
    saveDraft();

    listEl.innerHTML = questions.map((q, idx) => {
      const typeOptions = QUESTION_TYPES.map((t) =>
        `<option value="${t.value}" ${q.type === t.value ? 'selected' : ''}>${escapeHtml(t.label)}</option>`
      ).join('');

      const previewUrl = getImagePreviewUrl(q.image);
      const imagePreviewHtml = q.image ? `
        <div class="editor-img-preview">
          ${previewUrl ? `<img src="${escapeHtml(previewUrl)}" alt="${escapeHtml(q.image)}">` : '<span class="badge badge-amber">Fichier non chargé</span>'}
          <span class="muted" style="font-size:0.84rem;">${escapeHtml(q.image)}</span>
          <button type="button" class="btn btn-danger btn-sm" data-action="remove-image" aria-label="Retirer l'image de la question" data-tooltip="Dissocie cette image de la question.">${svgIcon('x', 14)}<span>Retirer l'image</span></button>
        </div>
      ` : '';

      const attUrl = getAttachmentUrl(q.attachment);
      const attLoaded = hasAttachmentLoaded(q.attachment);
      const attExt = q.attachment ? (q.attachment.split('.').pop() || 'FILE').toUpperCase() : '';
      const attachmentPreviewHtml = q.attachment ? `
        <div class="editor-attachment-chip">
          <span class="attachment-ext-badge">${escapeHtml(attExt)}</span>
          ${attUrl ? `<a href="${escapeHtml(attUrl)}" download style="font-weight:600; font-size:0.86rem;">${escapeHtml(q.attachment)}</a>` : `<span style="font-weight:600; font-size:0.86rem;">${escapeHtml(q.attachment)}</span>`}
          ${attLoaded ? '<span class="badge badge-green">Prêt</span>' : '<span class="badge badge-amber">Fichier non chargé</span>'}
          <button type="button" class="btn btn-danger btn-sm" data-action="remove-attachment" aria-label="Retirer le fichier joint" data-tooltip="Dissocie ce fichier de la question.">${svgIcon('x', 14)}<span>Retirer</span></button>
        </div>
      ` : '';

      const allowFocusChecked = q.allow_focus_loss ? 'checked' : '';
      const policyClass = q.allow_focus_loss ? 'is-allowed' : 'is-forbidden';
      const policyBadge = q.allow_focus_loss
        ? '<span class="badge badge-green">Sortie autorisée</span>'
        : '<span class="badge badge-red">Sortie interdite</span>';

      return `
        <article class="card editor-question-card" data-uid="${q.uid}">
          <div class="editor-q-header">
            <div class="actions-inline">
              <span class="badge badge-blue" style="font-size:0.9rem;">Question #${idx + 1}</span>
              <select class="select editor-type-select" data-role="q-type" aria-label="Type de la question ${idx + 1}">${typeOptions}</select>
            </div>
            <div class="actions-inline">
              <label class="editor-points-prominent" data-tooltip-title="Barème question" data-tooltip="Nombre de points attribués si la réponse est correcte (décimales acceptées).">
                ${svgIcon('star', 14)}
                <span>Points :</span>
                <input type="text" data-role="q-points" value="${escapeHtml(q.points)}" placeholder="1" aria-label="Points de la question ${idx + 1}">
              </label>
              <button type="button" class="btn btn-secondary btn-sm" data-action="move-up" ${idx === 0 ? 'disabled' : ''} aria-label="Monter la question ${idx + 1}" data-tooltip="Monter la question">${svgIcon('up', 14)}</button>
              <button type="button" class="btn btn-secondary btn-sm" data-action="move-down" ${idx === questions.length - 1 ? 'disabled' : ''} aria-label="Descendre la question ${idx + 1}" data-tooltip="Descendre la question">${svgIcon('down', 14)}</button>
              <button type="button" class="btn btn-secondary btn-sm" data-action="duplicate" aria-label="Dupliquer la question ${idx + 1}" data-tooltip="Crée une copie identique juste en dessous.">${svgIcon('copy', 14)}<span>Dupliquer</span></button>
              <button type="button" class="btn btn-danger btn-sm" data-action="remove" ${questions.length <= 1 ? 'disabled' : ''} aria-label="Supprimer la question ${idx + 1}" data-tooltip="Retire cette question du questionnaire.">${svgIcon('trash', 14)}<span>Supprimer</span></button>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Énoncé de la question</label>
            <textarea class="textarea" data-role="q-prompt" rows="2" placeholder="Saisissez votre question…">${escapeHtml(q.question)}</textarea>
          </div>

          ${renderQuestionBody(q, idx)}

          <div class="editor-policy-toggle ${policyClass}">
            <label class="checkbox-row" style="margin:0;">
              <input type="checkbox" data-role="q-allow-focus" ${allowFocusChecked}>
              <span><strong>Autoriser la sortie d'écran</strong> sur cette question (ex. ouvrir Excel, PDF ou un logiciel externe)</span>
            </label>
            ${policyBadge}
          </div>

          <div class="form-grid" style="margin-top: 12px;">
            <div class="form-group" style="margin-bottom:0;">
              <label class="form-label">Image associée ${q.type === 'hotspot' ? '(obligatoire)' : '(optionnel)'}</label>
              <div class="editor-image-box">
                <div class="editor-image-controls">
                  <label class="btn btn-secondary btn-sm" style="cursor:pointer;" data-tooltip="Joindre une illustration (JPG, PNG, GIF ou WebP).">
                    ${svgIcon('image', 14)}
                    <span>Choisir une image</span>
                    <input type="file" accept=".jpg,.jpeg,.png,.gif,.webp,image/*" data-role="q-image-file" class="sr-only">
                  </label>
                  <input type="text" class="input" data-role="q-image-name" value="${escapeHtml(q.image)}" placeholder="nom-image.png" style="min-height:36px; font-size:0.86rem;">
                </div>
                ${imagePreviewHtml}
              </div>

              <label class="form-label" style="margin-top:10px;">Fichier à télécharger (optionnel — Excel, PDF, Word, CSV, ZIP…)</label>
              <div class="editor-image-box">
                <div class="editor-image-controls">
                  <label class="btn btn-secondary btn-sm" style="cursor:pointer;" data-tooltip="Joindre un document téléchargeable par l'élève (max 10 Mo).">
                    ${svgIcon('paperclip', 14)}
                    <span>Choisir un fichier</span>
                    <input type="file" accept=".pdf,.xlsx,.xls,.xlsm,.ods,.csv,.docx,.doc,.odt,.pptx,.ppt,.odp,.txt,.rtf,.md,.json,.xml,.yaml,.yml,.sql,.zip,.svg,.dxf,.dwg,.step,.stp,.stl,.pkt,.drawio,.py,.c,.cpp,.h,.java,.mp3,.wav,.mp4,.jpg,.jpeg,.png,.gif,.webp" data-role="q-attachment-file" class="sr-only">
                  </label>
                  <input type="text" class="input" data-role="q-attachment-name" value="${escapeHtml(q.attachment)}" placeholder="exercice.xlsx" style="min-height:36px; font-size:0.86rem;">
                </div>
                ${attachmentPreviewHtml}
              </div>
            </div>

            <div class="form-group" style="margin-bottom:0;">
              <label class="form-label">Chrono individuel (secondes, optionnel)</label>
              <input type="number" class="input" data-role="q-time" min="0" max="86400" value="${escapeHtml(q.time_limit)}" placeholder="Vide = sans limite">
              <label class="form-label" style="margin-top:10px;">Explication pédagogique (affichée en feedback détaillé / rapport)</label>
              <textarea class="textarea" data-role="q-explanation" rows="2" placeholder="Justification ou rappel de cours…">${escapeHtml(q.explanation)}</textarea>
            </div>
          </div>
        </article>
      `;
    }).join('');
  }

  function findQByEl(el) {
    const card = el.closest('.editor-question-card');
    if (!card) return { q: null, idx: -1, card: null };
    const uid = parseInt(card.dataset.uid, 10);
    const idx = questions.findIndex((item) => item.uid === uid);
    return { q: idx >= 0 ? questions[idx] : null, idx, card };
  }

  let hsDragState = null;
  let hsVertexDrag = null;

  function syncHotspotOverlay(card, q, skipInputSync = false, rebuildHandles = false) {
    const zones = getHotspotZones(q);
    const hs = zones[getActiveZoneIndex(q)] || {};
    if (hs.shape === 'polygon') {
      const pts = Array.isArray(hs.points) ? hs.points : [];
      const selV = (typeof q._selectedVertexIdx === 'number' && q._selectedVertexIdx >= 0 && q._selectedVertexIdx < pts.length)
        ? q._selectedVertexIdx
        : (pts.length > 0 ? pts.length - 1 : -1);
      q._selectedVertexIdx = selV;
      const svgPts = pts.map((p) => `${p.x},${p.y}`).join(' ');
      const svg = card.querySelector('[data-role="hs-poly-svg"]');
      if (svg) {
        if (pts.length >= 3) {
          svg.innerHTML = `<polygon class="editor-hotspot-poly" data-role="hs-poly-shape" points="${svgPts}" />`;
        } else if (pts.length === 2) {
          svg.innerHTML = `<polyline class="editor-hotspot-line" data-role="hs-poly-line" points="${svgPts}" />`;
        } else {
          svg.innerHTML = '';
        }
      }
      const handlesWrap = card.querySelector('[data-role="hs-poly-handles"]');
      if (rebuildHandles && handlesWrap) {
        handlesWrap.innerHTML = pts.map((p, i) =>
          `<button type="button" class="editor-hotspot-vertex${i === selV ? ' is-selected' : ''}" data-role="hs-vertex" data-vidx="${i}" style="left:${p.x}%; top:${p.y}%;" title="Point ${i + 1} — Glisser pour déplacer, double-clic/clic droit ou bouton pour supprimer" aria-label="Point ${i + 1}${i === selV ? ' (sélectionné)' : ''}"></button>`
        ).join('');
      } else {
        card.querySelectorAll('[data-role="hs-vertex"]').forEach((btn) => {
          const i = parseInt(btn.dataset.vidx, 10);
          if (pts[i]) {
            btn.style.left = pts[i].x + '%';
            btn.style.top = pts[i].y + '%';
            btn.classList.toggle('is-selected', i === selV);
            btn.setAttribute('aria-label', `Point ${i + 1}${i === selV ? ' (sélectionné)' : ''}`);
          }
        });
      }
      const countBadge = card.querySelector('[data-role="hs-poly-count"]');
      if (countBadge) {
        countBadge.className = 'badge ' + (pts.length >= 3 ? 'badge-green' : 'badge-amber');
        countBadge.textContent = `${pts.length} point(s) ${pts.length >= 3 ? '— prêt' : '— min. 3'}`;
      }
      const warnEl = card.querySelector('[data-role="hs-poly-warn"]');
      if (warnEl) warnEl.classList.toggle('hidden', pts.length >= 3);
      const undoBtn = card.querySelector('[data-action="hs-poly-undo"]');
      if (undoBtn) undoBtn.disabled = pts.length === 0;
      const clearBtn = card.querySelector('[data-action="hs-poly-clear"]');
      if (clearBtn) clearBtn.disabled = pts.length === 0;
      const delSelBtn = card.querySelector('[data-action="hs-poly-del-selected"]');
      if (delSelBtn) delSelBtn.disabled = selV < 0;
      return;
    }
    if (!skipInputSync) {
      const xInp = card.querySelector('[data-role="hs-x"]');
      const yInp = card.querySelector('[data-role="hs-y"]');
      if (xInp) xInp.value = String(hs.x);
      if (yInp) yInp.value = String(hs.y);
    }
    if (hs.shape === 'rect') {
      if (!skipInputSync) {
        const wInp = card.querySelector('[data-role="hs-width"]');
        const hInp = card.querySelector('[data-role="hs-height"]');
        if (wInp) wInp.value = String(hs.width);
        if (hInp) hInp.value = String(hs.height);
      }
      const rectEl = card.querySelector('[data-role="hs-rect"]');
      if (rectEl) {
        rectEl.style.left = hs.x + '%';
        rectEl.style.top = hs.y + '%';
        rectEl.style.width = hs.width + '%';
        rectEl.style.height = hs.height + '%';
      }
    } else {
      const circle = card.querySelector('[data-role="hs-circle"]');
      const cross = card.querySelector('[data-role="hs-cross"]');
      if (circle) {
        circle.style.left = hs.x + '%';
        circle.style.top = hs.y + '%';
        circle.style.width = (hs.radius * 2) + '%';
      }
      if (cross) {
        cross.style.left = hs.x + '%';
        cross.style.top = hs.y + '%';
      }
    }
  }

  listEl.addEventListener('pointerdown', (ev) => {
    const vertex = ev.target.closest('[data-role="hs-vertex"]');
    if (vertex && ev.button === 0) {
      const stage = vertex.closest('[data-role="hs-stage"]');
      const { q, card } = findQByEl(vertex);
      if (stage && q && q.type === 'hotspot') {
        const zones = getHotspotZones(q);
        const aIdx = getActiveZoneIndex(q);
        if (zones[aIdx] && zones[aIdx].shape === 'polygon') {
          const vIdx = parseInt(vertex.dataset.vidx, 10);
          q._selectedVertexIdx = vIdx;
          syncHotspotOverlay(card, q, true, false);
          hsVertexDrag = { stage, card, q, vIdx, moved: false };
          try { vertex.setPointerCapture(ev.pointerId); } catch (_) {}
          ev.preventDefault();
          ev.stopPropagation();
          return;
        }
      }
    }

    const stage = ev.target.closest('[data-role="hs-stage"]');
    if (!stage || ev.button !== 0) return;
    const { q, card } = findQByEl(stage);
    if (!q || q.type !== 'hotspot') return;
    const zones = getHotspotZones(q);
    const aIdx = getActiveZoneIndex(q);
    if (!zones[aIdx] || zones[aIdx].shape !== 'rect') return;
    const rect = getStageRect(stage);
    const startX = clampNum(((ev.clientX - rect.left) / rect.width) * 100, 0, 0, 100);
    const startY = clampNum(((ev.clientY - rect.top) / rect.height) * 100, 0, 0, 100);
    hsDragState = { stage, card, q, startX, startY, moved: false };
    try { stage.setPointerCapture(ev.pointerId); } catch (_) {}
    ev.preventDefault();
  });

  listEl.addEventListener('pointermove', (ev) => {
    if (hsVertexDrag) {
      const { stage, card, q, vIdx } = hsVertexDrag;
      const rect = getStageRect(stage);
      const x = Math.round(clampNum(((ev.clientX - rect.left) / rect.width) * 100, 0, 0, 100) * 10) / 10;
      const y = Math.round(clampNum(((ev.clientY - rect.top) / rect.height) * 100, 0, 0, 100) * 10) / 10;
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      if (zones[aIdx] && Array.isArray(zones[aIdx].points) && zones[aIdx].points[vIdx]) {
        hsVertexDrag.moved = true;
        zones[aIdx].points[vIdx] = { x, y };
        writeHotspotZones(q, zones, aIdx);
        syncHotspotOverlay(card, q);
      }
      return;
    }

    if (!hsDragState) return;
    const { stage, card, q, startX, startY } = hsDragState;
    const rect = getStageRect(stage);
    const curX = clampNum(((ev.clientX - rect.left) / rect.width) * 100, 0, 0, 100);
    const curY = clampNum(((ev.clientY - rect.top) / rect.height) * 100, 0, 0, 100);
    const w = Math.abs(curX - startX);
    const h = Math.abs(curY - startY);
    if (w >= 1.5 || h >= 1.5) {
      hsDragState.moved = true;
      const x = Math.min(startX, curX);
      const y = Math.min(startY, curY);
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      zones[aIdx] = {
        shape: 'rect',
        x: Math.round(x * 10) / 10,
        y: Math.round(y * 10) / 10,
        width: Math.max(1, Math.round(w * 10) / 10),
        height: Math.max(1, Math.round(h * 10) / 10),
      };
      writeHotspotZones(q, zones, aIdx);
      syncHotspotOverlay(card, q);
    }
  });

  listEl.addEventListener('pointerup', (ev) => {
    if (hsVertexDrag) {
      if (hsVertexDrag.moved) markDirty();
      hsVertexDrag = null;
      saveDraft();
      return;
    }
    if (!hsDragState) return;
    const { stage, card, q, startX, startY, moved } = hsDragState;
    try { stage.releasePointerCapture(ev.pointerId); } catch (_) {}
    if (!moved) {
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      const curZ = zones[aIdx] || {};
      const w = clampNum(curZ.width, 25, 1, 100);
      const h = clampNum(curZ.height, 30, 1, 100);
      const x = Math.max(0, Math.min(100 - w, startX - w / 2));
      const y = Math.max(0, Math.min(100 - h, startY - h / 2));
      zones[aIdx] = {
        shape: 'rect',
        x: Math.round(x * 10) / 10,
        y: Math.round(y * 10) / 10,
        width: Math.round(w * 10) / 10,
        height: Math.round(h * 10) / 10,
      };
      writeHotspotZones(q, zones, aIdx);
      syncHotspotOverlay(card, q);
    }
    markDirty();
    hsDragState = null;
    saveDraft();
  });

  listEl.addEventListener('dblclick', (ev) => {
    const vertex = ev.target.closest('[data-role="hs-vertex"]');
    if (!vertex) return;
    const { q, card } = findQByEl(vertex);
    if (!q || q.type !== 'hotspot') return;
    const zones = getHotspotZones(q);
    const aIdx = getActiveZoneIndex(q);
    if (!zones[aIdx] || zones[aIdx].shape !== 'polygon') return;
    const vIdx = parseInt(vertex.dataset.vidx, 10);
    if (Array.isArray(zones[aIdx].points) && zones[aIdx].points[vIdx]) {
      zones[aIdx].points.splice(vIdx, 1);
      q._selectedVertexIdx = zones[aIdx].points.length > 0 ? Math.min(vIdx, zones[aIdx].points.length - 1) : -1;
      writeHotspotZones(q, zones, aIdx);
      syncHotspotOverlay(card, q, true, true);
      markDirty();
      saveDraft();
    }
    ev.preventDefault();
  });

  listEl.addEventListener('contextmenu', (ev) => {
    const vertex = ev.target.closest('[data-role="hs-vertex"]');
    if (!vertex) return;
    const { q, card } = findQByEl(vertex);
    if (!q || q.type !== 'hotspot') return;
    const zones = getHotspotZones(q);
    const aIdx = getActiveZoneIndex(q);
    if (!zones[aIdx] || zones[aIdx].shape !== 'polygon') return;
    ev.preventDefault();
    const vIdx = parseInt(vertex.dataset.vidx, 10);
    if (Array.isArray(zones[aIdx].points) && zones[aIdx].points[vIdx]) {
      zones[aIdx].points.splice(vIdx, 1);
      q._selectedVertexIdx = zones[aIdx].points.length > 0 ? Math.min(vIdx, zones[aIdx].points.length - 1) : -1;
      writeHotspotZones(q, zones, aIdx);
      syncHotspotOverlay(card, q, true, true);
      markDirty();
      saveDraft();
    }
  });

  listEl.addEventListener('click', (ev) => {
    // Ignore clicks directly on polygon vertex handles
    if (ev.target.closest('[data-role="hs-vertex"]')) {
      return;
    }
    // Hotspot click-on-image (circle & polygon modes; rect mode is handled by pointerdown/move/up)
    const stage = ev.target.closest('[data-role="hs-stage"]');
    if (stage) {
      const { q, card } = findQByEl(stage);
      if (q && q.type === 'hotspot') {
        const zones = getHotspotZones(q);
        const aIdx = getActiveZoneIndex(q);
        const activeZ = zones[aIdx] || { shape: 'circle', x: 50, y: 50, radius: 12 };
        const rect = getStageRect(stage);
        const x = Math.round(clampNum(((ev.clientX - rect.left) / rect.width) * 100, 50, 0, 100) * 10) / 10;
        const y = Math.round(clampNum(((ev.clientY - rect.top) / rect.height) * 100, 50, 0, 100) * 10) / 10;
        if (activeZ.shape === 'polygon') {
          if (!Array.isArray(activeZ.points)) activeZ.points = [];
          if (activeZ.points.length < 100) {
            activeZ.points.push({ x, y });
            q._selectedVertexIdx = activeZ.points.length - 1;
            zones[aIdx] = activeZ;
            writeHotspotZones(q, zones, aIdx);
            syncHotspotOverlay(card, q, true, true);
            markDirty();
            saveDraft();
          }
        } else if (activeZ.shape !== 'rect') {
          activeZ.x = x;
          activeZ.y = y;
          zones[aIdx] = activeZ;
          writeHotspotZones(q, zones, aIdx);
          syncHotspotOverlay(card, q);
          markDirty();
          saveDraft();
        }
      }
      return;
    }

    const btn = ev.target.closest('button[data-action]');
    if (!btn) return;
    const action = btn.dataset.action;
    const { q, idx, card } = findQByEl(btn);
    if (!q) return;

    if (action === 'remove' && questions.length > 1) {
      questions.splice(idx, 1);
      pruneUnreferencedMedia();
      markDirty();
      render();
    } else if (action === 'duplicate') {
      const clone = JSON.parse(JSON.stringify(q));
      clone.uid = nextUid++;
      questions.splice(idx + 1, 0, clone);
      markDirty();
      render();
    } else if (action === 'move-up' && idx > 0) {
      [questions[idx - 1], questions[idx]] = [questions[idx], questions[idx - 1]];
      markDirty();
      render();
    } else if (action === 'move-down' && idx < questions.length - 1) {
      [questions[idx], questions[idx + 1]] = [questions[idx + 1], questions[idx]];
      markDirty();
      render();
    } else if (action === 'add-opt') {
      q.options.push((q.type === 'ordering' ? 'Étape ' : 'Option ') + (q.options.length + 1));
      if (q.type === 'ordering') q.correct = q.options.map((_, i) => i + 1);
      markDirty();
      render();
    } else if (action === 'remove-opt' && q.options.length > 2) {
      const row = btn.closest('[data-opt-idx]');
      const oIdx = parseInt(row.dataset.optIdx, 10);
      q.options.splice(oIdx, 1);
      if (q.type === 'ordering') {
        q.correct = q.options.map((_, i) => i + 1);
      } else {
        q.correct = q.correct.filter((n) => n !== oIdx + 1).map((n) => n > oIdx + 1 ? n - 1 : n);
        if (q.type === 'single' && q.correct.length === 0) q.correct = [1];
      }
      markDirty();
      render();
    } else if (action === 'opt-up' || action === 'opt-down') {
      const row = btn.closest('[data-opt-idx]');
      const oIdx = parseInt(row.dataset.optIdx, 10);
      const swapIdx = action === 'opt-up' ? oIdx - 1 : oIdx + 1;
      if (swapIdx >= 0 && swapIdx < q.options.length) {
        [q.options[oIdx], q.options[swapIdx]] = [q.options[swapIdx], q.options[oIdx]];
        markDirty();
        render();
      }
    } else if (action === 'hs-zone-select') {
      const zIdx = parseInt(btn.dataset.zidx, 10);
      const zones = getHotspotZones(q);
      if (!Number.isNaN(zIdx) && zIdx >= 0 && zIdx < zones.length) {
        q._activeZoneIdx = zIdx;
        q._selectedVertexIdx = -1;
        render();
      }
    } else if (action === 'hs-zone-add') {
      const zones = getHotspotZones(q);
      if (zones.length < 20) {
        const offset = (zones.length * 8) % 50;
        zones.push({ shape: 'circle', x: Math.min(88, 25 + offset), y: Math.min(85, 30 + offset), radius: 10 });
        writeHotspotZones(q, zones, zones.length - 1);
        markDirty();
        render();
      }
    } else if (action === 'hs-zone-remove') {
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      if (zones.length > 1) {
        zones.splice(aIdx, 1);
        writeHotspotZones(q, zones, Math.max(0, aIdx - 1));
        markDirty();
        render();
      }
    } else if (action === 'hs-poly-undo') {
      if (q.type === 'hotspot') {
        const zones = getHotspotZones(q);
        const aIdx = getActiveZoneIndex(q);
        if (zones[aIdx] && zones[aIdx].shape === 'polygon' && Array.isArray(zones[aIdx].points)) {
          zones[aIdx].points.pop();
          q._selectedVertexIdx = zones[aIdx].points.length > 0 ? zones[aIdx].points.length - 1 : -1;
          writeHotspotZones(q, zones, aIdx);
          syncHotspotOverlay(card, q, true, true);
          markDirty();
          saveDraft();
        }
      }
    } else if (action === 'hs-poly-del-selected') {
      if (q.type === 'hotspot') {
        const zones = getHotspotZones(q);
        const aIdx = getActiveZoneIndex(q);
        const pts = zones[aIdx] && Array.isArray(zones[aIdx].points) ? zones[aIdx].points : [];
        const selV = (typeof q._selectedVertexIdx === 'number' && q._selectedVertexIdx >= 0 && q._selectedVertexIdx < pts.length)
          ? q._selectedVertexIdx
          : -1;
        if (selV >= 0) {
          pts.splice(selV, 1);
          q._selectedVertexIdx = pts.length > 0 ? Math.min(selV, pts.length - 1) : -1;
          writeHotspotZones(q, zones, aIdx);
          syncHotspotOverlay(card, q, true, true);
          markDirty();
          saveDraft();
        }
      }
    } else if (action === 'hs-poly-clear') {
      if (q.type === 'hotspot') {
        const zones = getHotspotZones(q);
        const aIdx = getActiveZoneIndex(q);
        if (zones[aIdx] && zones[aIdx].shape === 'polygon') {
          zones[aIdx].points = [];
          q._selectedVertexIdx = -1;
          writeHotspotZones(q, zones, aIdx);
          syncHotspotOverlay(card, q, true, true);
          markDirty();
          saveDraft();
        }
      }
    } else if (action === 'add-text') {
      q.correct.push('');
      markDirty();
      render();
    } else if (action === 'remove-text' && q.correct.length > 1) {
      const row = btn.closest('[data-text-idx]');
      q.correct.splice(parseInt(row.dataset.textIdx, 10), 1);
      markDirty();
      render();
    } else if (action === 'add-pair') {
      const n = q.options.left.length + 1;
      q.options.left.push('Élément ' + n);
      q.options.right.push('Correspondance ' + n);
      q.correct[String(n)] = n;
      markDirty();
      render();
    } else if (action === 'remove-pair' && q.options.left.length > 2) {
      const row = btn.closest('[data-pair-idx]');
      const pIdx = parseInt(row.dataset.pairIdx, 10);
      q.options.left.splice(pIdx, 1);
      q.options.right.splice(pIdx, 1);
      const newCorr = {};
      for (let i = 1; i <= q.options.left.length; i++) newCorr[String(i)] = i;
      q.correct = newCorr;
      markDirty();
      render();
    } else if (action === 'add-blank') {
      q.correct.push(['']);
      markDirty();
      render();
    } else if (action === 'remove-blank' && q.correct.length > 1) {
      const row = btn.closest('[data-blank-idx]');
      q.correct.splice(parseInt(row.dataset.blankIdx, 10), 1);
      markDirty();
      render();
    } else if (action === 'detect-blanks') {
      const matches = [];
      const re = /\[\[([^\]]+)\]\]|\{\{blank\}\}|_{3,}/g;
      let m;
      while ((m = re.exec(q.question)) !== null) {
        if (m[1]) matches.push(m[1].split('|').map((s) => s.trim()).filter(Boolean));
        else matches.push(['']);
      }
      if (matches.length === 0) {
        showError('Aucun marqueur {{blank}}, ___ ou [[mot]] trouvé dans l\'énoncé.');
      } else {
        q.correct = matches;
        clearMessages();
        markDirty();
        render();
      }
    } else if (action === 'remove-image') {
      q.image = '';
      pruneUnreferencedMedia();
      markDirty();
      render();
    } else if (action === 'remove-attachment') {
      q.attachment = '';
      pruneUnreferencedMedia();
      markDirty();
      render();
    }
  });

  listEl.addEventListener('change', (ev) => {
    const target = ev.target;
    const { q, card } = findQByEl(target);
    if (!q) return;
    const role = target.dataset.role;

    if (role === 'q-type') {
      const nextType = target.value;
      if (nextType !== q.type && questionHasCustomContent(q)) {
        if (!window.confirm('Changer le type de question va réinitialiser les options et réponses de cette carte. Continuer ?')) {
          target.value = q.type;
          return;
        }
      }
      applyTypeDefaults(q, nextType);
      markDirty();
      render();
    } else if (role === 'hs-x' || role === 'hs-y' || role === 'hs-width' || role === 'hs-height' || role === 'hs-radius') {
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      const z = zones[aIdx] || { shape: 'circle', x: 50, y: 50, radius: 12 };
      if (z.shape === 'rect') {
        if (role === 'hs-x') z.x = clampNum(target.value, 0, 0, 99);
        if (role === 'hs-y') z.y = clampNum(target.value, 0, 0, 99);
        if (role === 'hs-width') z.width = clampNum(target.value, 20, 1, 100);
        if (role === 'hs-height') z.height = clampNum(target.value, 20, 1, 100);
        z.width = Math.min(z.width, Math.max(1, 100 - z.x));
        z.height = Math.min(z.height, Math.max(1, 100 - z.y));
      } else {
        if (role === 'hs-x') z.x = clampNum(target.value, 50, 0, 100);
        if (role === 'hs-y') z.y = clampNum(target.value, 50, 0, 100);
        if (role === 'hs-radius') {
          const r = clampNum(target.value, 12, 1, 100);
          z.radius = r;
          const slider = card.querySelector('[data-role="hs-radius-slider"]');
          if (slider) slider.value = String(r);
        }
      }
      zones[aIdx] = z;
      writeHotspotZones(q, zones, aIdx);
      syncHotspotOverlay(card, q, false, false);
      markDirty();
      saveDraft();
    } else if (role === 'opt-correct') {
      const num = parseInt(target.dataset.optNum, 10);
      if (q.type === 'single') {
        q.correct = [num];
      } else {
        const s = new Set(Array.isArray(q.correct) ? q.correct : []);
        if (target.checked) s.add(num);
        else s.delete(num);
        q.correct = Array.from(s).sort((a, b) => a - b);
      }
      markDirty();
      saveDraft();
    } else if (role === 'bool-correct') {
      q.correct = [parseInt(target.value, 10) === 2 ? 2 : 1];
      markDirty();
      render();
    } else if (role === 'scoring-mode') {
      q.config = q.config || {};
      q.config.scoring_mode = target.value;
      markDirty();
      saveDraft();
    } else if (role === 'match-map') {
      const pIdx = parseInt(target.closest('[data-pair-idx]').dataset.pairIdx, 10);
      q.correct[String(pIdx + 1)] = parseInt(target.value, 10);
      markDirty();
      saveDraft();
    } else if (role === 'hs-shape') {
      const newShape = target.value === 'rect' ? 'rect' : (target.value === 'polygon' ? 'polygon' : 'circle');
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      const cur = zones[aIdx] || {};
      const getBounds = () => {
        if (cur.shape === 'polygon' && Array.isArray(cur.points) && cur.points.length >= 2) {
          const xs = cur.points.map((p) => p.x);
          const ys = cur.points.map((p) => p.y);
          const x = Math.min(...xs), y = Math.min(...ys);
          return { x, y, w: Math.max(4, Math.max(...xs) - x), h: Math.max(4, Math.max(...ys) - y) };
        }
        if (cur.shape === 'rect') {
          return {
            x: clampNum(cur.x, 35, 0, 99),
            y: clampNum(cur.y, 30, 0, 99),
            w: clampNum(cur.width, 25, 1, 100),
            h: clampNum(cur.height, 30, 1, 100),
          };
        }
        const cx = clampNum(cur.x, 50, 0, 100);
        const cy = clampNum(cur.y, 50, 0, 100);
        const r = clampNum(cur.radius, 12, 1, 50);
        const w = Math.min(100, Math.max(4, r * 2));
        const h = Math.min(100, Math.max(4, r * 2.4));
        return {
          x: Math.max(0, Math.min(100 - w, cx - w / 2)),
          y: Math.max(0, Math.min(100 - h, cy - h / 2)),
          w,
          h,
        };
      };
      const b = getBounds();
      if (newShape === 'polygon' && cur.shape !== 'polygon') {
        const x1 = Math.round(b.x * 10) / 10;
        const y1 = Math.round(b.y * 10) / 10;
        const x2 = Math.round(Math.min(100, b.x + b.w) * 10) / 10;
        const y2 = Math.round(Math.min(100, b.y + b.h) * 10) / 10;
        zones[aIdx] = {
          shape: 'polygon',
          points: [
            { x: x1, y: y1 },
            { x: x2, y: y1 },
            { x: x2, y: y2 },
            { x: x1, y: y2 },
          ],
        };
      } else if (newShape === 'rect' && cur.shape !== 'rect') {
        const w = Math.round(Math.min(100, b.w) * 10) / 10;
        const h = Math.round(Math.min(100, b.h) * 10) / 10;
        const x = Math.round(Math.max(0, Math.min(100 - w, b.x)) * 10) / 10;
        const y = Math.round(Math.max(0, Math.min(100 - h, b.y)) * 10) / 10;
        zones[aIdx] = { shape: 'rect', x, y, width: w, height: h };
      } else if (newShape === 'circle' && cur.shape !== 'circle') {
        const cx = Math.round((b.x + b.w / 2) * 10) / 10;
        const cy = Math.round((b.y + b.h / 2) * 10) / 10;
        const r = clampNum(Math.round((Math.min(b.w, b.h) / 2) * 10) / 10, 12, 2, 50);
        zones[aIdx] = { shape: 'circle', x: cx, y: cy, radius: r };
      }
      writeHotspotZones(q, zones, aIdx);
      render();
    } else if (role === 'num-tol-type') {
      q.correct.tolerance_type = target.value;
      q.config.tolerance_type = target.value;
      saveDraft();
    } else if (role === 'q-image-file' && target.files && target.files[0]) {
      const file = target.files[0];
      const ext = file.name.split('.').pop().toLowerCase();
      if (!ALLOWED_IMG_EXT.includes(ext)) {
        showError('Format d\'image non supporté (attendu : jpg, jpeg, png, gif, webp).');
        target.value = '';
        return;
      }
      const key = file.name.toLowerCase();
      imageFiles.set(key, file);
      if (objectUrls.has(key)) URL.revokeObjectURL(objectUrls.get(key));
      objectUrls.set(key, URL.createObjectURL(file));
      if (file.size <= 1500000) {
        const reader = new FileReader();
        reader.onload = () => {
          if (typeof reader.result === 'string') {
            inlineImages[file.name] = reader.result;
            saveDraft();
          }
        };
        reader.readAsDataURL(file);
      }
      q.image = file.name;
      markDirty();
      clearMessages();
      render();
    } else if (role === 'q-allow-focus') {
      q.allow_focus_loss = Boolean(target.checked);
      markDirty();
      render();
    } else if (role === 'q-attachment-file' && target.files && target.files[0]) {
      const file = target.files[0];
      const ext = (file.name.split('.').pop() || '').toLowerCase();
      if (!ALLOWED_FILE_EXT.includes(ext)) {
        showError('Format de fichier non autorisé (« .' + ext + ' »).');
        target.value = '';
        return;
      }
      if (file.size > 10 * 1024 * 1024) {
        showError('Le fichier « ' + file.name + ' » dépasse la taille maximale autorisée (10 Mo).');
        target.value = '';
        return;
      }
      attachmentFiles.set(file.name.toLowerCase(), file);
      if (file.size <= 1500000) {
        const reader = new FileReader();
        reader.onload = () => {
          if (typeof reader.result === 'string') {
            inlineFiles[file.name] = reader.result;
            saveDraft();
          }
        };
        reader.readAsDataURL(file);
      }
      q.attachment = file.name;
      // Confort formateur : si on joint un fichier (ex. Excel), autoriser la sortie d'écran par défaut
      if (!q.allow_focus_loss) {
        q.allow_focus_loss = true;
      }
      markDirty();
      clearMessages();
      render();
    }
  });

  listEl.addEventListener('input', (ev) => {
    const target = ev.target;
    const { q, card } = findQByEl(target);
    if (!q) return;
    const role = target.dataset.role;

    if (role === 'q-prompt') q.question = target.value;
    else if (role === 'q-points') { q.points = target.value; updateStats(); }
    else if (role === 'q-time') { q.time_limit = target.value; updateStats(); }
    else if (role === 'q-explanation') q.explanation = target.value;
    else if (role === 'q-image-name') q.image = target.value.trim();
    else if (role === 'q-attachment-name') q.attachment = target.value.trim();
    else if (role === 'opt-text') {
      const oIdx = parseInt(target.closest('[data-opt-idx]').dataset.optIdx, 10);
      q.options[oIdx] = target.value;
    } else if (role === 'text-correct') {
      const tIdx = parseInt(target.closest('[data-text-idx]').dataset.textIdx, 10);
      q.correct[tIdx] = target.value;
    } else if (role === 'num-value') { q.correct.value = target.value; q.config.value = target.value; }
    else if (role === 'num-unit') { q.correct.unit = target.value; q.config.unit = target.value; }
    else if (role === 'num-tol') { q.correct.tolerance = target.value; q.config.tolerance = target.value; }
    else if (role === 'num-min') { q.correct.min = target.value; q.config.min = target.value; }
    else if (role === 'num-max') { q.correct.max = target.value; q.config.max = target.value; }
    else if (role === 'match-left') {
      const pIdx = parseInt(target.closest('[data-pair-idx]').dataset.pairIdx, 10);
      q.options.left[pIdx] = target.value;
    } else if (role === 'match-right') {
      const pIdx = parseInt(target.closest('[data-pair-idx]').dataset.pairIdx, 10);
      q.options.right[pIdx] = target.value;
      // Mettre à jour les labels des selects correspondants
      card.querySelectorAll('[data-role="match-map"]').forEach((sel) => {
        if (sel.options[pIdx]) sel.options[pIdx].textContent = target.value || ('Droite ' + (pIdx + 1));
      });
    } else if (role === 'blank-variants') {
      const bIdx = parseInt(target.closest('[data-blank-idx]').dataset.blankIdx, 10);
      q.correct[bIdx] = target.value.split('|').map((s) => s.trim());
    } else if (role === 'open-rubric') {
      q.correct.rubric = target.value;
      q.config.rubric = target.value;
    } else if (role === 'open-max-chars') {
      q.config.max_chars = parseInt(target.value, 10) || 2000;
    } else if (role === 'hs-x' || role === 'hs-y' || role === 'hs-width' || role === 'hs-height' || role === 'hs-radius' || role === 'hs-radius-slider') {
      const zones = getHotspotZones(q);
      const aIdx = getActiveZoneIndex(q);
      const z = zones[aIdx] || { shape: 'circle', x: 50, y: 50, radius: 12 };
      const parsed = parseFloat(String(target.value ?? '').replace(',', '.'));
      if (!Number.isNaN(parsed)) {
        if (z.shape === 'rect') {
          if (role === 'hs-x') z.x = clampNum(parsed, 0, 0, 99);
          if (role === 'hs-y') z.y = clampNum(parsed, 0, 0, 99);
          if (role === 'hs-width') z.width = clampNum(parsed, 20, 1, 100);
          if (role === 'hs-height') z.height = clampNum(parsed, 20, 1, 100);
          z.width = Math.min(z.width, Math.max(1, 100 - z.x));
          z.height = Math.min(z.height, Math.max(1, 100 - z.y));
        } else {
          if (role === 'hs-x') z.x = clampNum(parsed, 50, 0, 100);
          if (role === 'hs-y') z.y = clampNum(parsed, 50, 0, 100);
          if (role === 'hs-radius' || role === 'hs-radius-slider') {
            const r = clampNum(parsed, 12, 1, 100);
            z.radius = r;
            const other = card.querySelector(role === 'hs-radius' ? '[data-role="hs-radius-slider"]' : '[data-role="hs-radius"]');
            if (other) other.value = String(r);
          }
        }
        zones[aIdx] = z;
        writeHotspotZones(q, zones, aIdx);
        syncHotspotOverlay(card, q, role !== 'hs-radius-slider', false);
      }
    }
    markDirty();
    saveDraft();
  });

  function buildPayloadFormData(action) {
    const fd = new FormData();
    fd.append('csrf_token', window.EDITOR_CSRF);
    fd.append('action', action);
    if (questionnaireId !== null) fd.append('questionnaire_id', String(questionnaireId));
    fd.append('quiz_title', titleEl.value.trim());
    fd.append('quiz_description', descEl.value.trim());
    fd.append('quiz_folder', folderEl.value.trim());
    fd.append('quiz_tags', tagsEl.value.trim());
    fd.append('quiz_status', statusEl.value);
    fd.append('global_time_limit_min', globalMinEl.value.trim());
    fd.append('pass_threshold_pct', passPctEl.value.trim() || '50');

    const cleanQuestions = questions.map(({ uid, _activeZoneIdx, ...rest }) => rest);
    fd.append('questions_json', JSON.stringify(cleanQuestions));

    if (Object.keys(inlineImages).length > 0) {
      fd.append('inline_images_json', JSON.stringify(inlineImages));
    }
    for (const file of imageFiles.values()) {
      fd.append('images[]', file, file.name);
    }
    if (Object.keys(inlineFiles).length > 0) {
      fd.append('inline_files_json', JSON.stringify(inlineFiles));
    }
    for (const file of attachmentFiles.values()) {
      fd.append('attachments[]', file, file.name);
    }
    return fd;
  }

  async function saveToLibrary() {
    clearMessages();
    if (!titleEl.value.trim()) {
      showError('Veuillez saisir un titre pour le questionnaire avant de l\'enregistrer.');
      titleEl.focus();
      return;
    }
    try {
      const fd = buildPayloadFormData('save_library');
      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const parsed = await parseJsonResponse(res);
      if (!parsed.ok || !parsed.data || !parsed.data.ok) {
        throw new Error((parsed.data && parsed.data.error) || 'Erreur lors de l\'enregistrement (HTTP ' + parsed.status + ').');
      }
      const data = parsed.data;
      questionnaireId = data.questionnaire_id;
      if (data.server_images) serverImages = data.server_images;
      if (data.renamed_images && typeof data.renamed_images === 'object') {
        questions.forEach((q) => {
          if (q.image) {
            const mapped = data.renamed_images[q.image.toLowerCase()];
            if (mapped) q.image = mapped;
          }
        });
      }
      if (data.server_files) serverFiles = data.server_files;
      inlineImages = {};
      inlineFiles = {};
      imageFiles.clear();
      attachmentFiles.clear();
      revokeAllObjectUrls();
      setDirty(false);
      render();
      try { localStorage.removeItem(DRAFT_KEY); } catch (_) {}
      const newUrl = '/trainer/editor.php?questionnaire=' + encodeURIComponent(String(questionnaireId));
      window.history.replaceState({}, '', newUrl);
      updateStats();
      showInfo(
        `<strong>${escapeHtml(data.message)}</strong> ` +
        `<a href="/trainer/library.php" style="font-weight:700; margin-left:8px;">Voir la bibliothèque</a> &bull; ` +
        `<a href="${escapeHtml(data.session_url)}" style="font-weight:700;">Lancer une session</a>`,
        true
      );
    } catch (err) {
      showError(err.message);
    }
  }

  async function downloadExport(action, defaultName) {
    clearMessages();
    try {
      const fd = buildPayloadFormData(action);
      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const ct = res.headers.get('Content-Type') || '';
      if (!res.ok || ct.includes('application/json') && action !== 'export_json') {
        const errData = await res.json().catch(() => ({}));
        throw new Error(errData.error || 'Erreur lors de l\'export.');
      }
      if (!res.ok && action === 'export_json') {
        const errData = await res.json().catch(() => ({}));
        throw new Error(errData.error || 'Erreur lors de l\'export JSON.');
      }
      const blob = await res.blob();
      const cd = res.headers.get('Content-Disposition') || '';
      const match = cd.match(/filename="([^"]+)"/);
      const fname = match ? match[1] : defaultName;
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = fname;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      showInfo('Téléchargement prêt : ' + fname);
    } catch (err) {
      showError(err.message);
    }
  }

  async function createDirectSession() {
    clearMessages();
    const t = titleEl.value.trim();
    if (!t) {
      showError('Veuillez saisir un titre pour le questionnaire / la session.');
      titleEl.focus();
      return;
    }
    try {
      const fd = buildPayloadFormData('create_session');
      fd.append('title', t);
      fd.append('code', document.getElementById('sess-code').value.trim());
      fd.append('target_scale', document.getElementById('sess-scale').value.trim());
      fd.append('penalty_mode', document.getElementById('sess-penalty').value);
      fd.append('feedback_mode', document.getElementById('sess-feedback').value);
      fd.append('grace_ms', String(window.EDITOR_DEFAULT_GRACE_MS || 1000));
      fd.append('question_draw_count', document.getElementById('sess-draw').value.trim());
      if (document.getElementById('sess-shuffle-q').checked) fd.append('shuffle_questions', '1');
      if (document.getElementById('sess-shuffle-o').checked) fd.append('shuffle_options', '1');

      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const parsed = await parseJsonResponse(res);
      if (!parsed.ok || !parsed.data || !parsed.data.ok) {
        throw new Error((parsed.data && parsed.data.error) || 'Impossible de créer la session (HTTP ' + parsed.status + ').');
      }
      isNavigatingAfterSave = true;
      setDirty(false);
      window.location.href = parsed.data.redirect;
    } catch (err) {
      showError(err.message);
    }
  }

  document.getElementById('btn-save-library').addEventListener('click', saveToLibrary);
  document.getElementById('btn-save-library-top').addEventListener('click', saveToLibrary);
  document.getElementById('btn-download-csv').addEventListener('click', () => downloadExport('export_csv', 'questions.csv'));
  document.getElementById('btn-download-json').addEventListener('click', () => downloadExport('export_json', 'questions.json'));
  document.getElementById('btn-download-zip').addEventListener('click', () => downloadExport('export_zip', 'kit.zip'));
  document.getElementById('btn-create-session').addEventListener('click', createDirectSession);

  function addQuestion() {
    questions.push(createEmptyQuestion('single'));
    markDirty();
    render();
    const last = listEl.lastElementChild;
    if (last) last.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  document.getElementById('btn-add-question').addEventListener('click', addQuestion);
  document.getElementById('btn-add-question-top').addEventListener('click', addQuestion);

  document.getElementById('btn-reset-editor').addEventListener('click', () => {
    if (!confirm('Réinitialiser l\'éditeur et repartir d\'un questionnaire vierge ?')) return;
    questionnaireId = null;
    titleEl.value = '';
    descEl.value = '';
    folderEl.value = '';
    tagsEl.value = '';
    statusEl.value = 'active';
    globalMinEl.value = '';
    passPctEl.value = '50';
    inlineImages = {};
    serverImages = {};
    inlineFiles = {};
    serverFiles = {};
    imageFiles.clear();
    attachmentFiles.clear();
    revokeAllObjectUrls();
    setDirty(false);
    questions = [createEmptyQuestion('single')];
    try { localStorage.removeItem(DRAFT_KEY); } catch (_) {}
    window.history.replaceState({}, '', '/trainer/editor.php');
    clearMessages();
    render();
  });

  document.getElementById('load-existing-file').addEventListener('change', async (ev) => {
    const file = ev.target.files && ev.target.files[0];
    if (!file) return;
    clearMessages();
    try {
      const fd = new FormData();
      fd.append('csrf_token', window.EDITOR_CSRF);
      fd.append('action', 'parse_existing');
      fd.append('source_file', file);
      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const parsed = await parseJsonResponse(res);
      if (!parsed.ok || !parsed.data || !parsed.data.ok) {
        throw new Error((parsed.data && parsed.data.error) || 'Fichier invalide (HTTP ' + parsed.status + ').');
      }
      const data = parsed.data;
      imageFiles.clear();
      attachmentFiles.clear();
      revokeAllObjectUrls();
      serverImages = {};
      serverFiles = {};
      questions = (data.questions || []).map(normalizeQuestionShape);
      if (questions.length === 0) questions = [createEmptyQuestion('single')];
      inlineImages = data.images || {};
      inlineFiles = data.attachments || {};
      if (data.title) titleEl.value = data.title;
      if (data.description) descEl.value = data.description;
      if (data.pass_threshold_pct != null) passPctEl.value = String(data.pass_threshold_pct);
      if (data.global_time_limit_sec) globalMinEl.value = String(Math.round((data.global_time_limit_sec / 60) * 100) / 100);
      markDirty();
      render();
      showInfo(questions.length + ' question(s) chargée(s) depuis « ' + file.name + ' » — pensez à cliquer sur « Enregistrer en bibliothèque » pour sauvegarder ce brouillon.');
    } catch (err) {
      showError(err.message);
    } finally {
      ev.target.value = '';
    }
  });

  [titleEl, descEl, folderEl, tagsEl, statusEl, globalMinEl, passPctEl].forEach((el) => {
    el.addEventListener('input', () => { updateStats(); markDirty(); saveDraft(); });
    el.addEventListener('change', () => { updateStats(); markDirty(); saveDraft(); });
  });

  // Initialisation
  if (window.EDITOR_INITIAL) {
    const init = window.EDITOR_INITIAL;
    questionnaireId = init.questionnaire_id || null;
    titleEl.value = init.title || '';
    descEl.value = init.description || '';
    folderEl.value = init.folder || '';
    tagsEl.value = init.tags || '';
    statusEl.value = init.status || 'active';
    globalMinEl.value = init.global_time_limit_min || '';
    passPctEl.value = String(init.pass_threshold_pct ?? 50);
    serverImages = init.server_images || {};
    serverFiles = init.server_files || {};
    questions = (init.questions || []).map(normalizeQuestionShape);
    if (questions.length === 0) questions = [createEmptyQuestion('single')];
  } else if (!loadDraft()) {
    questions = [createEmptyQuestion('single')];
  }

  render();
})();
