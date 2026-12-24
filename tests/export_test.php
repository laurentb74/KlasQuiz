<?php
declare(strict_types=1);

runTest('export: csvSafeCell neutralizes formula injection without breaking numbers', function (): void {
    $exportSrc = (string) file_get_contents(dirname(__DIR__) . '/public/trainer/export.php');
    assertTrue(
        preg_match('/function\s+csvSafeCell\s*\(string\s+\$value\)\s*:\s*string\s*\{.*?\n\}/s', $exportSrc, $m) === 1,
        'csvSafeCell definition must exist in public/trainer/export.php'
    );
    if (!function_exists('csvSafeCell')) {
        eval($m[0]);
    }

    assertSameValue("'=1+1", csvSafeCell('=1+1'));
    assertSameValue("'+cmd", csvSafeCell('+cmd'));
    assertSameValue("'@SUM(A1)", csvSafeCell('@SUM(A1)'));
    assertSameValue("'-1+1+cmd|' /C calc'!A0", csvSafeCell("-1+1+cmd|' /C calc'!A0"));
    assertSameValue("' -cmd", csvSafeCell(' -cmd'));
    assertSameValue('-5.2', csvSafeCell('-5.2'), 'Legitimate negative decimal stays untouched');
    assertSameValue('-12,5', csvSafeCell('-12,5'), 'Legitimate French negative decimal stays untouched');
    assertSameValue('Bonjour', csvSafeCell('Bonjour'));
    assertSameValue('', csvSafeCell(''));
});
