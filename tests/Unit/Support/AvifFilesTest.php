<?php

declare(strict_types=1);

// cspell:ignore iloc irot mdat

use Tests\Support\AvifFiles;

/**
 * @command  php artisan test --compact tests/Unit/Support/AvifFilesTest.php
 */
it('leaves the picture alone when it holds the same bytes as its position', function (): void {
    $image = new Imagick;
    $image->newPseudoImage(240, 160, 'plasma:red-blue');
    $image->setImageFormat('avif');
    $bytes = $image->getImageBlob();

    // Put the position of the picture inside the picture itself, as chance can (#2704)
    $start = (int) strpos($bytes, 'mdat') + 4;
    $bytes = substr_replace($bytes, pack('N', $start), $start + 100, 4);

    $changed = AvifFiles::withProperty($bytes, pack('N', 9)."irot\1");
    $moved = (int) strpos($changed, 'mdat') + 4;
    $positions = substr($changed, (int) strpos($changed, 'iloc'), 40);

    expect($moved)->toBe($start + 10)
        ->and(bin2hex(substr($changed, $moved)))->toBe(bin2hex(substr($bytes, $start)))
        ->and(bin2hex($positions))->toContain(bin2hex(pack('N', $moved)));
})->coversNothing();
