<?php
declare(strict_types=1);

/**
 * Fonctions de normalisation Unicode et parseurs d'import CSV / JSON
 * supportant les 10 formats de questions V2 et la rétrocompatibilité V1.
 */

const QUESTION_TYPES = [
    'single',
    'multiple',
    'text',
    'boolean',
    'numeric',
    'ordering',
    'matching',
    'fill_blanks',
    'open',
    'hotspot',
];

/**
 * Normalisation stricte des réponses texte (utilisée à l'import ET à la correction) :
 * - Conversion en minuscules UTF-8
 * - Suppression des accents et signes diacritiques (Normalizer::FORM_D + \p{Mn})
 * - Suppression des espaces superflus (début/fin + réduction des suites \s+ à 1 espace)
 */
function normalizeTextAnswer(string $input): string
{
    $normalized = preg_replace('/\s+/u', ' ', $input);
    if ($normalized === null) {
        $normalized = $input;
    }
    $normalized = trim($normalized);
    $normalized = mb_strtolower($normalized, 'UTF-8');

    if (class_exists('Normalizer')) {
        $decomposed = Normalizer::normalize($normalized, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $stripped = preg_replace('/\p{Mn}+/u', '', $decomposed);
            if ($stripped !== null) {
                $normalized = $stripped;
            }
        }
    } else {
        $normalized = strtr($normalized, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ì' => 'i', 'í' => 'i',
            'ñ' => 'n',
            'ô' => 'o', 'ö' => 'o', 'ò' => 'o', 'ó' => 'o', 'õ' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
        ]);
    }

    $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
    return trim($normalized);
}

/**
 * Normalise un nom ou prénom pour détecter les doubles soumissions (casse, accents, espaces).
 */
function normalizeIdentityPart(string $value): string
{
    return normalizeTextAnswer($value);
}

/**
 * Nettoie un code de session saisi par le formateur ou l'élève.
 */
function sanitizeSessionCode(string $code): string
{
    $upper = strtoupper(trim($code));
    return preg_replace('/[^A-Z0-9_-]/', '', $upper) ?? '';
}

/**
 * Génère un code de session unique, lisible et facile à saisir au clavier.
 */
function generateUniqueSessionCode(PDO $pdo, string $prefix = 'EVAL'): string
{
    $cleanPrefix = strtoupper(trim($prefix));
    $cleanPrefix = preg_replace('/[^A-Z0-9_-]/', '', $cleanPrefix) ?? '';
    $cleanPrefix = trim($cleanPrefix, '-_');
    if ($cleanPrefix === '') {
        $cleanPrefix = 'EVAL';
    }

    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $len = strlen($alphabet);
    $stmt = $pdo->prepare('SELECT 1 FROM sessions WHERE code = :code LIMIT 1');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 6; $i++) {
            $suffix .= $alphabet[random_int(0, $len - 1)];
        }
        $code = $cleanPrefix . '-' . $suffix;
        $stmt->execute([':code' => $code]);
        if ($stmt->fetchColumn() === false) {
            return $code;
        }
    }

    return $cleanPrefix . '-' . strtoupper(bin2hex(random_bytes(4)));
}

/**
 * S'assure que le contenu importé est en UTF-8 valide sans BOM.
 */
function normalizeImportedEncoding(string $rawContent): string
{
    if (str_starts_with($rawContent, "\xEF\xBB\xBF")) {
        $rawContent = substr($rawContent, 3);
    }

    if (!mb_check_encoding($rawContent, 'UTF-8')) {
        $converted = @mb_convert_encoding($rawContent, 'UTF-8', 'Windows-1252');
        if (is_string($converted)) {
            $rawContent = $converted;
        }
    }

    return $rawContent;
}

/**
 * Parse un nombre décimal (accepte "," ou ".").
 */
function parseDecimalNumber(mixed $raw, string $contextLabel, bool $allowNull = true): ?float
{
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return $allowNull ? null : throw new InvalidArgumentException("{$contextLabel} : valeur numérique requise.");
    }
    if (is_int($raw) || is_float($raw)) {
        return (float) $raw;
    }
    $clean = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', trim((string) $raw)) ?? trim((string) $raw);
    $clean = str_replace(',', '.', $clean);
    if (!is_numeric($clean)) {
        throw new InvalidArgumentException("{$contextLabel} : valeur numérique « {$raw} » invalide.");
    }
    return (float) $clean;
}

/**
 * Parse un nombre de points (accepte "." ou "," en séparateur décimal).
 */
function parseQuestionPoints(string|int|float|null $rawPoints, string $contextLabel): float
{
    if ($rawPoints === null || trim((string) $rawPoints) === '') {
        return 1.0;
    }
    $clean = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', trim((string) $rawPoints)) ?? trim((string) $rawPoints);
    $clean = str_replace(',', '.', $clean);
    if (!is_numeric($clean)) {
        throw new InvalidArgumentException("{$contextLabel} : barème « {$rawPoints} » invalide.");
    }
    $points = round((float) $clean, 2);
    if ($points <= 0.0 || $points > 1000.0) {
        throw new InvalidArgumentException("{$contextLabel} : les points doivent être compris entre 0,01 et 1000.");
    }
    return $points;
}

/**
 * Nettoie et valide un nom de fichier image associé à une question.
 */
function sanitizeImageFilename(mixed $rawImage, string $contextLabel): ?string
{
    if ($rawImage === null) {
        return null;
    }
    $trimmed = trim((string) $rawImage);
    if ($trimmed === '') {
        return null;
    }

    $normalized = str_replace('\\', '/', $trimmed);
    $filename = basename($normalized);
    if ($filename === '' || $filename === '.' || $filename === '..') {
        throw new InvalidArgumentException("{$contextLabel} : nom de fichier image invalide.");
    }

    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        throw new InvalidArgumentException("{$contextLabel} : format d'image « {$filename} » non supporté (attendu : jpg, jpeg, png, gif, webp).");
    }

    return $filename;
}

const ALLOWED_ATTACHMENT_EXTENSIONS = [
    'pdf', 'xlsx', 'xls', 'xlsm', 'ods', 'csv',
    'docx', 'doc', 'odt', 'pptx', 'ppt', 'odp',
    'txt', 'rtf', 'md', 'json', 'xml', 'yaml', 'yml', 'sql',
    'zip', 'svg', 'dxf', 'dwg', 'step', 'stp', 'stl', 'pkt', 'drawio',
    'py', 'c', 'cpp', 'h', 'java',
    'mp3', 'wav', 'mp4',
    'jpg', 'jpeg', 'png', 'gif', 'webp',
];

/**
 * Nettoie et valide un nom de fichier joint à télécharger pour une question.
 */
function sanitizeAttachmentFilename(mixed $rawFile, string $contextLabel): ?string
{
    if ($rawFile === null) {
        return null;
    }
    $trimmed = trim((string) $rawFile);
    if ($trimmed === '') {
        return null;
    }

    $normalized = str_replace('\\', '/', $trimmed);
    $filename = basename($normalized);
    if ($filename === '' || $filename === '.' || $filename === '..') {
        throw new InvalidArgumentException("{$contextLabel} : nom de fichier joint invalide.");
    }

    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
        throw new InvalidArgumentException("{$contextLabel} : format de fichier joint « {$filename} » non autorisé.");
    }

    return $filename;
}

/**
 * Convertit une valeur booléenne issue d'un CSV / JSON / formulaire.
 */
function parseBooleanFlag(mixed $raw): bool
{
    if (is_bool($raw)) {
        return $raw;
    }
    if (is_int($raw) || is_float($raw)) {
        return (int) $raw !== 0;
    }
    $norm = strtolower(trim((string) $raw));
    return in_array($norm, ['1', 'true', 'yes', 'oui', 'vrai', 'on'], true);
}

/**
 * Parse une durée limite en secondes (vide ou 0 = sans limite).
 */
function parseTimeLimitSec(string|int|float|null $rawTime, string $contextLabel): ?int
{
    if ($rawTime === null) {
        return null;
    }
    $clean = str_replace(',', '.', trim((string) $rawTime));
    if ($clean === '' || $clean === '0') {
        return null;
    }
    if (!is_numeric($clean)) {
        throw new InvalidArgumentException("{$contextLabel} : durée « {$rawTime} » invalide (nombre entier de secondes attendu).");
    }
    $seconds = (int) round((float) $clean);
    if ($seconds < 0 || $seconds > 86400) {
        throw new InvalidArgumentException("{$contextLabel} : la durée doit être comprise entre 1 et 86400 secondes.");
    }
    return $seconds === 0 ? null : $seconds;
}

/**
 * Normalise un alias de type de question vers le nom canonique V2.
 */
function normalizeQuestionType(string $rawType): string
{
    $t = strtolower(trim($rawType));
    return match ($t) {
        'qcu' => 'single',
        'qcm' => 'multiple',
        'true_false', 'vrai_faux', 'bool' => 'boolean',
        'number', 'num' => 'numeric',
        'order', 'classement' => 'ordering',
        'match', 'association' => 'matching',
        'blanks', 'texte_trous', 'cloze' => 'fill_blanks',
        'essay', 'ouverte' => 'open',
        'zone', 'image_click' => 'hotspot',
        default => $t,
    };
}

/**
 * Normalise un mode de notation (all_or_nothing | partial | negative).
 */
function normalizeScoringMode(mixed $mode, array $allowed = ['all_or_nothing', 'partial', 'negative']): string
{
    $m = strtolower(trim((string) ($mode ?? 'all_or_nothing')));
    return in_array($m, $allowed, true) ? $m : 'all_or_nothing';
}

/**
 * Parse un champ config (tableau ou chaîne JSON).
 *
 * @return array<string, mixed>
 */
function parseConfigInput(mixed $rawConfig): array
{
    if (is_array($rawConfig)) {
        return $rawConfig;
    }
    if (is_string($rawConfig) && trim($rawConfig) !== '') {
        $decoded = json_decode($rawConfig, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return [];
}

/**
 * Extrait la liste de variantes acceptées pour une réponse texte ou un trou.
 *
 * @return array{raw:array<int,string>,normalized:array<int,string>}
 */
function parseAcceptedTextVariants(mixed $input, string $contextLabel): array
{
    $acceptedRaw = [];
    if (is_array($input) && isset($input['raw']) && is_array($input['raw'])) {
        $input = $input['raw'];
    }
    if (is_array($input)) {
        foreach ($input as $item) {
            $val = trim((string) $item);
            if ($val !== '') {
                $acceptedRaw[] = $val;
            }
        }
    } else {
        foreach (explode('|', (string) $input) as $item) {
            $val = trim($item);
            if ($val !== '') {
                $acceptedRaw[] = $val;
            }
        }
    }

    if (count($acceptedRaw) === 0) {
        throw new InvalidArgumentException("{$contextLabel} : au moins une réponse texte attendue est requise.");
    }

    $normalizedList = [];
    foreach ($acceptedRaw as $variant) {
        $norm = normalizeTextAnswer($variant);
        if ($norm !== '' && !in_array($norm, $normalizedList, true)) {
            $normalizedList[] = $norm;
        }
    }

    if (count($normalizedList) === 0) {
        throw new InvalidArgumentException("{$contextLabel} : les réponses attendues ne peuvent pas être uniquement des espaces.");
    }

    return [
        'raw' => array_values(array_unique($acceptedRaw)),
        'normalized' => $normalizedList,
    ];
}

/**
 * Valide et normalise une liste simple d'options texte.
 *
 * @return array<int, string>
 */
function parseFlatOptionsList(array|string|null $rawOptions): array
{
    $options = [];
    if (is_array($rawOptions)) {
        foreach ($rawOptions as $opt) {
            $trimmed = trim((string) $opt);
            if ($trimmed !== '') {
                $options[] = $trimmed;
            }
        }
    } else {
        foreach (explode('|', (string) $rawOptions) as $opt) {
            $trimmed = trim($opt);
            if ($trimmed !== '') {
                $options[] = $trimmed;
            }
        }
    }
    return $options;
}

/**
 * Valide et normalise une zone unique de hotspot (circle, rect ou polygon) en pourcentages 0..100.
 *
 * @return array<string, mixed>
 */
function validateSingleHotspotZone(array $src, string $contextLabel): array
{
    $shape = strtolower(trim((string) ($src['shape'] ?? 'circle')));
    if (!in_array($shape, ['circle', 'rect', 'polygon'], true)) {
        $shape = 'circle';
    }

    if ($shape === 'polygon') {
        $rawPoints = $src['points'] ?? null;
        if (!is_array($rawPoints) || count($rawPoints) < 3) {
            throw new InvalidArgumentException("{$contextLabel} : un polygone hotspot doit comporter au moins 3 points.");
        }
        if (count($rawPoints) > 100) {
            throw new InvalidArgumentException("{$contextLabel} : un polygone hotspot ne peut pas dépasser 100 points.");
        }
        $cleanPoints = [];
        foreach ($rawPoints as $pIdx => $pt) {
            if (!is_array($pt) || !isset($pt['x'], $pt['y'])) {
                throw new InvalidArgumentException("{$contextLabel} : point #" . ($pIdx + 1) . ' du polygone invalide (x et y requis).');
            }
            $px = parseDecimalNumber($pt['x'], "{$contextLabel} (polygone x)", false);
            $py = parseDecimalNumber($pt['y'], "{$contextLabel} (polygone y)", false);
            if ($px < 0 || $px > 100 || $py < 0 || $py > 100) {
                throw new InvalidArgumentException("{$contextLabel} : les coordonnées du polygone doivent être comprises entre 0 et 100 (%).");
            }
            $cleanPoints[] = ['x' => round($px, 2), 'y' => round($py, 2)];
        }
        return [
            'shape' => 'polygon',
            'points' => $cleanPoints,
        ];
    }

    if ($shape === 'rect') {
        $x = parseDecimalNumber($src['x'] ?? null, "{$contextLabel} (hotspot x)", false);
        $y = parseDecimalNumber($src['y'] ?? null, "{$contextLabel} (hotspot y)", false);
        $w = parseDecimalNumber($src['width'] ?? null, "{$contextLabel} (hotspot width)", false);
        $h = parseDecimalNumber($src['height'] ?? null, "{$contextLabel} (hotspot height)", false);

        if ($x < 0 || $x > 100 || $y < 0 || $y > 100) {
            throw new InvalidArgumentException("{$contextLabel} : les coordonnées x et y du rectangle doivent être comprises entre 0 et 100 (%).");
        }
        if ($w <= 0 || $w > 100 || $h <= 0 || $h > 100) {
            throw new InvalidArgumentException("{$contextLabel} : la largeur et la hauteur du rectangle doivent être comprises entre 0,1 et 100 (%).");
        }
        if ($x + $w > 100.01) {
            $w = max(0.1, 100.0 - $x);
        }
        if ($y + $h > 100.01) {
            $h = max(0.1, 100.0 - $y);
        }

        return [
            'shape' => 'rect',
            'x' => round($x, 2),
            'y' => round($y, 2),
            'width' => round($w, 2),
            'height' => round($h, 2),
        ];
    }

    $x = parseDecimalNumber($src['x'] ?? null, "{$contextLabel} (hotspot x)", false);
    $y = parseDecimalNumber($src['y'] ?? null, "{$contextLabel} (hotspot y)", false);
    $radius = parseDecimalNumber($src['radius'] ?? 10, "{$contextLabel} (hotspot radius)", true) ?? 10.0;

    if ($x < 0 || $x > 100 || $y < 0 || $y > 100) {
        throw new InvalidArgumentException("{$contextLabel} : les coordonnées x et y du hotspot doivent être comprises entre 0 et 100 (%).");
    }
    if ($radius <= 0 || $radius > 100) {
        throw new InvalidArgumentException("{$contextLabel} : le rayon du hotspot doit être compris entre 0,1 et 100 (%).");
    }

    return [
        'x' => round($x, 2),
        'y' => round($y, 2),
        'radius' => round($radius, 2),
        'shape' => 'circle',
    ];
}

/**
 * Normalise une spécification hotspot (mono-zone historique ou multi-zones {"zones": [...]})
 * en une liste plate de zones valides.
 *
 * @return array<int, array<string, mixed>>
 */
function extractHotspotZones(array $spec): array
{
    if (isset($spec['zones']) && is_array($spec['zones'])) {
        $zones = [];
        foreach ($spec['zones'] as $z) {
            if (!is_array($z)) {
                continue;
            }
            if (isset($z['shape']) || isset($z['points']) || (isset($z['x']) && isset($z['y']))) {
                $zones[] = $z;
            }
        }
        return $zones;
    }

    if (isset($spec['shape']) || isset($spec['points']) || (isset($spec['x']) && isset($spec['y']))) {
        return [$spec];
    }

    return [];
}

/**
 * Valide et normalise une question individuelle issue d'un CSV, JSON ou formulaire éditeur.
 *
 * @return array{
 *   position:int,
 *   type:string,
 *   prompt:string,
 *   options:mixed,
 *   correct:mixed,
 *   config:array<string,mixed>,
 *   explanation:string,
 *   points:float,
 *   image:?string,
 *   attachment:?string,
 *   allow_focus_loss:int,
 *   time_limit_sec:?int
 * }
 */
function buildValidatedQuestion(
    int $position,
    string $rawType,
    string $rawPrompt,
    array|string|null $rawOptions,
    mixed $rawCorrect,
    string|int|float|null $rawPoints,
    string $contextLabel,
    mixed $rawImage = null,
    string|int|float|null $rawTimeLimit = null,
    mixed $rawConfig = null,
    string $rawExplanation = '',
    mixed $rawAttachment = null,
    mixed $rawAllowFocusLoss = false
): array {
    $type = normalizeQuestionType($rawType);
    if (!in_array($type, QUESTION_TYPES, true)) {
        throw new InvalidArgumentException(
            "{$contextLabel} : type « {$rawType} » non supporté (attendu : " . implode(', ', QUESTION_TYPES) . ').'
        );
    }

    $prompt = trim($rawPrompt);
    if ($prompt === '') {
        throw new InvalidArgumentException("{$contextLabel} : l'intitulé de la question est vide.");
    }

    $points = parseQuestionPoints($rawPoints, $contextLabel);
    $imageFilename = sanitizeImageFilename($rawImage, $contextLabel);
    $attachmentFilename = sanitizeAttachmentFilename($rawAttachment, $contextLabel);
    $timeLimitSec = parseTimeLimitSec($rawTimeLimit, $contextLabel);
    $configInput = parseConfigInput($rawConfig);
    $explanation = trim($rawExplanation);
    $allowFocusLoss = parseBooleanFlag($rawAllowFocusLoss)
        || (isset($configInput['allow_focus_loss']) && parseBooleanFlag($configInput['allow_focus_loss']));

    $base = [
        'position' => $position,
        'type' => $type,
        'prompt' => $prompt,
        'options' => [],
        'correct' => [],
        'config' => [],
        'explanation' => $explanation,
        'points' => $points,
        'image' => $imageFilename,
        'attachment' => $attachmentFilename,
        'allow_focus_loss' => $allowFocusLoss ? 1 : 0,
        'time_limit_sec' => $timeLimitSec,
    ];

    // 1. text (réponse courte)
    if ($type === 'text') {
        $base['correct'] = parseAcceptedTextVariants($rawCorrect, $contextLabel);
        return $base;
    }

    // 2. boolean (Vrai / Faux)
    if ($type === 'boolean') {
        $options = parseFlatOptionsList($rawOptions);
        if (count($options) < 2) {
            $options = ['Vrai', 'Faux'];
        } else {
            $options = array_slice($options, 0, 2);
        }

        $correctScalar = is_array($rawCorrect) ? ($rawCorrect[0] ?? '') : $rawCorrect;
        $normBool = normalizeTextAnswer(is_bool($correctScalar) ? ($correctScalar ? 'true' : 'false') : (string) $correctScalar);
        if (in_array($normBool, ['1', 'true', 'vrai', 'oui', 'yes'], true)) {
            $idx = 1;
        } elseif (in_array($normBool, ['2', '0', 'false', 'faux', 'non', 'no'], true)) {
            $idx = 2;
        } else {
            throw new InvalidArgumentException("{$contextLabel} : réponse booléenne « {$normBool} » invalide (attendu : Vrai/1 ou Faux/2).");
        }

        $base['options'] = $options;
        $base['correct'] = [$idx];
        return $base;
    }

    // 3. numeric (valeur numérique avec tolérance ou intervalle)
    if ($type === 'numeric') {
        $baseCfg = $configInput;
        if (is_array($rawCorrect)) {
            $hasCorrectMinMax = array_key_exists('min', $rawCorrect) || array_key_exists('max', $rawCorrect);
            $hasCorrectValue = array_key_exists('value', $rawCorrect) && $rawCorrect['value'] !== null && trim((string) $rawCorrect['value']) !== '';
            if ($hasCorrectValue && !$hasCorrectMinMax) {
                unset($baseCfg['min'], $baseCfg['max']);
            } elseif ($hasCorrectMinMax && !$hasCorrectValue) {
                unset($baseCfg['value']);
            }
            $src = array_merge($baseCfg, $rawCorrect);
        } else {
            $src = $baseCfg;
            if ($rawCorrect !== null && trim((string) $rawCorrect) !== '') {
                unset($src['min'], $src['max']);
                $src['value'] = $rawCorrect;
            }
        }

        $minVal = parseDecimalNumber($src['min'] ?? null, "{$contextLabel} (min)", true);
        $maxVal = parseDecimalNumber($src['max'] ?? null, "{$contextLabel} (max)", true);
        $val = parseDecimalNumber($src['value'] ?? null, "{$contextLabel} (value)", true);
        $tol = parseDecimalNumber($src['tolerance'] ?? 0, "{$contextLabel} (tolerance)", true) ?? 0.0;
        $tolType = strtolower(trim((string) ($src['tolerance_type'] ?? 'abs')));
        if (!in_array($tolType, ['abs', 'pct'], true)) {
            $tolType = 'abs';
        }
        $unit = trim((string) ($src['unit'] ?? ''));

        if ($minVal !== null && $maxVal !== null && $minVal > $maxVal) {
            throw new InvalidArgumentException("{$contextLabel} : min ne peut pas être supérieur à max.");
        }
        if ($minVal === null && $maxVal === null && $val === null) {
            throw new InvalidArgumentException("{$contextLabel} : une question numérique requiert une valeur attendue (value) ou un intervalle (min/max).");
        }
        if ($tol < 0) {
            $tol = abs($tol);
        }

        $numericSpec = [
            'value' => $val,
            'tolerance' => $tol,
            'tolerance_type' => $tolType,
            'min' => $minVal,
            'max' => $maxVal,
            'unit' => $unit,
        ];
        $base['correct'] = $numericSpec;
        $base['config'] = $numericSpec;
        return $base;
    }

    // 4. ordering (classement / mise en ordre)
    if ($type === 'ordering') {
        $options = parseFlatOptionsList($rawOptions);
        if (count($options) < 2) {
            throw new InvalidArgumentException("{$contextLabel} : une question « ordering » doit comporter au moins 2 éléments.");
        }
        $n = count($options);
        $canonical = range(1, $n);
        $order = $canonical;
        if (is_array($rawCorrect) && count($rawCorrect) > 0) {
            $cand = [];
            foreach ($rawCorrect as $item) {
                if (is_int($item)) {
                    $cand[] = $item;
                } elseif (is_scalar($item) && ctype_digit(trim((string) $item))) {
                    $cand[] = (int) trim((string) $item);
                } else {
                    throw new InvalidArgumentException("{$contextLabel} : l'ordre attendu de « ordering » contient une valeur invalide.");
                }
            }
            $sorted = $cand;
            sort($sorted, SORT_NUMERIC);
            if ($sorted !== $canonical) {
                throw new InvalidArgumentException("{$contextLabel} : l'ordre attendu de « ordering » doit être une permutation valide de 1 à {$n}.");
            }
            $order = $cand;
        } elseif (is_string($rawCorrect) && trim($rawCorrect) !== '') {
            $parts = preg_split('/[|,]/', trim($rawCorrect)) ?: [];
            $cand = [];
            foreach ($parts as $part) {
                $p = trim($part);
                if ($p === '') {
                    continue;
                }
                if (!ctype_digit($p)) {
                    throw new InvalidArgumentException("{$contextLabel} : l'ordre attendu de « ordering » contient une valeur invalide « {$p} ».");
                }
                $cand[] = (int) $p;
            }
            $sorted = $cand;
            sort($sorted, SORT_NUMERIC);
            if ($sorted !== $canonical) {
                throw new InvalidArgumentException("{$contextLabel} : l'ordre attendu de « ordering » doit être une permutation valide de 1 à {$n}.");
            }
            $order = $cand;
        }

        $base['options'] = $options;
        $base['correct'] = $order;
        $base['config'] = [
            'scoring_mode' => normalizeScoringMode($configInput['scoring_mode'] ?? 'all_or_nothing', ['all_or_nothing', 'partial']),
        ];
        return $base;
    }

    // 5. matching (appariement gauche <-> droite)
    if ($type === 'matching') {
        $left = [];
        $right = [];
        $correctMap = [];

        if (is_array($rawOptions) && isset($rawOptions['left'], $rawOptions['right']) && is_array($rawOptions['left']) && is_array($rawOptions['right'])) {
            foreach ($rawOptions['left'] as $item) {
                $t = trim((string) $item);
                if ($t !== '') {
                    $left[] = $t;
                }
            }
            foreach ($rawOptions['right'] as $item) {
                $t = trim((string) $item);
                if ($t !== '') {
                    $right[] = $t;
                }
            }
        } else {
            // Format compact "Gauche1=>Droite1|Gauche2=>Droite2"
            $pairs = is_array($rawOptions) ? $rawOptions : explode('|', (string) $rawOptions);
            foreach ($pairs as $pair) {
                $pairStr = trim((string) $pair);
                if ($pairStr === '') {
                    continue;
                }
                if (str_contains($pairStr, '=>')) {
                    [$l, $r] = explode('=>', $pairStr, 2);
                } elseif (str_contains($pairStr, '::')) {
                    [$l, $r] = explode('::', $pairStr, 2);
                } else {
                    throw new InvalidArgumentException("{$contextLabel} : format de paire invalide « {$pairStr} » (attendu : gauche=>droite).");
                }
                $l = trim($l);
                $r = trim($r);
                if ($l !== '' && $r !== '') {
                    $left[] = $l;
                    $right[] = $r;
                }
            }
        }

        if (count($left) < 2 || count($right) < 2) {
            throw new InvalidArgumentException("{$contextLabel} : une question « matching » doit comporter au moins 2 paires.");
        }

        // Construire la correspondance canonique {"1": 1, "2": 2, ...} (index 1-based gauche -> index 1-based droite)
        if (is_array($rawCorrect) && count($rawCorrect) > 0) {
            $isZeroBasedList = array_is_list($rawCorrect);
            foreach ($rawCorrect as $lk => $rv) {
                if ($isZeroBasedList) {
                    $lIdx = (int) $lk + 1;
                } elseif (is_int($lk)) {
                    $lIdx = $lk;
                } elseif (is_string($lk) && ctype_digit($lk)) {
                    $lIdx = (int) $lk;
                } else {
                    continue;
                }
                if ($lIdx < 1 || $lIdx > count($left)) {
                    continue;
                }
                if (is_int($rv) || (is_string($rv) && ctype_digit(trim($rv)))) {
                    $rIdx = (int) $rv;
                    if ($rIdx >= 1 && $rIdx <= count($right)) {
                        $correctMap[(string) $lIdx] = $rIdx;
                    }
                } else {
                    // Autoriser une chaîne correspondant au texte de la colonne droite
                    $targetNorm = normalizeTextAnswer((string) $rv);
                    foreach ($right as $ri => $rText) {
                        if (normalizeTextAnswer($rText) === $targetNorm) {
                            $correctMap[(string) $lIdx] = $ri + 1;
                            break;
                        }
                    }
                }
            }
        }

        if (count($correctMap) === 0) {
            // Correspondance 1->1 par défaut quand importé via "gauche=>droite"
            for ($i = 1; $i <= min(count($left), count($right)); $i++) {
                $correctMap[(string) $i] = $i;
            }
        }

        // Vérifier que chaque élément gauche possède une correspondance
        foreach (array_keys($left) as $li) {
            $key = (string) ($li + 1);
            if (!isset($correctMap[$key])) {
                throw new InvalidArgumentException("{$contextLabel} : correspondance manquante pour l'élément gauche #{$key}.");
            }
        }

        $base['options'] = [
            'left' => array_values($left),
            'right' => array_values($right),
        ];
        $base['correct'] = $correctMap;
        $base['config'] = [
            'scoring_mode' => normalizeScoringMode($configInput['scoring_mode'] ?? 'all_or_nothing'),
        ];
        return $base;
    }

    // 6. fill_blanks (texte à trous : {{blank}}, [[mot]], ___)
    if ($type === 'fill_blanks') {
        $hints = parseFlatOptionsList($rawOptions);
        $blanks = [];

        // Extraction automatique si le prompt contient [[mot]] et que correct est vide
        $hasInlineMatches = preg_match_all('/\[\[([^\]]+)\]\]/', $prompt, $inlineMatches) > 0;
        $isCorrectEmpty = $rawCorrect === null || $rawCorrect === '' || (is_array($rawCorrect) && count($rawCorrect) === 0);

        if ($isCorrectEmpty && $hasInlineMatches) {
            foreach ($inlineMatches[1] as $bIdx => $inlineAns) {
                $blanks[] = parseAcceptedTextVariants($inlineAns, "{$contextLabel} (trou #" . ($bIdx + 1) . ')');
            }
        } elseif (is_array($rawCorrect)) {
            foreach ($rawCorrect as $bIdx => $entry) {
                $blanks[] = parseAcceptedTextVariants($entry, "{$contextLabel} (trou #" . ($bIdx + 1) . ')');
            }
        } elseif (is_string($rawCorrect) && trim($rawCorrect) !== '') {
            // Séparateur ";;" ou "," entre trous ; "|" entre variantes d'un même trou
            $groups = str_contains($rawCorrect, ';;')
                ? explode(';;', $rawCorrect)
                : explode(',', $rawCorrect);
            foreach ($groups as $bIdx => $group) {
                $gTrim = trim($group);
                if ($gTrim === '') {
                    continue;
                }
                $blanks[] = parseAcceptedTextVariants($gTrim, "{$contextLabel} (trou #" . ($bIdx + 1) . ')');
            }
        }

        if (count($blanks) === 0) {
            throw new InvalidArgumentException("{$contextLabel} : une question « fill_blanks » doit définir au moins un trou avec sa réponse attendue.");
        }

        $base['options'] = $hints;
        $base['correct'] = array_values($blanks);
        $base['config'] = [
            'scoring_mode' => normalizeScoringMode($configInput['scoring_mode'] ?? 'all_or_nothing'),
        ];
        return $base;
    }

    // 7. open (réponse ouverte à correction manuelle)
    if ($type === 'open') {
        $correctRubric = '';
        if (is_array($rawCorrect) && isset($rawCorrect['rubric'])) {
            $correctRubric = trim((string) $rawCorrect['rubric']);
        } elseif (is_string($rawCorrect)) {
            $correctRubric = trim($rawCorrect);
        }
        $configRubric = isset($configInput['rubric']) ? trim((string) $configInput['rubric']) : '';
        if ($correctRubric !== '' && $configRubric !== '' && $correctRubric !== $configRubric) {
            $rubric = $correctRubric . "\n" . $configRubric;
        } else {
            $rubric = $correctRubric !== '' ? $correctRubric : $configRubric;
        }
        $maxChars = isset($configInput['max_chars']) ? (int) $configInput['max_chars'] : 2000;
        $maxChars = max(100, min($maxChars, 20000));

        $base['correct'] = ['rubric' => $rubric];
        $base['config'] = [
            'rubric' => $rubric,
            'max_chars' => $maxChars,
        ];
        return $base;
    }

    // 8. hotspot (une ou plusieurs zones cliquables OU sur image, en %)
    if ($type === 'hotspot') {
        if ($imageFilename === null) {
            throw new InvalidArgumentException("{$contextLabel} : une question « hotspot » nécessite une image associée.");
        }
        if (is_array($rawCorrect) && count($rawCorrect) > 0) {
            $hasCorrectZones = array_key_exists('zones', $rawCorrect);
            $hasCorrectFlat = array_key_exists('x', $rawCorrect)
                || array_key_exists('y', $rawCorrect)
                || array_key_exists('points', $rawCorrect)
                || array_key_exists('shape', $rawCorrect);
            if ($hasCorrectZones) {
                $src = $rawCorrect;
            } elseif ($hasCorrectFlat) {
                $baseCfg = $configInput;
                unset($baseCfg['zones'], $baseCfg['points'], $baseCfg['x'], $baseCfg['y'], $baseCfg['width'], $baseCfg['height'], $baseCfg['radius'], $baseCfg['shape']);
                $src = array_merge($baseCfg, $rawCorrect);
            } else {
                $src = array_merge($configInput, $rawCorrect);
            }
        } else {
            $src = $configInput;
        }
        $zones = [];
        if (isset($src['zones']) && is_array($src['zones'])) {
            $rawZones = array_values($src['zones']);
            if (count($rawZones) < 1) {
                throw new InvalidArgumentException("{$contextLabel} : une question « hotspot » doit définir au moins une zone.");
            }
            if (count($rawZones) > 20) {
                throw new InvalidArgumentException("{$contextLabel} : une question « hotspot » ne peut pas dépasser 20 zones.");
            }
            foreach ($rawZones as $zIdx => $rawZone) {
                if (!is_array($rawZone)) {
                    throw new InvalidArgumentException("{$contextLabel} (zone #" . ($zIdx + 1) . ') : objet zone invalide.');
                }
                $zones[] = validateSingleHotspotZone($rawZone, "{$contextLabel} (zone #" . ($zIdx + 1) . ')');
            }
        } else {
            $zones[] = validateSingleHotspotZone($src, $contextLabel);
        }

        // Rétrocompatibilité totale : 1 zone -> objet plat ; ≥ 2 zones -> {"zones": [...]}
        $hotspotSpec = count($zones) === 1 ? $zones[0] : ['zones' => $zones];
        $base['correct'] = $hotspotSpec;
        $base['config'] = $hotspotSpec;
        return $base;
    }

    // 9 & 10. single / multiple (QCU / QCM)
    $options = parseFlatOptionsList($rawOptions);
    $optCount = count($options);
    if ($optCount < 2) {
        throw new InvalidArgumentException("{$contextLabel} : une question « {$type} » doit comporter au moins 2 propositions séparées par « | ».");
    }

    $indices = [];
    if (is_array($rawCorrect)) {
        foreach ($rawCorrect as $idxVal) {
            $strVal = trim((string) $idxVal);
            if ($strVal === '' || !ctype_digit($strVal)) {
                throw new InvalidArgumentException("{$contextLabel} : index de réponse « {$strVal} » invalide (entier >= 1 attendu).");
            }
            $indices[] = (int) $strVal;
        }
    } else {
        $parts = preg_split('/[|,]/', trim((string) $rawCorrect)) ?: [];
        foreach ($parts as $part) {
            $strVal = trim($part);
            if ($strVal === '') {
                continue;
            }
            if (!ctype_digit($strVal)) {
                throw new InvalidArgumentException("{$contextLabel} : index de réponse « {$strVal} » invalide (entier >= 1 attendu).");
            }
            $indices[] = (int) $strVal;
        }
    }

    $indices = array_values(array_unique($indices));
    sort($indices, SORT_NUMERIC);

    if (count($indices) === 0) {
        throw new InvalidArgumentException("{$contextLabel} : aucune bonne réponse indiquée.");
    }

    foreach ($indices as $idx) {
        if ($idx < 1 || $idx > $optCount) {
            throw new InvalidArgumentException("{$contextLabel} : le numéro de réponse {$idx} est hors limites (1 à {$optCount}).");
        }
    }

    if ($type === 'single' && count($indices) !== 1) {
        throw new InvalidArgumentException("{$contextLabel} : une question « single » doit avoir exactement 1 numéro de réponse attendue.");
    }

    $base['options'] = $options;
    $base['correct'] = $indices;
    if ($type === 'multiple') {
        $base['config'] = [
            'scoring_mode' => normalizeScoringMode($configInput['scoring_mode'] ?? 'all_or_nothing'),
        ];
    }

    return $base;
}

/**
 * Parse un fichier CSV (; UTF-8) compatible V1 (5 ou 7 colonnes) et V2 (+ config, explanation).
 *
 * @return array<int, array<string, mixed>>
 */
function parseCsvQuestions(string $rawContent): array
{
    $content = normalizeImportedEncoding($rawContent);
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        throw new RuntimeException('Impossible d\'ouvrir le flux temporaire CSV.');
    }

    fwrite($stream, $content);
    rewind($stream);

    $questions = [];
    $lineNo = 0;
    $headerChecked = false;
    $colMap = [
        'type' => 0,
        'question' => 1,
        'options' => 2,
        'correct' => 3,
        'points' => 4,
        'image' => 5,
        'time_limit' => 6,
        'config' => 7,
        'explanation' => 8,
        'attachment' => 9,
        'allow_focus_loss' => 10,
    ];

    while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
        $lineNo++;
        if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
            continue;
        }

        if (!$headerChecked) {
            $headerChecked = true;
            $firstCol = strtolower(trim((string) ($row[0] ?? '')));
            if (in_array($firstCol, ['type', 'question_type', 'categorie'], true)) {
                if (count($row) < 4) {
                    fclose($stream);
                    throw new InvalidArgumentException('Le fichier CSV doit utiliser le point-virgule (;) comme séparateur (colonnes : type;question;options;correct;points).');
                }
                $normalizedHeaders = array_map(static fn($h) => strtolower(trim((string) $h)), $row);
                $findCol = static function (array $aliases) use ($normalizedHeaders): int|false {
                    foreach ($aliases as $alias) {
                        $idx = array_search($alias, $normalizedHeaders, true);
                        if ($idx !== false) {
                            return $idx;
                        }
                    }
                    return false;
                };

                $idxType = $findCol(['type']);
                $idxQuestion = $findCol(['question', 'prompt', 'intitule']);
                $idxOptions = $findCol(['options']);
                $idxCorrect = $findCol(['correct', 'reponse']);
                $idxPoints = $findCol(['points', 'bareme']);
                $idxImage = $findCol(['image', 'img', 'photo', 'media', 'fichier_image']);
                $idxTime = $findCol(['time_limit', 'time_limit_sec', 'temps', 'duree', 'duration', 'timing', 'chrono']);
                $idxConfig = $findCol(['config', 'config_json', 'options_json', 'parametres']);
                $idxExplanation = $findCol(['explanation', 'explication', 'feedback', 'correction']);
                $idxAttachment = $findCol(['attachment', 'attachment_filename', 'file', 'fichier', 'piece_jointe', 'download']);
                $idxAllowFocus = $findCol(['allow_focus_loss', 'allow_screen_leave', 'sortie_autorisee']);

                if ($idxType !== false && $idxQuestion !== false && $idxOptions !== false && $idxCorrect !== false) {
                    $colMap = [
                        'type' => $idxType,
                        'question' => $idxQuestion,
                        'options' => $idxOptions,
                        'correct' => $idxCorrect,
                        'points' => $idxPoints !== false ? $idxPoints : -1,
                        'image' => $idxImage !== false ? $idxImage : -1,
                        'time_limit' => $idxTime !== false ? $idxTime : -1,
                        'config' => $idxConfig !== false ? $idxConfig : -1,
                        'explanation' => $idxExplanation !== false ? $idxExplanation : -1,
                        'attachment' => $idxAttachment !== false ? $idxAttachment : -1,
                        'allow_focus_loss' => $idxAllowFocus !== false ? $idxAllowFocus : -1,
                    ];
                }
                continue;
            }
        }

        if (count($row) < 4) {
            fclose($stream);
            throw new InvalidArgumentException("Ligne {$lineNo} : au moins 4 colonnes séparées par « ; » sont attendues (type;question;options;correct;points).");
        }

        $position = count($questions) + 1;
        $rawPts = ($colMap['points'] >= 0) ? ($row[$colMap['points']] ?? null) : null;
        $rawImg = ($colMap['image'] >= 0) ? ($row[$colMap['image']] ?? null) : null;
        $rawTime = ($colMap['time_limit'] >= 0) ? ($row[$colMap['time_limit']] ?? null) : null;
        $rawConfig = ($colMap['config'] >= 0) ? ($row[$colMap['config']] ?? null) : null;
        $rawExpl = ($colMap['explanation'] >= 0) ? (string) ($row[$colMap['explanation']] ?? '') : '';
        $rawAttachment = ($colMap['attachment'] >= 0) ? ($row[$colMap['attachment']] ?? null) : null;
        $rawAllowFocus = ($colMap['allow_focus_loss'] >= 0) ? ($row[$colMap['allow_focus_loss']] ?? false) : false;

        $questions[] = buildValidatedQuestion(
            $position,
            (string) ($row[$colMap['type']] ?? ''),
            (string) ($row[$colMap['question']] ?? ''),
            (string) ($row[$colMap['options']] ?? ''),
            (string) ($row[$colMap['correct']] ?? ''),
            $rawPts,
            "CSV ligne {$lineNo}",
            $rawImg,
            $rawTime,
            $rawConfig,
            $rawExpl,
            $rawAttachment,
            $rawAllowFocus
        );
    }

    fclose($stream);

    if (count($questions) === 0) {
        throw new InvalidArgumentException('Aucune question valide trouvée dans le fichier CSV.');
    }

    return $questions;
}

/**
 * Parse un fichier JSON contenant un tableau de questions ou {"questions": [...], ...}.
 *
 * @return array{
 *   questions:array<int, array<string, mixed>>,
 *   global_time_limit_sec:?int,
 *   title?:string,
 *   description?:string,
 *   pass_threshold_pct?:float
 * }
 */
function parseJsonPackage(string $rawContent): array
{
    $content = normalizeImportedEncoding($rawContent);
    $decoded = json_decode($content, true);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Le fichier JSON est invalide : ' . json_last_error_msg());
    }

    $isList = array_is_list($decoded);
    $items = $isList ? $decoded : ($decoded['questions'] ?? null);
    if (!is_array($items) || count($items) === 0) {
        throw new InvalidArgumentException('Le JSON doit contenir une liste non vide de questions ou une clé "questions".');
    }

    $globalTimeLimitSec = null;
    $meta = [];
    if (!$isList) {
        $rawGlobalTime = $decoded['global_time_limit_sec']
            ?? ($decoded['global_time_limit']
            ?? ($decoded['time_limit_sec']
            ?? ($decoded['time_limit']
            ?? ($decoded['duration_sec']
            ?? ($decoded['duration'] ?? null)))));
        $globalTimeLimitSec = parseTimeLimitSec($rawGlobalTime, 'JSON durée globale');

        if (isset($decoded['title']) && is_string($decoded['title'])) {
            $meta['title'] = trim($decoded['title']);
        }
        if (isset($decoded['description']) && is_string($decoded['description'])) {
            $meta['description'] = trim($decoded['description']);
        }
        if (isset($decoded['pass_threshold_pct']) && is_numeric($decoded['pass_threshold_pct'])) {
            $meta['pass_threshold_pct'] = max(0.0, min(100.0, (float) $decoded['pass_threshold_pct']));
        }
    }

    $questions = [];
    foreach ($items as $idx => $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Question JSON #' . ($idx + 1) . ' : objet attendu.');
        }
        $position = count($questions) + 1;
        $prompt = (string) ($item['question'] ?? ($item['prompt'] ?? ''));
        $rawImage = $item['image'] ?? ($item['img'] ?? ($item['media'] ?? ($item['image_filename'] ?? null)));
        $rawTime = $item['time_limit_sec']
            ?? ($item['time_limit']
            ?? ($item['duration']
            ?? ($item['timing']
            ?? ($item['temps'] ?? null))));
        $rawConfig = $item['config'] ?? ($item['config_json'] ?? null);
        $rawExpl = (string) ($item['explanation'] ?? ($item['feedback'] ?? ''));
        $rawAttachment = $item['attachment'] ?? ($item['attachment_filename'] ?? ($item['file'] ?? ($item['fichier'] ?? null)));
        $rawAllowFocus = $item['allow_focus_loss'] ?? ($item['allow_screen_leave'] ?? false);

        $questions[] = buildValidatedQuestion(
            $position,
            (string) ($item['type'] ?? ''),
            $prompt,
            $item['options'] ?? [],
            $item['correct'] ?? null,
            $item['points'] ?? null,
            'JSON question #' . ($idx + 1),
            $rawImage,
            $rawTime,
            $rawConfig,
            $rawExpl,
            $rawAttachment,
            $rawAllowFocus
        );
    }

    return array_merge([
        'questions' => $questions,
        'global_time_limit_sec' => $globalTimeLimitSec,
    ], $meta);
}

/**
 * Parse un fichier JSON contenant un tableau de questions ou {"questions": [...]}.
 */
function parseJsonQuestions(string $rawContent): array
{
    return parseJsonPackage($rawContent)['questions'];
}

/**
 * Point d'entrée unifié d'import CSV ou JSON : retourne les questions et métadonnées.
 *
 * @return array{questions:array<int, array<string, mixed>>, global_time_limit_sec:?int}
 */
function parseQuestionsPackage(string $rawContent, string $filename): array
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext === 'json') {
        return parseJsonPackage($rawContent);
    }
    if ($ext === 'csv' || $ext === 'txt') {
        return [
            'questions' => parseCsvQuestions($rawContent),
            'global_time_limit_sec' => null,
        ];
    }
    throw new InvalidArgumentException('Format de fichier non supporté. Utilisez un fichier .csv (séparateur ;) ou .json.');
}

/**
 * Point d'entrée historique retournant uniquement la liste des questions.
 */
function parseQuestionsFile(string $rawContent, string $filename): array
{
    return parseQuestionsPackage($rawContent, $filename)['questions'];
}
