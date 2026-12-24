<?php
declare(strict_types=1);

runTest('image_optimizer: isAnimatedGif distinguishes static vs animated GIF', function (): void {
    $staticGif = "GIF89a\x01\x00\x01\x00\x00\x00\x00\x00\x21\xF9\x04\x00\x00\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x00\x3B";
    assertFalse(isAnimatedGif($staticGif), 'Single-frame GIF should not be flagged animated');

    $animGif = "GIF89a\x01\x00\x01\x00\x00\x00\x00"
             . "\x00\x21\xF9\x04\x04\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00"
             . "\x00\x21\xF9\x04\x04\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x3B";
    assertTrue(isAnimatedGif($animGif), 'Two-frame GIF must be flagged animated');
    assertFalse(isAnimatedGif('not-a-gif'));
});

runTest('image_optimizer: uniqueOptimizedFilename resolves collisions', function (): void {
    $used = [];
    $first = uniqueOptimizedFilename('photo.webp', 'jpg', $used);
    $second = uniqueOptimizedFilename('photo.webp', 'png', $used);
    assertSameValue('photo.webp', $first);
    assertTrue($second !== $first, 'Collision photo.jpg + photo.png -> .webp must produce unique name');
    assertTrue(str_ends_with($second, '.webp'), 'Optimized name keeps .webp extension');
});

runTest('image_optimizer: corrupt bytes are safely returned unchanged', function (): void {
    $res = optimizeImageBytesToWebp('not-an-image', 'bad.jpg');
    assertSameValue('bad.jpg', $res['name']);
    assertFalse($res['converted']);
    assertFalse($res['resized']);
});

runTest('image_optimizer: resize large PNG to WebP when GD/WebP is available', function (): void {
    if (!isWebpOptimizationAvailable()) {
        // Environment without GD WebP — skip conversion assertion
        assertTrue(true);
        return;
    }
    $im = imagecreatetruecolor(2000, 1000);
    $bg = imagecolorallocate($im, 30, 120, 200);
    imagefilledrectangle($im, 0, 0, 1999, 999, $bg);
    ob_start();
    imagepng($im);
    $pngBytes = (string) ob_get_clean();
    imagedestroy($im);

    $res = optimizeImageBytesToWebp($pngBytes, 'wide.png', 1600, 83);
    assertTrue($res['resized'], '2000px wide PNG should be resized to <=1600px');
    assertTrue(str_ends_with($res['name'], '.webp'), 'Converted file should end with .webp');
    $info = @getimagesizefromstring($res['bytes']);
    assertTrue(is_array($info) && $info[0] <= 1600 && $info[1] <= 800, 'Resized dimensions preserve aspect ratio');
});
