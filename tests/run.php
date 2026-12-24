<?php
declare(strict_types=1);

/**
 * Suite de tests CLI PHP sans dépendance externe pour "site WEB d'éval".
 * Usage :
 *   php tests/run.php
 *   docker compose exec php php /var/www/html/tests/run.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/db.php';
require_once dirname(__DIR__) . '/src/normalize.php';
require_once dirname(__DIR__) . '/src/grading.php';
require_once dirname(__DIR__) . '/src/image_optimizer.php';
require_once dirname(__DIR__) . '/src/zip_package.php';
require_once dirname(__DIR__) . '/src/backup.php';

$GLOBALS['__tests_passed'] = 0;
$GLOBALS['__tests_failed'] = 0;
$GLOBALS['__tests_errors'] = [];

function runTest(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__tests_passed']++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['__tests_failed']++;
        $msg = $name . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        $GLOBALS['__tests_errors'][] = $msg;
        echo "[FAIL] {$msg}\n";
    }
}

function assertTrue(bool $cond, string $message = 'Expected true'): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

function assertFalse(bool $cond, string $message = 'Expected false'): void
{
    if ($cond) {
        throw new RuntimeException($message);
    }
}

function assertSameValue(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $prefix = $message !== '' ? $message . ' — ' : '';
        throw new RuntimeException(
            $prefix . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assertFloatEquals(float $expected, float $actual, float $epsilon = 0.001, string $message = ''): void
{
    if (abs($expected - $actual) > $epsilon) {
        $prefix = $message !== '' ? $message . ' — ' : '';
        throw new RuntimeException($prefix . "expected {$expected}, got {$actual}");
    }
}

function assertThrows(string $exceptionClass, callable $fn, string $message = ''): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $exceptionClass) {
            return;
        }
        throw new RuntimeException(
            ($message !== '' ? $message . ' — ' : '') . "expected {$exceptionClass}, got " . get_class($e) . ': ' . $e->getMessage()
        );
    }
    throw new RuntimeException(($message !== '' ? $message . ' — ' : '') . "expected {$exceptionClass} to be thrown");
}

function createInMemoryTestDb(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    initSchema($pdo);
    return $pdo;
}

$suiteFiles = [
    __DIR__ . '/normalize_test.php',
    __DIR__ . '/grading_test.php',
    __DIR__ . '/image_optimizer_test.php',
    __DIR__ . '/export_test.php',
    __DIR__ . '/zip_and_backup_test.php',
];

foreach ($suiteFiles as $file) {
    require $file;
}

$passed = (int) $GLOBALS['__tests_passed'];
$failed = (int) $GLOBALS['__tests_failed'];
echo "\nSummary: {$passed} passed, {$failed} failed.\n";

if ($failed > 0) {
    exit(1);
}
