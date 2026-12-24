<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/db.php';

/**
 * Authentification multi-formateurs (admin + formateurs isolés),
 * inscription sur code d'invitation, isolation de propriété et protection CSRF.
 */

/**
 * Normalise un identifiant utilisateur (trim + minuscules).
 */
function normalizeUsername(string $username): string
{
    return strtolower(trim($username));
}

/**
 * Vérifie le format d'un identifiant utilisateur (3 à 40 car. a-z, 0-9, ., _, -).
 */
function isValidUsername(string $username): bool
{
    return preg_match('/^[a-z0-9._-]{3,40}$/', $username) === 1;
}

/**
 * Indique si le mot de passe admin configuré est encore la valeur par défaut d'exemple.
 */
function isDefaultAdminPassword(): bool
{
    $configured = (string) appConfig('admin.password', DEFAULT_ADMIN_PASSWORD);
    return hash_equals(DEFAULT_ADMIN_PASSWORD, $configured);
}

/**
 * Vérifie en base SQLite si au moins un compte administrateur actif utilise encore
 * le mot de passe d'exemple par défaut (ChangeMe-Admin-2026!).
 */
function isAdminUsingDefaultPassword(PDO $pdo): bool
{
    $stmt = $pdo->query("SELECT password_hash FROM trainers WHERE role = 'admin' AND is_active = 1");
    if ($stmt === false) {
        return false;
    }
    foreach ($stmt->fetchAll() as $row) {
        $hash = (string) ($row['password_hash'] ?? '');
        if ($hash !== '' && password_verify(DEFAULT_ADMIN_PASSWORD, $hash)) {
            return true;
        }
    }
    return false;
}

/**
 * Alias rétro-compatible V1.
 */
function isDefaultTrainerPassword(): bool
{
    return isDefaultAdminPassword();
}

/**
 * Purge occasionnelle des entrées expirées de la table rate_limits.
 */
function cleanupExpiredRateLimits(PDO $pdo, int $now): void
{
    if (random_int(1, 20) !== 1) {
        return;
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE locked_until < :now AND first_fail_at < :cutoff');
        $stmt->execute([
            ':now' => $now,
            ':cutoff' => $now - 3600,
        ]);
    } catch (Throwable) {
    }
}

/**
 * Vérifie si un bucket de rate-limit est actuellement verrouillé.
 * Retourne le nombre de secondes d'attente restantes (0 si autorisé).
 */
function checkRateLimit(PDO $pdo, string $bucketKey, int $maxAttempts, int $windowSec, int $lockSec): int
{
    $now = time();
    cleanupExpiredRateLimits($pdo, $now);

    $stmt = $pdo->prepare('SELECT fail_count, first_fail_at, locked_until FROM rate_limits WHERE bucket_key = :k LIMIT 1');
    $stmt->execute([':k' => $bucketKey]);
    $row = $stmt->fetch();
    if ($row === false) {
        return 0;
    }

    $lockedUntil = (int) ($row['locked_until'] ?? 0);
    if ($lockedUntil > $now) {
        return $lockedUntil - $now;
    }

    $firstFailAt = (int) ($row['first_fail_at'] ?? 0);
    if ($firstFailAt > 0 && ($now - $firstFailAt) > $windowSec) {
        clearRateLimit($pdo, $bucketKey);
        return 0;
    }

    $failCount = (int) ($row['fail_count'] ?? 0);
    if ($failCount >= $maxAttempts) {
        $newLock = $now + $lockSec;
        $upd = $pdo->prepare('UPDATE rate_limits SET locked_until = :lu WHERE bucket_key = :k');
        $upd->execute([':lu' => $newLock, ':k' => $bucketKey]);
        return $lockSec;
    }

    return 0;
}

/**
 * Enregistre un échec dans un bucket de rate-limit SQLite.
 * Retourne le nombre de secondes de verrouillage si le seuil vient d'être atteint (0 sinon).
 */
function recordRateLimitFailure(PDO $pdo, string $bucketKey, int $maxAttempts, int $windowSec, int $lockSec): int
{
    $now = time();
    $stmt = $pdo->prepare('SELECT fail_count, first_fail_at, locked_until FROM rate_limits WHERE bucket_key = :k LIMIT 1');
    $stmt->execute([':k' => $bucketKey]);
    $row = $stmt->fetch();

    if ($row === false || ($now - (int) ($row['first_fail_at'] ?? 0)) > $windowSec || ((int) ($row['locked_until'] ?? 0) > 0 && (int) $row['locked_until'] <= $now)) {
        $failCount = 1;
        $firstFailAt = $now;
        $lockedUntil = $failCount >= $maxAttempts ? ($now + $lockSec) : 0;
        $up = $pdo->prepare(
            'INSERT INTO rate_limits (bucket_key, fail_count, first_fail_at, locked_until)
             VALUES (:k, :fc, :ff, :lu)
             ON CONFLICT(bucket_key) DO UPDATE SET fail_count = excluded.fail_count, first_fail_at = excluded.first_fail_at, locked_until = excluded.locked_until'
        );
        $up->execute([
            ':k' => $bucketKey,
            ':fc' => $failCount,
            ':ff' => $firstFailAt,
            ':lu' => $lockedUntil,
        ]);
        return $lockedUntil > $now ? ($lockedUntil - $now) : 0;
    }

    $failCount = (int) ($row['fail_count'] ?? 0) + 1;
    $lockedUntil = $failCount >= $maxAttempts ? ($now + $lockSec) : (int) ($row['locked_until'] ?? 0);
    $upd = $pdo->prepare('UPDATE rate_limits SET fail_count = :fc, locked_until = :lu WHERE bucket_key = :k');
    $upd->execute([
        ':fc' => $failCount,
        ':lu' => $lockedUntil,
        ':k' => $bucketKey,
    ]);
    return $lockedUntil > $now ? ($lockedUntil - $now) : 0;
}

/**
 * Supprime un bucket de rate-limit SQLite (ex. après connexion réussie).
 */
function clearRateLimit(PDO $pdo, string $bucketKey): void
{
    $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE bucket_key = :k');
    $stmt->execute([':k' => $bucketKey]);
}

/**
 * Vérifie que la longueur en octets d'un mot de passe est acceptable (8..128 octets pour bcrypt).
 */
function validateNewPasswordLength(string $password): ?string
{
    $len = strlen($password);
    if ($len < 8) {
        return 'Le mot de passe doit contenir au moins 8 caractères.';
    }
    if ($len > 128) {
        return 'Le mot de passe ne doit pas dépasser 128 octets.';
    }
    return null;
}

/**
 * Retourne le formateur connecté (sans password_hash) ou null si non authentifié / désactivé / session révoquée.
 *
 * @return array{id:int,username:string,display_name:string,role:string,is_active:int,created_at:string,session_version:int}|null
 */
function getCurrentTrainer(?PDO $pdo = null): ?array
{
    static $cache = [];
    startAppSession();

    $trainerId = (int) ($_SESSION['trainer_id'] ?? 0);
    if ($trainerId <= 0) {
        return null;
    }

    if (array_key_exists($trainerId, $cache)) {
        return $cache[$trainerId];
    }

    $db = $pdo ?? getDb();
    $stmt = $db->prepare(
        'SELECT id, username, display_name, role, is_active, created_at, COALESCE(session_version, 1) AS session_version
         FROM trainers
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $trainerId]);
    $row = $stmt->fetch();

    $dbVersion = $row !== false ? (int) ($row['session_version'] ?? 1) : 0;
    $sessVersion = isset($_SESSION['trainer_session_version']) ? (int) $_SESSION['trainer_session_version'] : 0;

    if ($row === false || (int) $row['is_active'] !== 1 || $sessVersion !== $dbVersion) {
        unset($_SESSION['trainer_id'], $_SESSION['trainer_role'], $_SESSION['trainer_auth'], $_SESSION['trainer_session_version']);
        $cache[$trainerId] = null;
        return null;
    }

    $trainer = [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
        'display_name' => (string) $row['display_name'],
        'role' => (string) $row['role'],
        'is_active' => (int) $row['is_active'],
        'created_at' => (string) $row['created_at'],
        'session_version' => $dbVersion,
    ];
    $_SESSION['trainer_role'] = $trainer['role'];
    $_SESSION['trainer_auth'] = true;
    $cache[$trainerId] = $trainer;
    return $trainer;
}

function currentTrainerId(?PDO $pdo = null): ?int
{
    $trainer = getCurrentTrainer($pdo);
    return $trainer !== null ? $trainer['id'] : null;
}

function isTrainerAuthenticated(?PDO $pdo = null): bool
{
    return getCurrentTrainer($pdo) !== null;
}

function isAdminTrainer(?PDO $pdo = null): bool
{
    $trainer = getCurrentTrainer($pdo);
    return $trainer !== null && $trainer['role'] === 'admin';
}

/**
 * Exige une session formateur authentifiée, sinon redirige vers /trainer/login.php.
 */
function requireTrainerAuth(): void
{
    if (isTrainerAuthenticated()) {
        if (!headers_sent()) {
            header('Cache-Control: no-store, private');
        }
        return;
    }
    $next = $_SERVER['REQUEST_URI'] ?? '/trainer/library.php';
    // Sécuriser la redirection interne uniquement vers /trainer/
    if (!str_starts_with($next, '/trainer/')) {
        $next = '/trainer/library.php';
    }
    header('Location: /trainer/login.php?next=' . rawurlencode($next));
    exit;
}

/**
 * Exige un compte administrateur authentifié.
 */
function requireAdminAuth(): void
{
    if (!isTrainerAuthenticated()) {
        requireTrainerAuth();
    }
    if (!isAdminTrainer()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Accès réservé à l\'administrateur.';
        exit;
    }
}

/**
 * Authentifie un formateur (username + mot de passe) avec anti-brute-force SQLite
 * (par IP : 12 essais / 300 s -> 60 s ; par identifiant : 5 essais / 300 s -> 60 s).
 *
 * @return array{ok:bool,error:?string,trainer:?array}
 */
function attemptTrainerLogin(PDO $pdo, string $username, string $password): array
{
    startAppSession();
    $ipBucket = 'login:ip:' . getClientIp();
    $waitIp = checkRateLimit($pdo, $ipBucket, 12, 300, 60);
    if ($waitIp > 0) {
        return [
            'ok' => false,
            'error' => "Trop de tentatives échouées. Réessayez dans {$waitIp} seconde(s).",
            'trainer' => null,
        ];
    }

    $normUser = normalizeUsername($username);
    if ($normUser === '' || $password === '') {
        return [
            'ok' => false,
            'error' => 'Veuillez renseigner votre identifiant et votre mot de passe.',
            'trainer' => null,
        ];
    }

    $userBucket = 'login:user:' . $normUser;
    $waitUser = checkRateLimit($pdo, $userBucket, 5, 300, 60);
    if ($waitUser > 0) {
        return [
            'ok' => false,
            'error' => "Trop de tentatives échouées. Réessayez dans {$waitUser} seconde(s).",
            'trainer' => null,
        ];
    }

    $passwordTooLong = strlen($password) > 128;
    $stmt = $pdo->prepare(
        'SELECT id, username, display_name, password_hash, role, is_active, created_at, COALESCE(session_version, 1) AS session_version
         FROM trainers
         WHERE username = :username
         LIMIT 1'
    );
    $stmt->execute([':username' => $normUser]);
    $row = $stmt->fetch();

    $valid = false;
    $dummyHash = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    if ($passwordTooLong) {
        // Travail factice constant sans passer une chaîne géante à bcrypt
        password_verify('invalid', $dummyHash);
    } elseif ($row !== false) {
        $pwdOk = password_verify($password, (string) $row['password_hash']);
        if ($pwdOk && (int) $row['is_active'] === 1) {
            $valid = true;
        }
    } else {
        // Travail factice pour limiter les fuites de timing
        password_verify($password, $dummyHash);
    }

    if ($valid && $row !== false) {
        clearRateLimit($pdo, $userBucket);
        session_regenerate_id(true);
        $sessVersion = (int) ($row['session_version'] ?? 1);
        $trainer = [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'display_name' => (string) $row['display_name'],
            'role' => (string) $row['role'],
            'is_active' => (int) $row['is_active'],
            'created_at' => (string) $row['created_at'],
            'session_version' => $sessVersion,
        ];
        $_SESSION['trainer_id'] = $trainer['id'];
        $_SESSION['trainer_role'] = $trainer['role'];
        $_SESSION['trainer_auth'] = true;
        $_SESSION['trainer_session_version'] = $sessVersion;
        return ['ok' => true, 'error' => null, 'trainer' => $trainer];
    }

    $lockIp = recordRateLimitFailure($pdo, $ipBucket, 12, 300, 60);
    $lockUser = recordRateLimitFailure($pdo, $userBucket, 5, 300, 60);
    if ($lockIp > 0 || $lockUser > 0) {
        return [
            'ok' => false,
            'error' => 'Identifiants incorrects. Accès temporairement bloqué 60 secondes.',
            'trainer' => null,
        ];
    }

    // Message volontairement unifié (y compris pour les comptes désactivés)
    return [
        'ok' => false,
        'error' => 'Identifiant ou mot de passe incorrect.',
        'trainer' => null,
    ];
}

/**
 * Inscrit un nouveau compte formateur avec validation du code d'invitation et rate-limiting SQLite par IP.
 *
 * @return array{ok:bool,error:?string,trainer:?array}
 */
function registerTrainer(PDO $pdo, string $username, string $displayName, string $password, string $inviteCode): array
{
    $allowReg = getAppSetting($pdo, 'allow_registration', '0');
    if ($allowReg !== '1') {
        return [
            'ok' => false,
            'error' => 'Les inscriptions sont actuellement fermées par l\'administrateur.',
            'trainer' => null,
        ];
    }

    $ipBucket = 'register:ip:' . getClientIp();
    $wait = checkRateLimit($pdo, $ipBucket, 5, 600, 120);
    if ($wait > 0) {
        return [
            'ok' => false,
            'error' => "Trop de tentatives échouées. Réessayez dans {$wait} seconde(s).",
            'trainer' => null,
        ];
    }

    $expectedCode = getAppSetting($pdo, 'invite_code', '');
    if ($expectedCode === '' || !hash_equals($expectedCode, trim($inviteCode))) {
        $lock = recordRateLimitFailure($pdo, $ipBucket, 5, 600, 120);
        $msg = $lock > 0
            ? "Code d'invitation invalide. Inscriptions temporairement bloquées {$lock} seconde(s)."
            : 'Code d\'invitation invalide.';
        return [
            'ok' => false,
            'error' => $msg,
            'trainer' => null,
        ];
    }

    $normUser = normalizeUsername($username);
    if (!isValidUsername($normUser)) {
        return [
            'ok' => false,
            'error' => 'L\'identifiant doit contenir entre 3 et 40 caractères (lettres minuscules, chiffres, point, tiret ou underscore).',
            'trainer' => null,
        ];
    }

    $cleanDisplay = trim($displayName);
    if ($cleanDisplay === '') {
        $cleanDisplay = $normUser;
    }

    $pwdErr = validateNewPasswordLength($password);
    if ($pwdErr !== null) {
        return [
            'ok' => false,
            'error' => $pwdErr,
            'trainer' => null,
        ];
    }

    $dupStmt = $pdo->prepare('SELECT 1 FROM trainers WHERE LOWER(username) = :u LIMIT 1');
    $dupStmt->execute([':u' => $normUser]);
    if ($dupStmt->fetchColumn() !== false) {
        return [
            'ok' => false,
            'error' => 'Cet identifiant est déjà utilisé.',
            'trainer' => null,
        ];
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $createdAt = nowIso();
    $ins = $pdo->prepare(
        "INSERT INTO trainers (username, display_name, password_hash, role, is_active, created_at, session_version)
         VALUES (:u, :d, :h, 'trainer', 1, :c, 1)"
    );
    $ins->execute([
        ':u' => $normUser,
        ':d' => $cleanDisplay,
        ':h' => $hash,
        ':c' => $createdAt,
    ]);

    clearRateLimit($pdo, $ipBucket);

    $id = (int) $pdo->lastInsertId();
    $trainer = [
        'id' => $id,
        'username' => $normUser,
        'display_name' => $cleanDisplay,
        'role' => 'trainer',
        'is_active' => 1,
        'created_at' => $createdAt,
        'session_version' => 1,
    ];

    return ['ok' => true, 'error' => null, 'trainer' => $trainer];
}

function logoutTrainer(): void
{
    startAppSession();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]
        );
    }
    session_destroy();
}

/**
 * Génère ou retourne le jeton CSRF de la session courante.
 */
function getCsrfToken(): string
{
    startAppSession();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Valide un jeton CSRF envoyé en POST.
 */
function verifyCsrfToken(?string $token): bool
{
    startAppSession();
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($expected) || $expected === '' || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($expected, $token);
}

/**
 * Retourne une session si elle appartient au formateur indiqué, sinon null.
 * Isolation stricte : même un administrateur ne lit pas les sessions privées d'un autre formateur via ce helper.
 */
function getOwnedSession(PDO $pdo, string $code, int $trainerId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code AND trainer_id = :tid LIMIT 1');
    $stmt->execute([':code' => $code, ':tid' => $trainerId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Retourne la session si elle appartient à $trainerId, sinon lève une RuntimeException (code 404 ou 403).
 *
 * @throws RuntimeException code 404 si introuvable, 403 si détenue par un autre formateur.
 */
function assertSessionOwnership(PDO $pdo, string $code, int $trainerId): array
{
    $stmt = $pdo->prepare('SELECT * FROM sessions WHERE code = :code LIMIT 1');
    $stmt->execute([':code' => $code]);
    $row = $stmt->fetch();
    if ($row === false) {
        throw new RuntimeException('Session introuvable.', 404);
    }
    if ((int) ($row['trainer_id'] ?? 0) !== $trainerId) {
        throw new RuntimeException('Accès refusé : cette session appartient à un autre formateur.', 403);
    }
    return $row;
}

/**
 * Retourne un questionnaire s'il appartient à $trainerId, sinon null.
 */
function getOwnedQuestionnaire(PDO $pdo, int $questionnaireId, int $trainerId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM questionnaires WHERE id = :id AND trainer_id = :tid LIMIT 1');
    $stmt->execute([':id' => $questionnaireId, ':tid' => $trainerId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Retourne le questionnaire s'il appartient à $trainerId, sinon lève une RuntimeException (code 404 ou 403).
 *
 * @throws RuntimeException code 404 si introuvable, 403 si détenu par un autre formateur.
 */
function assertQuestionnaireOwnership(PDO $pdo, int $questionnaireId, int $trainerId): array
{
    $stmt = $pdo->prepare('SELECT * FROM questionnaires WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $questionnaireId]);
    $row = $stmt->fetch();
    if ($row === false) {
        throw new RuntimeException('Questionnaire introuvable.', 404);
    }
    if ((int) ($row['trainer_id'] ?? 0) !== $trainerId) {
        throw new RuntimeException('Accès refusé : ce questionnaire appartient à un autre formateur.', 403);
    }
    return $row;
}

/**
 * Liste tous les comptes formateurs (sans password_hash) pour le panneau d'administration.
 *
 * @return array<int, array<string, mixed>>
 */
function listTrainers(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT t.id, t.username, t.display_name, t.role, t.is_active, t.created_at,
                (SELECT COUNT(*) FROM questionnaires q WHERE q.trainer_id = t.id) AS questionnaire_count,
                (SELECT COUNT(*) FROM sessions s WHERE s.trainer_id = t.id) AS session_count
         FROM trainers t
         ORDER BY CASE WHEN t.role = \'admin\' THEN 0 ELSE 1 END, t.id ASC'
    );
    return $stmt !== false ? $stmt->fetchAll() : [];
}

/**
 * Active ou désactive un compte formateur (empêche de se désactiver soi-même).
 *
 * @return array{ok:bool,error:?string,is_active:?int}
 */
function toggleTrainerActive(PDO $pdo, int $targetTrainerId, int $actingAdminId): array
{
    if ($targetTrainerId === $actingAdminId) {
        return ['ok' => false, 'error' => 'Vous ne pouvez pas désactiver votre propre compte administrateur.', 'is_active' => null];
    }

    $stmt = $pdo->prepare('SELECT id, role, is_active FROM trainers WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $targetTrainerId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return ['ok' => false, 'error' => 'Compte introuvable.', 'is_active' => null];
    }

    $newStatus = ((int) $row['is_active'] === 1) ? 0 : 1;
    $upd = $pdo->prepare('UPDATE trainers SET is_active = :st WHERE id = :id');
    $upd->execute([':st' => $newStatus, ':id' => $targetTrainerId]);
    return ['ok' => true, 'error' => null, 'is_active' => $newStatus];
}

/**
 * Réinitialise le mot de passe d'un formateur (action admin).
 *
 * @return array{ok:bool,error:?string}
 */
function resetTrainerPassword(PDO $pdo, int $targetTrainerId, string $newPassword): array
{
    $pwdErr = validateNewPasswordLength($newPassword);
    if ($pwdErr !== null) {
        return ['ok' => false, 'error' => $pwdErr];
    }
    $stmt = $pdo->prepare(
        'UPDATE trainers SET password_hash = :h, session_version = COALESCE(session_version, 1) + 1 WHERE id = :id'
    );
    $stmt->execute([
        ':h' => password_hash($newPassword, PASSWORD_DEFAULT),
        ':id' => $targetTrainerId,
    ]);
    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'error' => 'Compte introuvable.'];
    }
    return ['ok' => true, 'error' => null];
}

/**
 * Permet à un formateur de changer son propre mot de passe (révoque les autres sessions actives).
 *
 * @return array{ok:bool,error:?string}
 */
function changeOwnPassword(PDO $pdo, int $trainerId, string $currentPassword, string $newPassword): array
{
    $pwdErr = validateNewPasswordLength($newPassword);
    if ($pwdErr !== null) {
        return ['ok' => false, 'error' => $pwdErr];
    }
    if (strlen($currentPassword) > 128) {
        return ['ok' => false, 'error' => 'Le mot de passe actuel est incorrect.'];
    }
    $stmt = $pdo->prepare('SELECT password_hash, COALESCE(session_version, 1) AS session_version FROM trainers WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $trainerId]);
    $row = $stmt->fetch();
    $hash = $row !== false ? ($row['password_hash'] ?? null) : null;
    if (!is_string($hash) || !password_verify($currentPassword, $hash)) {
        return ['ok' => false, 'error' => 'Le mot de passe actuel est incorrect.'];
    }
    $newVersion = (int) ($row['session_version'] ?? 1) + 1;
    $upd = $pdo->prepare('UPDATE trainers SET password_hash = :h, session_version = :sv WHERE id = :id');
    $upd->execute([
        ':h' => password_hash($newPassword, PASSWORD_DEFAULT),
        ':sv' => $newVersion,
        ':id' => $trainerId,
    ]);
    startAppSession();
    if ((int) ($_SESSION['trainer_id'] ?? 0) === $trainerId) {
        session_regenerate_id(true);
        $_SESSION['trainer_session_version'] = $newVersion;
    }
    return ['ok' => true, 'error' => null];
}

/**
 * Crée un compte formateur/admin directement depuis le panneau d'administration.
 *
 * @return array{ok:bool,error:?string,trainer_id:?int}
 */
function createTrainerByAdmin(PDO $pdo, string $username, string $displayName, string $password, string $role = 'trainer'): array
{
    $normUser = normalizeUsername($username);
    if (!isValidUsername($normUser)) {
        return ['ok' => false, 'error' => 'Identifiant invalide (3-40 car. a-z, 0-9, ., _, -).', 'trainer_id' => null];
    }
    if (!in_array($role, ['admin', 'trainer'], true)) {
        $role = 'trainer';
    }
    $pwdErr = validateNewPasswordLength($password);
    if ($pwdErr !== null) {
        return ['ok' => false, 'error' => $pwdErr, 'trainer_id' => null];
    }
    $cleanDisplay = trim($displayName) !== '' ? trim($displayName) : $normUser;

    $dup = $pdo->prepare('SELECT 1 FROM trainers WHERE LOWER(username) = :u LIMIT 1');
    $dup->execute([':u' => $normUser]);
    if ($dup->fetchColumn() !== false) {
        return ['ok' => false, 'error' => 'Cet identifiant existe déjà.', 'trainer_id' => null];
    }

    $ins = $pdo->prepare(
        'INSERT INTO trainers (username, display_name, password_hash, role, is_active, created_at, session_version)
         VALUES (:u, :d, :h, :r, 1, :c, 1)'
    );
    $ins->execute([
        ':u' => $normUser,
        ':d' => $cleanDisplay,
        ':h' => password_hash($password, PASSWORD_DEFAULT),
        ':r' => $role,
        ':c' => nowIso(),
    ]);

    return ['ok' => true, 'error' => null, 'trainer_id' => (int) $pdo->lastInsertId()];
}

/**
 * Met à jour les paramètres d'inscription globaux (code d'invitation + ouverture).
 *
 * @return array{ok:bool,error:?string}
 */
function updateRegistrationSettings(PDO $pdo, string $inviteCode, bool $allowRegistration): array
{
    $cleanCode = trim($inviteCode);
    if ($allowRegistration && strlen($cleanCode) < 8) {
        return ['ok' => false, 'error' => 'Le code d\'invitation doit contenir au moins 8 caractères lorsque les inscriptions sont ouvertes.'];
    }
    if ($cleanCode !== '') {
        setAppSetting($pdo, 'invite_code', $cleanCode);
    }
    setAppSetting($pdo, 'allow_registration', $allowRegistration ? '1' : '0');
    return ['ok' => true, 'error' => null];
}
