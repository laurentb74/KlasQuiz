<?php
declare(strict_types=1);

/**
 * Base de connaissances centralisée du système de guides (modale contextuelle par page
 * et Guide général recherchable /trainer/guide.php).
 *
 * Contenu 100 % autonome, vocabulaire neutre (« sortie d'écran ») et sans emoji.
 */

/**
 * Guide détaillé des 10 formats de questions supportés par la plateforme.
 *
 * @return array<int, array<string, mixed>>
 */
function getQuestionFormatsGuide(): array
{
    return [
        [
            'key' => 'single',
            'label' => 'Choix unique (QCU)',
            'badge' => 'Auto',
            'summary' => 'L\'apprenant sélectionne une seule proposition parmi plusieurs choix (boutons radio).',
            'when_to_use' => 'Idéal pour vérifier une notion précise, une définition, un protocole ou une règle sans ambiguïté.',
            'how_to_configure' => [
                'Saisissez l\'énoncé de la question et ajoutez au moins 2 propositions de réponse.',
                'Cochez la pastille correspondant à l\'unique bonne réponse.',
                'Indiquez le nombre de points et, si utile, une explication pédagogique affichée en restitution détaillée.',
            ],
            'scoring_modes' => 'Tout ou rien uniquement : la totalité des points si la bonne réponse est cochée, sinon 0 pt.',
            'example' => '« Quel protocole utilise par défaut le port TCP 443 ? » — Choix : HTTP | HTTPS | SSH | FTP (bonne réponse : HTTPS).',
            'tip' => 'Utilisez des distracteurs plausibles et de longueur homogène pour éviter de donner des indices involontaires.',
        ],
        [
            'key' => 'multiple',
            'label' => 'Choix multiples (QCM)',
            'badge' => 'Auto / Partiel',
            'summary' => 'L\'apprenant peut cocher une ou plusieurs propositions (cases à cocher).',
            'when_to_use' => 'Adapté lorsque plusieurs affirmations, critères ou bonnes pratiques doivent être identifiés ensemble.',
            'how_to_configure' => [
                'Ajoutez au moins 2 propositions et cochez toutes les bonnes réponses attendues.',
                'Choisissez le mode de notation : Tout ou rien, Partiel ou Négatif.',
                'Ajoutez éventuellement une explication pour justifier chaque choix attendu.',
            ],
            'scoring_modes' => 'Tout ou rien : totalité des points uniquement si tout est exact. Partiel : chaque bonne case rapporte sa part des points et chaque erreur retire une demi-bonne réponse (ex. sur 2 pts avec 2 réponses attendues : 1 bonne + 1 fausse = 0,5 pt). Négatif : chaque erreur annule une bonne réponse entière (plafonné à 0 pt minimum sur la question).',
            'example' => '« Quels critères renforcent un mot de passe ? » — 12 caractères minimum [x] | Même mot de passe partout [ ] | Caractères variés [x].',
            'tip' => 'Le mode Partiel évite qu\'un élève gagne des points simplement en cochant toutes les cases, tout en valorisant une réponse presque complète.',
        ],
        [
            'key' => 'boolean',
            'label' => 'Vrai / Faux',
            'badge' => 'Auto',
            'summary' => 'Question binaire rapide avec deux grands boutons tactiles côte à côte.',
            'when_to_use' => 'Parfait pour démarrer un Quiz en direct, valider une affirmation factuelle ou tester une idée reçue.',
            'how_to_configure' => [
                'Formulez une affirmation claire (évitez les doubles négations).',
                'Sélectionnez si la bonne réponse est Vrai (1) ou Faux (2).',
                'Les libellés Vrai / Faux sont pré-remplis automatiquement et peuvent être adaptés si besoin (ex. Oui / Non).',
            ],
            'scoring_modes' => 'Tout ou rien uniquement : 100 % des points si exact, sinon 0 pt.',
            'example' => '« Une adresse IPv4 est codée sur 32 bits. » — Bonne réponse : Vrai.',
            'tip' => 'Ajoutez systématiquement une courte explication lorsque la réponse est Faux afin de renforcer l\'apprentissage en mode détaillé ou Quiz en direct.',
        ],
        [
            'key' => 'text',
            'label' => 'Réponse courte (Texte)',
            'badge' => 'Auto',
            'summary' => 'Champ texte libre comparé automatiquement à une liste de réponses acceptées.',
            'when_to_use' => 'Utile pour un mot-clé, un sigle, un raccourci clavier, un nom propre ou une commande courte.',
            'how_to_configure' => [
                'Indiquez une ou plusieurs variantes acceptées (une par ligne dans l\'éditeur, ou séparées par | en CSV).',
                'La normalisation automatique ignore les accents, les majuscules/minuscules et les espaces superflus.',
                'Ex. «   LÉ   monde » est automatiquement normalisé en « le monde » avant comparaison.',
            ],
            'scoring_modes' => 'Tout ou rien : totalité des points si la réponse normalisée correspond à l\'une des variantes acceptées.',
            'example' => '« Quel raccourci clavier copie une sélection sous Windows ? » — Variantes : Ctrl+C | Ctrl C | CTRL + C.',
            'tip' => 'Pensez aux écritures avec ou sans article, tiret ou espace (ex. « adresse IP » et « IP ») pour limiter les faux négatifs.',
        ],
        [
            'key' => 'numeric',
            'label' => 'Valeur numérique',
            'badge' => 'Auto',
            'summary' => 'Champ numérique acceptant virgule ou point, avec tolérance ou intervalle.',
            'when_to_use' => 'Idéal pour un calcul, une mesure, un pourcentage, un débit ou une lecture de graphique.',
            'how_to_configure' => [
                'Choisissez soit le mode Valeur ± Tolérance (absolue « abs » ou en pourcentage « pct »), soit le mode Intervalle inclusif (min ; max).',
                'Renseignez l\'unité optionnelle (ex. Go, %, km, s) qui s\'affiche à côté du champ élève.',
                'Les élèves peuvent saisir indifféremment « 3,14 » ou « 3.14 ».',
            ],
            'scoring_modes' => 'Tout ou rien : totalité des points si la valeur est dans la marge de tolérance ou dans [min ; max] (bornes incluses).',
            'example' => '« Combien de Go représentent 1024 Mo ? » — Valeur : 1 | Tolérance : 0,05 (abs) | Unité : Go.',
            'tip' => 'La tolérance en % est pratique pour les résultats arrondis ou les estimations issues d\'un schéma.',
        ],
        [
            'key' => 'ordering',
            'label' => 'Classement / Remise en ordre',
            'badge' => 'Auto / Partiel',
            'summary' => 'L\'apprenant réorganise des éléments par boutons Monter/Descendre ou glisser-déposer.',
            'when_to_use' => 'Parfait pour une procédure, une chronologie, une hiérarchie ou les étapes d\'un algorithme.',
            'how_to_configure' => [
                'Saisissez impérativement les éléments dans le bon ordre (du premier au dernier).',
                'L\'application mélange automatiquement l\'ordre présenté à chaque élève.',
                'Choisissez Tout ou rien ou Partiel selon votre exigence pédagogique.',
            ],
            'scoring_modes' => 'Tout ou rien : toute la séquence doit être exacte. Partiel : note proportionnelle au nombre d\'éléments placés à la bonne position (ex. 2 étapes bien placées sur 4 = la moitié des points).',
            'example' => '1. Résolution DNS -> 2. Connexion TCP/TLS -> 3. Requête HTTP -> 4. Rendu navigateur.',
            'tip' => 'Limitez la liste à 3 à 6 étapes courtes pour conserver un confort optimal sur smartphone.',
        ],
        [
            'key' => 'matching',
            'label' => 'Appariement (Paires)',
            'badge' => 'Auto / Partiel',
            'summary' => 'L\'apprenant associe chaque élément de la colonne de gauche à son correspondant de droite.',
            'when_to_use' => 'Idéal pour relier des termes à leurs définitions, des ports à des protocoles, ou des outils à leurs usages.',
            'how_to_configure' => [
                'Ajoutez au moins 2 paires (Gauche -> Droite).',
                'La colonne de droite est automatiquement mélangée côté élève.',
                'Sélectionnez le mode de notation : Tout ou rien, Partiel ou Négatif.',
            ],
            'scoring_modes' => 'Tout ou rien : toutes les paires doivent être exactes. Partiel : note proportionnelle au nombre de paires justes (ex. 2 paires justes sur 4 = la moitié des points). Négatif : chaque mauvaise association annule une bonne paire (plafonné à 0 pt minimum).',
            'example' => 'Port 22 -> SSH | Port 80 -> HTTP | Port 443 -> HTTPS.',
            'tip' => 'Des libellés concis facilitent la lecture dans les menus déroulants sur petit écran.',
        ],
        [
            'key' => 'fill_blanks',
            'label' => 'Texte à trous',
            'badge' => 'Auto / Partiel',
            'summary' => 'Phrase ou paragraphe comportant des champs texte intégrés directement dans l\'énoncé.',
            'when_to_use' => 'Parfait pour tester la maîtrise du vocabulaire technique en contexte ou compléter une formule/commande.',
            'how_to_configure' => [
                'Trois syntaxes sont reconnues dans l\'énoncé : {{blank}}, ___ (3 underscores ou plus) ou [[mot attendu]].',
                'Utilisez le bouton « Auto-détecter depuis l\'énoncé » pour générer automatiquement la liste des trous.',
                'Pour chaque trou, séparez les variantes acceptées par « | » (ex. « IP|adresse IP »). La normalisation (accents, casse, espaces) s\'applique à chaque trou.',
                'Choisissez Tout ou rien, Partiel ou Négatif.',
            ],
            'scoring_modes' => 'Tout ou rien : tous les trous doivent être exacts. Partiel : note proportionnelle au nombre de trous justes (ex. 3 trous justes sur 4 = 75 % des points). Négatif : chaque trou faux annule un trou juste (plafonné à 0 pt minimum).',
            'example' => '« Le serveur [[DNS]] traduit un nom de domaine en adresse [[IP|adresse IP]]. »',
            'tip' => 'La syntaxe [[mot]] vous fait gagner un temps précieux : un clic sur Auto-détecter pré-remplit toutes les réponses attendues.',
        ],
        [
            'key' => 'open',
            'label' => 'Question ouverte (Manuelle)',
            'badge' => 'Manuelle',
            'summary' => 'Zone de rédaction libre corrigée par le formateur après soumission.',
            'when_to_use' => 'Indispensable pour évaluer l\'argumentation, l\'analyse, la justification ou la synthèse écrite.',
            'how_to_configure' => [
                'Rédigez une consigne précise (ce qui est attendu, longueur indicative).',
                'Renseignez la grille ou les critères de correction (rubric) : ils ne sont jamais visibles par l\'élève pendant l\'épreuve.',
                'Définissez la limite maximale de caractères (100 à 20 000, défaut 2 000).',
            ],
            'scoring_modes' => 'Correction manuelle obligatoire dans « Corriger manuellement » (grade.php). Tant qu\'une question ouverte n\'est pas notée, la copie reste « En attente » et le statut Acquis/Non acquis est différé.',
            'example' => '« Expliquez l\'intérêt de la double authentification (2FA) en 4 à 6 lignes. » — Grille : 1,5 pt deuxième facteur ; 1,5 pt protection si mot de passe compromis.',
            'tip' => 'Utilisez les boutons rapides « 0 pt » et « Max » dans la page de correction pour noter rapidement un groupe.',
        ],
        [
            'key' => 'hotspot',
            'label' => 'Zone cliquable (Hotspot)',
            'badge' => 'Auto — Image',
            'summary' => 'L\'apprenant clique ou touche directement l\'endroit attendu sur une image (schéma, interface, plan, carte).',
            'when_to_use' => 'Excellent pour repérer un composant matériel, une icône de logiciel, une zone d\'erreur, un élément réseau ou une partie anatomique.',
            'how_to_configure' => [
                'Associez obligatoirement une image nette (JPG, PNG, GIF ou WebP).',
                'Choisissez la forme adaptée à l\'élément ciblé : Cercle, Rectangle ou Polygone libre.',
                'Vous pouvez aussi combiner plusieurs zones valides (logique OU) sur la même image si plusieurs emplacements sont corrects.',
                'Toutes les coordonnées sont enregistrées en pourcentage (0 à 100 %) pour rester précises sur n\'importe quel écran.',
            ],
            'scoring_modes' => 'Tout ou rien : totalité des points si le clic de l\'élève tombe à l\'intérieur (ou sur le contour) de l\'une des zones valides.',
            'example' => '« Cliquez sur le pare-feu sur le schéma réseau ci-dessus. » ou « Cliquez sur l\'un des deux commutateurs redondants. » (multi-zones OU).',
            'tip' => 'Dans la correction formateur, le rapport PDF et la restitution détaillée élève, l\'image affiche à la fois les zones vertes attendues et l\'épingle exacte du clic élève.',
            'shapes' => [
                [
                    'key' => 'circle',
                    'label' => 'Cercle',
                    'usage' => 'Idéal pour un bouton, une icône ronde, un connecteur ou une zone centrée.',
                    'how_to' => 'Cliquez sur le centre de la cible directement sur l\'image, puis ajustez le curseur ou le champ Rayon (en % de la largeur).',
                ],
                [
                    'key' => 'rect',
                    'label' => 'Rectangle',
                    'usage' => 'Parfait pour une zone d\'interface, un menu, une cellule, un équipement ou un bloc de schéma.',
                    'how_to' => 'Cliquez-glissez sur l\'image pour tracer le rectangle (ou cliquez pour le repositionner) et affinez les champs X, Y, Largeur et Hauteur (en %).',
                ],
                [
                    'key' => 'polygon',
                    'label' => 'Polygone libre',
                    'usage' => 'Indispensable pour un contour irrégulier, une pièce oblique, une zone de plan ou un graphique non rectangulaire.',
                    'how_to' => 'Cliquez point par point autour de la zone (minimum 3 sommets). Faites glisser un sommet pour le déplacer, double-cliquez ou faites clic droit sur un sommet pour le supprimer. Utilisez « Annuler dernier point » ou « Effacer le tracé » si besoin.',
                ],
                [
                    'key' => 'multi',
                    'label' => 'Multi-zones (OU)',
                    'usage' => 'Utile lorsque plusieurs éléments distincts sur l\'image constituent une bonne réponse (ex. deux ports identiques ou deux commutateurs redondants).',
                    'how_to' => 'Utilisez la barre Zone 1, Zone 2... et cliquez sur « + Ajouter une zone » (jusqu\'à 20 zones). Vous pouvez mixer librement cercle, rectangle et polygone : la zone active apparaît en rouge, les autres en bleu pointillé. Un seul clic élève suffit dans l\'une de ces zones.',
                ],
            ],
        ],
    ];
}

/**
 * Retourne la fiche de guide contextuel d'une page donnée.
 *
 * @return array<string, mixed>
 */
function getPageGuide(string $pageKey): array
{
    $all = getAllPageGuides();
    if (isset($all[$pageKey])) {
        return $all[$pageKey];
    }

    // Fiche légère pour la page Guide général elle-même
    return [
        'key' => 'guide',
        'title' => 'Guide complet & recherche',
        'subtitle' => 'Toute la documentation de KlasQuiz au même endroit.',
        'url' => '/trainer/guide.php',
        'intro' => 'Cette page regroupe les concepts essentiels, le détail des 10 formats de questions (avec les formes Hotspot), le guide de chaque écran formateur et une FAQ pratique.',
        'sections' => [
            [
                'title' => 'Comment trouver une réponse rapidement',
                'items' => [
                    [
                        'label' => 'Recherche instantanée',
                        'text' => 'Tapez un mot-clé dans la barre de recherche en haut (les accents et la casse sont ignorés) pour filtrer en direct concepts, formats, fiches de page et FAQ.',
                    ],
                    [
                        'label' => 'Sommaire latéral',
                        'text' => 'Utilisez le sommaire à gauche pour sauter directement à un format, à une page précise ou aux questions fréquentes.',
                    ],
                ],
            ],
        ],
        'quick_tips' => [
            'Depuis n\'importe quelle page formateur, le bouton « ? Aide » dans la barre supérieure ouvre immédiatement l\'aide de la page en cours.',
        ],
        'faq' => [],
        'include_formats' => false,
    ];
}

/**
 * Retourne l'ensemble des 7 fiches de guides par page formateur.
 *
 * @return array<string, array<string, mixed>>
 */
function getAllPageGuides(): array
{
    return [
        'library' => [
            'key' => 'library',
            'title' => 'Bibliothèque de questionnaires',
            'subtitle' => 'Créez, classez et réutilisez vos modèles en toute indépendance.',
            'url' => '/trainer/library.php',
            'intro' => 'La Bibliothèque est votre espace privé : chaque formateur ne voit que ses propres modèles. Un questionnaire peut être réutilisé pour lancer autant d\'évaluations notées ou de Quiz en direct que vous le souhaitez.',
            'sections' => [
                [
                    'title' => 'Organisation & filtres',
                    'items' => [
                        [
                            'label' => 'Onglets Actifs / En veille / Archivés / Tous',
                            'text' => 'Actif : prêt à être lancé. En veille : brouillon ou sujet temporairement mis de côté. Archivé : conservé en historique sans encombrer la liste principale.',
                        ],
                        [
                            'label' => 'Dossier et recherche',
                            'text' => 'Filtrez instantanément vos modèles par dossier thématique ou par mot-clé (titre, description, tags).',
                        ],
                        [
                            'label' => 'Guide de démarrage',
                            'text' => 'Le bandeau en haut résume le parcours en 3 étapes. Vous pouvez le masquer puis le réafficher depuis le bouton « ? Aide ».',
                        ],
                    ],
                ],
                [
                    'title' => 'Actions sur chaque carte modèle',
                    'items' => [
                        [
                            'label' => 'Lancer une session / Quiz en direct',
                            'text' => 'Ouvre l\'écran de lancement avec ce modèle pré-sélectionné : en mode évaluation notée (EVAL-) ou en mode Quiz en direct d\'entraînement (LIVE-).',
                        ],
                        [
                            'label' => 'Éditer',
                            'text' => 'Charge le modèle complet (avec ses images et fichiers joints) dans l\'éditeur visuel.',
                        ],
                        [
                            'label' => 'Dupliquer & Exporter ZIP',
                            'text' => 'Dupliquer crée une copie indépendante en veille (pratique pour une variante de sujet). Exporter ZIP télécharge une archive sans perte (questions.json + images + fichiers joints).',
                        ],
                        [
                            'label' => 'Mettre en veille / Archiver / Supprimer',
                            'text' => 'Supprimer un modèle ne supprime jamais les sessions déjà lancées ni les copies élèves (les médias sont copiés lors du lancement).',
                        ],
                    ],
                ],
                [
                    'title' => 'Import direct dans la Bibliothèque',
                    'items' => [
                        [
                            'label' => 'Importer CSV / JSON / ZIP',
                            'text' => 'Ajoutez directement un fichier .csv (;), .json ou un pack .zip complet (avec images et fichiers joints dans files/) sans passer par l\'éditeur.',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Conservez vos modèles en « En veille » pendant la préparation et passez-les en « Actif » une fois relus.',
                'Utilisez des dossiers simples (ex. Bureautique, Réseau, Sécurité) et des tags courts pour retrouver vite vos sujets.',
            ],
            'faq' => [
                [
                    'q' => 'Si je supprime un modèle, est-ce que je perds les copies des élèves ?',
                    'a' => 'Non. Lorsqu\'une session est lancée, toutes les questions, images et pièces jointes sont copiées de manière indépendante dans la session.',
                ],
                [
                    'q' => 'Puis-je partager un questionnaire avec un collègue ?',
                    'a' => 'Oui : les espaces formateurs étant strictement privés, utilisez « Exporter ZIP » puis transmettez le fichier .zip à votre collègue qui pourra l\'importer dans sa propre bibliothèque.',
                ],
            ],
            'include_formats' => false,
        ],
        'editor' => [
            'key' => 'editor',
            'title' => 'Éditeur visuel de questionnaire',
            'subtitle' => 'Construisez ou ajustez des questions dans les 10 formats.',
            'url' => '/trainer/editor.php',
            'intro' => 'L\'éditeur permet de créer un questionnaire de zéro, d\'éditer un modèle de votre bibliothèque ou d\'importer un fichier existant (.csv, .json, .zip), puis d\'enregistrer, exporter ou lancer immédiatement une session.',
            'sections' => [
                [
                    'title' => 'Barre collante & actions globales',
                    'items' => [
                        [
                            'label' => 'Compteurs en direct',
                            'text' => 'Suivez en permanence le nombre de questions, le total des points, la durée globale estimée/configurée et le mode (nouveau modèle ou édition d\'un modèle existant).',
                        ],
                        [
                            'label' => 'Importer un fichier / Repartir de zéro',
                            'text' => 'Chargez un .csv, .json ou .zip dans l\'éditeur pour le modifier visuellement. « Repartir de zéro » vide uniquement le brouillon de l\'éditeur sans rien supprimer dans votre bibliothèque.',
                        ],
                        [
                            'label' => 'Enregistrer en bibliothèque',
                            'text' => 'Sauvegarde le titre, le dossier, les tags, la durée globale, le seuil d\'acquisition, les questions et les médias dans votre espace privé.',
                        ],
                    ],
                ],
                [
                    'title' => 'Paramètres par question',
                    'items' => [
                        [
                            'label' => 'Points & Explication pédagogique',
                            'text' => 'Définissez le barème de chaque question (décimales acceptées). L\'explication est masquée pendant l\'épreuve mais affichée en restitution détaillée ou lors de la révélation d\'un Quiz en direct.',
                        ],
                        [
                            'label' => 'Image & fichier joint à télécharger',
                            'text' => 'Associez une image (obligatoire pour Hotspot) et/ou un fichier de travail à télécharger (Excel, PDF, Word, CSV, ZIP, etc. jusqu\'à 10 Mo). Les images sont automatiquement optimisées en WebP à l\'enregistrement (max 1600 px, sans décaler les zones Hotspot).',
                        ],
                        [
                            'label' => 'Autoriser la sortie d\'écran',
                            'text' => 'Cochez cette option sur une question nécessitant d\'ouvrir Excel, un lecteur PDF ou un autre logiciel afin qu\'aucune sortie d\'écran ne soit comptabilisée pendant cette question.',
                        ],
                        [
                            'label' => 'Options avancées de lancement direct',
                            'text' => 'La carte « Créer une session directement » propose en replié le code session personnalisé, le barème cible, le tirage aléatoire et le mélange des questions/choix.',
                        ],
                    ],
                ],
                [
                    'title' => 'Exports disponibles',
                    'items' => [
                        [
                            'label' => 'Export ZIP All-in-One (recommandé)',
                            'text' => 'Pack complet sans perte contenant questions.json, toutes les images et tous les fichiers joints (dans files/).',
                        ],
                        [
                            'label' => 'Export JSON / CSV',
                            'text' => 'JSON préserve exactement les 10 formats. CSV est pratique pour un aperçu rapide dans Excel (UTF-8, séparateur point-virgule).',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Privilégiez la durée globale plutôt que des chronos individuels par question pour éviter de stresser inutilement les apprenants.',
                'Cliquez sur le bouton « Guide des 10 formats » dans la barre d\'outils pour ouvrir directement le mémo complet (dont Cercle, Rectangle, Polygone et Multi-zones OU).',
            ],
            'faq' => [
                [
                    'q' => 'Mes modifications sont-elles sauvegardées si je ferme l\'onglet ?',
                    'a' => 'Un brouillon local est conservé dans votre navigateur, mais pensez à cliquer sur « Enregistrer dans la Bibliothèque » pour sauvegarder durablement sur le serveur (avec vos images et fichiers joints).',
                ],
                [
                    'q' => 'Comment autoriser plusieurs endroits cliquables sur une image Hotspot ?',
                    'a' => 'Utilisez la barre « Zone 1, Zone 2... » au-dessus de l\'image et cliquez sur « + Ajouter une zone » (jusqu\'à 20 zones en logique OU). La zone active est en rouge et les autres en bleu pointillé.',
                ],
                [
                    'q' => 'Quel format d\'export choisir pour archiver un questionnaire avec images ?',
                    'a' => 'Choisissez « Exporter ZIP All-in-One » : il embarque questions.json, toutes les images et les pièces jointes sans aucune perte.',
                ],
            ],
            'include_formats' => true,
        ],
        'import' => [
            'key' => 'import',
            'title' => 'Sessions & Suivi en direct',
            'subtitle' => 'Lancez une évaluation notée (EVAL-) ou un Quiz en direct (LIVE-) et pilotez vos classes.',
            'url' => '/trainer/import.php',
            'intro' => 'Cette page centralise le lancement de nouvelles sessions (depuis la bibliothèque ou par import direct), la projection du QR code, le tableau de bord en direct des élèves et l\'accès aux corrections et exports.',
            'sections' => [
                [
                    'title' => 'Choisir le bon mode de lancement',
                    'items' => [
                        [
                            'label' => 'Évaluation notée (code EVAL-...)',
                            'text' => 'Identification Nom + Prénom, correction serveur, suivi optionnel des sorties d\'écran, restitution configurable (masquée, note seule, détaillée), exports CSV/PDF/ZIP.',
                        ],
                        [
                            'label' => 'Quiz en direct — Entraînement (code LIVE-...)',
                            'text' => 'Pseudonyme libre, sans note officielle ni suivi de sortie d\'écran, piloté question par question depuis le projecteur formateur (avec mode ludique optionnel).',
                        ],
                    ],
                ],
                [
                    'title' => 'Réglages essentiels & options avancées',
                    'items' => [
                        [
                            'label' => 'Restitution élève (feedback_mode)',
                            'text' => 'Masquée : simple confirmation d\'envoi. Note seule : score, pourcentage et Acquis/Non acquis. Détaillée : ajoute le corrigé question par question, les explications et les visuels Hotspot.',
                        ],
                        [
                            'label' => 'Sorties d\'écran (mode évaluation)',
                            'text' => '0 pt sur la question quittée (recommandé), Enregistrer sans pénalité (journalisation informative), ou Désactivé.',
                        ],
                        [
                            'label' => 'Options avancées (repliées)',
                            'text' => 'Code session personnalisé, barème cible (scale_to, ex. sur 20), seuil d\'acquisition (%), tirage aléatoire de N questions par copie (question_draw_count), tolérance de focus (ms), mélange des questions et des choix.',
                        ],
                    ],
                ],
                [
                    'title' => 'Suivi en direct & gestion des copies',
                    'items' => [
                        [
                            'label' => 'Tableau de bord temps réel (4 s) & 1/3 temps',
                            'text' => 'Affiche le statut En ligne / Inactif / Soumise, la barre de progression, la question en cours, les sorties d\'écran signalées, le badge « À corriger » et les statistiques de réussite par question (rouge si < 50 %). Sous le nom de chaque élève en cours, cochez « 1/3 temps » pour adapter immédiatement son chronomètre (en direct sous 6 s) et la limite serveur.',
                        ],
                        [
                            'label' => 'QR code plein écran & partage',
                            'text' => 'Cliquez sur le QR code pour l\'agrandir en plein écran (scan de loin), copiez le lien direct, téléchargez le PNG, imprimez la fiche QR ou filtrez la liste de vos sessions (Toutes / Évaluations notées / Quiz en direct).',
                        ],
                        [
                            'label' => 'Clôturer vs Purger (RGPD)',
                            'text' => 'Clôturer bloque temporairement les nouveaux départs tout en gardant les copies et exports. Purger supprime définitivement la session, les copies et ses médias associés.',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Utilisez « Réinit. copie » si un élève s\'est trompé de nom ou a eu un incident technique majeur et doit repasser l\'épreuve.',
                'Exportez le CSV ou le Pack ZIP des copies avant d\'effectuer une purge RGPD.',
            ],
            'faq' => [
                [
                    'q' => 'Pourquoi un élève apparaît-il « Inactif » alors qu\'il passe l\'épreuve ?',
                    'a' => 'Le statut passe en « En ligne » dès qu\'un signal régulier (heartbeat) est reçu dans les 20 dernières secondes. Une mise en veille écran ou une micro-coupure Wi-Fi le fait passer temporairement en « Inactif » sans perdre ses réponses.',
                ],
                [
                    'q' => 'Le tirage aléatoire garantit-il le même nombre de questions à chaque élève ?',
                    'a' => 'Oui : si vous indiquez N (ex. 10 sur une banque de 25), chaque tentative tire exactement N questions distinctes et la note maximale est calculée sur ce sous-ensemble.',
                ],
            ],
            'include_formats' => false,
        ],
        'live' => [
            'key' => 'live',
            'title' => 'Quiz en direct — Projecteur & Pilotage',
            'subtitle' => 'Animez une séance interactive question par question au tableau.',
            'url' => '/trainer/live.php',
            'intro' => 'Cet écran plein format est pensé pour la vidéoprojection. Il synchronise en direct les téléphones des participants sur un rythme unique piloté par le formateur, sans suivi de sortie d\'écran.',
            'sections' => [
                [
                    'title' => 'Les 4 phases de la séance',
                    'items' => [
                        [
                            'label' => '1. Salle d\'attente (Lobby)',
                            'text' => 'Affiche le QR code (cliquable pour l\'agrandir en plein écran si des retardataires arrivent), le code LIVE-XXXXXX et les pastilles des pseudonymes. Cliquez sur la croix d\'une pastille pour retirer un pseudo.',
                        ],
                        [
                            'label' => '2. Question ouverte',
                            'text' => 'Projette l\'énoncé, l\'image éventuelle et le compteur de réponses reçues. Les pastilles des participants passent au vert dès leur envoi (sans révéler leur réponse).',
                        ],
                        [
                            'label' => '3. Révélation',
                            'text' => 'Dévoile les résultats collectifs (barres horizontales, mur anonyme de cartes pour les questions ouvertes, nuage de clics + zones sur Hotspot, réponses fréquentes groupées), la réponse attendue, l\'explication et le Top 5 si le mode ludique est actif.',
                        ],
                        [
                            'label' => '4. Fin du quiz',
                            'text' => 'Affiche le podium final (si mode ludique) et le taux de réussite par question (les notions sous 50 % sont surlignées pour guider le débriefing).',
                        ],
                    ],
                ],
                [
                    'title' => 'Barre de pilotage & raccourcis clavier',
                    'items' => [
                        [
                            'label' => 'Boutons contextuels',
                            'text' => 'Démarrer le quiz, Clore & Révéler, +15 s (visible uniquement si un chrono est actif sur la question), Voir / Masquer les votes (sans montrer la bonne réponse), Question suivante / Terminer, Plein écran.',
                        ],
                        [
                            'label' => 'Raccourcis clavier',
                            'text' => 'Espace ou Flèche droite : avancer à l\'étape suivante. Touche V : afficher/masquer les votes en cours. Touche F : basculer en plein écran. Touche Échap : fermer la modale d\'aide ou l\'agrandissement du QR.',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Le bouton « Voir les votes » permet de créer de la discussion en classe sans jamais trahir la bonne réponse avant la révélation.',
                'En fin de séance, utilisez « Recommencer ce quiz » pour relancer le même sujet avec le groupe suivant (les pseudos sont conservés et les scores remis à zéro).',
            ],
            'faq' => [
                [
                    'q' => 'Pourquoi le bouton « +15 s » n\'apparaît-il pas ?',
                    'a' => 'En mode « Libre — pilotage manuel », aucun compte à rebours ne tourne : vous décidez librement du moment où vous révélez la réponse.',
                ],
                [
                    'q' => 'Les retardataires peuvent-ils rejoindre le quiz une fois démarré ?',
                    'a' => 'Oui : tant que le quiz n\'est pas terminé ni clôturé, ils peuvent scanner le QR code ou saisir le code LIVE-XXXXXX et participer dès la question en cours.',
                ],
                [
                    'q' => 'Les réponses des questions ouvertes affichent-elles le nom des élèves ?',
                    'a' => 'Non. Le mur de cartes affiché au tableau est totalement anonymisé afin de favoriser la prise de parole sans gêne.',
                ],
            ],
            'include_formats' => false,
        ],
        'grade' => [
            'key' => 'grade',
            'title' => 'Correction manuelle & ajustements',
            'subtitle' => 'Notez les questions ouvertes et ajustez toute réponse auto-corrigée.',
            'url' => '/trainer/grade.php',
            'intro' => 'Cet écran rassemble les copies d\'une session pour noter les réponses ouvertes et, si besoin, revenir sur n\'importe quelle question auto-corrigée (y compris après une sortie d\'écran ou sur un clic Hotspot limite).',
            'sections' => [
                [
                    'title' => 'Noter les questions ouvertes',
                    'items' => [
                        [
                            'label' => 'Barème & grille interne',
                            'text' => 'Consultez la réponse rédigée par l\'élève ainsi que vos critères de correction (rubric) qui restent privés.',
                        ],
                        [
                            'label' => 'Boutons rapides 0 pt et Max (champ vide = En attente)',
                            'text' => 'Remplissez instantanément le champ de score à 0 ou au maximum de points, ou saisissez une note intermédiaire (décimales acceptées, pas de 0,01). Laisser vide le champ d\'une question ouverte non encore notée la conserve « En attente » sans la forcer à 0.',
                        ],
                        [
                            'label' => 'Commentaire correcteur',
                            'text' => 'Le commentaire saisi est affiché à l\'élève en restitution détaillée et inclus dans le rapport PDF ainsi que dans l\'export CSV.',
                        ],
                    ],
                ],
                [
                    'title' => 'Questions corrigées automatiquement (ajustables)',
                    'items' => [
                        [
                            'label' => 'Revue visuelle Hotspot',
                            'text' => 'Pour chaque question Hotspot avec image, visualisez les zones attendues en vert et l\'épingle exacte du clic élève.',
                        ],
                        [
                            'label' => 'Valider (Max) / Invalider (0) / Ajuster',
                            'text' => 'Forcez la note d\'une question précise avec ou sans commentaire. Le badge « Ajustée manuellement » signale votre intervention.',
                        ],
                        [
                            'label' => 'Priorité sur la pénalité de sortie d\'écran',
                            'text' => 'Si une question a reçu 0 pt suite à une sortie d\'écran justifiée, votre note manuelle prévaut toujours tout en conservant la trace horodatée dans l\'historique.',
                        ],
                        [
                            'label' => 'Rétablir note auto',
                            'text' => 'Annule votre ajustement manuel sur une question et réapplique la correction automatique (ainsi que la règle de sortie d\'écran de la session).',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Pensez à cliquer sur « Enregistrer les notes et recalculer le total » après avoir saisi plusieurs scores : la note globale, la note ramenée (scale_to) et le statut Acquis/Non acquis sont recalculés immédiatement (toute question ouverte laissée vide reste « En attente »).',
                'Les lignes auto-corrigées que vous ne modifiez pas ne sont pas marquées « Ajustée manuellement ».',
            ],
            'faq' => [
                [
                    'q' => 'Comment valider une réponse texte avec une petite faute de frappe ?',
                    'a' => 'Ouvrez la section « Autres questions corrigées automatiquement (ajustables) », ajoutez un commentaire si souhaité et cliquez sur « Valider (Max) » (ou saisissez une note partielle puis enregistrez).',
                ],
                [
                    'q' => 'Comment lever un 0 pt après une sortie d\'écran justifiée ?',
                    'a' => 'Cliquez sur « Valider (Max) » (ou saisissez les points souhaités) : la note manuelle remplace immédiatement le 0 pt, tandis que la journalisation horodatée reste conservée pour traçabilité.',
                ],
            ],
            'include_formats' => false,
        ],
        'report' => [
            'key' => 'report',
            'title' => 'Rapports imprimables, PDF & Pack ZIP',
            'subtitle' => 'Générez des bilans individuels, collectifs ou des archives autonomes hors ligne.',
            'url' => '/trainer/report.php',
            'intro' => 'Cette page produit des comptes rendus prêts à imprimer ou à archiver en PDF au format A4 (incluant le logo de votre établissement, les statistiques, les visuels Hotspot et les commentaires correcteur).',
            'sections' => [
                [
                    'title' => 'Trois formats de restitution',
                    'items' => [
                        [
                            'label' => 'Copie individuelle corrigée',
                            'text' => 'En-tête établissement, identité, badge « Aménagement : 1/3 temps » si actif, note brute et ramenée, badge Acquis / Non acquis, récapitulatif des sorties d\'écran, détail question par question (réponse élève, réponse attendue, explication, visuel Hotspot, commentaire).',
                        ],
                        [
                            'label' => 'Synthèse de classe',
                            'text' => 'Indicateurs clés (moyenne, taux de réussite, sorties d\'écran), classement des apprenants et barres de réussite par question pour repérer immédiatement les notions à revoir.',
                        ],
                        [
                            'label' => 'Toutes les copies (PDF unique)',
                            'text' => 'Regroupe toutes les copies soumises par ordre alphabétique avec un saut de page automatique entre chaque élève pour imprimer ou enregistrer en un seul fichier PDF.',
                        ],
                    ],
                ],
                [
                    'title' => 'Pack copies (.zip) & Export CSV',
                    'items' => [
                        [
                            'label' => 'Pack copies (.zip)',
                            'text' => 'Télécharge une archive ZIP contenant 1 fichier HTML autonome par élève (CSS, logo et images Hotspot embarqués) ainsi que la synthèse de classe. Idéal pour archiver durablement ou remettre individuellement chaque copie hors ligne.',
                        ],
                        [
                            'label' => 'Exporter CSV (Excel)',
                            'text' => 'Génère un tableur UTF-8 avec BOM (séparateur point-virgule), prêt à ouvrir dans Microsoft Excel ou LibreOffice Calc, incluant la colonne « Aménagement » (1/3 temps), les commentaires et les détails de sortie d\'écran.',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Dans la fenêtre d\'impression du navigateur, choisissez « Enregistrer au format PDF » et désactivez « En-têtes et pieds de page » pour un rendu A4 irréprochable.',
                'Téléchargez le Pack copies (.zip) et le CSV avant toute purge RGPD de la session.',
            ],
            'faq' => [
                [
                    'q' => 'Les fichiers du Pack copies (.zip) fonctionnent-ils sans connexion Internet ni serveur ?',
                    'a' => 'Oui. Chaque fichier HTML embarque son style CSS, le logo et les images Hotspot nécessaires pour s\'ouvrir directement dans n\'importe quel navigateur.',
                ],
                [
                    'q' => 'Pourquoi une question porte-t-elle le badge « Ajustée manuellement » ?',
                    'a' => 'Ce badge indique que le formateur est intervenu manuellement sur le score ou le commentaire de cette question après la correction automatique.',
                ],
            ],
            'include_formats' => false,
        ],
        'admin' => [
            'key' => 'admin',
            'title' => 'Administration & Logo',
            'subtitle' => 'Gérez les comptes formateurs, le code d\'invitation et l\'identité visuelle.',
            'url' => '/trainer/admin.php',
            'intro' => 'Cette page est réservée aux comptes administrateurs. Elle contrôle l\'accès à la plateforme, la politique d\'inscription des formateurs et le logo affiché sur l\'ensemble des écrans et rapports.',
            'sections' => [
                [
                    'title' => 'Inscriptions & code d\'invitation',
                    'items' => [
                        [
                            'label' => 'Ouvrir / fermer les inscriptions',
                            'text' => 'Active ou désactive le formulaire public d\'auto-inscription (/trainer/register.php). Par défaut, l\'auto-inscription est désactivée tant qu\'elle n\'est pas explicitement activée en configuration ou ici.',
                        ],
                        [
                            'label' => 'Code d\'invitation',
                            'text' => 'Définissez ou générez aléatoirement le code requis lors de l\'inscription d\'un nouveau formateur (8 caractères minimum lorsque les inscriptions sont ouvertes).',
                        ],
                    ],
                ],
                [
                    'title' => 'Gestion des comptes formateurs',
                    'items' => [
                        [
                            'label' => 'Créer un compte manuellement',
                            'text' => 'Créez un compte formateur ou administrateur sans ouvrir l\'auto-inscription publique.',
                        ],
                        [
                            'label' => 'Désactiver / Réactiver & Changer MDP',
                            'text' => 'Bloquez temporairement l\'accès d\'un compte ou réinitialisez son mot de passe (8 caractères minimum) : toute autre session ouverte sur ce compte est immédiatement invalidée (incrément de session_version). Vous ne pouvez pas désactiver votre propre compte administrateur.',
                        ],
                        [
                            'label' => 'Mon mot de passe',
                            'text' => 'Modifiez votre mot de passe administrateur directement depuis la section dédiée (remplacez impérativement le mot de passe d\'exemple en production). Les autres sessions ouvertes sur votre compte sont invalidées automatiquement.',
                        ],
                    ],
                ],
                [
                    'title' => 'Logo d\'établissement & Sauvegarde',
                    'items' => [
                        [
                            'label' => 'Personnaliser le logo',
                            'text' => 'Importez un fichier PNG, JPG, WebP ou GIF (max 2 Mo). Il est optimisé automatiquement en WebP (max 600 px, transparence et GIF animés préservés) et remplace immédiatement le badge bleu par défaut « K » sur toutes les pages élèves, formateurs, Quiz en direct et rapports PDF.',
                        ],
                        [
                            'label' => 'Optimisation automatique des images (WebP)',
                            'text' => 'Toutes les images ajoutées ou importées sont automatiquement converties en WebP (max 1600 px) lorsque cela réduit leur taille, sans jamais décaler les zones cliquables Hotspot. Un bouton permet d\'optimiser rétroactivement les images déjà stockées (les sessions actives sont ignorées par précaution).',
                        ],
                        [
                            'label' => 'Sauvegarde intégrale (.zip) & chiffrement AES-256',
                            'text' => 'Téléchargez en 1 clic un snapshot cohérent SQLite (VACUUM INTO) + logo + images + fichiers joints + manifeste SHA-256. Un interrupteur permet d\'activer/désactiver le chiffrement AES-256 par défaut (mot de passe jamais stocké sur le serveur, compatible 7-Zip et Windows 11). Pour inclure aussi config.local.yml et automatiser par cron, lancez scripts/backup_etablissement.sh --with-config --encrypt.',
                        ],
                        [
                            'label' => 'Restauration sécurisée (.zip)',
                            'text' => 'Dans la zone sensible sous la sauvegarde, importez une archive .zip valide (avec son mot de passe si elle est chiffrée AES-256), votre mot de passe admin et le mot RESTAURER. L\'intégrité SQLite et le SHA-256 sont vérifiés, une copie de secours data/pre_restore_*.zip est créée automatiquement, puis vous êtes reconnecté.',
                        ],
                    ],
                ],
            ],
            'quick_tips' => [
                'Pensez à renouveler le code d\'invitation après l\'intégration d\'une nouvelle équipe pédagogique.',
                'Chaque compte formateur dispose d\'une bibliothèque et de sessions strictement isolées des autres comptes.',
            ],
            'faq' => [
                [
                    'q' => 'Un administrateur peut-il voir les questionnaires privés des autres formateurs ?',
                    'a' => 'Non. L\'administrateur gère les comptes, les réglages d\'inscription et le logo, mais les questionnaires et sessions de chaque formateur restent strictement privés.',
                ],
                [
                    'q' => 'Quel format de logo donne le meilleur rendu sur les rapports PDF ?',
                    'a' => 'Un logo PNG ou WebP sur fond transparent, de forme carrée ou légèrement horizontale, inférieur à 2 Mo. Il est automatiquement converti en WebP optimisé (max 600 px) en conservant la transparence.',
                ],
                [
                    'q' => 'Que contient exactement la sauvegarde intégrale et comment la restaurer ?',
                    'a' => 'L\'archive .zip contient la base SQLite complète (comptes, réglages, bibliothèques, sessions, copies, Quiz en direct), le logo, les images, les fichiers joints et un manifeste SHA-256. Pour restaurer, dépliez la zone sensible « Restaurer depuis une sauvegarde », choisissez l\'archive, saisissez votre mot de passe admin et le mot RESTAURER. Une copie de secours data/pre_restore_*.zip est créée automatiquement avant remplacement.',
                ],
                [
                    'q' => 'Le bouton « Optimiser les images existantes en WebP » est-il sans risque ?',
                    'a' => 'Oui. Seules les images qui deviennent plus légères (ou dépassent 1600 px) sont converties, les GIF animés sont conservés, les sessions actives (ouvertes) sont ignorées par précaution et les références en base sont mises à jour automatiquement. Les zones Hotspot étant en pourcentage, elles restent parfaitement alignées.',
                ],
            ],
            'include_formats' => false,
        ],
    ];
}

/**
 * Les 10 concepts clés du Guide général.
 *
 * @return array<int, array{title:string,text:string,keywords:string}>
 */
function getGeneralGuideCoreConcepts(): array
{
    return [
        [
            'title' => '1. Parcours en 3 étapes',
            'text' => '1) Créez ou importez un questionnaire modèle dans la Bibliothèque (ou l\'Éditeur). 2) Lancez une session (Évaluation notée EVAL- ou Quiz en direct LIVE-) et projetez le QR code. 3) Suivez le groupe en direct, corrigez si besoin les questions ouvertes et exportez vos bilans (CSV, PDF ou Pack ZIP).',
            'keywords' => 'parcours etapes demarrer debuter workflow qr code',
        ],
        [
            'title' => '2. Modèle vs Session (indépendance totale)',
            'text' => 'Un modèle de la Bibliothèque est un gabarit réutilisable. Dès que vous lancez une session, les questions, images et pièces jointes sont copiées de façon autonome : modifier ou supprimer un modèle ne casse jamais une session déjà lancée ni les copies élèves.',
            'keywords' => 'modele session copie supprimer bibliotheque independant tirage scale_to bareme',
        ],
        [
            'title' => '3. Statuts de la Bibliothèque (Actif / En veille / Archivé)',
            'text' => 'Actif : modèle validé et prêt à être lancé. En veille : brouillon en cours de préparation ou mis temporairement de côté. Archivé : conservé pour référence historique sans encombrer la vue courante.',
            'keywords' => 'statut actif veille archive brouillon organisation',
        ],
        [
            'title' => '4. Évaluation notée (EVAL-) vs Quiz en direct (LIVE-)',
            'text' => 'Évaluation notée (EVAL-) : nominative (Nom + Prénom), rythme individuel, correction serveur, suivi optionnel des sorties d\'écran et exports officiels. Quiz en direct (LIVE-) : pseudonyme libre, rythme collectif synchronisé au tableau, sans note officielle ni suivi de sortie d\'écran (podium ludique en option).',
            'keywords' => 'evaluation quiz direct eval live difference entrainement',
        ],
        [
            'title' => '5. Sorties d\'écran (global & par question)',
            'text' => 'En mode Évaluation notée, vous choisissez une politique globale : 0 pt sur la question quittée, Enregistrer sans pénalité, ou Désactivé (avec tolérance anti-rebond en ms). Si une question exige d\'ouvrir Excel, un PDF ou un logiciel externe, cochez « Autoriser la sortie d\'écran » sur cette question précise.',
            'keywords' => 'sortie ecran focus excel pdf logiciel externe tolerance penalite',
        ],
        [
            'title' => '6. Clôturer vs Purger (RGPD)',
            'text' => 'Clôturer ferme l\'accès aux nouveaux départs tout en conservant les copies, statistiques et exports. Purger efface définitivement la session, les copies, les réponses et ses médias copiés : à effectuer après archivage de vos bilans pour respecter la minimisation RGPD.',
            'keywords' => 'cloturer purger rgpd supprimer donnees conservation',
        ],
        [
            'title' => '7. Correction, reprise manuelle & exports groupés',
            'text' => 'Les questions ouvertes se corrigent dans grade.php, où vous pouvez aussi ajuster manuellement toute question auto-corrigée (avec revue visuelle des clics Hotspot). Côté archivage : CSV Excel (BOM UTF-8), synthèse de classe, PDF unique regroupant toutes les copies (1 élève par page) et Pack ZIP autonome (HTML hors ligne + images + logo).',
            'keywords' => 'correction manuelle ajustement export csv pdf zip autonome pack copies',
        ],
        [
            'title' => '8. Multi-formateurs, code d\'invitation & logo d\'établissement',
            'text' => 'Chaque formateur dispose de son propre compte isolé (créé manuellement par l\'admin ou via auto-inscription protégée par code d\'invitation). Depuis Administration, l\'admin peut remplacer le badge bleu « K » par le logo de l\'établissement (PNG/JPG/WebP/GIF, max 2 Mo) sur toute la plateforme et les PDF.',
            'keywords' => 'multi formateurs compte invite code invitation admin logo etablissement branding',
        ],
        [
            'title' => '9. Sauvegarde, chiffrement, restauration & images WebP',
            'text' => 'Depuis Administration, téléchargez en 1 clic une sauvegarde intégrale (.zip vérifié par SHA-256, chiffrement AES-256 optionnel par mot de passe) et restaurez-la si besoin (mot de passe admin + mot RESTAURER, copie de secours automatique). Toutes les images sont automatiquement converties en WebP léger (max 1600 px) sans jamais décaler les zones Hotspot.',
            'keywords' => 'sauvegarde restauration backup restore zip aes chiffrement mot de passe webp image optimisation poids chargement',
        ],
        [
            'title' => '10. Accessibilité : 1/3 temps & mode OpenDyslexic',
            'text' => 'Dans le suivi en direct d\'une évaluation, cochez « 1/3 temps » sous le nom d\'un élève : son chronomètre et la limite serveur s\'adaptent automatiquement (+1/3 de durée) et la mention apparaît sur le PDF/CSV. Côté élève, un bouton « OpenDyslexic » (police locale auto-hébergée SIL OFL) est disponible sur l\'accueil, les évaluations et les Quiz en direct.',
            'keywords' => 'tiers temps 1/3 temps amenagement handicap dyslexie opendyslexic police accessibilite',
        ],
    ];
}

/**
 * Foire aux questions complète (répartie en 5 thèmes).
 *
 * @return array<int, array{theme:string,q:string,a:string,keywords:string}>
 */
function getGeneralFaq(): array
{
    return [
        // Thème 1 : Création & formats
        [
            'theme' => 'Création & formats',
            'q' => 'Quelle est la différence entre Cercle, Rectangle et Polygone libre en Hotspot ?',
            'a' => 'Le Cercle convient à un bouton, une icône ronde ou un point précis. Le Rectangle est idéal pour un menu, une cellule ou un bloc d\'interface. Le Polygone libre (3 à 100 sommets) permet d\'épouser exactement une forme irrégulière, oblique ou complexe sur un plan ou un schéma.',
            'keywords' => 'hotspot cercle rectangle polygone forme image',
        ],
        [
            'theme' => 'Création & formats',
            'q' => 'Comment accepter plusieurs zones cliquables valides sur une même image Hotspot ?',
            'a' => 'Dans l\'éditeur, cliquez sur « + Ajouter une zone » dans la barre Zone 1, Zone 2... (jusqu\'à 20 zones en logique OU). Vous pouvez combiner cercle, rectangle et polygone : la zone active est en rouge, les autres en bleu pointillé. Il suffit que l\'élève clique dans l\'une d\'elles pour obtenir tous les points.',
            'keywords' => 'hotspot multi zones ou plusieurs valides',
        ],
        [
            'theme' => 'Création & formats',
            'q' => 'Comment écrire rapidement un texte à trous (fill_blanks) ?',
            'a' => 'Insérez directement les réponses dans l\'énoncé entre doubles crochets, par exemple : « Le protocole [[HTTPS]] utilise le port [[443]]. », puis cliquez sur « Auto-détecter depuis l\'énoncé ». Vous pouvez aussi utiliser {{blank}} ou ___ et saisir les variantes acceptées séparées par « | ».',
            'keywords' => 'texte a trous fill_blanks blank crochets detecter',
        ],
        [
            'theme' => 'Création & formats',
            'q' => 'Comment joindre un fichier Excel ou PDF sans pénaliser les sorties d\'écran ?',
            'a' => 'Ajoutez le fichier dans le champ « Fichier joint à télécharger » de la question (max 10 Mo), puis cochez « Autoriser la sortie d\'écran » sur cette même question. Les apprenants pourront ouvrir le fichier dans Excel ou leur lecteur PDF sans aucune alerte ni pénalité.',
            'keywords' => 'excel pdf piece jointe fichier sortie ecran autoriser',
        ],
        [
            'theme' => 'Création & formats',
            'q' => 'Quelle différence entre la skill ZIP (`klasquiz-create-zip`) et la skill JSON sans script (`klasquiz-create-json`) ?',
            'a' => 'La skill `klasquiz-create-zip` (pour agents avec terminal : Antigravity, Claude Code, Codex, Cursor, Gemini CLI…) exécute un script Python qui valide le schéma V2 et assemble directement un pack `.zip` complet (questions.json + images + fichiers joints dans files/). La skill `klasquiz-create-json` fonctionne sans script (Gemini Web / Gems, ChatGPT, Claude, Mistral…) et génère un fichier `questions.json` V2 prêt à importer avec vos images.',
            'keywords' => 'skill agent skills antigravity claude codex cursor gemini chatgpt web json zip generateur klasquiz',
        ],

        // Thème 2 : Passation & sorties d'écran
        [
            'theme' => 'Passation & sorties d\'écran',
            'q' => 'Que se passe-t-il si un élève perd le Wi-Fi ou ferme son navigateur ?',
            'a' => 'Ses réponses en cours sont sauvegardées en brouillon local dans son navigateur. Dès qu\'il reconnecte son téléphone ou recharge la page, il reprend exactement sa tentative sans rien perdre (tant qu\'elle n\'a pas été soumise).',
            'keywords' => 'wifi coupure connexion fermeture brouillon reprise',
        ],
        [
            'theme' => 'Passation & sorties d\'écran',
            'q' => 'Pourquoi vaut-il mieux utiliser une durée globale plutôt qu\'un chrono par question ?',
            'a' => 'Un chrono global laisse chaque apprenant gérer son rythme (relire, passer une question difficile puis y revenir). Les chronos par question restent possibles techniquement, notamment dans certains Quiz en direct, mais sont déconseillés pour les évaluations notées.',
            'keywords' => 'chrono duree globale temps limite par question',
        ],
        [
            'theme' => 'Passation & sorties d\'écran',
            'q' => 'Comment fonctionne le signalement de sortie d\'écran côté élève ?',
            'a' => 'Lorsqu\'un élève quitte l\'onglet au-delà de la tolérance réglée (par défaut 1 000 ms) sur une question non autorisée, l\'événement est journalisé côté serveur et une notification discrète et neutre s\'affiche. Aucune sortie n\'est enregistrée en mode Quiz en direct ou lorsque la question autorise la sortie d\'écran.',
            'keywords' => 'sortie ecran notification tolerance focus onglet',
        ],
        [
            'theme' => 'Passation & sorties d\'écran',
            'q' => 'Comment activer le 1/3 temps pour un élève en cours d\'épreuve ?',
            'a' => 'Dans « Sessions & Suivi en direct », cochez la case « 1/3 temps » sous le nom de l\'élève en cours. Son chronomètre global (et ses chronos par question s\'ils sont actifs) est automatiquement majoré d\'un tiers sous 6 secondes grâce au heartbeat, la limite serveur est recalculée et la mention « Aménagement : 1/3 temps » apparaît sur le bilan PDF et dans la colonne « Aménagement » du CSV.',
            'keywords' => 'tiers temps 1/3 temps amenagement chrono heartbeat pdf csv',
        ],
        [
            'theme' => 'Passation & sorties d\'écran',
            'q' => 'Comment un élève active-t-il la police adaptée OpenDyslexic ?',
            'a' => 'Un bouton « OpenDyslexic » discret est accessible sur la page d\'accueil, pendant l\'évaluation et dans les Quiz en direct. Le choix est mémorisé localement dans le navigateur de l\'élève (localStorage). La police OpenDyslexic (licence libre SIL OFL) est 100 % auto-hébergée sur le serveur et fonctionne intégralement hors ligne, sans aucun appel Internet.',
            'keywords' => 'opendyslexic dyslexie police accessibilite localstorage hors ligne ofl',
        ],
        [
            'theme' => 'Passation & sorties d\'écran',
            'q' => 'Pourquoi un élève voit-il « session clôturée » en saisissant son code ?',
            'a' => 'La session a été fermée manuellement depuis « Sessions & Suivi en direct ». Cliquez sur « Rouvrir » dans le tableau de vos sessions pour autoriser immédiatement l\'accès aux nouveaux départs.',
            'keywords' => 'session cloturee code refuse rouvrir',
        ],

        // Thème 3 : Quiz en direct (Entraînement)
        [
            'theme' => 'Quiz en direct (Entraînement)',
            'q' => 'Quelle différence concrète entre Quiz en direct et Évaluation notée ?',
            'a' => 'Le Quiz en direct (LIVE-) utilise un pseudonyme libre, progresse question par question au rythme du formateur, ne suit aucune sortie d\'écran et ne produit pas de note officielle. L\'Évaluation notée (EVAL-) identifie les élèves (Nom + Prénom) et archive les résultats en CSV/PDF/ZIP.',
            'keywords' => 'quiz en direct evaluation notee difference live eval',
        ],
        [
            'theme' => 'Quiz en direct (Entraînement)',
            'q' => 'Un élève en retard peut-il rejoindre un Quiz en direct déjà commencé ?',
            'a' => 'Oui. Cliquez sur le QR code projeté pour l\'agrandir un instant en plein écran : le retardataire scanne, choisit son pseudo et intègre immédiatement la question en cours tant que le quiz n\'est pas terminé.',
            'keywords' => 'retardataire rejoindre quiz direct qr code plein ecran',
        ],
        [
            'theme' => 'Quiz en direct (Entraînement)',
            'q' => 'Comment agrandir le QR code pour qu\'il soit lisible du fond de la salle ?',
            'a' => 'Dans la salle d\'attente du Quiz en direct, cliquez directement sur le QR code pour l\'ouvrir en très grand format (fermeture par clic ou touche Échap). Vous pouvez aussi activer le plein écran du projecteur avec la touche F.',
            'keywords' => 'qr code agrandir plein ecran salle fond',
        ],
        [
            'theme' => 'Quiz en direct (Entraînement)',
            'q' => 'Pourquoi le bouton « +15 s » n\'est-il pas visible sur mon Quiz en direct ?',
            'a' => 'Ce bouton n\'apparaît que lorsqu\'un compte à rebours est actif sur la question (chrono fixe 20/30/45/60 s ou chrono défini par question). En mode « Libre — pilotage manuel », vous cliquez simplement sur « Clore & Révéler » quand vous le décidez.',
            'keywords' => '15 secondes chrono bouton masque libre manuel',
        ],
        [
            'theme' => 'Quiz en direct (Entraînement)',
            'q' => 'Comment retirer un pseudonyme inapproprié en Quiz en direct ?',
            'a' => 'Sur la vue projecteur, cliquez sur la petite croix située sur la pastille du pseudonyme concerné. Le participant est retiré immédiatement et invité à rejoindre la séance avec un autre pseudo.',
            'keywords' => 'retirer pseudo kick inapproprie live',
        ],
        [
            'theme' => 'Quiz en direct (Entraînement)',
            'q' => 'Le podium et les points de rapidité sont-ils obligatoires en Quiz en direct ?',
            'a' => 'Non. Par défaut, le mode ludique est décoché pour une séance 100 % pédagogique axée sur le débriefing collectif. Cochez « Activer le mode ludique » au lancement uniquement si vous souhaitez les points de rapidité et le podium Top 5.',
            'keywords' => 'podium ludique points rapidite top 5 optionnel',
        ],

        // Thème 4 : Correction & exports
        [
            'theme' => 'Correction & exports',
            'q' => 'Comment revenir sur une question corrigée automatiquement ?',
            'a' => 'Ouvrez la copie dans « Corriger manuellement » (grade.php), dépliez « Autres questions corrigées automatiquement (ajustables) », utilisez « Valider (Max) », « Invalider (0) » ou saisissez un score précis avec un commentaire. Le bouton « Rétablir note auto » permet de revenir en arrière.',
            'keywords' => 'reprise manuelle ajuster auto corrigee note',
        ],
        [
            'theme' => 'Correction & exports',
            'q' => 'Comment lever un 0 pt attribué après une sortie d\'écran justifiée ?',
            'a' => 'Dans grade.php, retrouvez la question signalée et attribuez la note manuelle souhaitée (ou cliquez sur « Valider (Max) »). La note manuelle prévaut toujours et le total ainsi que le statut Acquis/Non acquis sont recalculés immédiatement.',
            'keywords' => 'lever zero 0 point sortie ecran justifiee',
        ],
        [
            'theme' => 'Correction & exports',
            'q' => 'Où puis-je voir exactement où un élève a cliqué sur une image Hotspot ?',
            'a' => 'L\'image annotée (zones attendues en vert + épingle exacte du clic élève en vert ou rouge) est visible à trois endroits : dans grade.php pour le formateur, sur le rapport individuel / PDF, et dans le retour détaillé élève si le mode « Détaillée » est activé.',
            'keywords' => 'clic eleve hotspot voir epingle image rapport',
        ],
        [
            'theme' => 'Correction & exports',
            'q' => 'Comment télécharger ou imprimer 30 copies en un seul clic ?',
            'a' => 'Depuis « Rapport PDF » d\'une session, cliquez sur « Toutes les copies (PDF) » pour obtenir un document unique prêt à imprimer (1 élève par page), ou sur « Pack copies (.zip) » pour télécharger une archive contenant 1 fichier HTML autonome par élève (images et logo inclus) plus la synthèse de classe.',
            'keywords' => '30 copies groupe pdf unique pack zip telecharger',
        ],

        // Thème 5 : Sécurité & administration
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Puis-je supprimer un modèle de la Bibliothèque sans effacer les sessions déjà passées ?',
            'a' => 'Oui. Les sessions possèdent leur propre copie des questions, des images et des fichiers joints. Supprimer un modèle ne modifie ni les sessions actives, ni les copies archivées, ni les rapports.',
            'keywords' => 'supprimer modele effacer session copies',
        ],
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Comment remplacer le badge bleu « K » par le logo de mon établissement ?',
            'a' => 'Avec un compte administrateur, ouvrez « Admin » puis la section « Logo d\'établissement ». Importez un fichier PNG, JPG, WebP ou GIF (2 Mo max) : le nouveau logo s\'applique aussitôt à toutes les pages élèves, formateurs, Quiz en direct et rapports PDF.',
            'keywords' => 'logo etablissement badge branding remplacer admin',
        ],
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Que faire si le bandeau rouge signale encore le mot de passe admin par défaut ?',
            'a' => 'Modifiez la valeur admin.password dans votre fichier local config.local.yml (ou la variable d\'environnement ADMIN_PASSWORD) puis changez le mot de passe de votre compte dans « Admin -> Changer mon mot de passe administrateur ».',
            'keywords' => 'mot de passe admin defaut securite bandeau rouge config local',
        ],
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Comment sont isolés les comptes formateurs entre eux ?',
            'a' => 'Chaque questionnaire, session, copie, fichier média et export est rattaché à un trainer_id unique. Aucun formateur — même administrateur — ne peut ouvrir, modifier ou exporter les contenus privés d\'un autre compte.',
            'keywords' => 'isolation comptes formateurs prive confidentialite',
        ],
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Comment sauvegarder et restaurer toute la plateforme ?',
            'a' => 'Admin -> « Télécharger la sauvegarde complète (.zip) ». Pour revenir à cet état, dépliez « Restaurer depuis une sauvegarde », sélectionnez l\'archive, saisissez votre mot de passe admin et le mot RESTAURER. L\'intégrité est vérifiée et une copie de secours pre_restore_*.zip est créée avant remplacement. Les scripts scripts/backup_etablissement.sh et scripts/restore_backup.sh permettent d\'automatiser côté serveur.',
            'keywords' => 'sauvegarde restauration backup restore zip cron script',
        ],
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Comment fonctionne le chiffrement AES-256 des sauvegardes ?',
            'a' => 'Dans « Admin -> Sauvegarde intégrale », l\'administrateur peut activer le chiffrement AES-256 par défaut ou ponctuellement lors d\'un téléchargement. Le mot de passe choisi (8 à 128 caractères) n\'est jamais stocké sur le serveur et l\'archive est compatible 7-Zip et Windows 11. Pour restaurer, renseignez ce mot de passe dans le champ dédié (ou via CLI avec --encrypt lors de la sauvegarde et restore_backup.sh).',
            'keywords' => 'chiffrement aes 256 sauvegarde backup mot de passe 7-zip windows 11 encrypt',
        ],
        [
            'theme' => 'Sécurité & administration',
            'q' => 'Pourquoi mon image PNG ou JPG porte-t-elle maintenant l\'extension .webp ?',
            'a' => 'Les images sont automatiquement converties en WebP lorsqu\'elles deviennent plus légères (souvent 30 à 80 % de gain), ce qui accélère le chargement sur les téléphones en classe et allège les sauvegardes. La référence de la question est mise à jour automatiquement, et les zones Hotspot restent alignées.',
            'keywords' => 'webp image png jpg extension conversion optimisation poids',
        ],
    ];
}
