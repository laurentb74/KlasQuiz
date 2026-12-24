# Référence du format `questions.json` V2 (web-evaluation)

Structure racine recommandée :

```json
{
  "title": "Titre du questionnaire",
  "description": "Consigne ou présentation courte (optionnel)",
  "time_limit": 1200,
  "pass_threshold_pct": 50,
  "questions": [
    { ... }
  ]
}
```

- `title` *(chaîne, recommandé)* : titre du questionnaire affiché dans la Bibliothèque.
- `description` *(chaîne, optionnel)* : présentation rapide.
- `time_limit` *(entier, secondes)* : durée globale de l'évaluation (`0` ou absent = sans limite).
- `pass_threshold_pct` *(nombre, `0` à `100`, défaut `50`)* : seuil d'acquisition en %.
- **Ne pas** définir `time_limit` sur les questions individuelles par défaut.
- Limites ZIP : max `150` fichiers, max `32 Mo` décompressé. Placez les fichiers joints dans `files/<nom>` (obligatoire si vous incluez un `.csv`/`.json` à télécharger ; plusieurs `.csv`/`.json` à la racine ne sont acceptés que si le questionnaire principal s'appelle `questions.json` ou `questions.csv`).
- Formats d'images acceptés : `jpg`, `jpeg`, `png`, `gif`, `webp`. Les noms référencés dans `"image"` doivent correspondre exactement aux fichiers ajoutés dans le `.zip`.
- Fichiers à télécharger (`"attachment"`) : Excel (`xlsx`, `xls`, `xlsm`, `ods`), `csv`, `pdf`, Word/ODT, PowerPoint/ODP, `txt`, `json`, `zip`, `svg`, `dxf`, `step`, `py`, etc. (max 10 Mo). Placez-les dans `files/<nom>` dans le `.zip` (obligatoire si c'est un `.csv`/`.json` à télécharger).

## Champs communs à chaque question

| Champ | Obligatoire | Description |
|-------|-------------|-------------|
| `type` | Oui | Un des 10 types ci-dessous |
| `question` | Oui | Intitulé de la question |
| `points` | Non (défaut `1`) | Nombre positif (`0.01` à `1000`) |
| `image` | Non (oui si `hotspot`) | Nom exact du fichier image dans le `.zip` |
| `attachment` | Non | Nom exact d'un fichier à télécharger (placé dans `files/` du `.zip`) |
| `allow_focus_loss` | Non (défaut `false`) | `true` si la question autorise la sortie d'écran (ex. ouvrir Excel, PDF, logiciel externe) |
| `explanation` | Non | Explication pédagogique affichée en restitution détaillée |
| `config` | Non | Options spécifiques (`scoring_mode`, `unit`, `max_chars`, etc.) |

## Contrat des 10 formats de questions

### 1. `single` (QCU — 1 bonne réponse)
```json
{
  "type": "single",
  "question": "Quel protocole est utilisé par défaut pour HTTPS ?",
  "options": ["Port 80", "Port 443", "Port 22", "Port 21"],
  "correct": 2,
  "points": 1,
  "explanation": "HTTPS utilise le port TCP 443."
}
```

### 2. `multiple` (QCM — plusieurs bonnes réponses)
`config.scoring_mode` : `"all_or_nothing"` *(défaut)* | `"partial"` | `"negative"`.
```json
{
  "type": "multiple",
  "question": "Quelles pratiques renforcent un mot de passe ?",
  "options": ["12 caractères minimum", "Même mot de passe partout", "Caractères variés", "Écrit sur un post-it"],
  "correct": [1, 3],
  "points": 2,
  "config": { "scoring_mode": "partial" },
  "explanation": "Un mot de passe robuste est long, unique et complexe."
}
```

### 3. `text` (Réponse texte courte normalisée)
Accents, majuscules et espaces superflus sont automatiquement ignorés.
```json
{
  "type": "text",
  "question": "Quel acronyme désigne le protocole de résolution de noms de domaine ?",
  "correct": ["DNS", "Domain Name System"],
  "points": 1.5
}
```

### 4. `boolean` (Vrai / Faux)
`correct`: `1` (Vrai) ou `2` (Faux).
```json
{
  "type": "boolean",
  "question": "Une adresse IPv4 est codée sur 32 bits.",
  "options": ["Vrai", "Faux"],
  "correct": 1,
  "points": 1
}
```

### 5. `numeric` (Valeur numérique avec tolérance ou plage)
Deux modes : `value` + `tolerance` + `tolerance_type` (`"abs"` | `"pct"`), OU `min` + `max`.
```json
{
  "type": "numeric",
  "question": "Combien de Go représentent 1024 Mo (tolérance ±0,05) ?",
  "correct": { "value": 1, "tolerance": 0.05, "tolerance_type": "abs", "unit": "Go" },
  "config": { "value": 1, "tolerance": 0.05, "tolerance_type": "abs", "unit": "Go" },
  "points": 2
}
```

### 6. `ordering` (Remise dans l'ordre)
`options` doit être fourni **dans le bon ordre** ; `correct` vaut `[1, 2, ..., N]`.
`config.scoring_mode` : `"all_or_nothing"` | `"partial"`.
```json
{
  "type": "ordering",
  "question": "Remettez dans l'ordre les étapes d'une requête web :",
  "options": ["Résolution DNS", "Connexion TCP/TLS", "Requête HTTP", "Rendu navigateur"],
  "correct": [1, 2, 3, 4],
  "config": { "scoring_mode": "partial" },
  "points": 2
}
```

### 7. `matching` (Association de paires)
Indices **1-based** dans `correct`.
`config.scoring_mode` : `"all_or_nothing"` | `"partial"` | `"negative"`.
```json
{
  "type": "matching",
  "question": "Associez chaque port à son protocole :",
  "options": {
    "left": ["Port 22", "Port 80", "Port 443"],
    "right": ["SSH", "HTTP", "HTTPS"]
  },
  "correct": { "1": 1, "2": 2, "3": 3 },
  "config": { "scoring_mode": "partial" },
  "points": 3
}
```

### 8. `fill_blanks` (Texte à trous)
Utilisez `{{blank}}` dans `question` (ou `___` / `[[mot]]`). Un tableau de variantes acceptées par trou dans `correct`.
`config.scoring_mode` : `"all_or_nothing"` | `"partial"` | `"negative"`.
```json
{
  "type": "fill_blanks",
  "question": "Le serveur {{blank}} traduit un nom de domaine en adresse {{blank}}.",
  "correct": [["DNS"], ["IP", "adresse IP"]],
  "config": { "scoring_mode": "partial" },
  "points": 2
}
```

### 9. `open` (Question ouverte à correction manuelle)
Utilisez la **même** chaîne `rubric` dans `correct` et `config` (`src/normalize.php` privilégie `correct.rubric` et ne lit `config.rubric` qu'en repli). `config.max_chars` est borné entre `100` et `20000` (défaut `2000`).
```json
{
  "type": "open",
  "question": "Expliquez l'intérêt de la double authentification (2FA).",
  "correct": { "rubric": "1,5 pt facteur ; 1,5 pt protection en cas de fuite du mot de passe." },
  "config": { "rubric": "1,5 pt facteur ; 1,5 pt protection en cas de fuite du mot de passe.", "max_chars": 600 },
  "points": 3
}
```

### 10. `hotspot` (Zone cliquable sur image — coordonnées en % de 0 à 100)
Trois formes supportées :
- **Cercle** : `{ "shape": "circle", "x": 78, "y": 50, "radius": 13 }` (`x,y` dans `[0,100]`, `radius` dans `[0.1,100]`)
- **Rectangle** : `{ "shape": "rect", "x": 63, "y": 27, "width": 30, "height": 46 }` (`x,y` dans `[0,100]`, `width,height` dans `[0.1,100]`)
- **Polygone libre** (3 à 100 sommets) : `{ "shape": "polygon", "points": [{"x": 10, "y": 10}, {"x": 40, "y": 10}, {"x": 40, "y": 80}, {"x": 10, "y": 80}] }`

Toujours dupliquer l'objet dans `correct` et `config`.
```json
{
  "type": "hotspot",
  "question": "Cliquez sur le pare-feu sur le schéma ci-dessus.",
  "image": "schema_reseau.png",
  "correct": { "shape": "rect", "x": 63, "y": 27, "width": 30, "height": 46 },
  "config": { "shape": "rect", "x": 63, "y": 27, "width": 30, "height": 46 },
  "points": 2
}
```

**Multi-zones optionnel (logique `OU`, 1 à 20 zones)** : si plusieurs endroits distincts sont valides (clic dans *l'une ou l'autre* des zones), encapsulez-les dans `"zones"`. Un format mono-zone reste 100 % supporté et recommandé quand une seule zone suffit.
```json
{
  "type": "hotspot",
  "question": "Cliquez sur l'un des deux commutateurs redondants.",
  "image": "schema_reseau.png",
  "correct": {
    "zones": [
      { "shape": "circle", "x": 28, "y": 50, "radius": 8 },
      { "shape": "rect", "x": 64, "y": 42, "width": 16, "height": 16 }
    ]
  },
  "config": {
    "zones": [
      { "shape": "circle", "x": 28, "y": 50, "radius": 8 },
      { "shape": "rect", "x": 64, "y": 42, "width": 16, "height": 16 }
    ]
  },
  "points": 2
}
```
