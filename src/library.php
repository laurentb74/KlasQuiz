<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/zip_package.php';
require_once __DIR__ . '/image_optimizer.php';

/**
 * Bibliothèque privée de questionnaires réutilisables (CRUD, dossiers, statuts,
 * duplication, export ZIP et lancement de sessions indépendantes).
 */

const QUESTIONNAIRE_IMAGES_DIR = IMAGES_DIR;

/**
 * Retourne le chemin absolu du dossier d'images d'un questionnaire (data/images/q_<id>).
 */
function getQuestionnaireImagesDir(int $questionnaireId): string
{
    return QUESTIONNAIRE_IMAGES_DIR . '/q_' . $questionnaireId;
}

/**
 * Supprime le dossier d'images d'un questionnaire.
 */
function deleteQuestionnaireImagesDir(int $questionnaireId): void
{
    if ($questionnaireId <= 0) {
        return;
    }
    deleteImagesDirectory(getQuestionnaireImagesDir($questionnaireId));
}

/**
 * Retourne le chemin absolu du dossier de fichiers joints d'un questionnaire (data/files/q_<id>).
 */
function getQuestionnaireFilesDir(int $questionnaireId): string
{
    return FILES_DIR . '/q_' . $questionnaireId;
}

/**
 * Supprime le dossier de fichiers joints d'un questionnaire.
 */
function deleteQuestionnaireFilesDir(int $questionnaireId): void
{
    if ($questionnaireId <= 0) {
        return;
    }
    deleteImagesDirectory(getQuestionnaireFilesDir($questionnaireId));
}

/**
 * Liste les questionnaires d'un formateur avec compteurs et filtres.
 *
 * @return array<int, array<string, mixed>>
 */
function listQuestionnaires(
    PDO $pdo,
    int $trainerId,
    ?string $statusFilter = null,
    ?string $folderFilter = null,
    string $search = ''
): array {
    $sql = 'SELECT q.*,
                   (SELECT COUNT(*) FROM questionnaire_questions qq WHERE qq.questionnaire_id = q.id) AS question_count,
                   (SELECT COALESCE(SUM(qq.points), 0) FROM questionnaire_questions qq WHERE qq.questionnaire_id = q.id) AS total_points,
                   (SELECT COUNT(*) FROM sessions s WHERE s.questionnaire_id = q.id) AS session_count
            FROM questionnaires q
            WHERE q.trainer_id = :tid';
    $params = [':tid' => $trainerId];

    if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
        if (in_array($statusFilter, ['active', 'standby', 'archived'], true)) {
            $sql .= ' AND q.status = :status';
            $params[':status'] = $statusFilter;
        }
    }

    if ($folderFilter !== null && $folderFilter !== '') {
        if ($folderFilter === '__none__') {
            $sql .= " AND (q.folder = '' OR q.folder IS NULL)";
        } else {
            $sql .= ' AND q.folder = :folder';
            $params[':folder'] = $folderFilter;
        }
    }

    $trimmedSearch = trim($search);
    if ($trimmedSearch !== '') {
        $sql .= ' AND (q.title LIKE :s OR q.description LIKE :s OR q.folder LIKE :s OR q.tags_json LIKE :s)';
        $params[':s'] = '%' . $trimmedSearch . '%';
    }

    $sql .= ' ORDER BY q.updated_at DESC, q.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $decodedTags = json_decode((string) ($row['tags_json'] ?? '[]'), true);
        $row['tags'] = is_array($decodedTags) ? array_values($decodedTags) : [];
    }
    unset($row);

    return $rows;
}

/**
 * Liste les noms de dossiers distincts utilisés par un formateur.
 *
 * @return array<int, string>
 */
function listQuestionnaireFolders(PDO $pdo, int $trainerId): array
{
    $stmt = $pdo->prepare(
        "SELECT DISTINCT folder FROM questionnaires
         WHERE trainer_id = :tid AND folder != ''
         ORDER BY folder COLLATE NOCASE ASC"
    );
    $stmt->execute([':tid' => $trainerId]);
    $folders = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) {
        $folders[] = (string) $f;
    }
    return $folders;
}

/**
 * Charge un questionnaire appartenant à $trainerId ainsi que toutes ses questions décodées.
 *
 * @return array<string, mixed>|null
 */
function getQuestionnaireWithQuestions(PDO $pdo, int $questionnaireId, int $trainerId): ?array
{
    $q = getOwnedQuestionnaire($pdo, $questionnaireId, $trainerId);
    if ($q === null) {
        return null;
    }

    $decodedTags = json_decode((string) ($q['tags_json'] ?? '[]'), true);
    $q['tags'] = is_array($decodedTags) ? array_values($decodedTags) : [];

    $qStmt = $pdo->prepare(
        'SELECT * FROM questionnaire_questions WHERE questionnaire_id = :qid ORDER BY position ASC, id ASC'
    );
    $qStmt->execute([':qid' => $questionnaireId]);
    $questions = [];
    foreach ($qStmt->fetchAll() as $row) {
        $questions[] = [
            'id' => (int) $row['id'],
            'position' => (int) $row['position'],
            'type' => (string) $row['type'],
            'prompt' => (string) $row['prompt'],
            'options' => json_decode((string) $row['options_json'], true) ?? [],
            'correct' => json_decode((string) $row['correct_json'], true) ?? [],
            'config' => json_decode((string) $row['config_json'], true) ?? [],
            'explanation' => (string) ($row['explanation'] ?? ''),
            'points' => (float) $row['points'],
            'image' => $row['image_filename'] !== null ? (string) $row['image_filename'] : null,
            'image_filename' => $row['image_filename'] !== null ? (string) $row['image_filename'] : null,
            'attachment' => ($row['attachment_filename'] ?? null) !== null ? (string) $row['attachment_filename'] : null,
            'attachment_filename' => ($row['attachment_filename'] ?? null) !== null ? (string) $row['attachment_filename'] : null,
            'allow_focus_loss' => (int) ($row['allow_focus_loss'] ?? 0),
            'time_limit_sec' => $row['time_limit_sec'] !== null ? (int) $row['time_limit_sec'] : null,
        ];
    }

    $q['questions'] = $questions;
    return $q;
}

/**
 * Normalise un tableau ou une chaîne de tags CSV en liste unique propre.
 *
 * @return array<int, string>
 */
function normalizeTagsInput(mixed $rawTags): array
{
    $list = [];
    if (is_array($rawTags)) {
        $list = $rawTags;
    } elseif (is_string($rawTags)) {
        $list = explode(',', $rawTags);
    }
    $clean = [];
    foreach ($list as $tag) {
        $t = trim((string) $tag);
        if ($t !== '' && !in_array($t, $clean, true)) {
            $clean[] = mb_substr($t, 0, 40, 'UTF-8');
        }
    }
    return $clean;
}

/**
 * Crée ou met à jour un questionnaire dans la bibliothèque privée d'un formateur.
 *
 * @param array<string, mixed> $meta (title, description, folder, tags, status, global_time_limit_sec, pass_threshold_pct, source_filename)
 * @param array<int, array<string, mixed>> $parsedQuestions
 * @param array<string, array{name:string,tmp?:string,bytes?:string,path?:string}> $imagesMap
 * @return int Identifiant du questionnaire enregistré
 */
function saveQuestionnaire(
    PDO $pdo,
    int $trainerId,
    ?int $questionnaireId,
    array $meta,
    array $parsedQuestions,
    array $imagesMap,
    bool $replaceMissingImages = false,
    array $attachmentsMap = [],
    ?array &$renameMapOut = null
): int {
    $title = trim((string) ($meta['title'] ?? ''));
    if ($title === '') {
        throw new InvalidArgumentException('Le titre du questionnaire est obligatoire.');
    }
    $description = trim((string) ($meta['description'] ?? ''));
    $folder = trim((string) ($meta['folder'] ?? ''));
    $tags = normalizeTagsInput($meta['tags'] ?? []);
    $status = (string) ($meta['status'] ?? 'active');
    if (!in_array($status, ['active', 'standby', 'archived'], true)) {
        $status = 'active';
    }

    $globalTime = $meta['global_time_limit_sec'] ?? null;
    $globalTimeSec = ($globalTime !== null && (int) $globalTime > 0) ? (int) $globalTime : null;

    $passPct = isset($meta['pass_threshold_pct']) && is_numeric($meta['pass_threshold_pct'])
        ? max(0.0, min(100.0, round((float) $meta['pass_threshold_pct'], 2)))
        : 50.0;
    $sourceFilename = isset($meta['source_filename']) && trim((string) $meta['source_filename']) !== ''
        ? trim((string) $meta['source_filename'])
        : null;

    if (count($parsedQuestions) === 0) {
        throw new InvalidArgumentException('Le questionnaire doit contenir au moins une question.');
    }

    // Si mise à jour, vérifier la propriété stricte et inventorier les images/fichiers déjà stockés
    $existingImages = [];
    $existingFiles = [];
    if ($questionnaireId !== null) {
        assertQuestionnaireOwnership($pdo, $questionnaireId, $trainerId);
        $existingDir = getQuestionnaireImagesDir($questionnaireId);
        if (is_dir($existingDir)) {
            $files = @scandir($existingDir);
            if (is_array($files)) {
                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') {
                        continue;
                    }
                    $existingImages[strtolower($f)] = $f;
                }
            }
        }
        $existingFilesDir = getQuestionnaireFilesDir($questionnaireId);
        if (is_dir($existingFilesDir)) {
            $files = @scandir($existingFilesDir);
            if (is_array($files)) {
                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') {
                        continue;
                    }
                    $existingFiles[strtolower($f)] = $f;
                }
            }
        }
    }

    // Optimiser automatiquement les nouvelles images en WebP (sans collision avec l'existant non remplacé)
    $reservedLower = [];
    foreach ($existingImages as $exLower => $exName) {
        if (!isset($imagesMap[$exLower])) {
            $reservedLower[] = $exLower;
        }
    }
    $optResult = optimizeImagesMap($imagesMap, 1600, 83, $reservedLower);
    $imagesMap = $optResult['images'];
    $renameMap = $optResult['rename_map'];
    if ($renameMapOut !== null) {
        $renameMapOut = $renameMap;
    }

    // Vérifier que les images et pièces jointes référencées existent
    foreach ($parsedQuestions as $idx => $q) {
        $imgRef = $q['image'] ?? ($q['image_filename'] ?? null);
        if ($imgRef !== null && $imgRef !== '') {
            $lookup = strtolower((string) $imgRef);
            if (isset($renameMap[$lookup])) {
                $mappedKey = strtolower($renameMap[$lookup]);
                $parsedQuestions[$idx]['image'] = $imagesMap[$mappedKey]['name'] ?? $renameMap[$lookup];
            } elseif (isset($imagesMap[$lookup])) {
                $parsedQuestions[$idx]['image'] = $imagesMap[$lookup]['name'];
            } elseif (isset($existingImages[$lookup])) {
                $parsedQuestions[$idx]['image'] = $existingImages[$lookup];
            } elseif ($replaceMissingImages) {
                $parsedQuestions[$idx]['image'] = null;
            } else {
                throw new InvalidArgumentException(
                    'Question #' . ($idx + 1) . ' : l\'image « ' . $imgRef . ' » est référencée mais n\'a pas été fournie.'
                );
            }
        } else {
            $parsedQuestions[$idx]['image'] = null;
        }

        $attRef = $q['attachment'] ?? ($q['attachment_filename'] ?? null);
        if ($attRef !== null && $attRef !== '') {
            $lookup = strtolower((string) $attRef);
            if (isset($attachmentsMap[$lookup])) {
                $parsedQuestions[$idx]['attachment'] = $attachmentsMap[$lookup]['name'];
            } elseif (isset($existingFiles[$lookup])) {
                $parsedQuestions[$idx]['attachment'] = $existingFiles[$lookup];
            } elseif ($replaceMissingImages) {
                $parsedQuestions[$idx]['attachment'] = null;
            } else {
                throw new InvalidArgumentException(
                    'Question #' . ($idx + 1) . ' : le fichier joint « ' . $attRef . ' » est référencé mais n\'a pas été fourni.'
                );
            }
        } else {
            $parsedQuestions[$idx]['attachment'] = null;
        }
    }

    $now = nowIso();
    $isNew = ($questionnaireId === null);

    $pdo->exec('BEGIN IMMEDIATE');
    $inTx = true;
    try {
        if ($isNew) {
            $ins = $pdo->prepare(
                'INSERT INTO questionnaires (trainer_id, title, description, folder, tags_json, status, global_time_limit_sec, pass_threshold_pct, source_filename, created_at, updated_at)
                 VALUES (:tid, :title, :desc, :folder, :tags, :status, :gtime, :pass_pct, :src, :created, :updated)'
            );
            $ins->execute([
                ':tid' => $trainerId,
                ':title' => $title,
                ':desc' => $description,
                ':folder' => $folder,
                ':tags' => json_encode($tags, JSON_UNESCAPED_UNICODE),
                ':status' => $status,
                ':gtime' => $globalTimeSec,
                ':pass_pct' => $passPct,
                ':src' => $sourceFilename,
                ':created' => $now,
                ':updated' => $now,
            ]);
            $questionnaireId = (int) $pdo->lastInsertId();
        } else {
            $upd = $pdo->prepare(
                'UPDATE questionnaires
                 SET title = :title,
                     description = :desc,
                     folder = :folder,
                     tags_json = :tags,
                     status = :status,
                     global_time_limit_sec = :gtime,
                     pass_threshold_pct = :pass_pct,
                     source_filename = COALESCE(:src, source_filename),
                     updated_at = :updated
                 WHERE id = :id AND trainer_id = :tid'
            );
            $upd->execute([
                ':title' => $title,
                ':desc' => $description,
                ':folder' => $folder,
                ':tags' => json_encode($tags, JSON_UNESCAPED_UNICODE),
                ':status' => $status,
                ':gtime' => $globalTimeSec,
                ':pass_pct' => $passPct,
                ':src' => $sourceFilename,
                ':updated' => $now,
                ':id' => $questionnaireId,
                ':tid' => $trainerId,
            ]);

            $pdo->prepare('DELETE FROM questionnaire_questions WHERE questionnaire_id = :qid')
                ->execute([':qid' => $questionnaireId]);
        }

        $insQ = $pdo->prepare(
            'INSERT INTO questionnaire_questions (questionnaire_id, position, type, prompt, options_json, correct_json, config_json, explanation, points, image_filename, attachment_filename, allow_focus_loss, time_limit_sec)
             VALUES (:qid, :pos, :type, :prompt, :opts, :correct, :config, :explanation, :pts, :img, :att, :allow_focus, :tlim)'
        );
        foreach ($parsedQuestions as $idx => $q) {
            $insQ->execute([
                ':qid' => $questionnaireId,
                ':pos' => (int) ($q['position'] ?? ($idx + 1)),
                ':type' => (string) $q['type'],
                ':prompt' => (string) $q['prompt'],
                ':opts' => json_encode($q['options'] ?? [], JSON_UNESCAPED_UNICODE),
                ':correct' => json_encode($q['correct'] ?? [], JSON_UNESCAPED_UNICODE),
                ':config' => json_encode($q['config'] ?? [], JSON_UNESCAPED_UNICODE),
                ':explanation' => (string) ($q['explanation'] ?? ''),
                ':pts' => (float) ($q['points'] ?? 1.0),
                ':img' => $q['image'],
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
        throw $e;
    }

    // Écrire les nouvelles images dans data/images/q_<id>/
    $writtenFiles = [];
    if (count($imagesMap) > 0) {
        $dir = getQuestionnaireImagesDir($questionnaireId);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            if ($isNew) {
                $pdo->prepare('DELETE FROM questionnaires WHERE id = :id')->execute([':id' => $questionnaireId]);
            }
            throw new RuntimeException('Impossible de créer le répertoire des images du questionnaire.');
        }
        foreach ($imagesMap as $imgInfo) {
            $dest = $dir . '/' . $imgInfo['name'];
            $ok = false;
            if (isset($imgInfo['bytes'])) {
                $ok = (file_put_contents($dest, $imgInfo['bytes']) !== false);
            } elseif (isset($imgInfo['path'])) {
                $ok = @copy($imgInfo['path'], $dest);
            } elseif (isset($imgInfo['tmp'])) {
                $ok = (move_uploaded_file($imgInfo['tmp'], $dest) || copy($imgInfo['tmp'], $dest));
            }
            if (!$ok) {
                if ($isNew) {
                    deleteQuestionnaireImagesDir($questionnaireId);
                    deleteQuestionnaireFilesDir($questionnaireId);
                    $pdo->prepare('DELETE FROM questionnaires WHERE id = :id')->execute([':id' => $questionnaireId]);
                } else {
                    foreach ($writtenFiles as $wf) {
                        @unlink($wf);
                    }
                }
                throw new RuntimeException('Impossible d\'enregistrer l\'image « ' . $imgInfo['name'] . ' ».');
            }
            $writtenFiles[] = $dest;
        }
    }

    // Écrire les nouvelles pièces jointes dans data/files/q_<id>/
    if (count($attachmentsMap) > 0) {
        $filesDir = getQuestionnaireFilesDir($questionnaireId);
        if (!is_dir($filesDir) && !mkdir($filesDir, 0775, true) && !is_dir($filesDir)) {
            if ($isNew) {
                deleteQuestionnaireImagesDir($questionnaireId);
                $pdo->prepare('DELETE FROM questionnaires WHERE id = :id')->execute([':id' => $questionnaireId]);
            }
            throw new RuntimeException('Impossible de créer le répertoire des fichiers joints du questionnaire.');
        }
        foreach ($attachmentsMap as $attInfo) {
            $dest = $filesDir . '/' . $attInfo['name'];
            $ok = false;
            if (isset($attInfo['bytes'])) {
                $ok = (file_put_contents($dest, $attInfo['bytes']) !== false);
            } elseif (isset($attInfo['path'])) {
                $ok = @copy($attInfo['path'], $dest);
            } elseif (isset($attInfo['tmp'])) {
                $ok = (move_uploaded_file($attInfo['tmp'], $dest) || copy($attInfo['tmp'], $dest));
            }
            if (!$ok) {
                if ($isNew) {
                    deleteQuestionnaireImagesDir($questionnaireId);
                    deleteQuestionnaireFilesDir($questionnaireId);
                    $pdo->prepare('DELETE FROM questionnaires WHERE id = :id')->execute([':id' => $questionnaireId]);
                } else {
                    foreach ($writtenFiles as $wf) {
                        @unlink($wf);
                    }
                }
                throw new RuntimeException('Impossible d\'enregistrer le fichier joint « ' . $attInfo['name'] . ' ».');
            }
            $writtenFiles[] = $dest;
        }
    }

    // Sur mise à jour, purger les anciens fichiers images/pièces jointes devenus orphelins
    if (!$isNew) {
        $stillUsedImages = [];
        $stillUsedFiles = [];
        foreach ($parsedQuestions as $pq) {
            if (!empty($pq['image'])) {
                $stillUsedImages[strtolower((string) $pq['image'])] = true;
            }
            if (!empty($pq['attachment'])) {
                $stillUsedFiles[strtolower((string) $pq['attachment'])] = true;
            }
        }
        $imgDir = getQuestionnaireImagesDir($questionnaireId);
        foreach ($existingImages as $exLower => $exName) {
            if (!isset($stillUsedImages[$exLower])) {
                @unlink($imgDir . '/' . $exName);
            }
        }
        $attDir = getQuestionnaireFilesDir($questionnaireId);
        foreach ($existingFiles as $exLower => $exName) {
            if (!isset($stillUsedFiles[$exLower])) {
                @unlink($attDir . '/' . $exName);
            }
        }
    }

    return $questionnaireId;
}

/**
 * Change le statut d'un questionnaire ('active' | 'standby' | 'archived').
 */
function setQuestionnaireStatus(PDO $pdo, int $questionnaireId, int $trainerId, string $status): bool
{
    if (!in_array($status, ['active', 'standby', 'archived'], true)) {
        throw new InvalidArgumentException('Statut invalide (attendu : active, standby ou archived).');
    }
    assertQuestionnaireOwnership($pdo, $questionnaireId, $trainerId);

    $stmt = $pdo->prepare(
        'UPDATE questionnaires SET status = :st, updated_at = :upd WHERE id = :id AND trainer_id = :tid'
    );
    $stmt->execute([
        ':st' => $status,
        ':upd' => nowIso(),
        ':id' => $questionnaireId,
        ':tid' => $trainerId,
    ]);
    return $stmt->rowCount() > 0;
}

/**
 * Duplique un questionnaire (métadonnées + questions + images) dans la bibliothèque du formateur.
 */
function duplicateQuestionnaire(PDO $pdo, int $questionnaireId, int $trainerId): int
{
    $original = getQuestionnaireWithQuestions($pdo, $questionnaireId, $trainerId);
    if ($original === null) {
        throw new RuntimeException('Questionnaire introuvable ou accès refusé.', 404);
    }

    $srcImgDir = getQuestionnaireImagesDir($questionnaireId);
    $imagesMap = [];
    $srcFilesDir = getQuestionnaireFilesDir($questionnaireId);
    $attachmentsMap = [];
    foreach ($original['questions'] as $q) {
        if ($q['image'] !== null) {
            $path = $srcImgDir . '/' . $q['image'];
            if (is_file($path)) {
                $imagesMap[strtolower($q['image'])] = [
                    'name' => $q['image'],
                    'path' => $path,
                ];
            }
        }
        if (($q['attachment'] ?? null) !== null) {
            $fpath = $srcFilesDir . '/' . $q['attachment'];
            if (is_file($fpath)) {
                $attachmentsMap[strtolower($q['attachment'])] = [
                    'name' => $q['attachment'],
                    'path' => $fpath,
                ];
            }
        }
    }

    return saveQuestionnaire(
        $pdo,
        $trainerId,
        null,
        [
            'title' => $original['title'] . ' (copie)',
            'description' => $original['description'],
            'folder' => $original['folder'],
            'tags' => $original['tags'],
            'status' => 'standby',
            'global_time_limit_sec' => $original['global_time_limit_sec'],
            'pass_threshold_pct' => $original['pass_threshold_pct'],
            'source_filename' => $original['source_filename'],
        ],
        $original['questions'],
        $imagesMap,
        true,
        $attachmentsMap
    );
}

/**
 * Supprime définitivement un questionnaire appartenant à $trainerId et ses dossiers d'images / fichiers.
 */
function deleteQuestionnaire(PDO $pdo, int $questionnaireId, int $trainerId): bool
{
    assertQuestionnaireOwnership($pdo, $questionnaireId, $trainerId);
    $stmt = $pdo->prepare('DELETE FROM questionnaires WHERE id = :id AND trainer_id = :tid');
    $stmt->execute([':id' => $questionnaireId, ':tid' => $trainerId]);
    $deleted = $stmt->rowCount() > 0;
    if ($deleted) {
        deleteQuestionnaireImagesDir($questionnaireId);
        deleteQuestionnaireFilesDir($questionnaireId);
    }
    return $deleted;
}

/**
 * Lance une nouvelle session d'évaluation autonome à partir d'un questionnaire de la bibliothèque.
 * Copie les questions et images dans data/images/<session_code>/ pour que la purge RGPD de la
 * session ne casse jamais le questionnaire d'origine.
 *
 * @param array<string, mixed> $sessionOpts (title, code, penalty_mode, target_scale, grace_ms,
 *                                           shuffle_questions, shuffle_options, global_time_limit_sec,
 *                                           pass_threshold_pct, feedback_mode, question_draw_count)
 * @return string Code unique de la session créée
 */
function createSessionFromQuestionnaire(PDO $pdo, int $questionnaireId, int $trainerId, array $sessionOpts): string
{
    $questionnaire = getQuestionnaireWithQuestions($pdo, $questionnaireId, $trainerId);
    if ($questionnaire === null) {
        throw new RuntimeException('Questionnaire introuvable ou accès refusé.', 404);
    }

    if (count($questionnaire['questions']) === 0) {
        throw new InvalidArgumentException('Ce questionnaire ne contient aucune question.');
    }

    $srcImgDir = getQuestionnaireImagesDir($questionnaireId);
    $imagesMap = [];
    $srcFilesDir = getQuestionnaireFilesDir($questionnaireId);
    $attachmentsMap = [];
    foreach ($questionnaire['questions'] as $q) {
        if ($q['image'] !== null) {
            $path = $srcImgDir . '/' . $q['image'];
            if (is_file($path)) {
                $imagesMap[strtolower($q['image'])] = [
                    'name' => $q['image'],
                    'path' => $path,
                ];
            }
        }
        if (($q['attachment'] ?? null) !== null) {
            $fpath = $srcFilesDir . '/' . $q['attachment'];
            if (is_file($fpath)) {
                $attachmentsMap[strtolower($q['attachment'])] = [
                    'name' => $q['attachment'],
                    'path' => $fpath,
                ];
            }
        }
    }

    $title = trim((string) ($sessionOpts['title'] ?? ''));
    if ($title === '') {
        $title = (string) $questionnaire['title'];
    }
    $rawCode = trim((string) ($sessionOpts['code'] ?? ''));
    $penaltyMode = (string) ($sessionOpts['penalty_mode'] ?? 'question_zero');
    $targetScale = isset($sessionOpts['target_scale']) && $sessionOpts['target_scale'] !== '' && $sessionOpts['target_scale'] !== null
        ? round((float) $sessionOpts['target_scale'], 2)
        : null;
    $graceMs = isset($sessionOpts['grace_ms']) ? (int) $sessionOpts['grace_ms'] : defaultGraceMs();
    $shuffleQuestions = !empty($sessionOpts['shuffle_questions']) ? 1 : 0;
    $shuffleOptions = !empty($sessionOpts['shuffle_options']) ? 1 : 0;

    $globalTime = array_key_exists('global_time_limit_sec', $sessionOpts)
        ? $sessionOpts['global_time_limit_sec']
        : $questionnaire['global_time_limit_sec'];
    $globalTimeSec = ($globalTime !== null && $globalTime !== '' && (int) $globalTime > 0) ? (int) $globalTime : null;

    $passThresholdPct = array_key_exists('pass_threshold_pct', $sessionOpts) && is_numeric($sessionOpts['pass_threshold_pct'])
        ? (float) $sessionOpts['pass_threshold_pct']
        : (float) $questionnaire['pass_threshold_pct'];
    $feedbackMode = (string) ($sessionOpts['feedback_mode'] ?? 'hidden');
    $drawCount = isset($sessionOpts['question_draw_count']) && $sessionOpts['question_draw_count'] !== '' && $sessionOpts['question_draw_count'] !== null
        ? (int) $sessionOpts['question_draw_count']
        : null;
    $sessionMode = ((string) ($sessionOpts['session_mode'] ?? 'exam')) === 'live' ? 'live' : 'exam';
    $liveGamified = !empty($sessionOpts['live_gamified']) ? 1 : 0;
    $liveTimerRaw = $sessionOpts['live_question_timer_sec'] ?? null;
    $liveQuestionTimerSec = ($liveTimerRaw === null || $liveTimerRaw === '' || (int) $liveTimerRaw === 0)
        ? null
        : (int) $liveTimerRaw;

    $jsonPayload = json_encode([
        'title' => $questionnaire['title'],
        'description' => $questionnaire['description'],
        'global_time_limit_sec' => $globalTimeSec,
        'pass_threshold_pct' => $passThresholdPct,
        'questions' => $questionnaire['questions'],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '';

    return persistNewSession(
        $pdo,
        $title,
        $rawCode,
        $penaltyMode,
        $targetScale,
        $graceMs,
        $shuffleQuestions,
        $shuffleOptions,
        $globalTimeSec,
        (string) ($questionnaire['source_filename'] ?: 'questionnaire.json'),
        $jsonPayload,
        $questionnaire['questions'],
        $imagesMap,
        $trainerId,
        $questionnaireId,
        $passThresholdPct,
        $feedbackMode,
        $drawCount,
        $attachmentsMap,
        $sessionMode,
        $liveGamified,
        $liveQuestionTimerSec
    );
}

/**
 * Exporte un questionnaire complet (JSON sans perte des 10 formats + images + fichiers joints) en archive ZIP temporaire.
 *
 * @return string Chemin du fichier ZIP temporaire (à supprimer après envoi)
 */
function exportQuestionnaireZip(PDO $pdo, int $questionnaireId, int $trainerId): string
{
    $questionnaire = getQuestionnaireWithQuestions($pdo, $questionnaireId, $trainerId);
    if ($questionnaire === null) {
        throw new RuntimeException('Questionnaire introuvable ou accès refusé.', 404);
    }

    $exportQuestions = [];
    $imgDir = getQuestionnaireImagesDir($questionnaireId);
    $images = [];
    $seenImages = [];
    $filesDir = getQuestionnaireFilesDir($questionnaireId);
    $attachments = [];
    $seenAttachments = [];

    foreach ($questionnaire['questions'] as $q) {
        $entry = [
            'type' => $q['type'],
            'question' => $q['prompt'],
            'options' => $q['options'],
            'correct' => $q['correct'],
            'config' => $q['config'],
            'explanation' => $q['explanation'],
            'points' => $q['points'],
            'allow_focus_loss' => !empty($q['allow_focus_loss']),
        ];
        if ($q['image'] !== null) {
            $entry['image'] = $q['image'];
            $key = strtolower($q['image']);
            if (!isset($seenImages[$key])) {
                $path = $imgDir . '/' . $q['image'];
                if (is_file($path)) {
                    $bytes = @file_get_contents($path);
                    if (is_string($bytes)) {
                        $images[] = ['name' => $q['image'], 'bytes' => $bytes];
                        $seenImages[$key] = true;
                    }
                }
            }
        }
        if (($q['attachment'] ?? null) !== null) {
            $entry['attachment'] = $q['attachment'];
            $akey = strtolower($q['attachment']);
            if (!isset($seenAttachments[$akey])) {
                $fpath = $filesDir . '/' . $q['attachment'];
                if (is_file($fpath)) {
                    $bytes = @file_get_contents($fpath);
                    if (is_string($bytes)) {
                        $attachments[] = ['name' => $q['attachment'], 'bytes' => $bytes];
                        $seenAttachments[$akey] = true;
                    }
                }
            }
        }
        if ($q['time_limit_sec'] !== null) {
            $entry['time_limit'] = $q['time_limit_sec'];
        }
        $exportQuestions[] = $entry;
    }

    $jsonContent = json_encode([
        'title' => $questionnaire['title'],
        'description' => $questionnaire['description'],
        'global_time_limit_sec' => $questionnaire['global_time_limit_sec'],
        'pass_threshold_pct' => $questionnaire['pass_threshold_pct'],
        'questions' => $exportQuestions,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    if ($jsonContent === false) {
        throw new RuntimeException('Impossible de sérialiser le questionnaire en JSON.');
    }

    return createAllInOneZipFile($jsonContent, $images, 'questions.json', $attachments);
}
