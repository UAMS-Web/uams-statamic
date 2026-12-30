<?php

declare(strict_types=1);

// cspell:ignore IMGTYPE acTL acsp cICP colr colrnclx colrprof colrr curv gAMA iCCP IDAT IHDR irot mdat mntr nclx prtr wtpt

use App\Services\Assets\ImageNormalizer;
use Illuminate\Support\Facades\File;
use Tests\Support\AvifFiles;
use Tests\TestCase;

uses(TestCase::class);

covers(ImageNormalizer::class);

/**
 * Tests of the class on its own, for the cases an upload cannot reach. `ImageProcessingTest` and
 * `OversizedImageReductionTest` test it through uploads.
 *
 * @command  php artisan test --compact tests/Feature/Assets/ImageNormalizerTest.php
 */
beforeEach(function (): void {
    $this->directory = storage_path('framework/testing/image-normalizer-'.uniqid());
    File::ensureDirectoryExists($this->directory);
    $this->target = "{$this->directory}/target";
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/**
 * Write an image to change, 400 by 300 pixels unless given another size.
 *
 * @param  string  $path  Absolute path, whose extension sets the format.
 * @param  Closure(Imagick): void|null  $change  Changes the image before it is written.
 * @param  array{int, int}  $size  Its width and height.
 */
function normalizerImage(string $path, ?Closure $change = null, array $size = [400, 300]): string
{
    $image = new Imagick;
    $image->newPseudoImage($size[0], $size[1], 'plasma:red-blue');
    $image->setImageCompressionQuality(str_ends_with($path, 'png') ? 75 : 100);

    if ($change instanceof Closure) {
        $change($image);
    }

    $image->writeImage($path);

    return $path;
}

/**
 * Build a color profile from its header fields and tags.
 *
 * @param  string  $kind  The kind of device and the kind of color, four letters each.
 * @param  array<string, string>  $tags  The data of each tag, by its name.
 */
function normalizerProfile(string $kind, array $tags): string
{
    $list = pack('N', count($tags));
    $body = '';
    $start = 128 + 4 + 12 * count($tags);

    foreach ($tags as $name => $data) {
        $data .= str_repeat("\0", (4 - strlen($data) % 4) % 4);
        $list .= $name.pack('NN', $start + strlen($body), strlen($data));
        $body .= $data;
    }

    $header = "\0\0\0\0".pack('N', 0x02100000).$kind.'XYZ '.pack('n6', 2026, 1, 1, 0, 0, 0)
        .'acsp'.str_repeat("\0", 28).pack('N3', 0xF6D6, 0x10000, 0xD32D).str_repeat("\0", 48);

    return pack('N', $start + strlen($body)).$header.$list.$body;
}

/**
 * Encode a color the way an XYZ tag holds it.
 */
function normalizerXyz(float ...$values): string
{
    return "XYZ \0\0\0\0".implode('', array_map(fn (float $value): string => pack('N', (int) round($value * 65536)), $values));
}

/**
 * Work out what an sRGB color is in the terms a profile uses.
 *
 * @param  list<float>  $color  Red, green and blue, from 0 to 1.
 * @return list<float>
 */
function normalizerFromSrgb(array $color): array
{
    [$red, $green, $blue] = array_map(
        fn (float $part): float => $part <= 0.04045 ? $part / 12.92 : (($part + 0.055) / 1.055) ** 2.4,
        $color
    );

    return [
        0.43607 * $red + 0.38515 * $green + 0.14307 * $blue,
        0.22249 * $red + 0.71687 * $green + 0.06061 * $blue,
        0.01392 * $red + 0.09708 * $green + 0.71410 * $blue,
    ];
}

/**
 * Build a profile that lists what single colors mean, evenly spaced, and blends those between.
 *
 * @param  string  $kind  The kind of device and the kind of color, four letters each.
 * @param  int  $inputs  How many parts a color has: 3 for RGB, 4 for CMYK.
 * @param  int  $steps  How many values of each part are listed.
 * @param  list<list<float>>  $colors  The sRGB color of each, with the last part changing fastest.
 */
function normalizerListedProfile(string $kind, int $inputs, int $steps, array $colors): string
{
    $table = '';

    foreach ($colors as $color) {
        foreach (normalizerFromSrgb($color) as $value) {
            $table .= pack('n', (int) round($value * 32768));
        }
    }

    $matrix = pack('N9', 65536, 0, 0, 0, 65536, 0, 0, 0, 65536);
    $line = pack('n2', 0, 65535);

    return normalizerProfile($kind, [
        'wtpt' => normalizerXyz(0.9642, 1.0, 0.8249),
        'A2B0' => "mft2\0\0\0\0".chr($inputs).chr(3).chr($steps)."\0".$matrix.pack('n2', 2, 2)
            .str_repeat($line, $inputs).$table.str_repeat($line, 3),
    ]);
}

/**
 * Every mix of none, half and all of red, green and blue.
 *
 * @return list<list<float>>
 */
function normalizerMixes(): array
{
    $mixes = [];

    foreach ([0.0, 0.5, 1.0] as $red) {
        foreach ([0.0, 0.5, 1.0] as $green) {
            foreach ([0.0, 0.5, 1.0] as $blue) {
                $mixes[] = [$red, $green, $blue];
            }
        }
    }

    return $mixes;
}

/**
 * Give a PNG one or more statements about its colors, in place of the ones it has.
 *
 * @param  array<string, string>  $statements  The data of each, by its name.
 */
function normalizerPngWith(string $path, array $statements): string
{
    $bytes = File::get($path);
    $result = substr($bytes, 0, 33);

    foreach ($statements as $name => $data) {
        $result .= pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
    }

    for ($at = 33; $at < strlen($bytes); $at += $length) {
        $length = (int) hexdec(bin2hex(substr($bytes, $at, 4))) + 12;

        if (! in_array(substr($bytes, $at + 4, 4), ['gAMA', 'cHRM', 'sRGB', 'iCCP', 'cICP'], true)) {
            $result .= substr($bytes, $at, $length);
        }
    }

    File::put($path, $result);

    return $path;
}

it('leaves an image that needs nothing alone, and writes no copy', function (?array $cover): void {
    /** @var array{int, int}|null $cover */
    $source = normalizerImage("{$this->directory}/plain.jpg");

    // Show that saving it again would make it smaller, which is no reason to
    expect((new ImageNormalizer)->normalize($source, $this->target, 50, $cover))->toBe([])
        ->and(File::exists($this->target))->toBeFalse();
})->with(['no size to cover' => [null], 'its own size' => [[400, 300]], 'a larger size' => [[500, 375]]]);

it('refuses a file that is not an image', function (): void {
    File::put("{$this->directory}/log.jpg", 'Captain’s log, not a picture');

    expect(fn (): array => (new ImageNormalizer)->normalize("{$this->directory}/log.jpg", $this->target, 85))
        ->toThrow(RuntimeException::class, 'The file is not a readable image.');
});

it('leaves a format it does not save alone', function (): void {
    $source = normalizerImage("{$this->directory}/plain.gif");

    expect((new ImageNormalizer)->normalize($source, $this->target, 85, [100, 75], 6))->toBe([]);
});

it('rounds the reduced size to the nearest pixel', function (array $cover, array $size): void {
    /** @var array{int, int} $cover */
    $source = normalizerImage("{$this->directory}/large.jpg");

    expect((new ImageNormalizer)->normalize($source, $this->target, 85, $cover))->toBe(['reduced'])
        ->and(array_slice((array) getimagesize($this->target), 0, 2))->toBe($size);
})->with([
    'width down' => [[10, 100], [133, 100]],
    'width up' => [[10, 101], [135, 101]],
    'height down' => [[103, 10], [103, 77]],
    'height up' => [[101, 10], [101, 76]],
]);

it('covers the size as the image is displayed', function (int $orientation, array $size): void {
    /** @var 3|4|5|6 $orientation */
    $source = normalizerImage("{$this->directory}/turned.jpg");

    expect((new ImageNormalizer)->normalize($source, $this->target, 85, [200, 75], $orientation))->toBe(['reduced', 'turned'])
        ->and(array_slice((array) getimagesize($this->target), 0, 2))->toBe($size);
})->with([
    'upside down' => [3, [200, 150]],
    'upside down and mirrored' => [4, [200, 150]],
    'on its side and mirrored' => [5, [200, 267]],
    'on its side' => [6, [200, 267]],
]);

it('uses a copy that is only reduced when it is smaller than the original', function (): void {
    $source = "{$this->directory}/large.jpg";
    $normalizer = new ImageNormalizer;

    // Save the picture in few bytes, then pad it to the size of its reduced copy
    normalizerImage($source, function (Imagick $image): void {
        $image->setImageCompressionQuality(1);
    });
    $normalizer->normalize($source, $this->target, 85, [360, 270]);
    clearstatcache();
    $size = File::size($this->target);
    File::put($source, str_pad(File::get($source), $size, "\0"));
    clearstatcache();

    expect(File::size($source))->toBe($size)
        ->and($normalizer->normalize($source, $this->target, 85, [360, 270]))->toBe([])
        // A copy that is also turned is used at any size
        ->and($normalizer->normalize($source, $this->target, 85, [360, 270], 3))->toBe(['reduced', 'turned']);
});

it('converts from a profile that differs from sRGB in any one color', function (): void {
    $source = "{$this->directory}/listed.jpg";
    $mixes = normalizerMixes();

    $write = fn (array $colors): string => normalizerImage($source, function (Imagick $image) use ($colors): void {
        /** @var list<list<float>> $colors */
        $image->setImageProfile('icc', normalizerListedProfile('mntrRGB ', 3, 3, $colors));
    }, [8, 8]);

    // Show that the profile counts as sRGB when it lists every color as sRGB has it
    expect((new ImageNormalizer)->normalize($write($mixes), $this->target, 85))->toBe([]);

    foreach ($mixes as $place => $mix) {
        // Move one color toward gray
        $moved = $mixes;
        $moved[$place] = array_map(fn (float $part): float => $part + ($part > 0.6 ? -0.2 : 0.2), $mix);

        expect((new ImageNormalizer)->normalize($write($moved), $this->target, 85))->toBe(['converted'], "color {$place}");
    }
});

it('gives a converted color image the sRGB profile, and a gray one none', function (bool $isGray, string $format): void {
    $source = normalizerImage("{$this->directory}/profile.{$format}", function (Imagick $image) use ($isGray): void {
        $image->newImage(40, 40, $isGray ? 'rgb(128,128,128)' : 'rgb(150,60,60)');

        if ($isGray) {
            $image->setImageType(Imagick::IMGTYPE_GRAYSCALE);
        }

        // Brighter than sRGB, by a curve of its own for the one kind of color or the three
        $curve = "curv\0\0\0\0".pack('Nn', 1, 0x0100)."\0\0";
        $image->setImageProfile('icc', $isGray
            ? normalizerProfile('mntrGRAY', ['wtpt' => normalizerXyz(0.9642, 1.0, 0.8249), 'kTRC' => $curve])
            : normalizerProfile('mntrRGB ', [
                'wtpt' => normalizerXyz(0.9642, 1.0, 0.8249),
                'rXYZ' => normalizerXyz(0.43607, 0.22249, 0.01392),
                'gXYZ' => normalizerXyz(0.38515, 0.71687, 0.09708),
                'bXYZ' => normalizerXyz(0.14307, 0.06061, 0.71410),
                'rTRC' => $curve,
                'gTRC' => $curve,
                'bTRC' => $curve,
            ]));
    });

    expect((new ImageNormalizer)->normalize($source, $this->target, 95))->toBe(['converted']);

    $stored = new Imagick($this->target);
    $color = $stored->getImagePixelColor(20, 20)->getColor();

    // Half of the light is 188 in sRGB
    expect(abs($color['r'] - ($isGray ? 188 : 200)))->toBeLessThanOrEqual(3)
        ->and($stored->getImageProfiles('icc')['icc'] ?? null)
        ->toBe($isGray ? null : File::get(resource_path('color-profiles/srgb.icc')));
})->with(['color' => false, 'gray' => true])->with(['jpg', 'png']);

it('changes a picture without color, whether or not it has a color profile', function (string $format, bool $hasProfile, ?array $cover, int $orientation, array $changes, array $size): void {
    /** @var array{int, int}|null $cover */
    /** @var 1|6 $orientation */
    $source = normalizerImage("{$this->directory}/colorless.{$format}", function (Imagick $image) use ($hasProfile): void {
        $image->setImageType(Imagick::IMGTYPE_GRAYSCALE);

        if ($hasProfile) {
            $image->setImageProfile('icc', File::get(resource_path('color-profiles/srgb.icc')));
        }
    });

    // Show that the file is what the case says
    $original = new Imagick($source);

    expect($original->getImageColorspace())->toBe(Imagick::COLORSPACE_GRAY)
        ->and(isset($original->getImageProfiles('icc')['icc']))->toBe($hasProfile);

    expect((new ImageNormalizer)->normalize($source, $this->target, 85, $cover, $orientation))->toBe($changes);

    $stored = new Imagick($this->target);

    expect([$stored->getImageWidth(), $stored->getImageHeight()])->toBe($size)
        ->and($stored->getImageColorspace())->toBe(Imagick::COLORSPACE_GRAY)
        ->and($stored->getImageProfiles('icc'))->toBe([]);
})->with([
    'a JPEG without one, reduced' => ['jpg', false, [200, 150], 1, ['reduced'], [200, 150]],
    'a JPEG without one, turned' => ['jpg', false, null, 6, ['turned'], [300, 400]],
    'a PNG without one, reduced' => ['png', false, [200, 150], 1, ['reduced'], [200, 150]],
    'a JPEG with one, reduced' => ['jpg', true, [200, 150], 1, ['reduced'], [200, 150]],
]);

it('leaves an image alone when its profile is for another kind of color', function (): void {
    $source = normalizerImage("{$this->directory}/other.jpg", function (Imagick $image): void {
        $image->setImageProfile('icc', File::get(resource_path('color-profiles/press.icc')));
    });

    expect((new ImageNormalizer)->normalize($source, $this->target, 85))->toBe([]);
});

it('reads printing colors by their own profile, or by the standard press without a usable one', function (?string $profile, bool $isGreen): void {
    $source = normalizerImage("{$this->directory}/press.jpg", function (Imagick $image) use ($profile): void {
        $image->newImage(40, 40, 'cyan');
        $image->transformImageColorspace(Imagick::COLORSPACE_CMYK);

        // A press that prints green for every ink
        $green = array_fill(0, 16, [0.0, 0.6, 0.0]);
        $green[0] = [1.0, 1.0, 1.0];

        if ($profile !== null) {
            $image->setImageProfile('icc', $profile === 'green'
                ? normalizerListedProfile('prtrCMYK', 4, 2, $green)
                : File::get(resource_path('color-profiles/srgb.icc')));
        }
    });

    expect((new Imagick($source))->getImageColorspace())->toBe(Imagick::COLORSPACE_CMYK)
        ->and((new ImageNormalizer)->normalize($source, $this->target, 95))->toBe(['converted']);

    $color = (new Imagick($this->target))->getImagePixelColor(20, 20)->getColor();

    expect($color['b'] > $color['g'])->toBe(! $isGreen);
})->with(['its own' => ['green', true], 'one for screens' => ['srgb', false], 'none' => [null, false]]);

it('saves a WebP without loss only when it was saved that way', function (bool $isLossless): void {
    $source = normalizerImage("{$this->directory}/picture.webp", function (Imagick $image) use ($isLossless): void {
        $image->setImageCompressionQuality(80);
        $image->setOption('webp:lossless', $isLossless ? 'true' : 'false');
    });

    expect(str_contains(File::get($source), 'VP8L'))->toBe($isLossless)
        ->and((new ImageNormalizer)->normalize($source, $this->target, 80, null, 3))->toBe(['turned'])
        ->and(str_contains(File::get($this->target), 'VP8L'))->toBe($isLossless);
})->with(['without loss' => true, 'with loss' => false]);

it('leaves a PNG alone only when it states other colors than sRGB by number', function (array $statements, bool $isLeft): void {
    /** @var array<string, string> $statements */
    $source = normalizerPngWith(normalizerImage("{$this->directory}/stated.png"), $statements);

    expect((new ImageNormalizer)->normalize($source, $this->target, 85, [100, 75]))->toBe($isLeft ? [] : ['reduced']);
})->with([
    'none' => [[], false],
    'cICP for a wide range' => [['cICP' => "\x0C\x0D\0\1"], true],
    'cICP for sRGB' => [['cICP' => "\1\x0D\0\1"], false],
    'cICP for sRGB, over a curve' => [['cICP' => "\1\x0D\0\1", 'gAMA' => pack('N', 100000)], false],
    'the curve of sRGB' => [['gAMA' => pack('N', 45455)], false],
    'a curve just near enough below' => [['gAMA' => pack('N', 44455)], false],
    'a curve just too far below' => [['gAMA' => pack('N', 44454)], true],
    'a curve just near enough above' => [['gAMA' => pack('N', 46455)], false],
    'a curve just too far above' => [['gAMA' => pack('N', 46456)], true],
    'a curve under sRGB' => [['sRGB' => "\0", 'gAMA' => pack('N', 100000)], false],
    'a curve under a profile' => [fn (): array => [
        'iCCP' => "sRGB\0\0".gzcompress(File::get(resource_path('color-profiles/srgb.icc'))),
        'gAMA' => pack('N', 100000),
    ], false],
]);

it('looks for the mark of an animated PNG only before the picture', function (string $chunks, bool $isAnimated): void {
    File::put("{$this->directory}/chunks.png", "\x89PNG\r\n\x1A\n".$chunks);

    expect((new ImageNormalizer)->isAnimatedPng("{$this->directory}/chunks.png"))->toBe($isAnimated);
})->with([
    'before it' => [pack('N', 13).'IHDR'.str_repeat("\0", 17).pack('N', 8).'acTL'.str_repeat("\0", 12), true],
    'after an empty chunk' => [pack('N', 0).'tEXt'.str_repeat("\0", 4).pack('N', 8).'acTL'.str_repeat("\0", 12), true],
    'inside it' => [pack('N', 20).'IDAT'.pack('N', 8).'acTL'.str_repeat("\0", 16), false],
]);

it('leaves an AVIF alone only when it states other colors than sRGB by number', function (string $range, string $curve, bool $isLeft): void {
    $source = normalizerImage("{$this->directory}/stated.avif", null, [80, 60]);
    $bytes = File::get($source);

    // Change the statement in place where the encoder writes one, or add one
    $statement = "colrnclx{$range}{$curve}";
    File::put($source, str_contains($bytes, 'colrnclx')
        ? (string) preg_replace('/colrnclx..../s', $statement, $bytes, 1)
        : AvifFiles::withProperty($bytes, pack('N', 19)."{$statement}\0\6\x80"));

    expect(File::get($source))->toContain($statement)
        ->and((new ImageNormalizer)->normalize($source, $this->target, 50, [40, 30]))->toBe($isLeft ? [] : ['reduced']);
})->with([
    'sRGB' => ["\0\1", "\0\x0D", false],
    'not stated' => ["\0\2", "\0\2", false],
    'the curves of video, as 1' => ["\0\1", "\0\1", false],
    'the curves of video, as 6' => ["\0\1", "\0\6", false],
    'a wide range' => ["\0\x0C", "\0\x0D", true],
    'another curve' => ["\0\1", "\0\x10", true],
]);

it('reads an AVIF by its profile when it has one, whatever numbers it also states', function (string $name): void {
    $source = normalizerImage("{$this->directory}/both.avif", function (Imagick $image): void {
        $image->setImageProfile('icc', File::get(resource_path('color-profiles/srgb.icc')));
    }, [80, 60]);
    $bytes = File::get($source);

    expect($bytes)->toContain('colrprof');
    File::put($source, AvifFiles::withProperty(
        str_replace('colrprof', $name, $bytes),
        pack('N', 19)."colrnclx\0\x0C\0\x0D\0\6\x80"
    ));

    expect((new ImageNormalizer)->normalize($source, $this->target, 50, [40, 30]))->toBe(['reduced']);
})->with(['colrprof', 'colrrICC']);
