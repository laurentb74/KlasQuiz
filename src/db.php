<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/**
 * Retourne la connexion PDO SQLite unique et initialise le schéma si nécessaire.
 */
function getDb(): PDO
{
    if (isset($GLOBALS['__site_eval_pdo']) && $GLOBALS['__site_eval_pdo'] instanceof PDO) {
        return $GLOBALS['__site_eval_pdo'];
    }

    if (!is_dir(DATA_DIR)) {
        mkdir(DATA_DIR, 0775, true);
    }
    if (!is_dir(IMPORTS_DIR)) {
        mkdir(IMPORTS_DIR, 0775, true);
    }
    if (!is_dir(IMAGES_DIR)) {
        mkdir(IMAGES_DIR, 0775, true);
    }
    if (!is_dir(FILES_DIR)) {
        mkdir(FILES_DIR, 0775, true);
    }
    if (!is_dir(BRANDING_DIR)) {
        mkdir(BRANDING_DIR, 0775, true);
    }

    $pdo = new PDO(
        'sqlite:' . DB_PATH,
        null,
        null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    // Paramètres essentiels pour accès concurrents de toute une classe sur smartphone
    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');

    initSchema($pdo);

    $GLOBALS['__site_eval_pdo'] = $pdo;
    return $pdo;
}

/**
 * Ferme proprement la connexion PDO SQLite partagée (ex. avant restauration atomique).
 */
function closeDb(): void
{
    $GLOBALS['__site_eval_pdo'] = null;
}

/**
 * Crée les tables et index SQLite de façon idempotente et applique les migrations V1 -> V2.
 */
function initSchema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS trainers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT NOT NULL UNIQUE,
            display_name TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT 'trainer' CHECK (role IN ('admin', 'trainer')),
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS app_settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS rate_limits (
            bucket_key TEXT PRIMARY KEY,
            fail_count INTEGER NOT NULL DEFAULT 0,
            first_fail_at INTEGER NOT NULL DEFAULT 0,
            locked_until INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS questionnaires (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            trainer_id INTEGER NOT NULL REFERENCES trainers(id) ON DELETE CASCADE,
            title TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            folder TEXT NOT NULL DEFAULT '',
            tags_json TEXT NOT NULL DEFAULT '[]',
            status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'standby', 'archived')),
            global_time_limit_sec INTEGER NULL,
            pass_threshold_pct REAL NOT NULL DEFAULT 50.0,
            source_filename TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS questionnaire_questions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            questionnaire_id INTEGER NOT NULL REFERENCES questionnaires(id) ON DELETE CASCADE,
            position INTEGER NOT NULL,
            type TEXT NOT NULL CHECK (type IN ('single','multiple','text','boolean','numeric','ordering','matching','fill_blanks','open','hotspot')),
            prompt TEXT NOT NULL,
            options_json TEXT NOT NULL DEFAULT '[]',
            correct_json TEXT NOT NULL DEFAULT '{}',
            config_json TEXT NOT NULL DEFAULT '{}',
            explanation TEXT NOT NULL DEFAULT '',
            points REAL NOT NULL DEFAULT 1.0,
            image_filename TEXT NULL,
            attachment_filename TEXT NULL,
            allow_focus_loss INTEGER NOT NULL DEFAULT 0,
            time_limit_sec INTEGER NULL
        );

        CREATE TABLE IF NOT EXISTS sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE,
            title TEXT NOT NULL,
            penalty_mode TEXT NOT NULL DEFAULT 'question_zero' CHECK (penalty_mode IN ('question_zero', 'log_only', 'none')),
            target_scale REAL NULL,
            grace_ms INTEGER NOT NULL DEFAULT 1000,
            shuffle_questions INTEGER NOT NULL DEFAULT 0,
            shuffle_options INTEGER NOT NULL DEFAULT 0,
            global_time_limit_sec INTEGER NULL DEFAULT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            source_filename TEXT NULL,
            trainer_id INTEGER NULL REFERENCES trainers(id) ON DELETE SET NULL,
            questionnaire_id INTEGER NULL REFERENCES questionnaires(id) ON DELETE SET NULL,
            pass_threshold_pct REAL NOT NULL DEFAULT 50.0,
            feedback_mode TEXT NOT NULL DEFAULT 'hidden',
            question_draw_count INTEGER NULL,
            session_mode TEXT NOT NULL DEFAULT 'exam',
            live_gamified INTEGER NOT NULL DEFAULT 0,
            live_question_timer_sec INTEGER NULL DEFAULT NULL,
            live_state TEXT NOT NULL DEFAULT 'lobby',
            live_question_index INTEGER NOT NULL DEFAULT 0,
            live_question_opened_at_ms INTEGER NULL DEFAULT NULL,
            live_question_deadline_ms INTEGER NULL DEFAULT NULL,
            live_show_votes_during INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS questions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
            position INTEGER NOT NULL,
            type TEXT NOT NULL CHECK (type IN ('single','multiple','text','boolean','numeric','ordering','matching','fill_blanks','open','hotspot')),
            prompt TEXT NOT NULL,
            options_json TEXT NOT NULL DEFAULT '[]',
            correct_json TEXT NOT NULL,
            config_json TEXT NOT NULL DEFAULT '{}',
            explanation TEXT NOT NULL DEFAULT '',
            points REAL NOT NULL DEFAULT 1.0,
            image_filename TEXT NULL DEFAULT NULL,
            attachment_filename TEXT NULL DEFAULT NULL,
            allow_focus_loss INTEGER NOT NULL DEFAULT 0,
            time_limit_sec INTEGER NULL DEFAULT NULL
        );

        CREATE TABLE IF NOT EXISTS attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
            student_key TEXT NOT NULL UNIQUE,
            identity_hash TEXT NOT NULL,
            last_name TEXT NOT NULL,
            first_name TEXT NOT NULL,
            question_order_json TEXT NOT NULL,
            option_orders_json TEXT NOT NULL DEFAULT '{}',
            status TEXT NOT NULL DEFAULT 'in_progress' CHECK (status IN ('in_progress', 'submitted')),
            raw_score REAL NULL,
            raw_max_score REAL NULL,
            scaled_score REAL NULL,
            target_scale REAL NULL,
            focus_loss_count INTEGER NOT NULL DEFAULT 0,
            current_question_index INTEGER NOT NULL DEFAULT 0,
            answered_count INTEGER NOT NULL DEFAULT 0,
            last_heartbeat_at TEXT NULL,
            passed INTEGER NULL,
            needs_manual_grading INTEGER NOT NULL DEFAULT 0,
            extra_time_pct INTEGER NOT NULL DEFAULT 0,
            started_at TEXT NOT NULL,
            started_at_ms INTEGER NOT NULL DEFAULT 0,
            submitted_at TEXT NULL,
            UNIQUE (session_id, identity_hash)
        );

        CREATE TABLE IF NOT EXISTS focus_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            attempt_id INTEGER NOT NULL REFERENCES attempts(id) ON DELETE CASCADE,
            question_id INTEGER NULL REFERENCES questions(id) ON DELETE SET NULL,
            event_type TEXT NOT NULL,
            phase TEXT NOT NULL CHECK (phase IN ('leave', 'return')),
            client_ts_ms INTEGER NULL,
            server_ts_ms INTEGER NOT NULL,
            duration_ms INTEGER NULL,
            is_flagged INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS attempt_answers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            attempt_id INTEGER NOT NULL REFERENCES attempts(id) ON DELETE CASCADE,
            question_id INTEGER NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
            answer_json TEXT NOT NULL,
            answer_display TEXT NOT NULL,
            is_correct_raw INTEGER NOT NULL DEFAULT 0,
            cheat_flagged INTEGER NOT NULL DEFAULT 0,
            cheat_details TEXT NOT NULL DEFAULT '',
            points_earned REAL NOT NULL DEFAULT 0.0,
            points_max REAL NOT NULL DEFAULT 0.0,
            manual_score REAL NULL,
            manual_comment TEXT NOT NULL DEFAULT '',
            needs_manual_grading INTEGER NOT NULL DEFAULT 0,
            UNIQUE (attempt_id, question_id)
        );

        CREATE INDEX IF NOT EXISTS idx_questions_session ON questions(session_id, position);
        CREATE INDEX IF NOT EXISTS idx_attempts_session ON attempts(session_id, status);
        CREATE INDEX IF NOT EXISTS idx_focus_attempt ON focus_events(attempt_id, question_id, is_flagged);
        CREATE INDEX IF NOT EXISTS idx_answers_attempt ON attempt_answers(attempt_id);
        CREATE INDEX IF NOT EXISTS idx_questionnaires_trainer ON questionnaires(trainer_id, status);
        CREATE INDEX IF NOT EXISTS idx_qq_qid ON questionnaire_questions(questionnaire_id, position);

        CREATE TABLE IF NOT EXISTS live_participants (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
            participant_key TEXT NOT NULL UNIQUE,
            nickname TEXT NOT NULL,
            nickname_norm TEXT NOT NULL,
            total_points INTEGER NOT NULL DEFAULT 0,
            correct_count INTEGER NOT NULL DEFAULT 0,
            answered_count INTEGER NOT NULL DEFAULT 0,
            current_streak INTEGER NOT NULL DEFAULT 0,
            is_kicked INTEGER NOT NULL DEFAULT 0,
            last_seen_at TEXT NOT NULL,
            joined_at TEXT NOT NULL,
            UNIQUE (session_id, nickname_norm)
        );

        CREATE TABLE IF NOT EXISTS live_answers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
            participant_id INTEGER NOT NULL REFERENCES live_participants(id) ON DELETE CASCADE,
            question_id INTEGER NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
            answer_json TEXT NOT NULL,
            answer_display TEXT NOT NULL,
            is_correct INTEGER NOT NULL DEFAULT 0,
            points_earned REAL NOT NULL DEFAULT 0.0,
            points_max REAL NOT NULL DEFAULT 0.0,
            live_points INTEGER NOT NULL DEFAULT 0,
            response_time_ms INTEGER NOT NULL DEFAULT 0,
            answered_at TEXT NOT NULL,
            UNIQUE (participant_id, question_id)
        );

        CREATE INDEX IF NOT EXISTS idx_live_participants_session ON live_participants(session_id, is_kicked);
        CREATE INDEX IF NOT EXISTS idx_live_answers_sq ON live_answers(session_id, question_id);
    SQL);

    // Migration critique : reconstruire questions si son CHECK ne contient pas encore les 10 types V2
    migrateQuestionsTableIfNeeded($pdo);

    // Migrations idempotentes de colonnes pour bases existantes
    ensureColumnExists($pdo, 'sessions', 'global_time_limit_sec', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'sessions', 'trainer_id', 'INTEGER NULL REFERENCES trainers(id) ON DELETE SET NULL');
    ensureColumnExists($pdo, 'sessions', 'questionnaire_id', 'INTEGER NULL REFERENCES questionnaires(id) ON DELETE SET NULL');
    ensureColumnExists($pdo, 'sessions', 'pass_threshold_pct', 'REAL NOT NULL DEFAULT 50.0');
    ensureColumnExists($pdo, 'sessions', 'feedback_mode', "TEXT NOT NULL DEFAULT 'hidden'");
    ensureColumnExists($pdo, 'sessions', 'question_draw_count', 'INTEGER NULL');
    ensureColumnExists($pdo, 'sessions', 'session_mode', "TEXT NOT NULL DEFAULT 'exam'");
    ensureColumnExists($pdo, 'sessions', 'live_gamified', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'sessions', 'live_question_timer_sec', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'sessions', 'live_state', "TEXT NOT NULL DEFAULT 'lobby'");
    ensureColumnExists($pdo, 'sessions', 'live_question_index', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'sessions', 'live_question_opened_at_ms', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'sessions', 'live_question_deadline_ms', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'sessions', 'live_show_votes_during', 'INTEGER NOT NULL DEFAULT 0');

    ensureColumnExists($pdo, 'questions', 'image_filename', 'TEXT NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'questions', 'attachment_filename', 'TEXT NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'questions', 'allow_focus_loss', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'questions', 'time_limit_sec', 'INTEGER NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'questions', 'config_json', "TEXT NOT NULL DEFAULT '{}'");
    ensureColumnExists($pdo, 'questions', 'explanation', "TEXT NOT NULL DEFAULT ''");

    ensureColumnExists($pdo, 'questionnaire_questions', 'attachment_filename', 'TEXT NULL DEFAULT NULL');
    ensureColumnExists($pdo, 'questionnaire_questions', 'allow_focus_loss', 'INTEGER NOT NULL DEFAULT 0');

    ensureColumnExists($pdo, 'attempts', 'started_at_ms', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'attempts', 'current_question_index', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'attempts', 'answered_count', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'attempts', 'last_heartbeat_at', 'TEXT NULL');
    ensureColumnExists($pdo, 'attempts', 'passed', 'INTEGER NULL');
    ensureColumnExists($pdo, 'attempts', 'needs_manual_grading', 'INTEGER NOT NULL DEFAULT 0');
    ensureColumnExists($pdo, 'attempts', 'extra_time_pct', 'INTEGER NOT NULL DEFAULT 0');

    ensureColumnExists($pdo, 'attempt_answers', 'manual_score', 'REAL NULL');
    ensureColumnExists($pdo, 'attempt_answers', 'manual_comment', "TEXT NOT NULL DEFAULT ''");
    ensureColumnExists($pdo, 'attempt_answers', 'needs_manual_grading', 'INTEGER NOT NULL DEFAULT 0');

    ensureColumnExists($pdo, 'trainers', 'session_version', 'INTEGER NOT NULL DEFAULT 1');

    // Index créé après ajout éventuel de sessions.trainer_id
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sessions_trainer ON sessions(trainer_id, id);');

    // Initialisation idempotente des réglages globaux et du compte administrateur
    seedAppSettingsAndAdmin($pdo);
}

/**
 * Reconstruit la table questions si son CHECK SQLite V1 n'inclut pas les nouveaux types V2.
 */
function migrateQuestionsTableIfNeeded(PDO $pdo): void
{
    $stmt = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'questions' LIMIT 1");
    $tableSql = '';
    if ($stmt !== false) {
        $tableSql = (string) ($stmt->fetchColumn() ?: '');
        $stmt->closeCursor();
        unset($stmt);
    }
    if ($tableSql === '' || str_contains($tableSql, "'hotspot'")) {
        return;
    }

    // Détecter les colonnes déjà présentes dans la table V1
    $colsStmt = $pdo->query('PRAGMA table_info(questions)');
    $existingCols = [];
    if ($colsStmt !== false) {
        foreach ($colsStmt->fetchAll() as $col) {
            $existingCols[(string) ($col['name'] ?? '')] = true;
        }
        $colsStmt->closeCursor();
        unset($colsStmt);
    }

    $selectConfig = isset($existingCols['config_json']) ? 'config_json' : "'{}'";
    $selectExplanation = isset($existingCols['explanation']) ? 'explanation' : "''";
    $selectImage = isset($existingCols['image_filename']) ? 'image_filename' : 'NULL';
    $selectAttachment = isset($existingCols['attachment_filename']) ? 'attachment_filename' : 'NULL';
    $selectAllowFocus = isset($existingCols['allow_focus_loss']) ? 'allow_focus_loss' : '0';
    $selectTimeLimit = isset($existingCols['time_limit_sec']) ? 'time_limit_sec' : 'NULL';

    // PRAGMA foreign_keys doit être désactivé HORS transaction en SQLite
    $pdo->exec('PRAGMA foreign_keys = OFF;');
    $pdo->exec('BEGIN IMMEDIATE;');
    try {
        $pdo->exec('DROP TABLE IF EXISTS questions_new;');
        $pdo->exec(<<<'SQL'
            CREATE TABLE questions_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
                position INTEGER NOT NULL,
                type TEXT NOT NULL CHECK (type IN ('single','multiple','text','boolean','numeric','ordering','matching','fill_blanks','open','hotspot')),
                prompt TEXT NOT NULL,
                options_json TEXT NOT NULL DEFAULT '[]',
                correct_json TEXT NOT NULL,
                config_json TEXT NOT NULL DEFAULT '{}',
                explanation TEXT NOT NULL DEFAULT '',
                points REAL NOT NULL DEFAULT 1.0,
                image_filename TEXT NULL DEFAULT NULL,
                attachment_filename TEXT NULL DEFAULT NULL,
                allow_focus_loss INTEGER NOT NULL DEFAULT 0,
                time_limit_sec INTEGER NULL DEFAULT NULL
            );
        SQL);

        $pdo->exec(
            "INSERT INTO questions_new (id, session_id, position, type, prompt, options_json, correct_json, config_json, explanation, points, image_filename, attachment_filename, allow_focus_loss, time_limit_sec)
             SELECT id, session_id, position, type, prompt, options_json, correct_json, {$selectConfig}, {$selectExplanation}, points, {$selectImage}, {$selectAttachment}, {$selectAllowFocus}, {$selectTimeLimit}
             FROM questions;"
        );

        $pdo->exec('DROP TABLE questions;');
        $pdo->exec('ALTER TABLE questions_new RENAME TO questions;');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_questions_session ON questions(session_id, position);');
        $pdo->exec('COMMIT;');
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK;');
        } catch (Throwable) {
        }
        $pdo->exec('PRAGMA foreign_keys = ON;');
        throw $e;
    }
    $pdo->exec('PRAGMA foreign_keys = ON;');
}

/**
 * Initialise les réglages d'inscription et le premier administrateur uniquement s'ils sont absents.
 */
function seedAppSettingsAndAdmin(PDO $pdo): void
{
    $insertSetting = $pdo->prepare('INSERT OR IGNORE INTO app_settings (key, value) VALUES (:k, :v)');

    $inviteCode = (string) appConfig('registration.invite_code', DEFAULT_INVITE_CODE);
    $allowReg = toConfigBool(appConfig('registration.allow_registration', false), false) ? '1' : '0';

    $insertSetting->execute([':k' => 'invite_code', ':v' => $inviteCode]);
    $insertSetting->execute([':k' => 'allow_registration', ':v' => $allowReg]);

    // Auto-seed admin seulement si aucun admin n'existe encore
    $adminStmt = $pdo->query("SELECT id FROM trainers WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
    $adminId = false;
    if ($adminStmt !== false) {
        $adminId = $adminStmt->fetchColumn();
        $adminStmt->closeCursor();
        unset($adminStmt);
    }

    if ($adminId === false) {
        $rawUser = (string) appConfig('admin.username', DEFAULT_ADMIN_USERNAME);
        $username = strtolower(trim($rawUser));
        if ($username === '' || preg_match('/^[a-z0-9._-]{3,40}$/', $username) !== 1) {
            $username = 'admin';
        }
        $displayName = trim((string) appConfig('admin.display_name', DEFAULT_ADMIN_DISPLAY_NAME));
        if ($displayName === '') {
            $displayName = 'Administrateur';
        }
        $password = (string) appConfig('admin.password', DEFAULT_ADMIN_PASSWORD);
        if ($password === '') {
            $password = DEFAULT_ADMIN_PASSWORD;
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);

        $insAdmin = $pdo->prepare(
            "INSERT OR IGNORE INTO trainers (username, display_name, password_hash, role, is_active, created_at)
             VALUES (:username, :display_name, :hash, 'admin', 1, :created_at)"
        );
        $insAdmin->execute([
            ':username' => $username,
            ':display_name' => $displayName,
            ':hash' => $hash,
            ':created_at' => nowIso(),
        ]);

        $adminStmt = $pdo->query("SELECT id FROM trainers WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
        if ($adminStmt !== false) {
            $adminId = $adminStmt->fetchColumn();
            $adminStmt->closeCursor();
            unset($adminStmt);
        }
        if ($adminId === false) {
            // Cas rare où un formateur portant déjà ce username existait
            $fallback = $pdo->prepare('SELECT id FROM trainers WHERE username = :u LIMIT 1');
            $fallback->execute([':u' => $username]);
            $adminId = $fallback->fetchColumn();
        }
    }

    // Rattacher toute session historique orpheline (V1) à l'administrateur initial
    if ($adminId !== false && (int) $adminId > 0) {
        $backfill = $pdo->prepare('UPDATE sessions SET trainer_id = :aid WHERE trainer_id IS NULL');
        $backfill->execute([':aid' => (int) $adminId]);
    }
}

/**
 * Retourne l'identifiant du premier administrateur, ou null.
 */
function getInitialAdminId(PDO $pdo): ?int
{
    $stmt = $pdo->query("SELECT id FROM trainers WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
    $val = $stmt !== false ? $stmt->fetchColumn() : false;
    return ($val !== false && (int) $val > 0) ? (int) $val : null;
}

/**
 * Lit un réglage global de la table app_settings.
 */
function getAppSetting(PDO $pdo, string $key, string $default = ''): string
{
    $stmt = $pdo->prepare('SELECT value FROM app_settings WHERE key = :k LIMIT 1');
    $stmt->execute([':k' => $key]);
    $val = $stmt->fetchColumn();
    return $val !== false ? (string) $val : $default;
}

/**
 * Enregistre (crée ou met à jour) un réglage global dans app_settings.
 */
function setAppSetting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO app_settings (key, value) VALUES (:k, :v)
         ON CONFLICT(key) DO UPDATE SET value = excluded.value'
    );
    $stmt->execute([':k' => $key, ':v' => $value]);
}

/**
 * Ajoute une colonne à une table SQLite existante si elle est absente.
 */
function ensureColumnExists(PDO $pdo, string $table, string $column, string $definition): void
{
    if (
        preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1
        || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column) !== 1
    ) {
        throw new InvalidArgumentException('Identifiant SQL invalide.');
    }
    $stmt = $pdo->query("PRAGMA table_info({$table})");
    if ($stmt === false) {
        return;
    }
    $cols = $stmt->fetchAll();
    $stmt->closeCursor();
    unset($stmt);
    foreach ($cols as $col) {
        if (($col['name'] ?? '') === $column) {
            return;
        }
    }
    $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
}
