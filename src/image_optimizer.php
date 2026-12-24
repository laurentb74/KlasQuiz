<?php
declare(strict_types=1);

/**
 * Optimisation automatique des images en WebP (avec redimensionnement proportionnel doux).
 * Conserve intacte la géométrie (%) des zones cliquables (Hotspot), préserve la transparence
 * alpha et laisse les GIF animés intacts.
 */

if (!function_exists('isWebpOptimizationAvailable')) {
    function isWebpOptimizationAvailable(): bool
    {
        return function_exists('imagewebp')
            && function_exists('imagecreatefromstring')
            && function_exists('imagecopyresampled');
    }
}

/**
 * Détecte un GIF animé multi-trames (au moins 2 blocs Graphic Control Extension / trames).
 */
function isAnimatedGif(string $bytes): bool
{
    $header = substr($bytes, 0, 6);
    if ($header !== 'GIF87a' && $header !== 'GIF89a') {
        return false;
    }

    $count = preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $bytes);
    return is_int($count) && $count >= 2;
}

/**
 * Optimise une image binaire vers WebP (et redimensionne proportionnellement si > $maxDim).
 * Retourne toujours l'original si l'extension GD/WebP est absente, si c'est un GIF animé,
 * si c'est déjà un WebP dans les dimensions autorisées ou si le WebP n'est pas plus léger.
 *
 * @return array{name:string,bytes:string,converted:bool,resized:bool,orig_bytes:int,new_bytes:int}
 */
function optimizeImageBytesToWebp(
    string $bytes,
    string $origFilename,
    int $maxDim = 1600,
    int $quality = 83
): array {
    $cleanName = basename(str_replace('\\', '/', $origFilename));
    if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
        $cleanName = 'image.bin';
    }
    $origLen = strlen($bytes);
    $unchanged = [
        'name' => $cleanName,
        'bytes' => $bytes,
        'converted' => false,
        'resized' => false,
        'orig_bytes' => $origLen,
        'new_bytes' => $origLen,
    ];

    if ($bytes === '' || !isWebpOptimizationAvailable()) {
        return $unchanged;
    }

    $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
    if ($ext === 'gif' && isAnimatedGif($bytes)) {
        return $unchanged;
    }

    $info = @getimagesizefromstring($bytes);
    if (!is_array($info)) {
        return $unchanged;
    }
    $w = (int) ($info[0] ?? 0);
    $h = (int) ($info[1] ?? 0);
    $maxPixels = ($maxDim > 0 && $maxDim <= 600) ? 4000000 : 16000000;
    if ($w <= 0 || $h <= 0 || ($w * $h) > $maxPixels) {
        return $unchanged;
    }

    $needsResize = $maxDim > 0 && ($w > $maxDim || $h > $maxDim);
    // Évite de ré-encoder avec perte un WebP déjà dans les dimensions maximales
    if ($ext === 'webp' && !$needsResize) {
        return $unchanged;
    }

    $src = @imagecreatefromstring($bytes);
    if ($src === false) {
        return $unchanged;
    }

    if (!imageistruecolor($src)) {
        @imagepalettetotruecolor($src);
    }
    imagealphablending($src, false);
    imagesavealpha($src, true);

    $dst = $src;
    if ($needsResize) {
        $scale = min($maxDim / $w, $maxDim / $h);
        $newW = max(1, (int) round($w * $scale));
        $newH = max(1, (int) round($h * $scale));
        $canvas = imagecreatetruecolor($newW, $newH);
        if ($canvas !== false) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefilledrectangle($canvas, 0, 0, $newW, $newH, $transparent);
            imagecopyresampled($canvas, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
            imagedestroy($src);
            $dst = $canvas;
        } else {
            $needsResize = false;
        }
    }

    $quality = max(1, min(100, $quality));
    ob_start();
    $ok = @imagewebp($dst, null, $quality);
    $webpBytes = ob_get_clean();
    imagedestroy($dst);

    if (!$ok || !is_string($webpBytes) || $webpBytes === '') {
        return $unchanged;
    }

    $newLen = strlen($webpBytes);
    if (!$needsResize && $newLen >= $origLen) {
        return $unchanged;
    }

    $stem = pathinfo($cleanName, PATHINFO_FILENAME);
    if ($stem === '') {
        $stem = 'image';
    }
    $newName = $stem . '.webp';

    return [
        'name' => $newName,
        'bytes' => $webpBytes,
        'converted' => true,
        'resized' => $needsResize,
        'orig_bytes' => $origLen,
        'new_bytes' => $newLen,
    ];
}

/**
 * Génère un nom de fichier unique (insensible à la casse) pour éviter toute collision
 * lorsqu'ex. photo.jpg et photo.png sont tous deux convertis en .webp.
 *
 * @param array<string, bool> $usedLower
 */
function uniqueOptimizedFilename(string $desiredName, string $origExt, array &$usedLower): string
{
    $cleanDesired = basename(str_replace('\\', '/', $desiredName));
    $candidate = $cleanDesired;
    $lower = strtolower($candidate);
    if (!isset($usedLower[$lower])) {
        $usedLower[$lower] = true;
        return $candidate;
    }

    $stem = pathinfo($cleanDesired, PATHINFO_FILENAME);
    $ext = pathinfo($cleanDesired, PATHINFO_EXTENSION);
    $suffix = $ext !== '' ? '.' . $ext : '';
    $cleanOrigExt = preg_replace('/[^a-z0-9]/', '', strtolower($origExt)) ?: '';

    if ($cleanOrigExt !== '' && $cleanOrigExt !== strtolower($ext)) {
        $candidate = $stem . '_' . $cleanOrigExt . $suffix;
        $lower = strtolower($candidate);
        if (!isset($usedLower[$lower])) {
            $usedLower[$lower] = true;
            return $candidate;
        }
    }

    $counter = 2;
    while (true) {
        $candidate = $stem . '_' . $counter . $suffix;
        $lower = strtolower($candidate);
        if (!isset($usedLower[$lower])) {
            $usedLower[$lower] = true;
            return $candidate;
        }
        $counter++;
    }
}

/**
 * Optimise une map d'images (issues d'un import ZIP, de l'éditeur ou d'une duplication).
 *
 * @param array<string, array{name:string,bytes?:string,path?:string,tmp?:string}> $imagesMap
 * @param array<string> $reservedLowerNames Noms déjà occupés (en minuscules) à éviter.
 * @return array{
 *   images: array<string, array{name:string,bytes?:string,path?:string,tmp?:string}>,
 *   rename_map: array<string, string>,
 *   stats: array{converted:int,saved_bytes:int}
 * }
 */
function optimizeImagesMap(
    array $imagesMap,
    int $maxDim = 1600,
    int $quality = 83,
    array $reservedLowerNames = []
): array {
    $optimized = [];
    $renameMap = [];
    $usedLower = [];
    foreach ($reservedLowerNames as $resName) {
        $usedLower[strtolower((string) $resName)] = true;
    }

    $convertedCount = 0;
    $savedBytes = 0;

    foreach ($imagesMap as $origKey => $imgInfo) {
        $origName = basename(str_replace('\\', '/', (string) ($imgInfo['name'] ?? $origKey)));
        $origLower = strtolower($origName);
        $origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        $rawBytes = null;
        if (isset($imgInfo['bytes']) && is_string($imgInfo['bytes'])) {
            $rawBytes = $imgInfo['bytes'];
        } elseif (isset($imgInfo['path']) && is_string($imgInfo['path']) && is_file($imgInfo['path'])) {
            $read = @file_get_contents($imgInfo['path']);
            $rawBytes = is_string($read) ? $read : null;
        } elseif (isset($imgInfo['tmp']) && is_string($imgInfo['tmp']) && is_file($imgInfo['tmp'])) {
            $read = @file_get_contents($imgInfo['tmp']);
            $rawBytes = is_string($read) ? $read : null;
        }

        if ($rawBytes === null || !isWebpOptimizationAvailable()) {
            $finalName = uniqueOptimizedFilename($origName, $origExt, $usedLower);
            $entry = $imgInfo;
            $entry['name'] = $finalName;
            $optimized[strtolower($finalName)] = $entry;
            $renameMap[$origLower] = $finalName;
            continue;
        }

        $opt = optimizeImageBytesToWebp($rawBytes, $origName, $maxDim, $quality);
        if ($opt['converted']) {
            $finalName = uniqueOptimizedFilename($opt['name'], $origExt, $usedLower);
            $optimized[strtolower($finalName)] = [
                'name' => $finalName,
                'bytes' => $opt['bytes'],
            ];
            $renameMap[$origLower] = $finalName;
            $convertedCount++;
            $savedBytes += max(0, $opt['orig_bytes'] - $opt['new_bytes']);
        } else {
            $finalName = uniqueOptimizedFilename($origName, $origExt, $usedLower);
            $entry = $imgInfo;
            $entry['name'] = $finalName;
            $optimized[strtolower($finalName)] = $entry;
            $renameMap[$origLower] = $finalName;
        }
    }

    return [
        'images' => $optimized,
        'rename_map' => $renameMap,
        'stats' => [
            'converted' => $convertedCount,
            'saved_bytes' => $savedBytes,
        ],
    ];
}

/**
 * Optimise rétroactivement toutes les images stockées dans data/images/ et le logo dans data/branding/,
 * en mettant à jour les références image_filename en base SQLite de manière sûre.
 *
 * @return array{converted:int,skipped:int,skipped_active_sessions:int,saved_bytes:int,errors:int}
 */
function optimizeExistingStoredImages(PDO $pdo, bool $skipActiveSessions = true): array
{
    $stats = [
        'converted' => 0,
        'skipped' => 0,
        'skipped_active_sessions' => 0,
        'saved_bytes' => 0,
        'errors' => 0,
    ];

    if (!isWebpOptimizationAvailable()) {
        return $stats;
    }

    $allowedExts = defined('ALLOWED_IMAGE_EXTENSIONS')
        ? ALLOWED_IMAGE_EXTENSIONS
        : ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    // 1. Parcourir data/images/ (questionnaires q_<id> et sessions <CODE>)
    if (is_dir(IMAGES_DIR)) {
        $imagesRootReal = realpath(IMAGES_DIR);
        $entries = @scandir(IMAGES_DIR);
        if (is_array($entries) && $imagesRootReal !== false) {
            $updQExactStmt = $pdo->prepare(
                'UPDATE questionnaire_questions SET image_filename = :new WHERE questionnaire_id = :qid AND image_filename = :old'
            );
            $updQLowerStmt = $pdo->prepare(
                'UPDATE questionnaire_questions SET image_filename = :new WHERE questionnaire_id = :qid AND LOWER(image_filename) = LOWER(:old)'
            );
            $selSessStmt = $pdo->prepare('SELECT id, is_active FROM sessions WHERE code = :code LIMIT 1');
            $updSExactStmt = $pdo->prepare(
                'UPDATE questions SET image_filename = :new WHERE session_id = :sid AND image_filename = :old'
            );
            $updSLowerStmt = $pdo->prepare(
                'UPDATE questions SET image_filename = :new WHERE session_id = :sid AND LOWER(image_filename) = LOWER(:old)'
            );

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $dirPath = IMAGES_DIR . '/' . $entry;
                if (is_link($dirPath) || !is_dir($dirPath)) {
                    continue;
                }
                $dirReal = realpath($dirPath);
                if ($dirReal === false || !str_starts_with($dirReal, $imagesRootReal . DIRECTORY_SEPARATOR)) {
                    continue;
                }

                $isQuestionnaireDir = preg_match('/^q_(\d+)$/', $entry, $qm) === 1;
                $questionnaireId = $isQuestionnaireDir ? (int) $qm[1] : null;
                $sessionId = null;
                if (!$isQuestionnaireDir) {
                    $selSessStmt->execute([':code' => $entry]);
                    $sessRow = $selSessStmt->fetch();
                    $selSessStmt->closeCursor();
                    if ($sessRow !== false) {
                        if ($skipActiveSessions && (int) ($sessRow['is_active'] ?? 0) === 1) {
                            $stats['skipped_active_sessions']++;
                            continue;
                        }
                        $sessionId = (int) $sessRow['id'];
                    }
                }

                $files = @scandir($dirPath);
                if (!is_array($files)) {
                    continue;
                }

                $usedLower = [];
                $lowerCounts = [];
                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') {
                        continue;
                    }
                    $low = strtolower($f);
                    $usedLower[$low] = true;
                    $lowerCounts[$low] = ($lowerCounts[$low] ?? 0) + 1;
                }

                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') {
                        continue;
                    }
                    $fullPath = $dirPath . '/' . $f;
                    if (is_link($fullPath) || !is_file($fullPath)) {
                        continue;
                    }
                    $fileReal = realpath($fullPath);
                    if ($fileReal === false || !str_starts_with($fileReal, $dirReal . DIRECTORY_SEPARATOR)) {
                        continue;
                    }
                    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                    if (!in_array($ext, $allowedExts, true)) {
                        continue;
                    }

                    $rawBytes = @file_get_contents($fullPath);
                    if (!is_string($rawBytes)) {
                        $stats['errors']++;
                        continue;
                    }

                    $opt = optimizeImageBytesToWebp($rawBytes, $f, 1600, 83);
                    if (!$opt['converted']) {
                        $stats['skipped']++;
                        continue;
                    }

                    $oldLower = strtolower($f);
                    $hasCaseSibling = ($lowerCounts[$oldLower] ?? 0) > 1;
                    $targetLower = strtolower($opt['name']);
                    if ($targetLower === $oldLower) {
                        // Même nom (ex : WebP redimensionné > 1600 px)
                        $finalName = $f;
                    } else {
                        // Évite d'écraser un autre fichier déjà nommé pareil
                        $finalName = uniqueOptimizedFilename($opt['name'], $ext, $usedLower);
                    }

                    $destPath = $dirPath . '/' . $finalName;
                    $tmpPath = $destPath . '.tmp_webp_' . bin2hex(random_bytes(4));
                    if (file_put_contents($tmpPath, $opt['bytes']) === false || !@rename($tmpPath, $destPath)) {
                        @unlink($tmpPath);
                        $stats['errors']++;
                        continue;
                    }
                    @chmod($destPath, 0664);

                    if ($finalName !== $f) {
                        $dbOk = true;
                        try {
                            if ($questionnaireId !== null) {
                                if ($hasCaseSibling) {
                                    $updQExactStmt->execute([
                                        ':new' => $finalName,
                                        ':qid' => $questionnaireId,
                                        ':old' => $f,
                                    ]);
                                } else {
                                    $updQLowerStmt->execute([
                                        ':new' => $finalName,
                                        ':qid' => $questionnaireId,
                                        ':old' => $f,
                                    ]);
                                }
                            } elseif ($sessionId !== null) {
                                if ($hasCaseSibling) {
                                    $updSExactStmt->execute([
                                        ':new' => $finalName,
                                        ':sid' => $sessionId,
                                        ':old' => $f,
                                    ]);
                                } else {
                                    $updSLowerStmt->execute([
                                        ':new' => $finalName,
                                        ':sid' => $sessionId,
                                        ':old' => $f,
                                    ]);
                                }
                            }
                        } catch (Throwable) {
                            $dbOk = false;
                        }

                        if (!$dbOk) {
                            @unlink($destPath);
                            $stats['errors']++;
                            continue;
                        }

                        @unlink($fullPath);
                        $lowerCounts[$oldLower] = max(0, ($lowerCounts[$oldLower] ?? 1) - 1);
                        if ($lowerCounts[$oldLower] === 0) {
                            unset($usedLower[$oldLower]);
                        }
                    }

                    $stats['converted']++;
                    $stats['saved_bytes'] += max(0, $opt['orig_bytes'] - $opt['new_bytes']);
                }
            }
        }
    }

    // 2. Optimiser le logo personnalisé de l'établissement (data/branding/)
    $logoPath = function_exists('getCustomBrandLogoPath') ? getCustomBrandLogoPath() : null;
    if (is_string($logoPath) && !is_link($logoPath) && is_file($logoPath)) {
        $brandingReal = realpath(BRANDING_DIR);
        $logoReal = realpath($logoPath);
        if ($brandingReal === false || $logoReal === false || !str_starts_with($logoReal, $brandingReal . DIRECTORY_SEPARATOR)) {
            return $stats;
        }
        $logoName = basename($logoPath);
        $rawLogo = @file_get_contents($logoPath);
        if (is_string($rawLogo)) {
            $optLogo = optimizeImageBytesToWebp($rawLogo, $logoName, 600, 88);
            if ($optLogo['converted']) {
                $destLogo = BRANDING_DIR . '/' . $optLogo['name'];
                $tmpLogo = $destLogo . '.tmp_webp_' . bin2hex(random_bytes(4));
                if (file_put_contents($tmpLogo, $optLogo['bytes']) !== false && @rename($tmpLogo, $destLogo)) {
                    @chmod($destLogo, 0664);
                    if ($destLogo !== $logoPath) {
                        @unlink($logoPath);
                    }
                    $stats['converted']++;
                    $stats['saved_bytes'] += max(0, $optLogo['orig_bytes'] - $optLogo['new_bytes']);
                } else {
                    @unlink($tmpLogo);
                    $stats['errors']++;
                }
            } else {
                $stats['skipped']++;
            }
        }
    }

    return $stats;
}
