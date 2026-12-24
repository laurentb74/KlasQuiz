<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/db.php';

/**
 * Compte récursivement les fichiers et octets d'un dossier (hors dotfiles).
 *
 * @return array{count:int,bytes:int}
 */
function backupDirStats(string $dir): array
{
    if (!is_dir($dir)) {
        return ['count' => 0, 'bytes' => 0];
    }
    $count = 0;
    $bytes = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && !str_starts_with($file->getFilename(), '.')) {
            $count++;
            $bytes += (int) $file->getSize();
        }
    }
    return ['count' => $count, 'bytes' => $bytes];
}

/**
 * Ajoute récursivement un dossier local dans un ZipArchive sous $zipPrefix.
 */
function addDirToBackupZip(ZipArchive $zip, string $dir, string $zipPrefix): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $added = 0;
    $baseLen = strlen(rtrim($dir, DIRECTORY_SEPARATOR)) + 1;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }
        $fname = $file->getFilename();
        if (str_starts_with($fname, '.')) {
            continue;
        }
        $fullPath = $file->getPathname();
        $rel = str_replace('\\', '/', substr($fullPath, $baseLen));
        if ($rel === '' || str_contains($rel, '..')) {
            continue;
        }
        if ($zip->addFile($fullPath, rtrim($zipPrefix, '/') . '/' . $rel)) {
            $added++;
        }
    }
    return $added;
}

/**
 * Calcule les statistiques actuelles de l'établissement pour la sauvegarde.
 *
 * @return array<string, int|bool|string>
 */
function getEstablishmentBackupStats(PDO $pdo): array
{
    $dbSize = is_file(DB_PATH) ? (int) filesize(DB_PATH) : 0;
    $imgStats = backupDirStats(IMAGES_DIR);
    $fileStats = backupDirStats(FILES_DIR);
    $impStats = backupDirStats(IMPORTS_DIR);
    $brandStats = backupDirStats(BRANDING_DIR);

    return [
        'db_bytes' => $dbSize,
        'trainers' => (int) ($pdo->query('SELECT COUNT(*) FROM trainers')->fetchColumn() ?: 0),
        'questionnaires' => (int) ($pdo->query('SELECT COUNT(*) FROM questionnaires')->fetchColumn() ?: 0),
        'sessions' => (int) ($pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn() ?: 0),
        'attempts' => (int) ($pdo->query('SELECT COUNT(*) FROM attempts')->fetchColumn() ?: 0),
        'images_count' => $imgStats['count'],
        'images_bytes' => $imgStats['bytes'],
        'files_count' => $fileStats['count'],
        'files_bytes' => $fileStats['bytes'],
        'imports_count' => $impStats['count'],
        'imports_bytes' => $impStats['bytes'],
        'has_custom_logo' => getCustomBrandLogoPath() !== null,
        'branding_count' => $brandStats['count'],
    ];
}

/**
 * Formate une taille en octets de façon lisible (Ko / Mo).
 */
function formatBackupBytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' o';
    }
    if ($bytes < 1048576) {
        return formatScore(round($bytes / 1024, 1)) . ' Ko';
    }
    return formatScore(round($bytes / 1048576, 2)) . ' Mo';
}

/**
 * Indique si le chiffrement AES-256 des archives ZIP est disponible sur ce serveur.
 */
function isBackupEncryptionSupported(): bool
{
    return class_exists('ZipArchive')
        && defined('ZipArchive::EM_AES_256')
        && method_exists('ZipArchive', 'isEncryptionMethodSupported')
        && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256);
}

/**
 * Détecte si au moins une entrée d'une archive ZIP est chiffrée.
 */
function isZipArchiveEncrypted(string $zipPath): bool
{
    if (!class_exists('ZipArchive') || !is_file($zipPath) || !is_readable($zipPath)) {
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return false;
    }
    $encrypted = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (is_array($stat) && isset($stat['encryption_method']) && (int) $stat['encryption_method'] !== ZipArchive::EM_NONE) {
            $encrypted = true;
            break;
        }
    }
    $zip->close();
    return $encrypted;
}

/**
 * Crée une sauvegarde intégrale cohérente (snapshot SQLite via VACUUM INTO + médias + manifest).
 * Note sécurité : n'embarque PAS les fichiers de secrets serveur (config.local.yml, .env, docker-compose.override.yml)
 * dans le téléchargement navigateur. Utilisez scripts/backup_etablissement.sh --with-config côté serveur.
 *
 * @param string|null $encryptionPassword Mot de passe optionnel (8..128 car.) pour chiffrer l'archive en AES-256.
 * @return array{path:string,filename:string,encrypted:bool,stats:array<string,int|bool|string>}
 */
function createEstablishmentBackupZip(PDO $pdo, ?string $encryptionPassword = null): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Extension PHP ZipArchive indisponible.');
    }

    $encrypt = ($encryptionPassword !== null && $encryptionPassword !== '');
    if ($encrypt) {
        if (!isBackupEncryptionSupported()) {
            throw new RuntimeException('Le chiffrement AES-256 des archives ZIP n\'est pas supporté par ce serveur.');
        }
        $pwdLen = strlen($encryptionPassword);
        if ($pwdLen < 8 || $pwdLen > 128) {
            throw new InvalidArgumentException('Le mot de passe de chiffrement doit contenir entre 8 et 128 caractères.');
        }
    }

    $stats = getEstablishmentBackupStats($pdo);
    $ts = date('Ymd_His');
    $snapshotPath = sys_get_temp_dir() . '/eval_snapshot_' . $ts . '_' . bin2hex(random_bytes(4)) . '.sqlite';
    $tmpZip = tempnam(sys_get_temp_dir(), 'eval_backup_');
    if ($tmpZip === false) {
        throw new RuntimeException('Impossible de créer le fichier ZIP temporaire.');
    }
    @chmod($tmpZip, 0600);

    try {
        // Snapshot cohérent SQLite même en mode WAL actif
        $usedFallback = false;
        try {
            $quoted = $pdo->quote($snapshotPath);
            $pdo->exec('VACUUM INTO ' . $quoted);
        } catch (Throwable) {
            $usedFallback = true;
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');
            if (!@copy(DB_PATH, $snapshotPath)) {
                throw new RuntimeException('Impossible de copier la base SQLite pour la sauvegarde.');
            }
        }
        @chmod($snapshotPath, 0600);

        if (!is_file($snapshotPath) || filesize($snapshotPath) === 0) {
            throw new RuntimeException('Le snapshot SQLite généré est vide.');
        }

        $dbSha256 = (string) (hash_file('sha256', $snapshotPath) ?: '');
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossible d\'ouvrir l\'archive ZIP en écriture.');
        }

        $zip->addFile($snapshotPath, 'database/eval.sqlite');
        $addedBranding = addDirToBackupZip($zip, BRANDING_DIR, 'branding');
        $addedImages = addDirToBackupZip($zip, IMAGES_DIR, 'images');
        $addedFiles = addDirToBackupZip($zip, FILES_DIR, 'files');
        $addedImports = addDirToBackupZip($zip, IMPORTS_DIR, 'imports');

        $manifest = [
            'app' => "site WEB d'éval",
            'format' => 'establishment-backup-v1',
            'created_at' => nowIso(),
            'timezone' => date_default_timezone_get(),
            'sqlite_snapshot_method' => $usedFallback ? 'checkpoint_copy' : 'vacuum_into',
            'db_sha256' => $dbSha256,
            'db_bytes' => (int) filesize($snapshotPath),
            'includes_server_secrets' => false,
            'encrypted' => $encrypt,
            'encryption_method' => $encrypt ? 'AES-256' : null,
            'stats' => $stats,
            'archive_entries' => [
                'branding' => $addedBranding,
                'images' => $addedImages,
                'files' => $addedFiles,
                'imports' => $addedImports,
            ],
        ];
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}');

        $readmeTxt = <<<TXT
SAUVEGARDE INTEGRALE — site WEB d'eval
Date : {$manifest['created_at']} ({$manifest['timezone']})
SHA-256 database/eval.sqlite : {$dbSha256}

CONTENU DE L'ARCHIVE :
- database/eval.sqlite : comptes formateurs, reglages admin, bibliotheque, sessions, copies, Quiz en direct
- branding/            : logo personnalise de l'etablissement
- images/              : toutes les images des questionnaires et sessions
- files/               : tous les fichiers joints telechargeables (Excel, PDF, etc.)
- imports/             : archives sources CSV/JSON des sessions
- manifest.json        : metadonnees et empreinte SHA-256 de verification

RESTAURATION AUTOMATIQUE (recommandee) :
  bash scripts/restore_backup.sh sauvegarde_etablissement_{$ts}.zip

RESTAURATION MANUELLE :
  1. Arretez le conteneur PHP : docker compose stop php
  2. Sauvegardez votre dossier data/ actuel par securite
  3. Remplacez data/eval.sqlite par database/eval.sqlite (supprimez d'abord eval.sqlite-wal et eval.sqlite-shm)
  4. Copiez branding/, images/, files/ et imports/ dans data/
  5. Redemarrez : docker compose up -d

IMPORTANT (secrets serveur) :
Cette archive telechargee depuis le navigateur ne contient PAS les fichiers
de secrets locaux (config.local.yml, docker-compose.override.yml, .env).
Conservez une copie chiffree separee de ces fichiers (ou utilisez le script
CLI : bash scripts/backup_etablissement.sh --with-config).
TXT;
        $zip->addFromString('RESTAURATION.txt', $readmeTxt);
        if ($encrypt) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (!$zip->setEncryptionIndex($i, ZipArchive::EM_AES_256, $encryptionPassword)) {
                    $zip->close();
                    throw new RuntimeException('Impossible de chiffrer l\'archive ZIP en AES-256.');
                }
            }
        }
        $zip->close();
        @chmod($tmpZip, 0600);

        return [
            'path' => $tmpZip,
            'filename' => 'sauvegarde_etablissement_' . $ts . ($encrypt ? '_chiffree' : '') . '.zip',
            'encrypted' => $encrypt,
            'stats' => $stats,
        ];
    } catch (Throwable $e) {
        @unlink($tmpZip);
        throw $e;
    } finally {
        if (is_file($snapshotPath)) {
            @unlink($snapshotPath);
        }
    }
}

/**
 * Supprime récursivement un répertoire local temporaire.
 */
function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

/**
 * Remplace atomiquement un répertoire cible par un répertoire préparé (même filesystem).
 */
function swapDirectorySafely(string $targetDir, string $stagedDir, string $oldDir): void
{
    if (!is_dir($stagedDir)) {
        mkdir($stagedDir, 0775, true);
    }
    if (is_dir($targetDir)) {
        if (!@rename($targetDir, $oldDir)) {
            throw new RuntimeException('Impossible de déplacer le dossier existant ' . basename($targetDir) . '.');
        }
    }
    if (!@rename($stagedDir, $targetDir)) {
        if (is_dir($oldDir) && !is_dir($targetDir)) {
            @rename($oldDir, $targetDir);
        }
        throw new RuntimeException('Impossible d\'activer le dossier restauré ' . basename($targetDir) . '.');
    }
    if (is_dir($oldDir)) {
        removeDirRecursive($oldDir);
    }
}

/**
 * Restaure de façon atomique et sécurisée une sauvegarde établissement (.zip)
 * en créant d'abord une copie de secours locale data/pre_restore_YYYYMMDD_HHMMSS.zip.
 * Prend en charge les archives chiffrées AES-256 si $backupPassword est fourni.
 *
 * @return array{safety_backup:string,restored_stats:array<string,int|bool|string>}
 */
function restoreEstablishmentBackupZip(PDO &$pdo, string $zipPath, ?string $backupPassword = null): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Extension PHP ZipArchive indisponible.');
    }
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        throw new InvalidArgumentException('Archive ZIP introuvable ou illisible.');
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new InvalidArgumentException('Le fichier envoyé n\'est pas une archive ZIP valide.');
    }

    $maxEntries = 5000;
    $maxTotalBytes = 512 * 1024 * 1024;
    if ($zip->numFiles <= 0 || $zip->numFiles > $maxEntries) {
        $zip->close();
        throw new InvalidArgumentException('Archive invalide ou contenant trop de fichiers (max 5 000).');
    }

    $imageExts = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
    $importExts = ['csv', 'json', 'txt', 'zip'];
    $hasDb = false;
    $hasEncrypted = false;
    $totalUncompressed = 0;
    $manifestIndex = null;
    $manifest = null;
    $validEntries = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!is_array($stat)) {
            continue;
        }
        $rawName = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
        if ($rawName === '' || str_contains($rawName, "\0") || str_starts_with($rawName, '/')) {
            $zip->close();
            throw new InvalidArgumentException('Archive rejetée : chemin de fichier non sûr détecté.');
        }
        $segments = explode('/', $rawName);
        if (in_array('..', $segments, true)) {
            $zip->close();
            throw new InvalidArgumentException('Archive rejetée : tentative de traversée de répertoire détectée.');
        }
        if (str_ends_with($rawName, '/')) {
            continue;
        }

        // Rejeter les liens symboliques UNIX stockés dans le ZIP
        $opsys = 0;
        $extAttr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $extAttr) && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($extAttr >> 16) & 0170000;
            if ($mode === 0120000) {
                $zip->close();
                throw new InvalidArgumentException('Archive rejetée : lien symbolique interdit détecté.');
            }
        }

        if (isset($stat['encryption_method']) && (int) $stat['encryption_method'] !== ZipArchive::EM_NONE) {
            $hasEncrypted = true;
        }

        $totalUncompressed += (int) ($stat['size'] ?? 0);
        if ($totalUncompressed > $maxTotalBytes) {
            $zip->close();
            throw new InvalidArgumentException('Archive trop volumineuse une fois décompressée (max 512 Mo).');
        }

        if ($rawName === 'database/eval.sqlite') {
            $hasDb = true;
            $validEntries[] = ['index' => $i, 'name' => $rawName, 'category' => 'db'];
            continue;
        }
        if ($rawName === 'manifest.json') {
            $manifestIndex = $i;
            continue;
        }
        if ($rawName === 'RESTAURATION.txt' || str_starts_with($rawName, 'config/')) {
            // Ignoré volontairement : les secrets serveur ne sont jamais écrasés depuis le navigateur.
            continue;
        }

        $top = $segments[0] ?? '';
        $ext = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
        $base = basename($rawName);
        if ($base === '' || str_starts_with($base, '.')) {
            continue;
        }

        if ($top === 'branding') {
            if (!in_array($ext, $imageExts, true)) {
                $zip->close();
                throw new InvalidArgumentException("Fichier interdit dans branding/ : « {$base} ».");
            }
            $validEntries[] = ['index' => $i, 'name' => $rawName, 'category' => 'branding'];
        } elseif ($top === 'images') {
            if (!in_array($ext, $imageExts, true)) {
                $zip->close();
                throw new InvalidArgumentException("Fichier interdit dans images/ : « {$base} ».");
            }
            $validEntries[] = ['index' => $i, 'name' => $rawName, 'category' => 'images'];
        } elseif ($top === 'files') {
            if (!in_array($ext, ALLOWED_ATTACHMENT_EXTENSIONS, true)) {
                $zip->close();
                throw new InvalidArgumentException("Fichier interdit dans files/ : « {$base} ».");
            }
            $validEntries[] = ['index' => $i, 'name' => $rawName, 'category' => 'files'];
        } elseif ($top === 'imports') {
            if (!in_array($ext, $importExts, true)) {
                $zip->close();
                throw new InvalidArgumentException("Fichier interdit dans imports/ : « {$base} ».");
            }
            $validEntries[] = ['index' => $i, 'name' => $rawName, 'category' => 'imports'];
        } else {
            $zip->close();
            throw new InvalidArgumentException("Dossier ou fichier inattendu dans l'archive : « {$rawName} ».");
        }
    }

    if (!$hasDb) {
        $zip->close();
        throw new InvalidArgumentException('Archive invalide : database/eval.sqlite est absent.');
    }
    if ($hasEncrypted) {
        if ($backupPassword === null || $backupPassword === '') {
            $zip->close();
            throw new InvalidArgumentException('Cette archive est chiffrée (AES-256) : veuillez saisir le mot de passe de déchiffrement de la sauvegarde.');
        }
        $zip->setPassword($backupPassword);
    }
    if ($manifestIndex !== null) {
        $mRaw = @$zip->getFromIndex($manifestIndex);
        if ($mRaw === false && $hasEncrypted) {
            $zip->close();
            throw new InvalidArgumentException('Mot de passe de déchiffrement de la sauvegarde incorrect (ou archive corrompue).');
        }
        if (is_string($mRaw)) {
            $decoded = json_decode($mRaw, true);
            if (is_array($decoded)) {
                $manifest = $decoded;
            }
        }
    }
    if (!is_array($manifest) || empty($manifest['db_sha256']) || !is_string($manifest['db_sha256'])) {
        $zip->close();
        throw new InvalidArgumentException('Archive rejetée : manifest.json ou son empreinte db_sha256 est manquant.');
    }

    // Staging sur le même filesystem que data/ pour un rename() atomique sans erreur EXDEV
    $stageRoot = DATA_DIR . '/.restore_stage_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $oldRoot = DATA_DIR . '/.restore_old_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $lockPath = DATA_DIR . '/.restore.lock';
    $lockHandle = @fopen($lockPath, 'c+');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        $zip->close();
        if (is_resource($lockHandle)) {
            fclose($lockHandle);
        }
        throw new RuntimeException('Une autre opération de restauration est déjà en cours.');
    }

    $maxBytesByCategory = [
        'db' => 256 * 1024 * 1024,
        'branding' => 20 * 1024 * 1024,
        'images' => 20 * 1024 * 1024,
        'files' => 20 * 1024 * 1024,
        'imports' => 64 * 1024 * 1024,
    ];

    try {
        foreach (['', '/branding', '/images', '/files', '/imports'] as $sub) {
            if (!mkdir($stageRoot . $sub, 0775, true) && !is_dir($stageRoot . $sub)) {
                throw new RuntimeException('Impossible de créer l\'espace temporaire de restauration.');
            }
        }
        $stagedDb = $stageRoot . '/eval.sqlite';
        $actualTotalBytes = 0;

        foreach ($validEntries as $entry) {
            $category = (string) $entry['category'];
            $entryLimit = $maxBytesByCategory[$category] ?? (20 * 1024 * 1024);

            $dest = $category === 'db'
                ? $stagedDb
                : $stageRoot . '/' . $entry['name'];
            $destDir = dirname($dest);
            if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) {
                throw new RuntimeException('Impossible de créer le sous-dossier ' . basename($destDir) . '.');
            }

            $stream = @$zip->getStream($entry['name']);
            if ($stream === false) {
                throw new RuntimeException($hasEncrypted
                    ? 'Mot de passe de déchiffrement de la sauvegarde incorrect (ou fichier « ' . $entry['name'] . ' » illisible).'
                    : 'Impossible de lire « ' . $entry['name'] . ' » dans l\'archive.');
            }
            $out = @fopen($dest, 'wb');
            if ($out === false) {
                fclose($stream);
                throw new RuntimeException('Impossible d\'écrire « ' . basename($entry['name']) . ' ».');
            }

            $written = 0;
            try {
                while (!feof($stream)) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === false) {
                        throw new RuntimeException('Lecture échouée pour « ' . $entry['name'] . ' ».');
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $chunkLen = strlen($chunk);
                    $written += $chunkLen;
                    $actualTotalBytes += $chunkLen;
                    if ($written > $entryLimit) {
                        throw new InvalidArgumentException('Archive rejetée : le fichier « ' . basename($entry['name']) . ' » dépasse la taille maximale autorisée.');
                    }
                    if ($actualTotalBytes > $maxTotalBytes) {
                        throw new InvalidArgumentException('Archive rejetée : la taille réelle décompressée dépasse 512 Mo.');
                    }
                    if (fwrite($out, $chunk) !== $chunkLen) {
                        throw new RuntimeException('Écriture incomplète pour « ' . basename($entry['name']) . ' ».');
                    }
                }
            } finally {
                fclose($out);
                fclose($stream);
            }

            if ($category === 'db') {
                @chmod($stagedDb, 0600);
                continue;
            }

            if ($category === 'branding') {
                $info = @getimagesize($dest);
                if ($info === false || !in_array((string) ($info['mime'] ?? ''), ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
                    @unlink($dest);
                    throw new InvalidArgumentException('Image invalide dans branding/ : ' . basename($entry['name']));
                }
            }
        }
        $zip->close();
        $zip = null;

        // Vérifier l'empreinte SHA-256 obligatoire du manifest.json
        $actualSha = (string) (hash_file('sha256', $stagedDb) ?: '');
        if ($actualSha === '' || !hash_equals(strtolower(trim($manifest['db_sha256'])), strtolower($actualSha))) {
            throw new InvalidArgumentException('Contrôle SHA-256 invalide : la base SQLite de l\'archive semble altérée.');
        }

        // Valider l'intégrité SQLite + schéma minimum + présence d'au moins 1 admin actif
        $testPdo = new PDO('sqlite:' . $stagedDb, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $intStmt = $testPdo->query('PRAGMA integrity_check');
        $integrity = $intStmt !== false ? (string) ($intStmt->fetchColumn() ?: '') : '';
        if ($intStmt !== false) {
            $intStmt->closeCursor();
            unset($intStmt);
        }
        if (strtolower($integrity) !== 'ok') {
            $testPdo = null;
            throw new InvalidArgumentException('Base SQLite corrompue (integrity_check : ' . $integrity . ').');
        }
        foreach (['trainers', 'questionnaires', 'sessions', 'questions', 'attempts'] as $reqTable) {
            $chk = $testPdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
            $chk->execute([':t' => $reqTable]);
            $exists = $chk->fetchColumn() !== false;
            $chk->closeCursor();
            unset($chk);
            if (!$exists) {
                $testPdo = null;
                throw new InvalidArgumentException("Base SQLite invalide : table obligatoire « {$reqTable} » manquante.");
            }
        }
        $admStmt = $testPdo->query("SELECT COUNT(*) FROM trainers WHERE role = 'admin' AND is_active = 1");
        $adminCount = $admStmt !== false ? (int) ($admStmt->fetchColumn() ?: 0) : 0;
        if ($admStmt !== false) {
            $admStmt->closeCursor();
            unset($admStmt);
        }
        $testPdo = null;
        if ($adminCount < 1) {
            throw new InvalidArgumentException('Restauration refusée : la sauvegarde ne contient aucun compte administrateur actif.');
        }

        // Sauvegarde automatique de secours avant tout écrasement
        $safety = createEstablishmentBackupZip($pdo);
        $safetyName = 'pre_restore_' . date('Ymd_His') . '.zip';
        $safetyPath = DATA_DIR . '/' . $safetyName;
        if (!@rename($safety['path'], $safetyPath)) {
            if (!@copy($safety['path'], $safetyPath)) {
                @unlink($safety['path']);
                throw new RuntimeException('Impossible de créer la sauvegarde de secours pre_restore.');
            }
            @unlink($safety['path']);
        }
        @chmod($safetyPath, 0600);

        // Préparer la sauvegarde de rollback de la base + dossiers avant swap
        if (!mkdir($oldRoot, 0770, true) && !is_dir($oldRoot)) {
            throw new RuntimeException('Impossible de créer le dossier temporaire de rollback.');
        }

        // Checkpoint WAL & fermeture propre de la connexion active
        try {
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE);');
        } catch (Throwable) {
        }
        closeDb();
        $pdo = null;

        $oldDbBackup = $oldRoot . '/eval.sqlite.bak';
        $hadExistingDb = is_file(DB_PATH);

        // Swap atomique en 5 étapes avec rollback inverse complet en cas d'erreur
        $dirSwaps = [
            [BRANDING_DIR, $stageRoot . '/branding', $oldRoot . '/branding'],
            [IMAGES_DIR, $stageRoot . '/images', $oldRoot . '/images'],
            [FILES_DIR, $stageRoot . '/files', $oldRoot . '/files'],
            [IMPORTS_DIR, $stageRoot . '/imports', $oldRoot . '/imports'],
        ];
        $swappedDb = false;
        $swappedDirs = [];

        try {
            if ($hadExistingDb) {
                if (!@copy(DB_PATH, $oldDbBackup)) {
                    throw new RuntimeException('Impossible de sauvegarder data/eval.sqlite avant le remplacement.');
                }
                @chmod($oldDbBackup, 0600);
            }
            @unlink(DB_PATH . '-wal');
            @unlink(DB_PATH . '-shm');
            if (!@rename($stagedDb, DB_PATH)) {
                throw new RuntimeException('Impossible de remplacer data/eval.sqlite.');
            }
            $swappedDb = true;
            @chmod(DB_PATH, 0660);

            foreach ($dirSwaps as [$targetDir, $stagedDir, $oldDir]) {
                if (!is_dir($stagedDir)) {
                    mkdir($stagedDir, 0775, true);
                }
                $hadTarget = is_dir($targetDir);
                if ($hadTarget && !@rename($targetDir, $oldDir)) {
                    throw new RuntimeException('Impossible de déplacer le dossier existant ' . basename($targetDir) . '.');
                }
                if (!@rename($stagedDir, $targetDir)) {
                    if ($hadTarget && is_dir($oldDir) && !is_dir($targetDir)) {
                        @rename($oldDir, $targetDir);
                    }
                    throw new RuntimeException('Impossible d\'activer le dossier restauré ' . basename($targetDir) . '.');
                }
                $swappedDirs[] = [$targetDir, $stagedDir, $oldDir, $hadTarget];
            }
        } catch (Throwable $swapErr) {
            // Rollback inverse : restaurer les dossiers puis l'ancienne base SQLite
            foreach (array_reverse($swappedDirs) as [$targetDir, $stagedDir, $oldDir, $hadTarget]) {
                if (is_dir($targetDir)) {
                    @rename($targetDir, $stagedDir);
                }
                if ($hadTarget && is_dir($oldDir)) {
                    @rename($oldDir, $targetDir);
                }
            }
            if ($swappedDb) {
                @unlink(DB_PATH . '-wal');
                @unlink(DB_PATH . '-shm');
                if ($hadExistingDb && is_file($oldDbBackup)) {
                    @rename($oldDbBackup, DB_PATH);
                }
            }
            try {
                $pdo = getDb();
            } catch (Throwable) {
            }
            throw $swapErr;
        }

        // Réouverture propre + migration idempotente éventuelle
        $pdo = getDb();
        $restoredStats = getEstablishmentBackupStats($pdo);

        return [
            'safety_backup' => $safetyName,
            'restored_stats' => $restoredStats,
        ];
    } finally {
        if ($zip instanceof ZipArchive) {
            @$zip->close();
        }
        if (is_dir($stageRoot)) {
            removeDirRecursive($stageRoot);
        }
        if (is_dir($oldRoot)) {
            removeDirRecursive($oldRoot);
        }
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
