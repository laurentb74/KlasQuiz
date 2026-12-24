<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/db.php';
require_once dirname(__DIR__, 2) . '/src/normalize.php';
require_once dirname(__DIR__, 2) . '/src/zip_package.php';
require_once dirname(__DIR__, 2) . '/src/auth.php';
require_once dirname(__DIR__, 2) . '/src/library.php';

requireTrainerAuth();
$pdo = getDb();
$trainerId = (int) currentTrainerId($pdo);
$csrf = getCsrfToken();

/**
 * Valide le tableau de questions V2 envoyé par l'éditeur JS via buildValidatedQuestion().
 *
 * @return array<int, array<string, mixed>>
 */
function parseEditorPayloadQuestions(string $rawJson): array
{
    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded) || count($decoded) === 0) {
        throw new InvalidArgumentException('Ajoutez au moins une question valide avant d\'enregistrer, exporter ou créer la session.');
    }

    $validated = [];
    foreach ($decoded as $idx => $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Question #' . ($idx + 1) . ' : format invalide.');
        }
        $validated[] = buildValidatedQuestion(
            $idx + 1,
            (string) ($item['type'] ?? 'single'),
            (string) ($item['question'] ?? ''),
            $item['options'] ?? [],
            $item['correct'] ?? null,
            $item['points'] ?? 1,
            'Question #' . ($idx + 1),
            $item['image'] ?? null,
            $item['time_limit'] ?? null,
            $item['config'] ?? [],
            (string) ($item['explanation'] ?? ''),
            $item['attachment'] ?? null,
            !empty($item['allow_focus_loss'])
        );
    }

    return $validated;
}

/**
 * Collecte les images envoyées depuis l'éditeur :
 * 1) Images existantes d'un questionnaire en cours d'édition (si questionnaire_id > 0)
 * 2) Data URLs base64 issues d'un ZIP rechargé dans l'éditeur
 * 3) Fichiers uploadés fraîchement dans $_FILES['images']
 *
 * @return array<string, array{name:string,bytes:string}>
 */
function collectEditorImages(PDO $pdo, int $trainerId, ?int $questionnaireId = null): array
{
    $imagesMap = [];

    // 1. Images déjà présentes sur le serveur pour le questionnaire édité
    if ($questionnaireId !== null && $questionnaireId > 0) {
        $owned = getOwnedQuestionnaire($pdo, $questionnaireId, $trainerId);
        if ($owned !== null) {
            $dir = getQuestionnaireImagesDir($questionnaireId);
            if (is_dir($dir)) {
                $files = @scandir($dir);
                if (is_array($files)) {
                    foreach ($files as $f) {
                        if ($f === '.' || $f === '..') {
                            continue;
                        }
                        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                        if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                            continue;
                        }
                        $path = $dir . '/' . $f;
                        if (is_file($path)) {
                            $bytes = @file_get_contents($path);
                            if (is_string($bytes)) {
                                $imagesMap[strtolower($f)] = [
                                    'name' => $f,
                                    'bytes' => $bytes,
                                ];
                            }
                        }
                    }
                }
            }
        }
    }

    // 2. Images ré-encodées (issues d'un ZIP rechargé dans l'éditeur)
    $rawInline = (string) ($_POST['inline_images_json'] ?? '');
    if ($rawInline !== '') {
        $inline = json_decode($rawInline, true);
        if (is_array($inline)) {
            foreach ($inline as $name => $dataUrl) {
                if (!is_string($name) || !is_string($dataUrl)) {
                    continue;
                }
                $cleanName = basename(str_replace('\\', '/', $name));
                $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
                if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                    continue;
                }
                if (preg_match('#^data:image/[a-zA-Z0-9+.-]+;base64,(.+)$#s', $dataUrl, $m)) {
                    $bytes = base64_decode($m[1], true);
                    if ($bytes !== false && @getimagesizefromstring($bytes) !== false) {
                        $imagesMap[strtolower($cleanName)] = [
                            'name' => $cleanName,
                            'bytes' => $bytes,
                        ];
                    }
                }
            }
        }
    }

    // 3. Fichiers images fraîchement sélectionnés dans l'éditeur
    if (isset($_FILES['images']) && is_array($_FILES['images']) && isset($_FILES['images']['name']) && is_array($_FILES['images']['name'])) {
        $count = count($_FILES['images']['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $rawName = basename(str_replace('\\', '/', (string) ($_FILES['images']['name'][$i] ?? '')));
            if ($err !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException("Erreur lors de l'envoi de l'image « {$rawName} ».");
            }
            $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true)) {
                throw new InvalidArgumentException("Image « {$rawName} » : format non supporté (jpg, jpeg, png, gif, webp).");
            }
            $tmpPath = (string) ($_FILES['images']['tmp_name'][$i] ?? '');
            $bytes = $tmpPath !== '' ? @file_get_contents($tmpPath) : false;
            if ($bytes === false || @getimagesizefromstring($bytes) === false) {
                throw new InvalidArgumentException("Le fichier « {$rawName} » n'est pas une image valide.");
            }
            $imagesMap[strtolower($rawName)] = [
                'name' => $rawName,
                'bytes' => $bytes,
            ];
        }
    }

    return $imagesMap;
}

/**
 * Collecte les fichiers joints à télécharger depuis l'éditeur :
 * 1) Fichiers existants d'un questionnaire en cours d'édition (si questionnaire_id > 0)
 * 2) Data URLs base64 issues d'un ZIP rechargé dans l'éditeur
 * 3) Fichiers uploadés fraîchement dans $_FILES['attachments']
 *
 * @return array<string, array{name:string,bytes:string}>
 */
function collectEditorAttachments(PDO $pdo, int $trainerId, ?int $questionnaireId = null, int $maxBytes = 10485760): array
{
    $filesMap = [];

    if ($questionnaireId !== null && $questionnaireId > 0) {
        $owned = getOwnedQuestionnaire($pdo, $questionnaireId, $trainerId);
        if ($owned !== null) {
            $dir = getQuestionnaireFilesDir($questionnaireId);
            if (is_dir($dir)) {
                $files = @scandir($dir);
                if (is_array($files)) {
                    foreach ($files as $f) {
                        if ($f === '.' || $f === '..') {
                            continue;
                        }
                        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                        if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
                            continue;
                        }
                        $path = $dir . '/' . $f;
                        if (is_file($path)) {
                            $bytes = @file_get_contents($path);
                            if (is_string($bytes)) {
                                $filesMap[strtolower($f)] = [
                                    'name' => $f,
                                    'bytes' => $bytes,
                                ];
                            }
                        }
                    }
                }
            }
        }
    }

    $rawInline = (string) ($_POST['inline_files_json'] ?? '');
    if ($rawInline !== '') {
        $inline = json_decode($rawInline, true);
        if (is_array($inline)) {
            foreach ($inline as $name => $dataUrl) {
                if (!is_string($name) || !is_string($dataUrl)) {
                    continue;
                }
                $cleanName = basename(str_replace('\\', '/', $name));
                $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
                if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
                    continue;
                }
                if (preg_match('#^data:[^;]+;base64,(.+)$#s', $dataUrl, $m)) {
                    $bytes = base64_decode($m[1], true);
                    if ($bytes !== false && strlen($bytes) <= $maxBytes) {
                        $filesMap[strtolower($cleanName)] = [
                            'name' => $cleanName,
                            'bytes' => $bytes,
                        ];
                    }
                }
            }
        }
    }

    if (isset($_FILES['attachments']) && is_array($_FILES['attachments']) && isset($_FILES['attachments']['name']) && is_array($_FILES['attachments']['name'])) {
        $count = count($_FILES['attachments']['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($_FILES['attachments']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $rawName = basename(str_replace('\\', '/', (string) ($_FILES['attachments']['name'][$i] ?? '')));
            if ($err !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException("Erreur lors de l'envoi du fichier « {$rawName} ».");
            }
            $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
                throw new InvalidArgumentException("Fichier « {$rawName} » : format non autorisé.");
            }
            $tmpPath = (string) ($_FILES['attachments']['tmp_name'][$i] ?? '');
            $bytes = $tmpPath !== '' ? @file_get_contents($tmpPath) : false;
            if ($bytes === false || strlen($bytes) > $maxBytes) {
                throw new InvalidArgumentException("Le fichier « {$rawName} » est invalide ou dépasse 10 Mo.");
            }
            $filesMap[strtolower($rawName)] = [
                'name' => $rawName,
                'bytes' => $bytes,
            ];
        }
    }

    return $filesMap;
}

function editorSlugify(string $title, string $fallback = 'questionnaire'): string
{
    $norm = normalizeTextAnswer($title);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $norm) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 48) : $fallback;
}

function editorQuestionForJs(array $q): array
{
    $type = (string) ($q['type'] ?? 'single');
    $correct = $q['correct'] ?? [];
    if ($type === 'text' && is_array($correct) && isset($correct['raw'])) {
        $correct = array_values((array) $correct['raw']);
    }
    if ($type === 'fill_blanks' && is_array($correct)) {
        $blanks = [];
        foreach ($correct as $b) {
            if (is_array($b) && isset($b['raw'])) {
                $blanks[] = array_values((array) $b['raw']);
            } elseif (is_array($b)) {
                $blanks[] = array_values($b);
            } else {
                $blanks[] = [(string) $b];
            }
        }
        $correct = $blanks;
    }

    return [
        'type' => $type,
        'question' => (string) ($q['prompt'] ?? ($q['question'] ?? '')),
        'options' => $q['options'] ?? [],
        'correct' => $correct,
        'config' => is_array($q['config'] ?? null) ? $q['config'] : [],
        'explanation' => (string) ($q['explanation'] ?? ''),
        'points' => (float) ($q['points'] ?? 1.0),
        'image' => (string) ($q['image'] ?? ''),
        'attachment' => (string) ($q['attachment'] ?? ''),
        'allow_focus_loss' => !empty($q['allow_focus_loss']),
        'time_limit' => ($q['time_limit_sec'] ?? null) !== null ? (string) $q['time_limit_sec'] : '',
    ];
}

function buildLosslessJsonPayload(array $questions, array $meta): string
{
    $exportQuestions = [];
    foreach ($questions as $q) {
        $entry = [
            'type' => $q['type'],
            'question' => $q['prompt'],
            'options' => $q['options'],
            'correct' => $q['correct'],
            'config' => $q['config'] ?? [],
            'explanation' => $q['explanation'] ?? '',
            'points' => $q['points'],
            'allow_focus_loss' => !empty($q['allow_focus_loss']),
        ];
        if (!empty($q['image'])) {
            $entry['image'] = $q['image'];
        }
        if (!empty($q['attachment'])) {
            $entry['attachment'] = $q['attachment'];
        }
        if (($q['time_limit_sec'] ?? null) !== null) {
            $entry['time_limit'] = $q['time_limit_sec'];
        }
        $exportQuestions[] = $entry;
    }

    $json = json_encode([
        'title' => (string) ($meta['title'] ?? ''),
        'description' => (string) ($meta['description'] ?? ''),
        'global_time_limit_sec' => $meta['global_time_limit_sec'] ?? null,
        'pass_threshold_pct' => (float) ($meta['pass_threshold_pct'] ?? 50.0),
        'questions' => $exportQuestions,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    if ($json === false) {
        throw new RuntimeException('Impossible de sérialiser le questionnaire en JSON.');
    }
    return $json;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Jeton de sécurité CSRF invalide. Rechargez la page.');
        }

        $postedQid = isset($_POST['questionnaire_id']) && ctype_digit((string) $_POST['questionnaire_id']) && (int) $_POST['questionnaire_id'] > 0
            ? (int) $_POST['questionnaire_id']
            : null;

        if ($action === 'parse_existing') {
            if (!isset($_FILES['source_file']) || !is_array($_FILES['source_file']) || $_FILES['source_file']['error'] !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('Veuillez sélectionner un fichier .csv, .json ou .zip valide.');
            }
            $origName = basename((string) $_FILES['source_file']['name']);
            $tmpPath = (string) $_FILES['source_file']['tmp_name'];
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            $imagesOut = [];
            $filesOut = [];
            if ($ext === 'zip') {
                $pkg = extractZipPackage($tmpPath);
                foreach ($pkg['images'] as $img) {
                    $imgExt = strtolower(pathinfo($img['name'], PATHINFO_EXTENSION));
                    $mime = $imgExt === 'jpg' ? 'jpeg' : $imgExt;
                    $imagesOut[$img['name']] = 'data:image/' . $mime . ';base64,' . base64_encode($img['bytes']);
                }
                foreach (($pkg['attachments'] ?? []) as $att) {
                    $filesOut[$att['name']] = 'data:application/octet-stream;base64,' . base64_encode($att['bytes']);
                }
            } else {
                $rawContent = file_get_contents($tmpPath);
                if ($rawContent === false || trim($rawContent) === '') {
                    throw new InvalidArgumentException('Le fichier est vide ou illisible.');
                }
                $pkg = parseQuestionsPackage($rawContent, $origName);
            }

            $editorQuestions = array_map('editorQuestionForJs', $pkg['questions']);

            jsonResponse([
                'ok' => true,
                'questions' => $editorQuestions,
                'global_time_limit_sec' => $pkg['global_time_limit_sec'] ?? null,
                'title' => (string) ($pkg['title'] ?? ''),
                'description' => (string) ($pkg['description'] ?? ''),
                'pass_threshold_pct' => isset($pkg['pass_threshold_pct']) ? (float) $pkg['pass_threshold_pct'] : null,
                'images' => $imagesOut,
                'attachments' => $filesOut,
            ]);
        }

        $rawGlobalMin = str_replace(',', '.', trim((string) ($_POST['global_time_limit_min'] ?? '')));
        $globalTimeLimitSec = null;
        if ($rawGlobalMin !== '' && $rawGlobalMin !== '0') {
            if (!is_numeric($rawGlobalMin) || (float) $rawGlobalMin <= 0 || (float) $rawGlobalMin > 1440) {
                throw new InvalidArgumentException('La durée globale doit être un nombre de minutes positif (max 1440 min).');
            }
            $globalTimeLimitSec = (int) round((float) $rawGlobalMin * 60);
        }

        $rawPassPct = str_replace(',', '.', trim((string) ($_POST['pass_threshold_pct'] ?? '50')));
        $passThresholdPct = is_numeric($rawPassPct) ? max(0.0, min(100.0, round((float) $rawPassPct, 2))) : 50.0;

        $meta = [
            'title' => trim((string) ($_POST['quiz_title'] ?? ($_POST['title'] ?? ''))),
            'description' => trim((string) ($_POST['quiz_description'] ?? '')),
            'folder' => trim((string) ($_POST['quiz_folder'] ?? '')),
            'tags' => trim((string) ($_POST['quiz_tags'] ?? '')),
            'status' => (string) ($_POST['quiz_status'] ?? 'active'),
            'global_time_limit_sec' => $globalTimeLimitSec,
            'pass_threshold_pct' => $passThresholdPct,
        ];

        if ($action === 'save_library') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $imagesMap = collectEditorImages($pdo, $trainerId, $postedQid);
            $filesMap = collectEditorAttachments($pdo, $trainerId, $postedQid);

            $meta['source_filename'] = 'editeur_qcm.json';
            $renameMap = [];
            $savedId = saveQuestionnaire($pdo, $trainerId, $postedQid, $meta, $questions, $imagesMap, false, $filesMap, $renameMap);

            // Reconstruire les URL d'images et fichiers serveur pour rafraîchir les aperçus
            $serverImages = [];
            $qDir = getQuestionnaireImagesDir($savedId);
            if (is_dir($qDir)) {
                $files = @scandir($qDir);
                if (is_array($files)) {
                    foreach ($files as $f) {
                        if ($f === '.' || $f === '..') {
                            continue;
                        }
                        $serverImages[$f] = '/image.php?questionnaire=' . $savedId . '&file=' . rawurlencode($f);
                    }
                }
            }
            $serverFiles = [];
            $fDir = getQuestionnaireFilesDir($savedId);
            if (is_dir($fDir)) {
                $files = @scandir($fDir);
                if (is_array($files)) {
                    foreach ($files as $f) {
                        if ($f === '.' || $f === '..') {
                            continue;
                        }
                        $serverFiles[$f] = '/download.php?questionnaire=' . $savedId . '&file=' . rawurlencode($f);
                    }
                }
            }

            jsonResponse([
                'ok' => true,
                'questionnaire_id' => $savedId,
                'server_images' => $serverImages,
                'server_files' => $serverFiles,
                'renamed_images' => $renameMap,
                'message' => $postedQid !== null ? 'Questionnaire mis à jour dans votre bibliothèque.' : 'Questionnaire enregistré dans votre bibliothèque.',
                'session_url' => '/trainer/import.php?from_questionnaire=' . $savedId,
            ]);
        }

        if ($action === 'export_csv') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $csv = buildQuestionsCsv($questions);
            $slug = editorSlugify($meta['title']);

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="questions_' . $slug . '.csv"');
            header('Cache-Control: no-store');
            echo "\xEF\xBB\xBF" . $csv;
            exit;
        }

        if ($action === 'export_json') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $json = buildLosslessJsonPayload($questions, $meta);
            $slug = editorSlugify($meta['title']);

            header('Content-Type: application/json; charset=UTF-8');
            header('Content-Disposition: attachment; filename="questions_' . $slug . '.json"');
            header('Cache-Control: no-store');
            echo $json;
            exit;
        }

        if ($action === 'export_zip') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $imagesMap = collectEditorImages($pdo, $trainerId, $postedQid);
            $filesMap = collectEditorAttachments($pdo, $trainerId, $postedQid);

            $referencedImages = [];
            $referencedFiles = [];
            foreach ($questions as $idx => $q) {
                if ($q['image'] !== null) {
                    $lookup = strtolower((string) $q['image']);
                    if (!isset($imagesMap[$lookup])) {
                        throw new InvalidArgumentException(
                            'Question #' . ($idx + 1) . ' : l\'image « ' . $q['image'] . ' » est indiquée mais aucun fichier image correspondant n\'a été chargé.'
                        );
                    }
                    $questions[$idx]['image'] = $imagesMap[$lookup]['name'];
                    $referencedImages[$lookup] = $imagesMap[$lookup];
                }
                if (($q['attachment'] ?? null) !== null) {
                    $alookup = strtolower((string) $q['attachment']);
                    if (!isset($filesMap[$alookup])) {
                        throw new InvalidArgumentException(
                            'Question #' . ($idx + 1) . ' : le fichier joint « ' . $q['attachment'] . ' » est indiqué mais aucun fichier correspondant n\'a été chargé.'
                        );
                    }
                    $questions[$idx]['attachment'] = $filesMap[$alookup]['name'];
                    $referencedFiles[$alookup] = $filesMap[$alookup];
                }
            }

            $jsonContent = buildLosslessJsonPayload($questions, $meta);
            $tmpZip = createAllInOneZipFile($jsonContent, array_values($referencedImages), 'questions.json', array_values($referencedFiles));
            $slug = editorSlugify($meta['title']);

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="kit_' . $slug . '.zip"');
            header('Content-Length: ' . (string) filesize($tmpZip));
            header('Cache-Control: no-store');
            readfile($tmpZip);
            @unlink($tmpZip);
            exit;
        }

        if ($action === 'create_session') {
            $questions = parseEditorPayloadQuestions((string) ($_POST['questions_json'] ?? ''));
            $imagesMap = collectEditorImages($pdo, $trainerId, $postedQid);
            $filesMap = collectEditorAttachments($pdo, $trainerId, $postedQid);
            $jsonContent = buildLosslessJsonPayload($questions, $meta);

            $title = trim((string) ($_POST['title'] ?? $meta['title']));
            $rawCode = trim((string) ($_POST['code'] ?? ''));
            $penaltyMode = (string) ($_POST['penalty_mode'] ?? 'question_zero');
            $rawScale = str_replace(',', '.', trim((string) ($_POST['target_scale'] ?? '')));
            $rawGraceMs = trim((string) ($_POST['grace_ms'] ?? (string) defaultGraceMs()));
            $shuffleQuestions = isset($_POST['shuffle_questions']) && $_POST['shuffle_questions'] === '1' ? 1 : 0;
            $shuffleOptions = isset($_POST['shuffle_options']) && $_POST['shuffle_options'] === '1' ? 1 : 0;
            $feedbackMode = (string) ($_POST['feedback_mode'] ?? 'hidden');
            $rawDraw = trim((string) ($_POST['question_draw_count'] ?? ''));

            $targetScale = null;
            if ($rawScale !== '') {
                if (!is_numeric($rawScale) || (float) $rawScale <= 0 || (float) $rawScale > 1000) {
                    throw new InvalidArgumentException('Le barème cible doit être un nombre positif (ex : 20).');
                }
                $targetScale = round((float) $rawScale, 2);
            }

            $graceMs = ctype_digit($rawGraceMs) ? (int) $rawGraceMs : defaultGraceMs();
            $drawCount = ($rawDraw !== '' && ctype_digit($rawDraw) && (int) $rawDraw > 0) ? (int) $rawDraw : null;

            $code = persistNewSession(
                $pdo,
                $title,
                $rawCode,
                $penaltyMode,
                $targetScale,
                $graceMs,
                $shuffleQuestions,
                $shuffleOptions,
                $globalTimeLimitSec,
                'editeur_qcm.json',
                $jsonContent,
                $questions,
                $imagesMap,
                $trainerId,
                $postedQid,
                $passThresholdPct,
                $feedbackMode,
                $drawCount,
                $filesMap
            );

            jsonResponse([
                'ok' => true,
                'redirect' => '/trainer/import.php?session=' . rawurlencode($code) . '&msg=created',
            ]);
        }

        throw new InvalidArgumentException('Action non reconnue.');
    } catch (Throwable $e) {
        if (in_array($action, ['parse_existing', 'save_library', 'create_session', 'export_csv', 'export_json', 'export_zip'], true)) {
            jsonResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        http_response_code(400);
        exit(e($e->getMessage()));
    }
}

// Chargement d'un questionnaire existant depuis la bibliothèque (?questionnaire=<ID>)
$editingId = null;
$initialData = null;
$loadError = '';
if (isset($_GET['questionnaire']) && ctype_digit((string) $_GET['questionnaire'])) {
    $reqId = (int) $_GET['questionnaire'];
    if ($reqId > 0) {
        $loaded = getQuestionnaireWithQuestions($pdo, $reqId, $trainerId);
        if ($loaded === null) {
            $loadError = 'Questionnaire introuvable ou vous n\'avez pas la permission de le modifier.';
        } else {
            $editingId = $reqId;
            $serverImages = [];
            $serverFiles = [];
            foreach ($loaded['questions'] as $lq) {
                if (!empty($lq['image'])) {
                    $fn = (string) $lq['image'];
                    $serverImages[$fn] = '/image.php?questionnaire=' . $reqId . '&file=' . rawurlencode($fn);
                }
                if (!empty($lq['attachment'])) {
                    $afn = (string) $lq['attachment'];
                    $serverFiles[$afn] = '/download.php?questionnaire=' . $reqId . '&file=' . rawurlencode($afn);
                }
            }
            $initialData = [
                'questionnaire_id' => $reqId,
                'title' => (string) $loaded['title'],
                'description' => (string) $loaded['description'],
                'folder' => (string) $loaded['folder'],
                'tags' => implode(', ', (array) $loaded['tags']),
                'status' => (string) $loaded['status'],
                'global_time_limit_min' => $loaded['global_time_limit_sec'] !== null ? (string) round(((int) $loaded['global_time_limit_sec']) / 60, 2) : '',
                'pass_threshold_pct' => (float) $loaded['pass_threshold_pct'],
                'questions' => array_map('editorQuestionForJs', $loaded['questions']),
                'server_images' => $serverImages,
                'server_files' => $serverFiles,
            ];
        }
    }
}

$folders = listQuestionnaireFolders($pdo, $trainerId);
$navActive = 'editor';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Éditeur de questionnaires — site WEB d'éval</title>
  <link rel="stylesheet" href="/assets/style.css?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/style.css') ?>">
  <style>
    .editor-sticky-bar {
      position: sticky;
      top: 56px;
      z-index: 20;
      background: rgba(255, 255, 255, 0.96);
      backdrop-filter: blur(8px);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      box-shadow: 0 6px 18px rgba(15, 23, 42, 0.08);
      padding: 10px 16px;
      margin-bottom: 16px;
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
    }
    .editor-points-prominent {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 4px 10px;
      border-radius: 10px;
      background: var(--success-soft);
      border: 1.5px solid #86efac;
      color: #14532d;
      font-weight: 800;
      font-size: 0.95rem;
    }
    .editor-points-prominent input {
      width: 68px;
      min-height: 32px;
      padding: 3px 6px;
      font-size: 0.95rem;
      font-weight: 800;
      text-align: center;
      border: 1px solid #86efac;
      border-radius: 6px;
      background: #fff;
      color: #14532d;
    }
    .editor-total-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 6px 14px;
      border-radius: 999px;
      background: var(--success);
      color: #fff;
      font-weight: 800;
      font-size: 0.95rem;
    }
    .editor-hotspot-stage {
      position: relative;
      display: inline-block;
      max-width: 100%;
      border: 2px solid var(--primary);
      border-radius: 10px;
      overflow: hidden;
      cursor: crosshair;
      background: #fff;
      margin-top: 8px;
      user-select: none;
      touch-action: none;
    }
    .editor-hotspot-stage img {
      display: block;
      max-width: 100%;
      max-height: 380px;
      width: auto;
      height: auto;
      pointer-events: none;
    }
    .editor-hotspot-circle {
      position: absolute;
      border: 3px solid #dc2626;
      background: rgba(220, 38, 38, 0.22);
      border-radius: 50%;
      transform: translate(-50%, -50%);
      pointer-events: none;
      box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.85);
    }
    .editor-hotspot-rect {
      position: absolute;
      border: 3px solid #dc2626;
      background: rgba(220, 38, 38, 0.22);
      border-radius: 4px;
      pointer-events: none;
      box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.85);
    }
    .editor-hotspot-svg {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      pointer-events: none;
    }
    .editor-hotspot-poly {
      fill: rgba(220, 38, 38, 0.22);
      stroke: #dc2626;
      stroke-width: 3;
      vector-effect: non-scaling-stroke;
    }
    .editor-hotspot-line {
      fill: none;
      stroke: #dc2626;
      stroke-width: 3;
      stroke-dasharray: 5 4;
      vector-effect: non-scaling-stroke;
    }
    .editor-hotspot-vertex {
      position: absolute;
      width: 16px;
      height: 16px;
      margin: 0;
      padding: 0;
      border: 2px solid #fff;
      border-radius: 50%;
      background: #dc2626;
      transform: translate(-50%, -50%);
      cursor: grab;
      box-shadow: 0 1px 4px rgba(15, 23, 42, 0.45);
      z-index: 4;
      touch-action: none;
    }
    .editor-hotspot-vertex.is-selected {
      background: #1d4ed8;
      box-shadow: 0 0 0 3px rgba(29, 78, 216, 0.35);
      z-index: 5;
    }
    @media (pointer: coarse), (max-width: 640px) {
      .editor-hotspot-vertex::after {
        content: "";
        position: absolute;
        inset: -14px;
      }
    }
    .editor-hotspot-vertex:active {
      cursor: grabbing;
      transform: translate(-50%, -50%) scale(1.15);
    }
    .editor-hotspot-cross {
      position: absolute;
      width: 8px;
      height: 8px;
      background: #dc2626;
      border: 2px solid #fff;
      border-radius: 50%;
      transform: translate(-50%, -50%);
      pointer-events: none;
    }
    .editor-pair-row {
      display: grid;
      grid-template-columns: 1fr auto 1fr auto;
      gap: 8px;
      align-items: center;
    }
    .editor-blank-card {
      padding: 10px;
      border: 1px solid var(--border);
      border-radius: 8px;
      background: var(--surface-alt);
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .editor-sub-box {
      padding: 12px;
      border-radius: var(--radius-sm);
      background: var(--surface-alt);
      border: 1px solid var(--border);
      margin-top: 10px;
    }
    @media (max-width: 640px) {
      .editor-sticky-bar {
        top: 0;
      }
      .editor-pair-row {
        grid-template-columns: 1fr;
      }
    }
  </style>
</head>
<body>
  <?php require __DIR__ . '/_nav.php'; ?>

  <main class="container container-wide" style="margin-top: 16px; padding-bottom: 60px;">
    <?php if ($loadError !== ''): ?>
      <div class="alert alert-danger" role="alert"><?= e($loadError) ?></div>
    <?php endif; ?>

    <div id="editor-alert" class="alert alert-danger" role="alert" style="display:none;"></div>
    <div id="editor-info" class="alert alert-success" role="status" style="display:none;"></div>

    <!-- Barre collante : total points + actions rapides -->
    <div class="editor-sticky-bar">
      <div class="actions-inline">
        <span class="badge badge-blue" id="stat-count"
              data-tooltip-title="Nombre de questions"
              data-tooltip="Total de questions actuellement présentes dans ce questionnaire.">0 question</span>
        <span class="editor-total-pill" id="stat-points"
              data-tooltip-title="Barème total"
              data-tooltip="Somme des points de toutes les questions (utilisée comme base avant conversion éventuelle sur /20).">Total : 0 pt</span>
        <span class="badge badge-gray" id="stat-time"
              data-tooltip-title="Durée prévue"
              data-tooltip="Indique la limite globale saisie ou le cumul des chronos individuels par question.">Sans limite</span>
        <span class="badge badge-gray" id="stat-mode-badge"
              data-tooltip-title="État d'édition"
              data-tooltip="Indique si vous modifiez un modèle déjà enregistré (#ID) ou un nouveau brouillon."><?= $editingId !== null ? 'Édition #' . $editingId : 'Nouveau' ?></span>
        <span class="badge editor-dirty-badge hidden" id="stat-dirty-badge" role="status" aria-live="polite"
              data-tooltip-title="Modifications non enregistrées"
              data-tooltip="Pensez à cliquer sur « Enregistrer en bibliothèque » pour sauvegarder vos changements côté serveur.">Modifications non enregistrées</span>
      </div>
      <div class="actions-inline">
        <button type="button" class="btn btn-primary btn-sm" id="btn-save-library-top"
                data-tooltip-title="Enregistrer en bibliothèque"
                data-tooltip="Sauvegarde ce questionnaire dans votre bibliothèque privée sans lancer de session élèves.">
          <?= trainerSvg('save', 14) ?>
          <span>Enregistrer en bibliothèque</span>
        </button>
        <button type="button" class="btn btn-secondary btn-sm" id="btn-add-question-top"
                data-tooltip-title="Ajouter une question"
                data-tooltip="Ajoute une nouvelle carte de question en bas de la liste.">
          <?= trainerSvg('plus', 14) ?>
          <span>Question</span>
        </button>
      </div>
    </div>

    <!-- Métadonnées du questionnaire -->
    <section class="card" style="margin-bottom: 18px;">
      <div class="editor-toolbar">
        <div>
          <h1 class="card-title" style="margin-bottom: 4px;">
            <?= $editingId !== null ? 'Modifier le questionnaire' : 'Construire un questionnaire' ?>
          </h1>
          <p class="muted" style="margin:0;">10 formats de questions pris en charge (QCU, QCM, Texte, Vrai/Faux, Numérique, Classement, Appariement, Texte à trous, Ouverte, Zone cliquable).</p>
        </div>
        <div class="actions-inline">
          <button type="button" class="btn btn-ghost btn-sm"
                  onclick="if (window.openTrainerHelp) window.openTrainerHelp('page');"
                  data-tooltip-title="Guide des 10 formats"
                  data-tooltip="Ouvre l'aide détaillée de l'éditeur (10 formats, modes de notation, 3 formes Hotspot et multi-zones OU).">
            <?= trainerSvg('help', 14) ?>
            <span>Guide des 10 formats</span>
          </button>
          <a class="btn btn-ghost btn-sm" href="/trainer/guide.php#formats-questions"
             data-tooltip-title="Page guide complète"
             data-tooltip="Ouvre la documentation complète avec recherche instantanée sur les formats.">
            <?= trainerSvg('book', 14) ?>
          </a>
          <label class="btn btn-secondary btn-sm" style="cursor:pointer;"
                 data-tooltip-title="Importer un fichier"
                 data-tooltip="Charge les questions (et images/fichiers joints d'un ZIP) depuis un fichier .csv, .json ou .zip dans l'éditeur.">
            <?= trainerSvg('upload', 14) ?>
            <span>Importer un fichier</span>
            <input type="file" id="load-existing-file" accept=".csv,.json,.txt,.zip" class="sr-only">
          </label>
          <button type="button" class="btn btn-ghost btn-sm" id="btn-reset-editor"
                  data-tooltip-title="Repartir de zéro"
                  data-tooltip="Efface le brouillon affiché pour créer un nouveau sujet vierge. Ne supprime rien dans votre bibliothèque.">
            <?= trainerSvg('rotate-ccw', 14) ?>
            <span>Repartir de zéro</span>
          </button>
        </div>
      </div>

      <div class="form-grid" style="margin-top: 16px;">
        <div class="form-group">
          <label class="form-label" for="quiz-title">Titre du questionnaire *</label>
          <input class="input" type="text" id="quiz-title" placeholder="Ex : Évaluation Tableur &amp; Culture numérique">
        </div>
        <div class="form-group">
          <label class="form-label" for="quiz-folder">Dossier</label>
          <input class="input" type="text" id="quiz-folder" list="editor-folders" placeholder="Ex : 2026 - Bac Pro">
          <span class="form-hint">Permet de classer et filtrer vos modèles par groupe ou module.</span>
          <datalist id="editor-folders">
            <?php foreach ($folders as $f): ?>
              <option value="<?= e($f) ?>">
            <?php endforeach; ?>
          </datalist>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="quiz-description">Description / consigne générale (optionnel)</label>
        <textarea class="textarea" id="quiz-description" rows="2" placeholder="Présentation rapide visible dans votre bibliothèque…"></textarea>
      </div>

      <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:12px;">
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label" for="quiz-tags">Tags (séparés par virgules)</label>
          <input class="input" type="text" id="quiz-tags" placeholder="ex : web, sql, 2nde">
          <span class="form-hint">Mots-clés pour retrouver vite le sujet.</span>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label" for="quiz-status">Statut</label>
          <select class="select" id="quiz-status">
            <option value="active" selected>Actif</option>
            <option value="standby">En veille (brouillon)</option>
          </select>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label" for="sess-global-min">Durée globale (min)</label>
          <input class="input" type="text" id="sess-global-min" placeholder="Vide = sans limite">
          <span class="form-hint">Laissez vide pour aucune limite globale.</span>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label" for="quiz-pass-pct">Seuil d'acquisition (%)</label>
          <input class="input" type="number" id="quiz-pass-pct" min="0" max="100" step="1" value="50">
          <span class="form-hint">Pourcentage minimal pour « Acquis ».</span>
        </div>
      </div>
    </section>

    <!-- Liste des questions -->
    <div id="questions-list" class="editor-questions-list"></div>

    <div style="margin: 16px 0 24px;">
      <button type="button" class="btn btn-secondary btn-block" id="btn-add-question"
              data-tooltip-title="Ajouter une question"
              data-tooltip="Insère une nouvelle question à la fin du questionnaire.">
        <?= trainerSvg('plus', 15) ?>
        <span>Ajouter une question</span>
      </button>
    </div>

    <!-- Sauvegarde, Export et création directe de session -->
    <div class="grid-2">
      <section class="card">
        <h2 class="card-title">Bibliothèque &amp; Export</h2>
        <p class="muted">Enregistrez votre questionnaire dans votre bibliothèque privée pour le réutiliser, ou téléchargez-le (le <strong>JSON</strong> et le <strong>ZIP All-in-One</strong> conservent les 10 formats sans perte).</p>
        <div class="actions-inline" style="margin-top: 14px;">
          <button type="button" class="btn btn-primary" id="btn-save-library"
                  data-tooltip-title="Enregistrer dans la Bibliothèque"
                  data-tooltip="Sauvegarde ce modèle (questions, médias et paramètres) dans votre espace privé.">
            <?= trainerSvg('save', 15) ?>
            <span>Enregistrer dans la Bibliothèque</span>
          </button>
          <a class="btn btn-secondary" href="/trainer/library.php"
             data-tooltip-title="Ouvrir la Bibliothèque"
             data-tooltip="Retourne à la liste de vos modèles enregistrés.">
            <?= trainerSvg('book', 15) ?>
            <span>Ouvrir la Bibliothèque</span>
          </a>
        </div>
        <div class="actions-inline" style="margin-top: 12px;">
          <button type="button" class="btn btn-subtle btn-sm" id="btn-download-csv"
                  data-tooltip-title="Exporter CSV"
                  data-tooltip="Export tableur léger (sans les images). Pratique pour éditer dans Excel, mais préférez JSON ou ZIP pour les 10 formats V2.">
            <?= trainerSvg('file-spreadsheet', 14) ?>
            <span>Exporter CSV</span>
          </button>
          <button type="button" class="btn btn-subtle btn-sm" id="btn-download-json"
                  data-tooltip-title="Exporter JSON"
                  data-tooltip="Export texte sans perte des 10 formats et paramètres (sans les fichiers images).">
            <?= trainerSvg('file-code', 14) ?>
            <span>Exporter JSON</span>
          </button>
          <button type="button" class="btn btn-success btn-sm" id="btn-download-zip"
                  data-tooltip-title="Exporter ZIP All-in-One"
                  data-tooltip="Export complet prêt à réimporter ou partager : contient questions.json, toutes les images et les fichiers joints.">
            <?= trainerSvg('download', 14) ?>
            <span>Exporter ZIP All-in-One</span>
          </button>
        </div>
      </section>

      <section class="card">
        <h2 class="card-title">Créer une session directement</h2>
        <p class="muted">Publiez immédiatement ce questionnaire pour obtenir son QR code.</p>
        <div class="form-grid" style="margin-top: 10px;">
          <div class="form-group">
            <label class="form-label" for="sess-penalty">Gestion des sorties d'écran</label>
            <select class="select" id="sess-penalty">
              <option value="question_zero" selected>0 pt sur la question quittée (recommandé)</option>
              <option value="log_only">Enregistrer sans pénalité</option>
              <option value="none">Désactivé</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label" for="sess-feedback">Feedback élève</label>
            <select class="select" id="sess-feedback">
              <option value="hidden" selected>Masqué (copie enregistrée)</option>
              <option value="score_only">Score uniquement</option>
              <option value="detailed">Corrigé détaillé + explications</option>
            </select>
          </div>
        </div>

        <details class="advanced-options">
          <summary>
            <span style="display:inline-flex; align-items:center; gap:7px;">
              <?= trainerSvg('sliders', 15) ?>
              <span>Options avancées (code, barème, tirage, mélange)</span>
            </span>
            <?= trainerSvg('chevron-down', 16, 'advanced-chevron') ?>
          </summary>
          <div class="advanced-options-body">
            <div class="form-grid" style="margin-top:10px;">
              <div class="form-group">
                <label class="form-label" for="sess-code">Code session (optionnel)</label>
                <input class="input" type="text" id="sess-code" placeholder="Auto (ex : EVAL-A7K9M2)">
              </div>
              <div class="form-group">
                <label class="form-label" for="sess-scale">Barème cible (optionnel)</label>
                <input class="input" type="text" id="sess-scale" placeholder="Ex : 20">
              </div>
            </div>
            <div class="form-grid">
              <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" for="sess-draw">Tirage aléatoire (nb questions)</label>
                <input class="input" type="number" id="sess-draw" min="1" placeholder="Vide = toutes">
              </div>
              <div class="form-group" style="margin-bottom:0; display:flex; flex-direction:column; justify-content:flex-end;">
                <label class="checkbox-row">
                  <input type="checkbox" id="sess-shuffle-q">
                  <span>Mélanger les questions</span>
                </label>
                <label class="checkbox-row">
                  <input type="checkbox" id="sess-shuffle-o">
                  <span>Mélanger les choix QCM</span>
                </label>
              </div>
            </div>
          </div>
        </details>

        <button type="button" class="btn btn-primary btn-block" id="btn-create-session"
                data-tooltip-title="Lancer la session"
                data-tooltip="Publie immédiatement une session autonome avec son code unique et son QR code.">
          <?= trainerSvg('qr', 15) ?>
          <span>Créer la session et générer le QR code</span>
        </button>
      </section>
    </div>
  </main>

  <script>
    window.EDITOR_CSRF = <?= jsonEncodeForHtml($csrf) ?>;
    window.EDITOR_DEFAULT_GRACE_MS = <?= (int) defaultGraceMs() ?>;
    window.EDITOR_INITIAL = <?= jsonEncodeForHtml($initialData) ?>;
  </script>
  <script src="/assets/editor.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/editor.js') ?>"></script>
</body>
</html>
