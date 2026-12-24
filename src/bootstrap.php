<?php
declare(strict_types=1);

/**
 * Bootstrap commun de l'application "site WEB d'éval".
 * Situé hors du répertoire public/ afin d'empêcher tout accès HTTP direct.
 */

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . '/data');
define('IMPORTS_DIR', DATA_DIR . '/imports');
define('IMAGES_DIR', DATA_DIR . '/images');
define('FILES_DIR', DATA_DIR . '/files');
define('BRANDING_DIR', DATA_DIR . '/branding');
define('DB_PATH', DATA_DIR . '/eval.sqlite');
define('DEFAULT_TRAINER_PASSWORD', 'ChangeMe-Admin-2026!');

require_once __DIR__ . '/config.php';

// Fuseau horaire configuré via config.local.yml / Docker / .env (Europe/Paris par défaut)
$tz = (string) appConfig('app.timezone', 'Europe/Paris');
if ($tz === '' || @date_default_timezone_set($tz) === false) {
    date_default_timezone_set('Europe/Paris');
}

/**
 * Lit une variable d'environnement avec valeur par défaut.
 */
function envValue(string $key, string $default = ''): string
{
    $val = getenv($key);
    if ($val === false || $val === '') {
        return $_ENV[$key] ?? $default;
    }
    return (string) $val;
}

/**
 * Tolérance anti-rebond par défaut en millisecondes (1000 ms = 1 s).
 */
function defaultGraceMs(): int
{
    $raw = appConfig('app.cheat_grace_ms', 1000);
    $ms = filter_var($raw, FILTER_VALIDATE_INT);
    if ($ms === false || $ms < 0) {
        return 1000;
    }
    return min($ms, 30000);
}

/**
 * Protection XSS systématique pour toute sortie HTML.
 */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Horodatage serveur lisible (YYYY-MM-DD HH:MM:SS).
 */
function nowIso(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
}

/**
 * Horodatage UNIX courant en millisecondes.
 */
function nowMs(): int
{
    return (int) round(microtime(true) * 1000);
}

/**
 * Détermine si l'adresse IP cliente appartient à un proxy local/privé de confiance
 * (loopback ou RFC 1918) autorisé à fournir X-Forwarded-Proto / X-Forwarded-Host.
 */
function isTrustedProxyRemoteAddr(): bool
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === '') {
        return false;
    }
    if ($ip === '::1') {
        return true;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return false;
    }
    $long = ip2long($ip);
    if ($long === false) {
        return false;
    }
    $unsigned = (int) sprintf('%u', $long);
    $ranges = [
        ['127.0.0.0', '255.0.0.0'],
        ['10.0.0.0', '255.0.0.0'],
        ['172.16.0.0', '255.240.0.0'],
        ['192.168.0.0', '255.255.0.0'],
    ];
    foreach ($ranges as [$net, $mask]) {
        $netLong = (int) sprintf('%u', ip2long($net));
        $maskLong = (int) sprintf('%u', ip2long($mask));
        if (($unsigned & $maskLong) === ($netLong & $maskLong)) {
            return true;
        }
    }
    return false;
}

/**
 * Retourne l'adresse IP cliente normalisée (pour le rate-limiting).
 */
function getClientIp(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (isTrustedProxyRemoteAddr()) {
        $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }
    }
    return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : 'unknown';
}

/**
 * Détermine si la requête courante arrive en HTTPS (directement ou via reverse proxy de confiance).
 */
function isHttpsRequest(): bool
{
    if (isTrustedProxyRemoteAddr()) {
        $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
        if ($forwardedProto !== '') {
            $first = strtolower(trim(explode(',', $forwardedProto)[0]));
            if ($first === 'https') {
                return true;
            }
        }
    }
    $https = $_SERVER['HTTPS'] ?? '';
    if ($https !== '' && strtolower($https) !== 'off') {
        return true;
    }
    return ((string) ($_SERVER['SERVER_PORT'] ?? '')) === '443';
}

/**
 * Construit l'URL publique de base (compatible reverse proxy HTTPS / APP_PUBLIC_URL / config.local.yml).
 */
function getBaseUrl(): string
{
    $forced = trim((string) appConfig('app.public_url', ''));
    if ($forced !== '') {
        return rtrim($forced, '/');
    }

    $proto = isHttpsRequest() ? 'https' : 'http';

    $cleanHost = '';
    if (isTrustedProxyRemoteAddr()) {
        $forwardedHost = (string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? '');
        if ($forwardedHost !== '') {
            $candidate = trim(explode(',', $forwardedHost)[0]);
            if (preg_match('/^[a-zA-Z0-9.-]+(?::\d{1,5})?$/', $candidate) === 1) {
                $cleanHost = $candidate;
            }
        }
    }
    if ($cleanHost === '') {
        $rawHost = (string) ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost'));
        $firstHost = trim(explode(',', $rawHost)[0]);
        $cleanHost = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $firstHost) ?? 'localhost';
    }
    if ($cleanHost === '') {
        $cleanHost = 'localhost';
    }

    return $proto . '://' . $cleanHost;
}

/**
 * Démarre la session PHP avec paramètres de sécurité adaptés au reverse proxy.
 */
function startAppSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = isHttpsRequest();
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('EVAL_SESSID');
    session_start();
}

/**
 * Encode une valeur en JSON sûr pour intégration directe dans une balise <script>.
 */
function jsonEncodeForHtml(mixed $value): string
{
    $json = json_encode(
        $value,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    return $json !== false ? $json : 'null';
}

/**
 * Envoie une réponse JSON propre et termine le script.
 */
function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Lit le corps JSON d'une requête POST (sendBeacon / fetch), avec repli sur $_POST et borne mémoire stricte.
 */
function readJsonBody(int $maxBytes = 2097152): array
{
    $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($contentLength !== null && is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
        jsonResponse(['ok' => false, 'error' => 'Requête trop volumineuse.'], 413);
    }

    $fp = @fopen('php://input', 'rb');
    if (is_resource($fp)) {
        $raw = stream_get_contents($fp, $maxBytes + 1);
        fclose($fp);
        if (is_string($raw)) {
            if (strlen($raw) > $maxBytes) {
                jsonResponse(['ok' => false, 'error' => 'Requête trop volumineuse.'], 413);
            }
            if (trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
    }
    return is_array($_POST) ? $_POST : [];
}

/**
 * Formate proprement un nombre de points (supprime les décimales inutiles ex. 2.00 -> 2).
 */
function formatScore(float $val): string
{
    $formatted = number_format($val, 2, ',', '');
    $formatted = rtrim($formatted, '0');
    return rtrim($formatted, ',');
}

/**
 * Retourne le chemin absolu du logo d'établissement personnalisé, ou null.
 */
function getCustomBrandLogoPath(): ?string
{
    foreach (['png', 'webp', 'jpg', 'jpeg', 'gif'] as $ext) {
        $candidate = BRANDING_DIR . '/logo.' . $ext;
        if (is_file($candidate) && is_readable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/**
 * Retourne l'URL publique cache-bustée du logo d'établissement personnalisé, ou null.
 */
function getCustomBrandLogoUrl(): ?string
{
    $path = getCustomBrandLogoPath();
    if ($path === null) {
        return null;
    }
    $ver = (int) (@filemtime($path) ?: time());
    return '/logo.php?v=' . $ver;
}

/**
 * Génère le badge de marque (logo personnalisé ou pastille par défaut « É »).
 */
function renderBrandBadge(string $alt = "Logo de l'établissement"): string
{
    $url = getCustomBrandLogoUrl();
    if ($url !== null) {
        return '<span class="brand-badge is-custom"><img src="' . e($url) . '" alt="' . e($alt) . '" class="brand-logo-img"></span>';
    }
    return '<span class="brand-badge" aria-hidden="true">É</span>';
}

/**
 * Supprime tout logo d'établissement personnalisé stocké dans data/branding/.
 */
function deleteCustomBrandLogo(): void
{
    foreach (['png', 'webp', 'jpg', 'jpeg', 'gif'] as $ext) {
        $candidate = BRANDING_DIR . '/logo.' . $ext;
        if (is_file($candidate)) {
            @unlink($candidate);
        }
    }
}
