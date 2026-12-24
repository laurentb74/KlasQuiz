<?php
declare(strict_types=1);

runTest('zip_package: round-trip with image and files/ CSV attachment', function (): void {
    if (!class_exists('ZipArchive')) {
        assertTrue(true);
        return;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'eval_zip_test_');
    assertTrue($tmp !== false);
    try {
        $payload = [
            'title' => 'Test Pack',
            'time_limit' => 600,
            'pass_threshold_pct' => 50,
            'questions' => [
                [
                    'type' => 'single',
                    'question' => 'Question 1',
                    'options' => ['A', 'B'],
                    'correct' => 1,
                    'points' => 1,
                    'image' => 'dot.png',
                    'attachment' => 'data.csv',
                    'allow_focus_loss' => true,
                ],
            ],
        ];
        // Minimal 1x1 PNG
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=');
        $zip = new ZipArchive();
        assertTrue($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('questions.json', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $zip->addFromString('dot.png', (string) $tinyPng);
        $zip->addFromString('files/data.csv', "col1;col2\n1;2\n");
        $zip->close();

        $extracted = extractZipPackage($tmp);
        assertSameValue('Test Pack', $extracted['title'] ?? '');
        assertSameValue(1, count($extracted['questions']));
        assertTrue(isset($extracted['images']['dot.png']), 'Image extracted');
        assertTrue(isset($extracted['attachments']['data.csv']), 'CSV attachment inside files/ extracted');
        assertSameValue(1, $extracted['questions'][0]['allow_focus_loss']);
    } finally {
        @unlink($tmp);
    }
});

runTest('zip_package: kit_test_v2_complet.zip extracts cleanly with all 10 formats', function (): void {
    if (!class_exists('ZipArchive')) {
        assertTrue(true);
        return;
    }
    $kitPath = dirname(__DIR__) . '/kit-exemple-questionnaire/kit_test_v2_complet.zip';
    assertTrue(is_file($kitPath), 'kit_test_v2_complet.zip exists');
    $extracted = extractZipPackage($kitPath);
    $types = [];
    foreach ($extracted['questions'] as $q) {
        $types[$q['type']] = true;
    }
    assertSameValue(10, count($types), 'All 10 question types covered');
    $hasMultiZone = false;
    foreach ($extracted['questions'] as $q) {
        if ($q['type'] === 'hotspot' && isset($q['correct']['zones']) && count($q['correct']['zones']) >= 2) {
            $hasMultiZone = true;
        }
    }
    assertTrue($hasMultiZone, 'kit_test_v2_complet.zip exercises multi-zone hotspot');
});

runTest('backup: formatBackupBytes and invalid archive rejection', function (): void {
    assertSameValue('512 o', formatBackupBytes(512));
    assertTrue(str_contains(formatBackupBytes(2048), 'Ko'));

    if (!class_exists('ZipArchive')) {
        assertTrue(true);
        return;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'eval_bad_bk_');
    assertTrue($tmp !== false);
    try {
        $zip = new ZipArchive();
        assertTrue($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('../evil.txt', 'nope');
        $zip->close();

        $pdo = createInMemoryTestDb();
        assertThrows(
            InvalidArgumentException::class,
            function () use (&$pdo, $tmp): void {
                restoreEstablishmentBackupZip($pdo, $tmp);
            },
            'Path traversal backup ZIP must be rejected'
        );
    } finally {
        @unlink($tmp);
    }
});

runTest('backup: AES-256 encrypted backup round-trip and wrong password rejection', function (): void {
    if (!isBackupEncryptionSupported()) {
        assertTrue(true);
        return;
    }

    $pdo = createInMemoryTestDb();
    assertThrows(
        InvalidArgumentException::class,
        fn() => createEstablishmentBackupZip($pdo, 'short'),
        'Password < 8 chars must be rejected'
    );

    $encZip = createEstablishmentBackupZip($pdo, 'MotDePasseFort-2026!');
    try {
        assertTrue($encZip['encrypted'], 'Backup marked encrypted');
        assertTrue(str_ends_with($encZip['filename'], '_chiffree.zip'), 'Encrypted filename suffix');
        assertTrue(isZipArchiveEncrypted($encZip['path']), 'Archive entries are AES-256 encrypted');

        // Missing password rejected
        assertThrows(
            InvalidArgumentException::class,
            function () use (&$pdo, $encZip): void {
                restoreEstablishmentBackupZip($pdo, $encZip['path'], null);
            },
            'Encrypted archive without password must fail'
        );

        // Wrong password rejected
        assertThrows(
            InvalidArgumentException::class,
            function () use (&$pdo, $encZip): void {
                restoreEstablishmentBackupZip($pdo, $encZip['path'], 'MauvaisMotDePasse!');
            },
            'Encrypted archive with wrong password must fail'
        );

        // Correct password decrypts manifest.json and database/eval.sqlite
        $zip = new ZipArchive();
        assertTrue($zip->open($encZip['path']) === true);
        $zip->setPassword('MotDePasseFort-2026!');
        $manifestRaw = $zip->getFromName('manifest.json');
        assertTrue(is_string($manifestRaw), 'Correct password decrypts manifest.json');
        $manifest = json_decode($manifestRaw, true);
        assertTrue(is_array($manifest) && !empty($manifest['encrypted']) && ($manifest['encryption_method'] ?? '') === 'AES-256');
        $dbBytes = $zip->getFromName('database/eval.sqlite');
        assertTrue(is_string($dbBytes) && str_starts_with($dbBytes, "SQLite format 3\x00"), 'Decrypted SQLite header valid');
        $zip->close();
    } finally {
        @unlink($encZip['path']);
    }
});
