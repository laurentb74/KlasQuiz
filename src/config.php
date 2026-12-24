<?php
declare(strict_types=1);

/**
 * Chargeur de configuration YAML minimaliste (sans extension PECL yaml).
 * Supporte les maps imbriquées à 2 niveaux, commentaires #, chaînes quotées/non quotées,
 * booléens, entiers, flottants et null.
 *
 * Ordre de priorité :
 *   1. config.local.yml (si présent à la racine du projet)
 *   2. Variables d'environnement
 *   3. Valeurs par défaut sûres
 */

const DEFAULT_ADMIN_USERNAME = 'admin';
const DEFAULT_ADMIN_DISPLAY_NAME = 'Administrateur';
const DEFAULT_ADMIN_PASSWORD = 'ChangeMe-Admin-2026!';
const DEFAULT_INVITE_CODE = 'ChangeMe-Invite-2026';

/**
 * Parse un scalaire YAML simple.
 */
function parseYamlScalar(string $raw): string|int|float|bool|null
{
    $val = trim($raw);
    if ($val === '') {
        return '';
    }

    // Chaîne entre guillemets doubles
    if (strlen($val) >= 2 && $val[0] === '"' && $val[strlen($val) - 1] === '"') {
        $inner = substr($val, 1, -1);
        return stripcslashes($inner);
    }

    // Chaîne entre apostrophes simples (en YAML '' échappe ')
    if (strlen($val) >= 2 && $val[0] === "'" && $val[strlen($val) - 1] === "'") {
        $inner = substr($val, 1, -1);
        return str_replace("''", "'", $inner);
    }

    // Retirer un commentaire inline (# précédé d'un espace) hors guillemets
    $commentPos = preg_match('/\s+#/', $val, $m, PREG_OFFSET_CAPTURE) === 1 ? (int) $m[0][1] : -1;
    if ($commentPos >= 0) {
        $val = rtrim(substr($val, 0, $commentPos));
    }

    $lower = strtolower($val);
    if ($lower === 'null' || $lower === '~') {
        return null;
    }
    if (in_array($lower, ['true', 'yes', 'on'], true)) {
        return true;
    }
    if (in_array($lower, ['false', 'no', 'off'], true)) {
        return false;
    }
    if (preg_match('/^-?\d+$/', $val) === 1) {
        return (int) $val;
    }
    if (preg_match('/^-?\d+\.\d+$/', $val) === 1) {
        return (float) $val;
    }

    return $val;
}

/**
 * Parse un fichier YAML simple (maps 1 à 2 niveaux).
 *
 * @return array<string, mixed>
 */
function parseSimpleYaml(string $content): array
{
    if (str_starts_with($content, "\xEF\xBB\xBF")) {
        $content = substr($content, 3);
    }

    $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
    $result = [];
    $currentSection = null;

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        // Compter l'indentation de début de ligne (espaces uniquement)
        $leadingSpaces = strlen($line) - strlen(ltrim($line, ' '));

        if (!str_contains($trimmed, ':')) {
            continue;
        }

        [$rawKey, $rawValue] = explode(':', $trimmed, 2);
        $key = trim($rawKey);
        $key = trim($key, "\"'");
        if ($key === '') {
            continue;
        }

        $valueStr = trim($rawValue);

        if ($leadingSpaces === 0) {
            if ($valueStr === '' || str_starts_with($valueStr, '#')) {
                $currentSection = $key;
                if (!isset($result[$currentSection]) || !is_array($result[$currentSection])) {
                    $result[$currentSection] = [];
                }
            } else {
                $currentSection = null;
                $result[$key] = parseYamlScalar($valueStr);
            }
        } elseif ($currentSection !== null) {
            $result[$currentSection][$key] = parseYamlScalar($valueStr);
        }
    }

    return $result;
}

/**
 * Retourne le tableau brut lu depuis config.local.yml (mis en cache).
 *
 * @return array<string, mixed>
 */
function loadLocalYamlConfig(): array
{
    static $loaded = null;
    if (is_array($loaded)) {
        return $loaded;
    }

    $loaded = [];
    $configPath = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__)) . '/config.local.yml';
    if (is_file($configPath) && is_readable($configPath)) {
        $raw = @file_get_contents($configPath);
        if (is_string($raw) && $raw !== '') {
            $loaded = parseSimpleYaml($raw);
        }
    }

    return $loaded;
}

/**
 * Indique si config.local.yml est présent et lisible.
 */
function hasLocalConfigFile(): bool
{
    $configPath = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__)) . '/config.local.yml';
    return is_file($configPath) && is_readable($configPath);
}

/**
 * Lit une variable d'environnement non vide si définie.
 */
function readEnvIfPresent(string $key): ?string
{
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string) $val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    return null;
}

/**
 * Convertit une valeur texte/booléenne en booléen.
 */
function toConfigBool(mixed $value, bool $default): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value !== 0;
    }
    if (is_string($value)) {
        $lower = strtolower(trim($value));
        if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }
    }
    return $default;
}

/**
 * Accède à un paramètre de configuration par clé pointée (ex: 'admin.password', 'app.cheat_grace_ms').
 * Priorité : config.local.yml -> variables d'environnement -> défaut.
 */
function appConfig(string $dottedKey, mixed $default = null): mixed
{
    $yaml = loadLocalYamlConfig();
    $parts = explode('.', $dottedKey);

    $cursor = $yaml;
    $foundInYaml = true;
    foreach ($parts as $part) {
        if (is_array($cursor) && array_key_exists($part, $cursor)) {
            $cursor = $cursor[$part];
        } else {
            $foundInYaml = false;
            break;
        }
    }

    if ($foundInYaml && $cursor !== null && $cursor !== '') {
        return $cursor;
    }

    // Repli vers les variables d'environnement connues
    $envMap = [
        'app.public_url' => ['APP_PUBLIC_URL'],
        'app.timezone' => ['TZ'],
        'app.cheat_grace_ms' => ['CHEAT_GRACE_MS'],
        'admin.username' => ['ADMIN_USERNAME'],
        'admin.display_name' => ['ADMIN_DISPLAY_NAME'],
        'admin.password' => ['ADMIN_PASSWORD', 'TRAINER_PASSWORD'],
        'registration.invite_code' => ['TRAINER_INVITE_CODE'],
        'registration.allow_registration' => ['ALLOW_REGISTRATION'],
    ];

    foreach ($envMap[$dottedKey] ?? [] as $envKey) {
        $envVal = readEnvIfPresent($envKey);
        if ($envVal !== null) {
            if ($dottedKey === 'app.cheat_grace_ms') {
                $ms = filter_var($envVal, FILTER_VALIDATE_INT);
                if ($ms !== false) {
                    return $ms;
                }
            } elseif ($dottedKey === 'registration.allow_registration') {
                return toConfigBool($envVal, true);
            } else {
                return $envVal;
            }
        }
    }

    if ($default !== null) {
        return $default;
    }

    return match ($dottedKey) {
        'app.public_url' => '',
        'app.timezone' => 'Europe/Paris',
        'app.cheat_grace_ms' => 1000,
        'admin.username' => DEFAULT_ADMIN_USERNAME,
        'admin.display_name' => DEFAULT_ADMIN_DISPLAY_NAME,
        'admin.password' => DEFAULT_ADMIN_PASSWORD,
        'registration.invite_code' => DEFAULT_INVITE_CODE,
        'registration.allow_registration' => false,
        default => null,
    };
}
