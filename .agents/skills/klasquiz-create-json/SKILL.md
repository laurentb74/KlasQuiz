---
name: klasquiz-create-json
description: >-
  Génère un fichier questions.json V2 strictement valide (sans script Python)
  prêt à télécharger et importer dans l'application KlasQuiz (web-evaluation) à partir de
  supports de cours ou d'un Notebook Gemini. Conçu spécialement pour Gemini Web
  (gemini.google.com) qui n'accepte pas les compétences contenant du code
  exécutable.
---

# Création rapide d'un questionnaire `questions.json` V2 (Gemini Web — sans script)

Transforme des supports de cours (PDF, DOCX, PPTX, texte, Notebook, images/schémas) et les consignes du formateur en un **unique bloc `questions.json` V2 strictement valide**, prêt à être téléchargé via le bouton **`↓` (Télécharger)** de Gemini Web puis importé dans `/trainer/library.php` ou `/trainer/import.php`.

> Cette compétence ne contient **aucun script exécutable** : elle fonctionne nativement dans tous les assistants web sans terminal (`gemini.google.com`, ChatGPT, Claude, Mistral…). (Pour générer un `.zip` complet automatiquement avec Python dans un agent avec terminal, utilisez `klasquiz-create-zip`.)

## Règles essentielles (STRICTES)

1. **Noms de clés JSON en anglais exactement conformes** : consultez [references/schema_v2.md](./references/schema_v2.md).
   - **Racine** : `title`, `description`, `time_limit`, `pass_threshold_pct`, `questions`.
   - **Chaque question** : `type`, `question`, `options`, `correct`, `points`, `config`, `explanation`, et optionnellement `image`, `attachment`, `allow_focus_loss`.
   - **INTERDICTION** d'inventer des clés françaises ou hors schéma comme `titre`, `id`, `enonce`, `reponses`, `bonne_reponse`, `duree`, `bareme` ou `explication`.
2. **Pas de chrono par question par défaut** : ne renseignez **jamais** `time_limit` (ni `time_limit_sec`) à l'intérieur d'une question, sauf si le formateur le demande explicitement.
3. **Durée globale réaliste** : renseignez toujours `time_limit` (en secondes) à la racine du JSON, calculé selon la grille ci-dessous + 15 à 20 % de marge de relecture.
4. **Vocabulaire neutre** : utilisez toujours **« sortie d'écran »** (jamais « triche » ni « anti-triche »).
5. **Images et fichiers joints** :
   - Si une question référence une image (`"image": "schema.png"`) ou un fichier à télécharger (`"attachment": "exercice.xlsx"`), indiquez le nom de fichier exact.
   - Si la question nécessite d'ouvrir ce fichier ou un logiciel externe, ajoutez `"allow_focus_loss": true` (sinon laissez `false` par défaut).
   - Rappelez au formateur de sélectionner ces fichiers dans les champs **Images associées** / **Fichiers à télécharger** au moment d'importer le `.json` dans `/trainer/library.php`.

## Procédure étape par étape

### 1. Analyser les supports et cadrer le besoin
- Lisez intégralement les supports fournis par le formateur (documents joints, Notebook, images, consignes).
- Relevez les notions clés, objectifs pédagogiques, niveau du public et consignes particulières.
- Si des informations indispensables manquent (nombre approximatif de questions, niveau de difficulté, préférence pour une correction 100 % automatique sans question `open`), posez une question courte avant de générer.

### 2. Choisir le mode de validation avec le formateur
Avant de produire le JSON final, proposez **explicitement** ces deux options au formateur :
1. **Tout créer en une seule étape** : générer directement l'ensemble des questions, calculer la durée globale et livrer le bloc `questions.json` prêt à télécharger.
2. **Valider question par question** : présenter les questions une à une pour que le formateur puisse répondre **Valider**, **Modifier** ou **Refuser / remplacer** chaque question avant la génération finale.

### 3. Rédiger les questions (variées, fidèles au cours, bien notées)
- Variez intelligemment les 10 formats V2 selon les notions du cours :
  `single`, `multiple` (`scoring_mode`: `all_or_nothing` / `partial` / `negative`), `text`, `boolean`, `numeric`, `ordering`, `matching`, `fill_blanks`, `open`, `hotspot` (`circle` / `rect` / `polygon` ou multi-zones OU `{"zones":[...]}` de 1 à 20 zones).
- Note : si le questionnaire est destiné à une correction 100 % automatique ou à un **Quiz en direct (Entraînement)** dynamique, privilégiez les formats corrigés automatiquement (et limitez les questions `open` si souhaité).
- Attribuez un barème cohérent (`points` entre `0.5` et `5` selon la complexité).
- Rédigez une `explanation` pédagogique concise pour chaque question.
- N'inventez pas de faits absents des supports sans le signaler clairement.
- **N'ajoutez jamais `time_limit` à l'intérieur d'une question individuelle** (sauf consigne contraire explicite).
- Si le formateur a choisi la **validation question par question** : présentez chaque question clairement (numéro, type, points, énoncé, options/réponse attendue, explication, image/fichier joint éventuel, sortie d'écran autorisée ou non) et attendez sa décision avant d'avancer.

### 4. Calculer et proposer une durée globale réaliste
Additionnez une base réaliste par type de question :

| Type de question | Base conseillée |
|------------------|-----------------|
| `boolean` | ~30 s |
| `single`, `text`, `numeric` | ~45–60 s |
| `multiple`, `fill_blanks`, `hotspot` | ~60–75 s |
| `ordering`, `matching` | ~90 s |
| Question avec fichier joint (`attachment`) | +90 à 120 s (téléchargement + manipulation externe) |
| `open` (rédaction courte) | ~180–240 s |

Ajoutez ensuite **+15 % à +20 %** de marge de lecture/relecture, puis arrondissez proprement (ex. multiple de 5 min au-delà de 10 min). Présentez ce détail au formateur.

### 5. Livrer un unique bloc `questions.json` V2 valide
- Vérifiez avant d'afficher que le JSON est syntaxiquement valide (guillemets doubles, pas de virgule traînante, aucun commentaire `//` ou `/* */`).
- Vérifiez que **toutes** les clés respectent exactement [references/schema_v2.md](./references/schema_v2.md) (aucune clé `titre`, `id`, etc.).
- Fournissez le résultat dans un **unique bloc de code `json`** afin que le formateur puisse cliquer directement sur le bouton **`↓` (Télécharger)** en haut à droite du bloc dans Gemini Web et enregistrer le fichier sous `questions.json`.

### 6. Clôture obligatoire
À la fin de chaque génération, affichez toujours :
1. Un **récapitulatif compact** : nombre de questions, répartition par type, total des points, images et fichiers joints à associer à l'import, questions avec sortie d'écran autorisée (`allow_focus_loss`), et **durée globale proposée** (en confirmant qu'aucun chrono par question n'a été posé).
2. La **procédure d'import rapide** :
   - Cliquez sur **`↓` (Télécharger)** sur le bloc JSON ci-dessus (renommez-le en `.json` si nécessaire).
   - Ouvrez **`/trainer/library.php`** → **Importer CSV / JSON / ZIP** (ajoutez vos éventuelles images dans *Images associées* et fichiers dans *Fichiers à télécharger*).
   - Une fois importé dans la Bibliothèque, lancez-le au choix en **Évaluation notée** ou en **Quiz en direct (Entraînement)** (tous les 10 formats sont compatibles).
3. Une **recommandation explicite d'éditer manuellement le questionnaire dans `/trainer/editor.php`** après import pour apporter d'éventuelles retouches (reformulations, barème, ajustement visuel des zones cliquables `hotspot` en cercle/rectangle/polygone, case sortie d'écran autorisée, fichiers joints et explications pédagogiques).
