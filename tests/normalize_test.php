<?php
declare(strict_types=1);

runTest('normalize: Unicode accents and spaces', function (): void {
    assertSameValue('le monde', normalizeTextAnswer("  LÉ\u{00A0}  monde  "));
    assertSameValue('ecole ete', normalizeTextAnswer("E\u{0301}cole   Été"));
    assertSameValue('ctrl+c', normalizeTextAnswer('  CTRL+C '));
});

runTest('normalize: French NBSP decimal numbers', function (): void {
    assertFloatEquals(1234.5, (float) parseDecimalNumber("1\u{00A0}234,5", 'test', false));
    assertFloatEquals(1234.5, (float) parseDecimalNumber("1\u{202F}234,5", 'test', false));
    assertFloatEquals(3.14, (float) parseDecimalNumber('3,14', 'test', false));
});

runTest('normalize: sanitize filenames blocks traversal and bad exts', function (): void {
    assertSameValue('schema.png', sanitizeImageFilename('folder/../schema.png', 'ctx'));
    assertThrows(InvalidArgumentException::class, fn() => sanitizeImageFilename('exploit.php', 'ctx'));
    assertSameValue('data.xlsx', sanitizeAttachmentFilename('files/data.xlsx', 'ctx'));
    assertThrows(InvalidArgumentException::class, fn() => sanitizeAttachmentFilename('shell.sh', 'ctx'));
});

runTest('normalize: all 10 question formats validate cleanly', function (): void {
    $qSingle = buildValidatedQuestion(1, 'single', 'Port HTTPS ?', ['80', '443'], 2, 1, 'Q1');
    assertSameValue([2], $qSingle['correct']);

    $qMulti = buildValidatedQuestion(2, 'multiple', 'Multi ?', ['A', 'B', 'C'], [1, 3], 2, 'Q2', null, null, ['scoring_mode' => 'partial']);
    assertSameValue('partial', $qMulti['config']['scoring_mode']);

    $qText = buildValidatedQuestion(3, 'text', 'Sigle ?', [], ['DNS', 'Domain Name System'], 1, 'Q3');
    assertSameValue(['dns', 'domain name system'], $qText['correct']['normalized']);

    $qBool = buildValidatedQuestion(4, 'boolean', 'IPv4 32 bits ?', ['Vrai', 'Faux'], '0', 1, 'Q4');
    assertSameValue([2], $qBool['correct']);

    $qNum = buildValidatedQuestion(5, 'numeric', '1024 Mo ?', [], ['value' => 1, 'tolerance' => 0.05, 'tolerance_type' => 'abs', 'unit' => 'Go'], 2, 'Q5');
    assertFloatEquals(1.0, (float) $qNum['correct']['value']);

    $qOrd = buildValidatedQuestion(6, 'ordering', 'Ordre ?', ['A', 'B', 'C'], [2, 1, 3], 2, 'Q6');
    assertSameValue([2, 1, 3], $qOrd['correct']);

    $qMatch = buildValidatedQuestion(7, 'matching', 'Pairs ?', ['left' => ['L1', 'L2', 'L3'], 'right' => ['R1', 'R2', 'R3']], ['1' => 2, '2' => 1, '3' => 3], 3, 'Q7');
    assertSameValue(['1' => 2, '2' => 1, '3' => 3], $qMatch['correct']);

    $qFill = buildValidatedQuestion(8, 'fill_blanks', 'Le [[DNS]] donne [[IP|adresse IP]].', [], null, 2, 'Q8');
    assertSameValue(2, count($qFill['correct']));

    $qOpen = buildValidatedQuestion(9, 'open', 'Expliquez ?', [], ['rubric' => 'Résumé'], 3, 'Q9', null, null, ['rubric' => '1,5 pt + 1,5 pt', 'max_chars' => 500]);
    assertTrue(str_contains($qOpen['correct']['rubric'], 'Résumé'), 'correct.rubric preserved');
    assertTrue(str_contains($qOpen['correct']['rubric'], '1,5 pt + 1,5 pt'), 'config.rubric merged');
    assertSameValue(500, $qOpen['config']['max_chars']);

    $qHot = buildValidatedQuestion(10, 'hotspot', 'Cliquez ?', [], [
        'zones' => [
            ['shape' => 'rect', 'x' => 10, 'y' => 10, 'width' => 20, 'height' => 20],
            ['shape' => 'circle', 'x' => 70, 'y' => 50, 'radius' => 10],
        ],
    ], 2, 'Q10', 'img.png');
    assertSameValue(2, count($qHot['correct']['zones']));
});

runTest('normalize: invalid ordering permutation is rejected', function (): void {
    assertThrows(
        InvalidArgumentException::class,
        fn() => buildValidatedQuestion(1, 'ordering', 'Ordre ?', ['A', 'B', 'C'], [1, 2, 2], 1, 'OrdBad'),
        'Duplicate index must throw'
    );
    assertThrows(
        InvalidArgumentException::class,
        fn() => buildValidatedQuestion(1, 'ordering', 'Ordre ?', ['A', 'B', 'C'], [1, 2], 1, 'OrdShort'),
        'Incomplete permutation must throw'
    );
});

runTest('normalize: matching distinguishes 0-based list vs partial 1-based map', function (): void {
    $listQ = buildValidatedQuestion(1, 'matching', 'Pairs ?', ['left' => ['L1', 'L2', 'L3'], 'right' => ['R1', 'R2', 'R3']], [2, 3, 1], 3, 'MatchList');
    assertSameValue(['1' => 2, '2' => 3, '3' => 1], $listQ['correct']);

    // Partial 1-based map missing left #3 must throw mentioning #3 (proving no +1 shift to #1)
    try {
        buildValidatedQuestion(2, 'matching', 'Pairs ?', ['left' => ['L1', 'L2', 'L3'], 'right' => ['R1', 'R2', 'R3']], [1 => 2, 2 => 1], 3, 'MatchMapPartial');
        throw new RuntimeException('Expected InvalidArgumentException for missing left key #3');
    } catch (InvalidArgumentException $e) {
        assertTrue(str_contains($e->getMessage(), '#3'), 'Error must mention missing #3, got: ' . $e->getMessage());
    }

    $mapQ = buildValidatedQuestion(3, 'matching', 'Pairs ?', ['left' => ['L1', 'L2', 'L3'], 'right' => ['R1', 'R2', 'R3']], [1 => 2, 2 => 1, 3 => 3], 3, 'MatchMapFull');
    assertSameValue(['1' => 2, '2' => 1, '3' => 3], $mapQ['correct']);
});

runTest('normalize: hotspot rejects > 20 zones and out-of-bounds coords', function (): void {
    $zones = [];
    for ($i = 0; $i < 21; $i++) {
        $zones[] = ['shape' => 'circle', 'x' => 10, 'y' => 10, 'radius' => 5];
    }
    assertThrows(
        InvalidArgumentException::class,
        fn() => buildValidatedQuestion(1, 'hotspot', 'Too many', [], ['zones' => $zones], 1, 'Hot21', 'img.png')
    );
    assertThrows(
        InvalidArgumentException::class,
        fn() => buildValidatedQuestion(1, 'hotspot', 'Bad rect', [], ['shape' => 'rect', 'x' => 110, 'y' => 10, 'width' => 10, 'height' => 10], 1, 'HotOOB', 'img.png')
    );
});

runTest('normalize: CSV V1/V2 and JSON metadata parsing', function (): void {
    $csv = "\xEF\xBB\xBFtype;question;options;correct;points;image;time_limit;config;explanation;attachment;allow_focus_loss\n"
         . "single;Q1?;A|B;2;1,5;;;{};Expl;data.xlsx;1\n"
         . "matching;Q2?;G1=>D1|G2=>D2;;2;;;;;;0\n";
    $rows = parseCsvQuestions($csv);
    assertSameValue(2, count($rows));
    assertSameValue(1, $rows[0]['allow_focus_loss']);
    assertSameValue('data.xlsx', $rows[0]['attachment']);
    assertSameValue(['1' => 1, '2' => 2], $rows[1]['correct']);

    $json = json_encode([
        'title' => 'Mon Quiz',
        'description' => 'Desc',
        'time_limit' => 900,
        'pass_threshold_pct' => 65,
        'questions' => [
            ['type' => 'boolean', 'question' => 'OK ?', 'correct' => 1, 'points' => 1],
        ],
    ], JSON_UNESCAPED_UNICODE);
    $pkg = parseJsonPackage((string) $json);
    assertSameValue('Mon Quiz', $pkg['title']);
    assertSameValue(900, $pkg['global_time_limit_sec']);
    assertFloatEquals(65.0, (float) $pkg['pass_threshold_pct']);
});
