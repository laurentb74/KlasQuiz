# KlasQuiz

Plateforme web d'évaluations et de **Quiz en direct** auto-hébergée (**Docker : Nginx + PHP 8.3-FPM Alpine + SQLite**), pensée pour une utilisation fluide **sur ordinateur (PC / salle informatique), tablette ou smartphone** (accès par lien, code session ou QR code à la discrétion du formateur).

Conçue pour les enseignants, formateurs, lycées, CFA et organismes de formation :
- **10 formats de questions** (QCU, QCM, Vrai/Faux, Texte, Numérique, Classement, Appariement, Texte à trous, Ouverte, Hotspot cercle / rectangle / polygone / multi-zones OU) + **fichiers joints téléchargeables** (Excel, PDF…).
- **Deux modes** : **Évaluation notée** (`EVAL-`, suivi temps réel, correction auto/manuelle, reprise manuelle, détection neutre des sorties d'écran façon PIX) et **Quiz en direct — Entraînement** (`LIVE-`, synchronisé au tableau façon Kahoot / Wooclap, sans note officielle).
- **Inclusive & accessible** : **aménagement 1/3 temps** activable en direct par élève côté formateur (adaptation immédiate du chronomètre) et **mode OpenDyslexic** (police auto-hébergée SIL OFL) activable à tout moment au choix de l'élève.
- **Prête pour un établissement** : **multi-formateurs strictement isolés**, bibliothèque privée, **logo d'établissement personnalisable**, exports groupés (CSV Excel, PDF unique, Pack ZIP autonome hors ligne), **conversion automatique des images en WebP**, **sauvegarde & restauration sécurisées avec chiffrement optionnel AES-256**, et **génération de questionnaires par IA** (Agent Skills standards compatibles Antigravity, Claude Code, Codex, Cursor, Gemini, ChatGPT…).

100 % autonome (aucun CDN externe), conforme RGPD (purge en 1 clic) et compatible reverse proxy HTTPS.

---

## Architecture du projet

```text
.
├── config.example.yml           # Modèle YAML versionné (app, admin, inscription)
├── config.local.yml             # Secrets locaux (admin password, invite code) — IGNORÉ par Git
├── docker-compose.yml                  # Stack production nginx + php (mounts :ro, healthchecks, log rotation, bind ${APP_BIND_IP:-127.0.0.1}:${APP_PORT:-7777}:80)
├── docker-compose.override.example.yml # Modèle de surcharge locale versionné
├── docker-compose.override.yml         # Override local (monte config.local.yml:ro) — IGNORÉ par Git
├── Dockerfile                          # PHP 8.3-FPM Alpine (25 workers, max_execution_time=120, perms 770/660) + pdo_sqlite, intl, zip, gd (WebP), opcache
├── .gitignore                          # Ignore config.local.yml, docker-compose.override.yml, .env, data/*, *.sqlite*
├── .agents/skills/
│   ├── klasquiz-create-zip/         # Agent Skill (standard ouvert + script Python) : génère un pack .zip All-in-One
│   └── klasquiz-create-json/        # Agent Skill sans script (Gemini Web, ChatGPT, Claude…) : génère questions.json V2
├── kit-exemple-questionnaire/          # Kits de test prêts à importer (kit_test_v2_complet.zip, exemple_anatomie_coeur_poumon.zip, exemples CSV/JSON)
├── tests/                              # Suite de 27 tests CLI PHP sans dépendance (php tests/run.php)
├── .github/workflows/ci.yml            # CI GitHub Actions (php -l, tests PHP, validation skill Python)
├── LICENSE                             # Licence PolyForm Noncommercial 1.0.0
├── nginx/default.conf           # Nginx (root public/, client_max_body_size 1M par défaut / 136M ciblé, en-têtes complets sur /assets/)
├── data/                        # Volume persistant SQLite (eval.sqlite), imports, images, fichiers joints et logo (branding/)
├── src/                         # Logique métier hors webroot (jamais exposée via HTTP)
│   ├── config.php               # Parseur YAML autonome (config.local.yml -> env -> défauts, allow_registration=false par défaut)
│   ├── bootstrap.php            # Configuration, helpers URL reverse proxy (X-Forwarded-* durcis), logo établissement, protection XSS e()
│   ├── db.php                   # Connexion SQLite (WAL) et schéma complet (rate_limits, session_version, extra_time_pct)
│   ├── auth.php                 # Auth multi-formateurs, CSRF, rate_limits SQLite, session_version, invite_code >= 8 car., isolation trainer_id
│   ├── normalize.php            # Normalisation Unicode + parseurs CSV/JSON des 10 formats
│   ├── grading.php              # Sorties d'écran par question, notation avancée (partial/negative/manuelle), échéance serveur + 1/3 temps, feedback élève
│   ├── zip_package.php          # Export/import CSV/JSON/ZIP All-in-One (images + fichiers joints) et création de session
│   ├── library.php              # CRUD bibliothèque privée, dossiers, statuts, duplication, export ZIP
│   ├── live_quiz.php            # Moteur Quiz en direct (Entraînement) synchronisé (10 formats, zéro fuite avant révélation)
│   ├── report_render.php        # Rendu partagé des copies individuelles (badge Aménagement), livret PDF (?all=1) et synthèse ZIP
│   ├── guides_data.php          # Base de connaissances (10 formats, formes Hotspot, guides de page, concepts, FAQ)
│   ├── image_optimizer.php      # Conversion automatique des images en WebP (max 1600 px, alpha, GIF animés préservés, ignore les sessions actives)
│   └── backup.php               # Sauvegarde intégrale (VACUUM INTO + médias + SHA-256 + chiffrement AES-256 optionnel) et restauration web atomique
├── scripts/
│   ├── backup_etablissement.sh  # Sauvegarde CLI / cron (--with-config, --encrypt AES-256, PRAGMA integrity_check, RESTAURATION.txt)
│   └── restore_backup.sh        # Restauration CLI vérifiée (--yes, déchiffrement AES-256, staging SHA-256, recharge override)
└── public/                      # Webroot Nginx
    ├── index.php                # Accueil élève (routage auto Évaluation / Quiz en direct, bouton OpenDyslexic) et lien espace formateur
    ├── exam.php                 # Parcours élève mobile-first (10 widgets, bandeau sortie d'écran, fichiers joints, chronos, OpenDyslexic)
    ├── live.php                 # Parcours élève synchronisé pour Quiz en direct (Entraînement, 10 formats, OpenDyslexic)
    ├── image.php                # Service sécurisé des images (session publique & bibliothèque privée)
    ├── download.php             # Téléchargement sécurisé des fichiers joints (Excel, PDF, CSV, ZIP…)
    ├── logo.php                 # Service public sécurisé du logo d'établissement personnalisé
    ├── api/
    │   ├── heartbeat.php        # Progression élève en temps réel (current_question, answered_count) et synchro 1/3 temps (extra_time_pct)
    │   ├── log_event.php        # Journalisation des sorties d'écran (pertes/retours de focus, plafonnée)
    │   ├── submit_exam.php      # Correction serveur (contrôle échéance + 1/3 temps) + retour selon feedback_mode
    │   ├── live_join.php        # Connexion pseudo au Quiz en direct (rate-limit + plafond participants)
    │   ├── live_poll.php        # État synchronisé élève du Quiz en direct
    │   └── live_answer.php      # Envoi de réponse en direct (sans révéler la correction avant reveal)
    ├── trainer/
    │   ├── _nav.php             # Barre de navigation commune, infobulles riches et modale ? Aide
    │   ├── login.php            # Connexion username + mot de passe
    │   ├── register.php         # Auto-inscription via code d'invitation (min. 8 car., rate-limitée)
    │   ├── logout.php           # Déconnexion sécurisée (POST + CSRF, destruction complète session + cookie)
    │   ├── admin.php            # Panneau admin : comptes, invitations, logo, sauvegarde / restauration + AES-256, optimisation WebP
    │   ├── library.php          # Bibliothèque privée (actifs / en veille / archivés, dossiers, tags, import/export, Quiz en direct)
    │   ├── editor.php           # Éditeur visuel des 10 formats (Hotspot cercle / rectangle / polygone / multi-zones OU)
    │   ├── import.php           # Lancement session (Évaluation ou Quiz en direct), QR code plein écran, live dashboard + case 1/3 temps
    │   ├── live.php             # Écran Projecteur & Pilotage au tableau pour Quiz en direct
    │   ├── grade.php            # Correction des questions ouvertes (step 0.01, vide = En attente) + reprise manuelle + revue visuelle Hotspot
    │   ├── export.php           # Export bilan Excel CSV UTF-8 BOM (;) enrichi (colonne Aménagement, anti-injection formules renforcée)
    │   ├── report.php           # Fiche corrigée individuelle (badge Aménagement), toutes les copies (?all=1) & synthèse de classe PDF
    │   ├── report_zip.php       # Pack ZIP autonome (1 HTML par élève + synthèse de classe)
    │   ├── guide.php            # Guide général complet recherchable + fiches par page + 10 formats
    │   └── api/
    │       ├── live_status.php       # Endpoint JSON du tableau de bord temps réel (4 s)
    │       ├── toggle_extra_time.php # Activation/désactivation en direct de l'aménagement 1/3 temps par élève
    │       ├── live_quiz_state.php   # État temps réel du projecteur Quiz en direct
    │       └── live_quiz_control.php # Commandes de pilotage (start, reveal, next, add_time, toggle_votes, kick, finish, restart)
    └── assets/
        ├── accessibility.js     # Bascule mode OpenDyslexic (mémorisation localStorage, 100 % hors ligne)
        ├── fonts/
        │   ├── OpenDyslexic-Regular.woff2 # Police OpenDyslexic Regular auto-hébergée (SIL OFL 1.1)
        │   ├── OpenDyslexic-Bold.woff2    # Police OpenDyslexic Bold auto-hébergée (SIL OFL 1.1)
        │   └── OFL-OpenDyslexic.txt       # Licence officielle SIL OFL 1.1
        ├── editor.js            # Logique interactive de l'éditeur (10 formats + hotspot)
        ├── exam.js              # Widgets élève, heartbeat (6 s), chronos (+ 1/3 temps), suivi sortie d'écran, brouillon local
        ├── live_student.js      # Client élève synchronisé du Quiz en direct (10 formats)
        ├── live_projector.js    # Contrôleur projecteur formateur (agrégations, QR plein écran, raccourcis clavier)
        ├── qrcode.min.js        # Générateur QR code local autonome sans CDN
        └── style.css            # Design responsive mobile-first + mode OpenDyslexic + règles d'impression A4 PDF
```

---

## Installation rapide & configuration hors Git

Les secrets ne sont **jamais** commités sur GitHub. Le dépôt fournit uniquement des fichiers modèles (`*.example.*`) :

| Versionnés sur GitHub (modèles) | Locaux uniquement (`.gitignore`) |
|---------------------------------|----------------------------------|
| `config.example.yml` *(contient `ChangeMe-...`)* | `config.local.yml` *(vos vrais secrets)* |
| `docker-compose.override.example.yml` | `docker-compose.override.yml` *(surcharge locale)* |
| `.env.example` | `.env` *(optionnel)* |

### 1. Copier les modèles locaux
```bash
cp config.example.yml config.local.yml
cp docker-compose.override.example.yml docker-compose.override.yml
nano config.local.yml   # CHANGEZ IMPÉRATIVEMENT admin.password et registration.invite_code
```

> **Alerte intégrée :** si un compte administrateur actif utilise encore le mot de passe d'exemple (`ChangeMe-Admin-2026!`), un **bandeau rouge de sécurité** s'affiche en permanence dans l'espace formateur tant qu'il n'a pas été modifié dans **Admin → Changer mon mot de passe**.

Contenu de `config.example.yml` :
```yaml
app:
  public_url: ""
  timezone: "Europe/Paris"
  cheat_grace_ms: 1000

admin:
  username: "admin"
  display_name: "Administrateur"
  password: "ChangeMe-Admin-2026!"

registration:
  invite_code: "ChangeMe-Invite-2026"
  allow_registration: true
```

> **Repli variables d'environnement (Portainer / CI) :** si `config.local.yml` est absent, `src/config.php` lit automatiquement `APP_PUBLIC_URL`, `TZ`, `CHEAT_GRACE_MS`, `ADMIN_USERNAME`, `ADMIN_DISPLAY_NAME`, `ADMIN_PASSWORD` (ou `TRAINER_PASSWORD` legacy), `TRAINER_INVITE_CODE` et `ALLOW_REGISTRATION`.

### 2. Démarrer et tester localement
```bash
docker compose up -d --build
```
Par défaut, l'application écoute sur **`http://localhost:7777`** (`${APP_BIND_IP:-127.0.0.1}:${APP_PORT:-7777}:80`).
- Accueil élève : `http://localhost:7777/`
- Connexion formateur / admin : `http://localhost:7777/trainer/login.php`
- Inscription formateur (code d'invitation) : `http://localhost:7777/trainer/register.php`

### 3. Déploiement derrière un reverse proxy HTTPS
Transmettez `X-Forwarded-Proto` et `X-Forwarded-Host` afin que les QR codes génèrent automatiquement des liens `https://` :
```nginx
location / {
    proxy_pass http://127.0.0.1:7777;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host $host;
}
```

---

## Espace multi-formateurs & Bibliothèque privée

- **Comptes isolés (`role = admin | trainer`)** : au premier démarrage (si aucun admin n'existe), le compte admin est initialisé depuis `config.local.yml`/env. Les mots de passe sont hachés avec `password_hash()` (max 128 octets) et tout changement/réinitialisation incrémente `session_version`, déconnectant automatiquement les autres sessions actives.
- **Inscription sur code d'invitation (`register.php`)** : contrôlée en base (`app_settings.allow_registration`, **désactivée par défaut** si ni `config.local.yml` ni `ALLOW_REGISTRATION` ne sont définis) et `app_settings.invite_code` (**8 caractères minimum** lorsque l'inscription est ouverte). Protégée par limitation de débit SQLite (`rate_limits`).
- **Administration (`admin.php`)** : réservée à l'administrateur (rotation du code d'invitation, ouverture/fermeture des inscriptions, création/activation/désactivation de comptes, réinitialisation des mots de passe).
- **Confidentialité stricte** : chaque formateur ne voit et ne manipule que **ses propres questionnaires et sessions** (`trainer_id`).
- **Bibliothèque (`library.php`)** : organisez vos sujets par **dossiers** et **tags**, gérez leur statut (**Actif**, **En veille**, **Archivé**), dupliquez-les, éditez-les, exportez-les en **ZIP sans perte (`questions.json` + images + fichiers joints)**, et lancez des sessions indépendantes (les images sont copiées dans `data/images/<CODE>/` : purger une session RGPD ne casse jamais le questionnaire d'origine).

---

## Les 10 formats de questions (JSON / CSV / Éditeur visuel)

| Type | Description | `options` | `correct` | `config` |
|------|-------------|-----------|-----------|----------|
| `single` | QCU (1 choix) | `["A","B",...]` | `[2]` (1-based) | `{}` |
| `multiple` | QCM (multi-choix) | `["A","B",...]` | `[1,3]` (1-based) | `{"scoring_mode":"all_or_nothing"\|"partial"\|"negative"}` |
| `text` | Réponse courte | `[]` | `{"raw":["..."],"normalized":["..."]}` | `{}` |
| `boolean` | Vrai / Faux | `["Vrai","Faux"]` | `[1]` ou `[2]` | `{}` |
| `numeric` | Valeur numérique | `[]` | `{"value":3.14,"tolerance":0.1,"tolerance_type":"abs"\|"pct","min":null,"max":null,"unit":"cm"}` | identique |
| `ordering` | Classement / ordre | `["Étape 1","Étape 2",...]` | `[1,2,...,N]` | `{"scoring_mode":"all_or_nothing"\|"partial"}` |
| `matching` | Appariement G ↔ D | `{"left":[...],"right":[...]}` | `{"1":1,"2":2}` (1-based) | `{"scoring_mode":"all_or_nothing"\|"partial"\|"negative"}` |
| `fill_blanks` | Texte à trous (`{{blank}}`, `___`, `[[mot]]`) | `["indice1",...]` (optionnel) | `[{"raw":[...],"normalized":[...]},...]` | `{"scoring_mode":"all_or_nothing"\|"partial"\|"negative"}` |
| `open` | Réponse ouverte (manuelle) | `[]` | `{"rubric":"..."}` | `{"rubric":"...","max_chars":2000}` |
| `hotspot` | Zone cliquable sur image (%) | `[]` (image requise) | `circle` (`x,y,radius`), `rect` (`x,y,width,height`), `polygon` (`points:[{x,y},...]`) ou multi-zones OU `{"zones":[...]}` (1 à 20 zones mixables) | identique |

> **Hotspot multi-zones (logique OU)** : lorsque plusieurs emplacements sont corrects (ex. deux boutons qui font la même action), utilisez `{"zones":[{"shape":"circle",...},{"shape":"rect",...}]}`. Un seul clic dans l'une des zones suffit. Toutes les coordonnées sont en **%** (0–100) : elles restent exactes quelle que soit la taille d'affichage ou de l'image (y compris après redimensionnement WebP).

### Sortie d'écran par question & Fichiers joints téléchargeables
- **Sortie d'écran par question (`allow_focus_loss`)** : cochez l'option dans l'éditeur (ou `"allow_focus_loss": true` dans le JSON) pour les questions nécessitant d'ouvrir un logiciel ou un fichier externe (Excel, PDF, etc.). Sur chaque question, l'élève voit un bandeau explicite :
  - **Rouge** : *« Sortie de l'écran non autorisée ! »* (détectée / pénalisée selon la session)
  - **Vert** : *« Sortie d'écran autorisée sur cette question »* (jamais flaggée ni pénalisée)
- **Fichiers à télécharger (`attachment`)** : joignez un fichier (Excel `.xlsx`/`.xls`/`.xlsm`/`.ods`, `csv`, `pdf`, Word/ODT, PowerPoint/ODP, `txt`, `json`, `zip`, `svg`, `dxf`, `dwg`, `step`, `py`, etc., max 10 Mo) exactement comme une image.
  - Stockage indépendant : `data/files/q_<id>/` (bibliothèque) et `data/files/<CODE>/` (session lancée).
  - Servi via `/download.php` avec `Content-Disposition: attachment` et `X-Content-Type-Options: nosniff` (accès propriétaire strict en mode bibliothèque).
  - Dans un pack `.zip`, les fichiers joints sont rangés sous `files/<nom>` (cohabitation propre même avec un `.csv` ou `.json` à télécharger).
  - Joindre un fichier dans l'éditeur coche automatiquement *Sortie d'écran autorisée* (modifiable librement).

### Kit de test prêt à importer
Le fichier **`kit-exemple-questionnaire/kit_test_v2_complet.zip`** contient un questionnaire complet de **13 questions** (**26,5 pts**, durée globale **20 min**, sans chrono par question) couvrant :
- les **10 formats de questions** (dont `hotspot` rectangulaire et **multi-zones OU** rectangle + cercle sur `schema_zones.png`, et `single` avec `raccourci_clavier.jpg`),
- les notations `partial` et `negative`,
- un **vrai fichier Excel joint** (`files/ventes_trimestre.xlsx`) avec sortie d'écran autorisée (`allow_focus_loss: true`) pour tester le bandeau vert vs les bandeaux rouges.

Le fichier **`kit-exemple-questionnaire/exemple_anatomie_coeur_poumon.zip`** fournit également un exemple dédié de **2 questions `hotspot` en polygone libre** (coordonnées en %).

### Notation avancée & seuils
- **Tout ou rien (`all_or_nothing`)** : l'élève obtient la totalité des points uniquement si sa réponse est 100 % exacte, sinon `0 pt`.
- **Partiel (`partial`)** *(récompense les réponses en partie justes, jamais en dessous de `0 pt`)* :
  - **QCM (`multiple`)** : chaque bonne case rapporte sa part des points, et chaque mauvaise case cochée retire l'équivalent d'**une demi-bonne réponse** (évite de tout cocher au hasard). *Ex. sur 2 pts avec 2 bonnes réponses attendues : 1 bonne + 0 fausse = `1 pt` ; 1 bonne + 1 fausse = `0,5 pt`.*
  - **Classement (`ordering`)** : note proportionnelle au nombre d'éléments placés à la bonne position *(ex. 2 étapes bien placées sur 4 = moitié des points)*.
  - **Appariement (`matching`) & Texte à trous (`fill_blanks`)** : note proportionnelle au nombre de paires ou de trous exacts *(ex. 3 trous justes sur 4 = 75 % des points)*.
- **Négatif (`negative`)** (`multiple`, `matching`, `fill_blanks`) : plus strict — chaque mauvaise réponse annule **une bonne réponse entière**, tout en restant plafonné à `0 pt` minimum sur la question *(ex. 1 bonne + 1 fausse = `0 pt`)*.
- **Correction manuelle (`grade.php`)** : les questions `open` placent la copie en statut **« À corriger »** (`needs_manual_grading = 1`, `passed = NULL`). Dès la saisie des notes manuelles, le score total, la note ramenée et le statut **Acquis / Non acquis** sont recalculés.
- **Reprise manuelle de toute question auto-corrigée** : dans `grade.php`, la section *Autres questions corrigées automatiquement (ajustables)* propose **Valider (Max)**, **Invalider (0)**, une note personnalisée et un commentaire (réponse texte valide non prévue, clic Hotspot limite…). La note manuelle prévaut même sur une question pénalisée pour sortie d'écran (la trace reste conservée). **Rétablir note auto** annule l'ajustement. Un badge *Ajustée manuellement* signale l'intervention.
- **Revue visuelle Hotspot** : zones attendues en vert + épingle exacte du clic élève (verte ou rouge), visibles dans `grade.php`, le rapport PDF et la restitution détaillée élève.
- **Seuil de réussite (`pass_threshold_pct`)** : configurable par questionnaire/session (défaut `50 %`).
- **Tirage aléatoire (`question_draw_count`)** : permet de tirer N questions aléatoirement par copie à partir d'une banque plus large.
- **Feedback élève (`feedback_mode`)** : `hidden` (aucune note affichée), `score_only` (note + Acquis/Non acquis), ou `detailed` (correction complète + `explanation` + commentaires correcteur).

### Import / Export CSV (`;` UTF-8)
- Colonnes supportées : `type;question;options;correct;points;image;time_limit;config;explanation;attachment;allow_focus_loss` *(les colonnes facultatives à droite peuvent être omises pour un QCM simple)*.
- Astuces CSV : `matching` accepte `Gauche1=>Droite1|Gauche2=>Droite2` ; `fill_blanks` extrait automatiquement les réponses écrites sous la forme `[[mot]]` dans l'énoncé.
- Pour un export/import **100 % sans perte** des 10 formats, images et fichiers joints, privilégiez l'archive **ZIP (`questions.json` + images + `files/`)**.

---

## Suivi temps réel, Exports & Fiches PDF

- **Dashboard temps réel (`import.php` + `trainer/api/live_status.php`)** : rafraîchissement toutes les 4 s (pause/reprise), statut **En ligne / Inactif / Soumise** basé sur le `heartbeat.php` élève (6 s), case **1/3 temps** en direct par élève (`toggle_extra_time.php`), barre de progression, question en cours, alertes de sortie d'écran, lien direct **À corriger**, et **statistiques de réussite par question** (met en évidence les questions `< 50 %`).
- **Export Excel (`export.php`)** : CSV UTF-8 avec BOM (`;`), protection renforcée contre l'injection de formules (y compris `-1+1...` et espaces en tête), incluant type, score/max, `%`, `Acquis / Non acquis / En attente`, colonne **`Aménagement`**, réponse attendue, commentaire correcteur, détails de sortie d'écran et horodatages.
- **Fiches imprimables / PDF (`report.php`)** : copie corrigée individuelle (`?session=<CODE>&attempt=<ID>`, avec badge `Aménagement : 1/3 temps` le cas échéant) et synthèse de classe (`?session=<CODE>`) prêtes pour `Imprimer / Enregistrer en PDF` (A4).
- **Toutes les copies en une fois** :
  - **PDF unique** (`report.php?session=<CODE>&all=1`) : toutes les copies soumises par ordre alphabétique, 1 élève par page.
  - **Pack copies `.zip`** (`report_zip.php`) : `00_synthese_classe.html` + 1 fichier HTML **autonome hors ligne** par élève (CSS, logo et images Hotspot embarqués).

---

## Quiz en direct (Entraînement)

Mode synchronisé façon Kahoot / Wooclap (code `LIVE-XXXXXX`), idéal pour réviser sans enjeu :
- **Pseudonyme libre**, aucune note officielle, **aucun suivi de sortie d'écran**.
- Le formateur pilote depuis l'écran **Projecteur** (`/trainer/live.php`) : salle d'attente avec QR code (clic = plein écran), question ouverte, révélation (barres, mur anonyme pour les questions ouvertes, nuage de clics Hotspot), fin avec taux de réussite par question.
- Chrono libre ou fixe (le bouton **+15 s** n'apparaît que si un chrono est actif), **Voir / Masquer les votes** sans dévoiler la bonne réponse, retrait d'un pseudo, **mode ludique** optionnel (points de rapidité + podium Top 5).
- Raccourcis clavier : `Espace` / `→` avancer, `V` votes, `F` plein écran, `Échap` fermer.
- Les 10 formats sont supportés ; aucune correction n'est envoyée aux téléphones avant la révélation.

---

## Aide intégrée & Guide complet

- **Bouton `? Aide`** dans la barre formateur : aide contextuelle de la page en cours + onglet concepts / FAQ.
- **Guide complet recherchable** (`/trainer/guide.php`) : concepts essentiels, fiches détaillées des 10 formats (dont Cercle, Rectangle, Polygone libre et Multi-zones OU), mode d'emploi de chaque écran et FAQ par thème. Recherche instantanée insensible aux accents.
- **Infobulles riches** sur les boutons ambigus (Archiver vs Mettre en veille, Clôturer vs Purger, etc.).

---

## Génération de questionnaires par IA (Agent Skills standards)

Les compétences fournies dans `.agents/skills/` suivent le format ouvert **Agent Skills** (`SKILL.md` + `references/` + `scripts/`) et fonctionnent dans la plupart des assistants IA modernes (10 formats V2, durée globale réaliste sans chrono par question, mode 1 étape ou validation question par question) :

- **Agents avec exécution de scripts** *(Antigravity, Claude Code, Codex, Cursor, Gemini CLI…)* : utilisez [`.agents/skills/klasquiz-create-zip/`](.agents/skills/klasquiz-create-zip/) (`SKILL.md` + [`scripts/build_eval_zip.py`](.agents/skills/klasquiz-create-zip/scripts/build_eval_zip.py)) pour valider et assembler directement le pack `.zip` complet.
- **Assistants web sans exécution de script** *(Gemini Web / Gems, ChatGPT Custom GPT, Claude Projects, Mistral…)* :
  - Compétence dédiée **0 script** : [`.agents/skills/klasquiz-create-json/`](.agents/skills/klasquiz-create-json/) (`SKILL.md` + `references/schema_v2.md`), génère un `questions.json` V2 strictement valide à importer directement (avec vos images) dans l'éditeur ou la bibliothèque.
  - Guide prêt à copier-coller : [`WEB_ASSISTANT_INSTRUCTIONS.md`](.agents/skills/klasquiz-create-zip/WEB_ASSISTANT_INSTRUCTIONS.md) + [`references/schema_v2.md`](.agents/skills/klasquiz-create-zip/references/schema_v2.md) dans les connaissances de votre assistant web.

> Après génération, pensez à **ouvrir le questionnaire dans l'éditeur** pour une dernière relecture (zones Hotspot, variantes de réponses, barème).

---

## Sauvegarde, Restauration & Optimisation des images

### Sauvegarde intégrale (Admin → Sauvegarde intégrale)
- 1 clic = archive `.zip` cohérente : snapshot SQLite (`VACUUM INTO`), logo (`branding/`), images, fichiers joints, imports, `manifest.json` (SHA-256) et `RESTAURATION.txt`.
- **Chiffrement optionnel AES-256** : activable par défaut par l'admin (ou ponctuellement à chaque téléchargement) avec un mot de passe jamais stocké sur le serveur (`ZipArchive::EM_AES_256`, compatible 7-Zip / Windows 11).
- Les secrets serveur (`config.local.yml`, `docker-compose.override.yml`, `.env`) ne sont **jamais** inclus dans le téléchargement navigateur.
- Automatisation / cron côté serveur (inclut aussi `RESTAURATION.txt`, contrôle `PRAGMA integrity_check` et SHA-256) :
  ```bash
  bash scripts/backup_etablissement.sh --with-config --encrypt  # inclut la config locale + chiffrement AES-256 (chmod 600)
  bash scripts/restore_backup.sh [--yes] <archive.zip>          # restauration CLI vérifiée (déchiffre si AES-256 + recharge override)
  ```

### Accessibilité & aménagements d'épreuve
- **Aménagement 1/3 temps (tiers-temps)** : depuis le tableau de bord en direct (`Sessions & Suivi`), cochez `1/3 temps` sous le nom d'un élève en cours. Son chronomètre s'adapte sous 6 s via le heartbeat (et côté serveur à la soumission) ; la mention figure dans le rapport PDF et l'export CSV.
- **Mode OpenDyslexic** : bouton accessible sur l'accueil élève, les évaluations et les Quiz en direct. Utilise les polices officielles **OpenDyslexic Regular/Bold** (SIL OFL 1.1) **100 % auto-hébergées** dans `public/assets/fonts/` (zéro CDN), préférence mémorisée dans `localStorage`.

### Restauration web sécurisée (zone sensible)
- Exige l'archive `.zip`, son **mot de passe de déchiffrement** si elle est chiffrée AES-256, le **mot de passe admin actuel** et la saisie du mot **`RESTAURER`**.
- Vérifications : anti-ZIP-slip, extensions autorisées par dossier, SHA-256 du manifeste, `PRAGMA integrity_check`, présence d'un admin actif.
- Une **copie de secours automatique** `data/pre_restore_*.zip` est créée avant tout remplacement, puis bascule atomique et reconnexion.
- Limites d'upload : 128 Mo (PHP `upload_max_filesize` / Nginx `client_max_body_size 136M` uniquement sur `/trainer/admin.php`, `/trainer/import.php`, `/trainer/editor.php` et `/trainer/library.php`, `1M` ailleurs).

---

## Tests automatisés & CI

La suite de **27 tests** CLI PHP (sans dépendance externe) couvre `normalize.php`, `grading.php` (10 formats, modes `partial`/`negative`, géométrie Hotspot, SQLite `:memory:` pour les échéances, la reprise manuelle et la non-fuite de corrigés), `image_optimizer.php`, `export.php` (`csvSafeCell`) et `zip_package.php` / `backup.php` :

```bash
php tests/run.php
# ou via l'image Docker (./tests n'est pas monté dans docker-compose.yml) :
docker run --rm --entrypoint php -v "$(pwd)":/work:ro -w /work site-evaluations-php:latest tests/run.php
```

Le workflow GitHub Actions [`.github/workflows/ci.yml`](.github/workflows/ci.yml) exécute automatiquement `php -l`, `php tests/run.php`, la compilation Python et la validation des kits d'exemple via `build_eval_zip.py`.

### Optimisation automatique des images en WebP
- Chaque image importée (éditeur, ZIP, bibliothèque, session directe) est convertie en **WebP** (qualité 83, **max 1600 px**) **uniquement si le fichier devient plus léger** ou trop grand ; le logo est limité à 600 px.
- Transparence préservée, **GIF animés conservés tels quels**, WebP déjà optimisés non ré-encodés, collisions de noms gérées (`photo.jpg` + `photo.png`).
- Les coordonnées Hotspot étant en %, le redimensionnement proportionnel ne décale **jamais** les zones.
- Bouton **« Optimiser les images existantes en WebP »** dans Admin pour convertir rétroactivement les images déjà stockées (références en base mises à jour automatiquement ; les **sessions actives sont ignorées** par défaut pour ne pas perturber une épreuve en cours).
- Nécessite l'extension PHP `gd` avec WebP (incluse dans le `Dockerfile`) ; sinon, repli transparent sur les images d'origine.

---

## Sécurité et conformité RGPD

- **Secrets hors Git** : ne commitez jamais `config.local.yml`, `docker-compose.override.yml`, `.env` ni `data/`.
- **Confidentialité des sujets** : durant l'épreuve active, ni `correct_json`, ni `explanation`, ni les paramètres sensibles (`tolerance`, `rubric`, coordonnées `hotspot`) ne sont envoyés au navigateur élève.
- **Conteneurs durcis & observabilité** : `./public` et `./src` montés en lecture seule (`:ro`) dans PHP, `php-fpm` dimensionné à **25 workers** (`pm.max_children = 25`, `max_execution_time = 120`), permissions `data/` propres (`770` dossiers / `660` fichiers), `healthcheck` sur `php` et `nginx` (`depends_on: service_healthy`), rotation des logs (`10m × 3`).
- **Isolation webroot** : seul `public/` est monté dans Nginx. `src/`, `config.local.yml` et `data/` restent inaccessibles en HTTP (et les fichiers internes `/trainer/_*` sont bloqués).
- **En-têtes de sécurité** : `Content-Security-Policy`, `Permissions-Policy`, `X-Content-Type-Options: nosniff` (également répétés sur `/assets/`), `Cache-Control: no-store, private` sur l'espace formateur.
- **Protection applicative** : échappement systématique `e()`, JSON embarqué sécurisé (`JSON_HEX_TAG`), jetons CSRF sur toutes les actions, limitation de débit SQLite (`rate_limits`) et invalidation multi-sessions (`session_version`), anti-énumération à la connexion, isolation stricte `trainer_id`, chemins de fichiers confinés (`realpath()`).
- **Vocabulaire neutre** : l'interface parle systématiquement de « sortie d'écran » afin de ne pas stigmatiser l'apprenant.
- **RGPD** : minimisation des données (`Nom`, `Prénom`, réponses, traces focus). Une fois les bilans exportés, utilisez le bouton **« Purger »** dans `/trainer/import.php` pour supprimer définitivement la session, les copies et ses images (sans affecter votre bibliothèque privée).
- **Licence** : distribué sous licence [PolyForm Noncommercial 1.0.0](LICENSE) (usage personnel et non commercial ouvert ; toute utilisation commerciale ou revente d'hébergement nécessite une autorisation / licence dédiée). Les polices OpenDyslexic restent sous leur licence d'origine SIL OFL 1.1 (`public/assets/fonts/OFL-OpenDyslexic.txt`).
