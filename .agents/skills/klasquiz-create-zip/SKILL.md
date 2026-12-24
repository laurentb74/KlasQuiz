---
name: klasquiz-create-zip
description: >-
  Crée un pack `.zip` All-in-One prêt à importer dans l'application KlasQuiz (web-evaluation)
  (questions.json V2 + images + fichiers joints à télécharger) à partir de supports
  de cours et des indications du formateur. Utiliser cette skill lorsque
  l'utilisateur demande de générer un questionnaire, un QCM, une évaluation ou
  un fichier ZIP importable pour KlasQuiz (web-evaluation) à partir d'un cours, d'un document
  ou d'un thème donné.
---

# Création rapide d'un pack ZIP d'évaluation (KlasQuiz (web-evaluation) V2)

Transforme des supports de cours et des consignes formateur en un fichier `.zip` directement importable dans `/trainer/library.php` ou `/trainer/import.php`.

## Règles essentielles

1. **Pas de chrono par question par défaut** : ne renseignez **jamais** `time_limit` (ni `time_limit_sec`) sur les questions individuelles, sauf si le formateur le demande explicitement.
2. **Durée globale réaliste** : proposez toujours une durée globale (`time_limit` à la racine du JSON, en secondes) calculée selon le nombre et la complexité des questions + une marge de relecture de 15 à 20 %, arrondie aux 5 minutes (ou à la minute pour les petits quiz).
3. **Schéma V2 sans perte** : utilisez toujours `questions.json` (et jamais le CSV seul si des images, fichiers joints, `allow_focus_loss`, `hotspot`, `matching`, `fill_blanks`, `open` ou `scoring_mode` sont utilisés). Consultez [references/schema_v2.md](./references/schema_v2.md) pour le contrat exact des 10 formats.
4. **Images et fichiers joints propres** :
   - Toute question référençant une image (`image`) ou de type `hotspot` doit inclure le fichier image (`.jpg`, `.jpeg`, `.png`, `.gif` ou `.webp`) à la racine du `.zip`.
   - Tout fichier à télécharger (`attachment` : Excel `.xlsx`/`.ods`, PDF, Word, CSV, ZIP, etc., max 10 Mo) doit être placé dans `files/<nom>` dans le `.zip`.
   - Pour toute question nécessitant d'ouvrir un fichier ou un logiciel externe, définissez **`"allow_focus_loss": true`** (sinon laissez `false` par défaut pour garder la détection de sortie d'écran active).

## Procédure étape par étape

### 1. Analyser les supports et cadrer le besoin
- Lisez intégralement les supports fournis par le formateur (PDF, DOCX, PPTX, Markdown, texte, images/schémas).
- Relevez les notions clés, objectifs pédagogiques, niveau du public, points de vigilance et consignes données par le formateur.
- Si des informations indispensables manquent (nombre approximatif de questions, niveau de difficulté, images à intégrer, format souhaité), posez une question ciblée.

### 2. Choisir le mode de validation avec le formateur
Avant de générer le `.zip`, proposez **explicitement** au formateur (via `ask_question`) le mode de construction :
- **Tout créer en une seule étape** : générer directement l'ensemble des questions, calculer la durée globale et produire le `.zip`.
- **Valider question par question** : présenter les questions une à une pour que le formateur puisse **Valider**, **Modifier** ou **Refuser / remplacer** chaque question avant l'empaquetage final.

Profitez-en si utile pour confirmer :
- le nombre de questions visé (ou laissez une proposition adaptée au volume du cours),
- les types de questions privilégiés (mix varié des 10 formats V2, ou QCM/texte uniquement si correction 100 % automatique souhaitée sans question `open`).

### 3. Rédiger les questions (variées, fidèles au cours, bien notées)
- Adaptez les types aux notions du cours : `single`, `multiple` (`scoring_mode`: `all_or_nothing` / `partial` / `negative`), `text`, `boolean`, `numeric`, `ordering`, `matching`, `fill_blanks`, `open`, `hotspot` (`circle` / `rect` / `polygon` ou multi-zones OU `{"zones":[...]}` de 1 à 20 zones).
- Attribuez un barème cohérent (`points` entre `0.5` et `5` selon la complexité).
- Rédigez une `explanation` pédagogique concise pour chaque question (affichée en mode de restitution *Correction complète*).
- **N'ajoutez pas de `time_limit` sur les questions individuelles** (sauf consigne contraire explicite).
- Si une question s'appuie sur un fichier à télécharger (`attachment`), ajoutez `"allow_focus_loss": true` (et précisez-le au formateur).
- Si le formateur a choisi la **validation question par question** :
  - Présentez chaque question clairement (numéro, type, barème, énoncé, options/réponse attendue, explication, image / fichier joint éventuel, sortie d'écran autorisée ou interdite).
  - Attendez la décision (**Valider** / **Modifier** / **Refuser & remplacer**) avant d'avancer jusqu'à atteindre le nombre de questions validé.

### 4. Calculer et proposer une durée globale réaliste
Estimez le temps total en additionnant une base réaliste par type de question :

| Type de question | Base conseillée |
|------------------|-----------------|
| `boolean` | ~30 s |
| `single`, `text`, `numeric` | ~45–60 s |
| `multiple`, `fill_blanks`, `hotspot` | ~60–75 s |
| `ordering`, `matching` | ~90 s |
| Question avec fichier joint (`attachment`) | +90 à 120 s (téléchargement + manipulation externe) |
| `open` (rédaction courte) | ~180–240 s |

Ajoutez ensuite **+15 % à +20 %** de marge de lecture/relecture, puis arrondissez proprement (ex. multiple de 5 min au-delà de 10 min). Présentez explicitement ce calcul au formateur et ajustez `time_limit` (en secondes) s'il le souhaite.

### 5. Empaqueter et valider le `.zip`
Écrivez `questions.json` dans un dossier de travail temporaire (avec les images et fichiers joints éventuels), puis exécutez le script de validation et d'empaquetage :

```bash
python3 .agents/skills/klasquiz-create-zip/scripts/build_eval_zip.py \
  --json /chemin/questions.json \
  --images-dir /chemin/dossier-images \
  --files-dir /chemin/dossier-fichiers \
  --output /chemin/nom_questionnaire.zip
```
*(Omettez `--images-dir` ou `--files-dir` s'il n'y a aucune image / aucun fichier joint.)*

Le script :
- vérifie la validité de toutes les questions selon le schéma V2 (types, champs obligatoires, `hotspot` cercle/rectangle/polygone, images et fichiers joints référencés et présents, extensions autorisées) ;
- avertit si une question contient un `time_limit` individuel ;
- affiche le nombre de questions, le total des points et la durée globale recommandée vs configurée ;
- crée le `.zip` final (`questions.json` + images à plat + fichiers joints dans `files/`).

Si l'application Docker `site_eval_php` est démarrée localement, complétez la vérification avec `extractZipPackage()` :

```bash
docker exec -i site_eval_php sh -c 'cat > /tmp/check_eval.zip && php -r "require \"/var/www/html/src/zip_package.php\"; \$p = extractZipPackage(\"/tmp/check_eval.zip\"); echo \"OK: \" . count(\$p[\"questions\"]) . \" questions, \" . count(\$p[\"images\"]) . \" images, \" . count(\$p[\"attachments\"]) . \" fichiers, global=\" . (\$p[\"global_time_limit_sec\"] ?? \"none\") . \"s\n\";" && rm -f /tmp/check_eval.zip' < /chemin/nom_questionnaire.zip
```

### 6. Livrer et recommander la relecture manuelle
Dans votre réponse finale :
1. Donnez le lien cliquable vers le `.zip` généré.
2. Résumez : nombre de questions, répartition par type, total des points, images et fichiers joints inclus, questions avec sortie d'écran autorisée (`allow_focus_loss`), et **durée globale proposée** (avec rappel qu'aucun chrono par question n'a été posé).
3. Indiquez comment l'importer en 1 clic :
   - `/trainer/library.php` (recommandé pour le conserver, le dupliquer ou le mettre en veille), puis le lancer au choix en **Évaluation notée** ou en **Quiz en direct (Entraînement)** (tous les 10 formats sont compatibles), ou
   - `/trainer/import.php` (*Import direct CSV / JSON / ZIP*).
4. **Suggérez systématiquement à l'utilisateur d'éditer manuellement le questionnaire dans l'éditeur visuel (`/trainer/editor.php`)** après import pour apporter d'éventuelles retouches finales (reformulations, ajustement du barème, précision des zones cliquables `hotspot` en cercle/rectangle/polygone, vérification de la case sortie d'écran autorisée, fichiers joints et explications pédagogiques).
