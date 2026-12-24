<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/image_optimizer.php';

const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

/**
 * Valide et indexe les images uploadées dans $_FILES['question_images'].
 *
 * @return array<string, array{name:string,tmp:string}>
 */
function collectUploadedImages(mixed $filesInput): array
{
    if (!is_array($filesInput) || !isset($filesInput['name']) || !is_array($filesInput['name'])) {
        return [];
    }

    $result = [];
    $count = count($filesInput['name']);
    for ($i = 0; $i < $count; $i++) {
        $err = (int) ($filesInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $rawName = basename(str_replace('\\', '/', (string) ($filesInput['name'][$i] ?? '')));
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException("Erreur lors du téléversement de l'image « {$rawName} » (code {$err}).");
        }
        $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
        if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Image « {$rawName} » : format non supporté (jpg, jpeg, png, gif, webp).");
        }
        $tmpPath = (string) ($filesInput['tmp_name'][$i] ?? '');
        if ($tmpPath === '' || @getimagesize($tmpPath) === false) {
            throw new InvalidArgumentException("Le fichier « {$rawName} » n'est pas une image valide.");
        }
        $result[strtolower($rawName)] = [
            'name' => $rawName,
            'tmp' => $tmpPath,
        ];
    }

    return $result;
}

/**
 * Valide et indexe les pièces jointes uploadées (Excel, PDF, Word, CSV, ZIP, etc.).
 *
 * @return array<string, array{name:string,tmp:string}>
 */
function collectUploadedAttachments(mixed $filesInput, int $maxBytes = 10485760): array
{
    if (!is_array($filesInput) || !isset($filesInput['name']) || !is_array($filesInput['name'])) {
        return [];
    }

    $result = [];
    $count = count($filesInput['name']);
    for ($i = 0; $i < $count; $i++) {
        $err = (int) ($filesInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $rawName = basename(str_replace('\\', '/', (string) ($filesInput['name'][$i] ?? '')));
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException("Erreur lors du téléversement du fichier « {$rawName} » (code {$err}).");
        }
        $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
        if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Fichier joint « {$rawName} » : format non autorisé.");
        }
        $tmpPath = (string) ($filesInput['tmp_name'][$i] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new InvalidArgumentException("Le fichier « {$rawName} » est illisible.");
        }
        $size = (int) (@filesize($tmpPath) ?: 0);
        if ($size > $maxBytes) {
            throw new InvalidArgumentException("Le fichier « {$rawName} » dépasse la taille maximale autorisée (10 Mo).");
        }
        $result[strtolower($rawName)] = [
            'name' => $rawName,
            'tmp' => $tmpPath,
        ];
    }

    return $result;
}

/**
 * Construit un CSV UTF-8 (séparateur ;) compatible V1/V2 à partir d'une liste de questions validées.
 *
 * @param array<int, array<string, mixed>> $questions
 */
function buildQuestionsCsv(array $questions): string
{
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        throw new RuntimeException('Impossible de créer le flux CSV.');
    }

    fputcsv($stream, ['type', 'question', 'options', 'correct', 'points', 'image', 'time_limit', 'config', 'explanation', 'attachment', 'allow_focus_loss'], ';', '"', '');

    foreach ($questions as $q) {
        $type = (string) ($q['type'] ?? '');
        $prompt = (string) ($q['prompt'] ?? '');
        $optionsRaw = $q['options'] ?? [];
        $correctRaw = $q['correct'] ?? [];
        $configArr = is_array($q['config'] ?? null) ? $q['config'] : [];
        $explanation = (string) ($q['explanation'] ?? '');

        $optionsStr = '';
        $correctStr = '';

        switch ($type) {
            case 'text':
                $optionsStr = '';
                $correctStr = implode('|', (array) ($correctRaw['raw'] ?? []));
                break;

            case 'single':
            case 'boolean':
                $optionsStr = implode('|', (array) $optionsRaw);
                $correctStr = (string) (((array) $correctRaw)[0] ?? '');
                break;

            case 'multiple':
            case 'ordering':
                $optionsStr = implode('|', (array) $optionsRaw);
                $correctStr = implode('|', (array) $correctRaw);
                break;

            case 'matching':
                $left = is_array($optionsRaw['left'] ?? null) ? $optionsRaw['left'] : [];
                $right = is_array($optionsRaw['right'] ?? null) ? $optionsRaw['right'] : [];
                $pairs = [];
                foreach ($left as $i => $lVal) {
                    $lIdx = (string) ($i + 1);
                    $rIdx = (int) ($correctRaw[$lIdx] ?? ($i + 1));
                    $pairs[] = $lVal . '=>' . ($right[$rIdx - 1] ?? '');
                }
                $optionsStr = implode('|', $pairs);
                $correctStr = '';
                break;

            case 'fill_blanks':
                $optionsStr = implode('|', (array) $optionsRaw);
                $groups = [];
                foreach ((array) $correctRaw as $blank) {
                    if (is_array($blank) && isset($blank['raw'])) {
                        $groups[] = implode('|', (array) $blank['raw']);
                    }
                }
                $correctStr = implode(';;', $groups);
                break;

            case 'numeric':
                $optionsStr = '';
                $correctStr = isset($correctRaw['value']) && $correctRaw['value'] !== null ? (string) $correctRaw['value'] : '';
                break;

            case 'open':
                $optionsStr = '';
                $correctStr = (string) ($correctRaw['rubric'] ?? '');
                break;

            case 'hotspot':
                $optionsStr = '';
                $correctStr = '';
                break;

            default:
                $optionsStr = is_array($optionsRaw) ? implode('|', $optionsRaw) : (string) $optionsRaw;
                $correctStr = is_array($correctRaw) ? implode('|', $correctRaw) : (string) $correctRaw;
                break;
        }

        $ptsFloat = (float) ($q['points'] ?? 1.0);
        $ptsFormatted = rtrim(rtrim(number_format($ptsFloat, 2, ',', ''), '0'), ',');
        $image = (string) ($q['image'] ?? '');
        $timeLimit = ($q['time_limit_sec'] ?? null) !== null ? (string) $q['time_limit_sec'] : '';
        $configJson = count($configArr) > 0 ? (string) json_encode($configArr, JSON_UNESCAPED_UNICODE) : '';
        $attachment = (string) ($q['attachment'] ?? '');
        $allowFocus = !empty($q['allow_focus_loss']) ? '1' : '0';

        fputcsv($stream, [$type, $prompt, $optionsStr, $correctStr, $ptsFormatted, $image, $timeLimit, $configJson, $explanation, $attachment, $allowFocus], ';', '"', '');
    }

    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);

    if ($csv === false) {
        throw new RuntimeException('Impossible de lire le flux CSV généré.');
    }

    return $csv;
}

/**
 * Extrait un pack ZIP All-in-One contenant un fichier CSV/JSON de questions, ses images et ses fichiers joints.
 *
 * @return array{
 *   questions:array<int, array<string, mixed>>,
 *   global_time_limit_sec:?int,
 *   title?:string,
 *   description?:string,
 *   pass_threshold_pct?:float,
 *   source_filename:string,
 *   raw_content:string,
 *   images:array<string, array{name:string,bytes:string}>,
 *   attachments:array<string, array{name:string,bytes:string}>
 * }
 */
function extractZipPackage(string $zipPath, int $maxEntries = 150, int $maxTotalBytes = 33554432): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('L\'extension PHP ZipArchive n\'est pas installée. Reconstruisez le conteneur Docker (docker compose up -d --build).');
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new InvalidArgumentException('Le fichier ZIP est invalide ou corrompu.');
    }

    try {
        if ($zip->numFiles === 0) {
            throw new InvalidArgumentException('L\'archive ZIP est vide.');
        }
        if ($zip->numFiles > $maxEntries) {
            throw new InvalidArgumentException("L'archive ZIP contient trop de fichiers (max {$maxEntries}).");
        }

        $totalBytes = 0;
        $questionCandidates = [];
        $images = [];
        $attachments = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $entryName = str_replace('\\', '/', (string) $stat['name']);

            if (str_ends_with($entryName, '/') || str_starts_with($entryName, '__MACOSX/') || str_contains($entryName, '/__MACOSX/')) {
                continue;
            }
            $base = basename($entryName);
            if ($base === '' || str_starts_with($base, '.')) {
                continue;
            }

            $size = (int) ($stat['size'] ?? 0);
            $totalBytes += max(0, $size);
            if ($totalBytes > $maxTotalBytes) {
                throw new InvalidArgumentException('L\'archive ZIP dépasse la taille maximale autorisée après décompression (32 Mo).');
            }

            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            $lowerEntry = strtolower(ltrim($entryName, '/'));
            $isInFilesDir = str_starts_with($lowerEntry, 'files/')
                || str_contains($lowerEntry, '/files/')
                || str_starts_with($lowerEntry, 'attachments/')
                || str_contains($lowerEntry, '/attachments/');

            if ($isInFilesDir) {
                if (in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
                    $attKey = strtolower($base);
                    if (isset($attachments[$attKey])) {
                        throw new InvalidArgumentException("Collision de nom de pièce jointe dans le ZIP : « {$base} » apparaît plusieurs fois.");
                    }
                    $bytes = $zip->getFromIndex($i);
                    if ($bytes !== false) {
                        $attachments[$attKey] = [
                            'name' => $base,
                            'bytes' => $bytes,
                        ];
                    }
                }
                continue;
            }

            if (in_array($ext, ['csv', 'json'], true)) {
                $content = $zip->getFromIndex($i);
                if ($content !== false) {
                    $questionCandidates[] = ['name' => $base, 'content' => $content];
                }
            } elseif (in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                $imgKey = strtolower($base);
                if (isset($images[$imgKey])) {
                    throw new InvalidArgumentException("Collision de nom d'image dans le ZIP : « {$base} » apparaît plusieurs fois (utilisez des noms de fichiers uniques).");
                }
                $bytes = $zip->getFromIndex($i);
                if ($bytes === false || @getimagesizefromstring($bytes) === false) {
                    throw new InvalidArgumentException("Image « {$base} » dans le ZIP invalide ou corrompue.");
                }
                $images[$imgKey] = [
                    'name' => $base,
                    'bytes' => $bytes,
                ];
            } elseif (in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
                $attKey = strtolower($base);
                if (isset($attachments[$attKey])) {
                    throw new InvalidArgumentException("Collision de nom de pièce jointe dans le ZIP : « {$base} » apparaît plusieurs fois.");
                }
                $bytes = $zip->getFromIndex($i);
                if ($bytes !== false) {
                    $attachments[$attKey] = [
                        'name' => $base,
                        'bytes' => $bytes,
                    ];
                }
            }
        }
    } finally {
        $zip->close();
    }

    if (count($questionCandidates) === 0) {
        throw new InvalidArgumentException('Aucun fichier .csv ou .json trouvé dans l\'archive ZIP.');
    }

    $main = null;
    if (count($questionCandidates) === 1) {
        $main = $questionCandidates[0];
    } else {
        // S'il y a aussi des fichiers .csv/.json joints à télécharger, privilégier questions.json / questions.csv
        foreach ($questionCandidates as $cand) {
            $lowerName = strtolower($cand['name']);
            if ($lowerName === 'questions.json' || $lowerName === 'questions.csv') {
                if ($main === null || $lowerName === 'questions.json') {
                    $main = $cand;
                }
            }
        }
        if ($main === null) {
            throw new InvalidArgumentException('L\'archive ZIP contient plusieurs fichiers .csv/.json à la racine. Placez les fichiers joints dans un dossier files/ ou nommez le questionnaire questions.json.');
        }
        foreach ($questionCandidates as $cand) {
            if ($cand['name'] !== $main['name']) {
                $attachments[strtolower($cand['name'])] = [
                    'name' => $cand['name'],
                    'bytes' => $cand['content'],
                ];
            }
        }
    }

    $package = parseQuestionsPackage($main['content'], $main['name']);

    return array_merge($package, [
        'source_filename' => $main['name'],
        'raw_content' => $main['content'],
        'images' => $images,
        'attachments' => $attachments,
    ]);
}

/**
 * Crée un fichier ZIP temporaire contenant le fichier de questions (CSV ou JSON), les images
 * et les éventuels fichiers joints à télécharger (placés dans files/).
 *
 * @param array<int, array{name:string,bytes:string}> $images
 * @param array<int, array{name:string,bytes:string}> $attachments
 */
function createAllInOneZipFile(
    string $mainContent,
    array $images,
    string $mainFilename = 'questions.csv',
    array $attachments = []
): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('L\'extension PHP ZipArchive n\'est pas installée. Reconstruisez le conteneur Docker (docker compose up -d --build).');
    }

    $tmpZip = tempnam(sys_get_temp_dir(), 'qcmzip_');
    if ($tmpZip === false) {
        throw new RuntimeException('Impossible de créer le fichier ZIP temporaire.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpZip);
        throw new RuntimeException('Impossible d\'ouvrir l\'archive ZIP en écriture.');
    }

    $zip->addFromString($mainFilename, $mainContent);
    foreach ($images as $img) {
        $zip->addFromString($img['name'], $img['bytes']);
    }
    foreach ($attachments as $att) {
        $zip->addFromString('files/' . $att['name'], $att['bytes']);
    }
    $zip->close();

    return $tmpZip;
}

/**
 * Supprime un dossier d'images (session ou questionnaire).
 */
function deleteImagesDirectory(string $dir): void
{
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            @unlink($dir . '/' . $item);
        }
    }
    @rmdir($dir);
}

/**
 * Supprime le dossier d'images d'une session lors de la purge RGPD ou d'un échec.
 */
function deleteSessionImagesDir(string $sessionCode): void
{
    if ($sessionCode === '') {
        return;
    }
    deleteImagesDirectory(IMAGES_DIR . '/' . $sessionCode);
}

/**
 * Supprime le dossier de fichiers joints d'une session lors de la purge RGPD ou d'un échec.
 */
function deleteSessionFilesDir(string $sessionCode): void
{
    if ($sessionCode === '') {
        return;
    }
    deleteImagesDirectory(FILES_DIR . '/' . $sessionCode);
}

/**
 * Supprime les archives source d'import liées à une session (data/imports/<CODE>_*).
 */
function deleteSessionImportsArchive(string $sessionCode): void
{
    $safe = sanitizeSessionCode($sessionCode);
    if ($safe === '' || !is_dir(IMPORTS_DIR)) {
        return;
    }
    $matches = @glob(IMPORTS_DIR . '/' . $safe . '_*');
    if (is_array($matches)) {
        foreach ($matches as $file) {
            if (is_file($file) && !is_link($file)) {
                @unlink($file);
            }
        }
    }
}

/**
 * Enregistre une nouvelle session, ses questions (10 types V2), ses images et l'archive source.
 * Les paramètres V2 ajoutés en fin de signature sont optionnels pour rétrocompatibilité V1.
 *
 * @param array<int, array<string, mixed>> $parsedQuestions
 * @param array<string, array{name:string,tmp?:string,bytes?:string,path?:string}> $imagesMap
 */
function persistNewSession(
    PDO $pdo,
    string $title,
    string $rawCode,
    string $penaltyMode,
    ?float $targetScale,
    int $graceMs,
    int $shuffleQuestions,
    int $shuffleOptions,
    ?int $globalTimeLimitSec,
    string $sourceFilename,
    string $rawArchiveContent,
    array $parsedQuestions,
    array $imagesMap,
    ?int $trainerId = null,
    ?int $questionnaireId = null,
    float $passThresholdPct = 50.0,
    string $feedbackMode = 'hidden',
    ?int $questionDrawCount = null,
    array $attachmentsMap = [],
    string $sessionMode = 'exam',
    int $liveGamified = 0,
    ?int $liveQuestionTimerSec = null
): string {
    if ($title === '') {
        throw new InvalidArgumentException('Veuillez indiquer un titre pour la session d\'évaluation.');
    }
    $sessionMode = ($sessionMode === 'live') ? 'live' : 'exam';
    if ($sessionMode === 'live') {
        $penaltyMode = 'none';
        $feedbackMode = 'detailed';
        $liveGamified = $liveGamified ? 1 : 0;
        if ($liveQuestionTimerSec !== null) {
            if ($liveQuestionTimerSec === 0) {
                $liveQuestionTimerSec = null;
            } elseif ($liveQuestionTimerSec < -1) {
                $liveQuestionTimerSec = -1;
            } elseif ($liveQuestionTimerSec > 86400) {
                $liveQuestionTimerSec = 86400;
            }
        }
    } else {
        $liveGamified = 0;
        $liveQuestionTimerSec = null;
    }
    if (!in_array($penaltyMode, ['question_zero', 'log_only', 'none'], true)) {
        $penaltyMode = 'question_zero';
    }
    if (!in_array($feedbackMode, ['hidden', 'score_only', 'detailed'], true)) {
        $feedbackMode = 'hidden';
    }
    $passThresholdPct = max(0.0, min(100.0, round($passThresholdPct, 2)));
    if ($questionDrawCount !== null && $questionDrawCount <= 0) {
        $questionDrawCount = null;
    }
    if ($questionDrawCount !== null && $questionDrawCount > count($parsedQuestions)) {
        $questionDrawCount = null;
    }

    $graceMs = max(0, min($graceMs, 30000));
    $defaultPrefix = $sessionMode === 'live' ? 'LIVE' : 'EVAL';
    $code = $rawCode !== '' ? sanitizeSessionCode($rawCode) : generateUniqueSessionCode($pdo, $defaultPrefix);
    if (strlen($code) < 3) {
        throw new InvalidArgumentException('Le code session doit contenir au moins 3 caractères alphanumériques.');
    }

    $dupCheck = $pdo->prepare('SELECT 1 FROM sessions WHERE code = :code LIMIT 1');
    $dupCheck->execute([':code' => $code]);
    if ($dupCheck->fetchColumn() !== false) {
        throw new InvalidArgumentException("Le code session « {$code} » existe déjà. Choisissez-en un autre ou laissez vide.");
    }

    // Optimiser automatiquement les images importées en WebP
    $optResult = optimizeImagesMap($imagesMap, 1600, 83);
    $imagesMap = $optResult['images'];
    $renameMap = $optResult['rename_map'];

    // Vérifier que toutes les images et pièces jointes référencées sont présentes
    foreach ($parsedQuestions as $idx => $q) {
        if (($q['image'] ?? null) !== null) {
            $lookup = strtolower((string) $q['image']);
            if (isset($renameMap[$lookup])) {
                $mappedKey = strtolower($renameMap[$lookup]);
                $parsedQuestions[$idx]['image'] = $imagesMap[$mappedKey]['name'] ?? $renameMap[$lookup];
            } elseif (isset($imagesMap[$lookup])) {
                $parsedQuestions[$idx]['image'] = $imagesMap[$lookup]['name'];
            } else {
                throw new InvalidArgumentException(
                    'Question #' . ($idx + 1) . ' : l\'image « ' . $q['image'] . ' » est référencée mais n\'a pas été fournie.'
                );
            }
        }
        $attRef = $q['attachment'] ?? ($q['attachment_filename'] ?? null);
        if ($attRef !== null && $attRef !== '') {
            $lookup = strtolower((string) $attRef);
            if (!isset($attachmentsMap[$lookup])) {
                throw new InvalidArgumentException(
                    'Question #' . ($idx + 1) . ' : le fichier joint « ' . $attRef . ' » est référencé mais n\'a pas été fourni.'
                );
            }
            $parsedQuestions[$idx]['attachment'] = $attachmentsMap[$lookup]['name'];
        } else {
            $parsedQuestions[$idx]['attachment'] = null;
        }
    }

    $createdArchivePath = null;
    // Archivage du fichier source dans data/imports/
    if ($rawArchiveContent !== '') {
        $ext = strtolower(pathinfo($sourceFilename, PATHINFO_EXTENSION));
        $safeExt = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'json';
        $archiveName = $code . '_' . date('Ymd_His') . '.' . $safeExt;
        $candidatePath = IMPORTS_DIR . '/' . $archiveName;
        if (@file_put_contents($candidatePath, $rawArchiveContent) !== false) {
            $createdArchivePath = $candidatePath;
        }
    }

    // Stockage indépendant des images dans data/images/<CODE>/
    if (count($imagesMap) > 0) {
        $sessImgDir = IMAGES_DIR . '/' . $code;
        if (!is_dir($sessImgDir) && !mkdir($sessImgDir, 0775, true) && !is_dir($sessImgDir)) {
            throw new RuntimeException('Impossible de créer le répertoire des images de la session.');
        }
        foreach ($imagesMap as $imgInfo) {
            $dest = $sessImgDir . '/' . $imgInfo['name'];
            if (isset($imgInfo['bytes'])) {
                if (file_put_contents($dest, $imgInfo['bytes']) === false) {
                    deleteSessionImagesDir($code);
                    throw new RuntimeException('Impossible d\'enregistrer l\'image « ' . $imgInfo['name'] . ' ».');
                }
            } elseif (isset($imgInfo['path'])) {
                if (!@copy($imgInfo['path'], $dest)) {
                    deleteSessionImagesDir($code);
                    throw new RuntimeException('Impossible de copier l\'image « ' . $imgInfo['name'] . ' ».');
                }
            } elseif (isset($imgInfo['tmp'])) {
                if (!move_uploaded_file($imgInfo['tmp'], $dest) && !copy($imgInfo['tmp'], $dest)) {
                    deleteSessionImagesDir($code);
                    throw new RuntimeException('Impossible d\'enregistrer l\'image « ' . $imgInfo['name'] . ' ».');
                }
            }
        }
    }

    // Stockage indépendant des fichiers joints dans data/files/<CODE>/
    if (count($attachmentsMap) > 0) {
        $sessFilesDir = FILES_DIR . '/' . $code;
        if (!is_dir($sessFilesDir) && !mkdir($sessFilesDir, 0775, true) && !is_dir($sessFilesDir)) {
            deleteSessionImagesDir($code);
            throw new RuntimeException('Impossible de créer le répertoire des fichiers joints de la session.');
        }
        foreach ($attachmentsMap as $attInfo) {
            $dest = $sessFilesDir . '/' . $attInfo['name'];
            if (isset($attInfo['bytes'])) {
                if (file_put_contents($dest, $attInfo['bytes']) === false) {
                    deleteSessionImagesDir($code);
                    deleteSessionFilesDir($code);
                    throw new RuntimeException('Impossible d\'enregistrer le fichier joint « ' . $attInfo['name'] . ' ».');
                }
            } elseif (isset($attInfo['path'])) {
                if (!@copy($attInfo['path'], $dest)) {
                    deleteSessionImagesDir($code);
                    deleteSessionFilesDir($code);
                    throw new RuntimeException('Impossible de copier le fichier joint « ' . $attInfo['name'] . ' ».');
                }
            } elseif (isset($attInfo['tmp'])) {
                if (!move_uploaded_file($attInfo['tmp'], $dest) && !copy($attInfo['tmp'], $dest)) {
                    deleteSessionImagesDir($code);
                    deleteSessionFilesDir($code);
                    throw new RuntimeException('Impossible d\'enregistrer le fichier joint « ' . $attInfo['name'] . ' ».');
                }
            }
        }
    }

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        $insSess = $pdo->prepare(
            'INSERT INTO sessions (
                code, title, penalty_mode, target_scale, grace_ms,
                shuffle_questions, shuffle_options, global_time_limit_sec,
                is_active, source_filename, trainer_id, questionnaire_id,
                pass_threshold_pct, feedback_mode, question_draw_count,
                session_mode, live_gamified, live_question_timer_sec,
                created_at
             ) VALUES (
                :code, :title, :penalty_mode, :target_scale, :grace_ms,
                :shuffle_q, :shuffle_o, :global_time,
                1, :source_file, :trainer_id, :questionnaire_id,
                :pass_threshold_pct, :feedback_mode, :question_draw_count,
                :session_mode, :live_gamified, :live_question_timer_sec,
                :created_at
             )'
        );
        $insSess->execute([
            ':code' => $code,
            ':title' => $title,
            ':penalty_mode' => $penaltyMode,
            ':target_scale' => $targetScale,
            ':grace_ms' => $graceMs,
            ':shuffle_q' => $shuffleQuestions,
            ':shuffle_o' => $shuffleOptions,
            ':global_time' => $globalTimeLimitSec,
            ':source_file' => $sourceFilename !== '' ? $sourceFilename : null,
            ':trainer_id' => $trainerId,
            ':questionnaire_id' => $questionnaireId,
            ':pass_threshold_pct' => $passThresholdPct,
            ':feedback_mode' => $feedbackMode,
            ':question_draw_count' => $questionDrawCount,
            ':session_mode' => $sessionMode,
            ':live_gamified' => $liveGamified,
            ':live_question_timer_sec' => $liveQuestionTimerSec,
            ':created_at' => nowIso(),
        ]);
        $sessionId = (int) $pdo->lastInsertId();

        $insQ = $pdo->prepare(
            'INSERT INTO questions (session_id, position, type, prompt, options_json, correct_json, config_json, explanation, points, image_filename, attachment_filename, allow_focus_loss, time_limit_sec)
             VALUES (:sid, :pos, :type, :prompt, :opts, :correct, :config, :explanation, :pts, :img, :att, :allow_focus, :tlim)'
        );
        foreach ($parsedQuestions as $q) {
            $insQ->execute([
                ':sid' => $sessionId,
                ':pos' => (int) $q['position'],
                ':type' => (string) $q['type'],
                ':prompt' => (string) $q['prompt'],
                ':opts' => json_encode($q['options'] ?? [], JSON_UNESCAPED_UNICODE),
                ':correct' => json_encode($q['correct'] ?? [], JSON_UNESCAPED_UNICODE),
                ':config' => json_encode($q['config'] ?? [], JSON_UNESCAPED_UNICODE),
                ':explanation' => (string) ($q['explanation'] ?? ''),
                ':pts' => (float) ($q['points'] ?? 1.0),
                ':img' => $q['image'] ?? null,
                ':att' => $q['attachment'] ?? null,
                ':allow_focus' => !empty($q['allow_focus_loss']) ? 1 : 0,
                ':tlim' => $q['time_limit_sec'] ?? null,
            ]);
        }
        $pdo->exec('COMMIT');
        $inTx = false;
    } catch (Throwable $e) {
        if ($inTx) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        deleteSessionImagesDir($code);
        deleteSessionFilesDir($code);
        if ($createdArchivePath !== null && is_file($createdArchivePath)) {
            @unlink($createdArchivePath);
        } else {
            deleteSessionImportsArchive($code);
        }
        if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
            throw new InvalidArgumentException("Le code session « {$code} » existe déjà. Choisissez-en un autre ou laissez vide.", 0, $e);
        }
        throw $e;
    }

    return $code;
}
