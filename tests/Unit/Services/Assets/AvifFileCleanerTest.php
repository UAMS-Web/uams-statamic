<?php

declare(strict_types=1);

// cspell:ignore Cddd Cdddkept Etileprivate Fmdat GRIDDAT GRIDDATA PREVIEWPRIVAT avifmif ftypavif mmavifmm pictureextra a1lx a1op amve auxC auxl avis cclv cdsc clap clli colr dimg ftyp grpl hdlr idat iden iinf iloc imir infe iovl ipco ipma iprp iref irot ispe junk lsel mdat mdcv mif1 mime moov ndwt pasp pict pitm pixi prem reve sato thmb tmap udes

use App\Services\Assets\AvifFileCleaner;
use Tests\Support\TestLimits;
use Tests\Support\TestWarnings;

covers(AvifFileCleaner::class);

/**
 * Tests that build an AVIF from its boxes and compare the result byte for byte. The pictures in
 * them are stand-ins, since the cleaner never decodes one. `ImageFileCleanerTest` tests it on
 * files that programs can open.
 *
 * They start no app, which would take far longer than the tests themselves. The tests of the tests
 * run them hundreds of times, and must end within the time GitHub allows.
 *
 * @command  php artisan test --compact tests/Unit/Services/Assets/AvifFileCleanerTest.php
 */
beforeEach(function (): void {
    TestLimits::apply();
    TestWarnings::refuse();
});

afterEach(function (): void {
    TestWarnings::restore();
    TestLimits::restore();
});

/**
 * Build a box.
 */
function avifBox(string $type, string ...$contents): string
{
    return pack('N', strlen(implode('', $contents)) + 8).$type.implode('', $contents);
}

/**
 * Clean a file, and return the result in readable form.
 */
function avifResult(string $bytes, ?string $xmp = null): string
{
    $result = '';

    foreach ((new AvifFileCleaner)->parts($bytes, $xmp) as $part) {
        $result .= is_string($part) ? $part : substr($bytes, ...$part);
    }

    return bin2hex($result);
}

/**
 * Build the entry of an item, in the version most files use.
 */
function avifItem(int $id, string $type, string $name = ''): string
{
    return avifBox('infe', "\2\0\0\0", pack('nn', $id, 0), $type, "{$name}\0");
}

/**
 * The first box, which says that the file is an AVIF.
 */
function avifStart(): string
{
    return avifBox('ftyp', "avif\0\0\0\0avifmif1");
}

/**
 * The box a clean file has in place of the one that names the program.
 */
function avifHandler(): string
{
    return avifBox('hdlr', str_repeat("\0", 8), 'pict', str_repeat("\0", 13));
}

/**
 * Build a clean file from the boxes in its list and its data, whose places the list must name.
 *
 * @param  Closure(int): list<string>  $boxes  Gives the boxes in the list, from where the data starts.
 */
function avifClean(Closure $boxes, string $data): string
{
    $build = fn (int $at): string => avifStart().avifBox('meta', "\0\0\0\0", ...$boxes($at));

    return bin2hex($build(strlen($build(0)) + 8).avifBox('mdat', $data));
}

/**
 * Build a file with one item, with a part changed or left out.
 *
 * @param  array<string, string>  $changes  The new contents of a box in the list, by its type.
 * @param  string  $picture  What the item holds, at the end of the file.
 */
function avifSimple(array $changes = [], string $picture = 'picture'): string
{
    $build = function (int $at) use ($changes, $picture): string {
        $boxes = array_filter([
            'pitm' => "\0\0\0\0\0\1",
            'iinf' => "\0\0\0\0\0\1".avifItem(1, 'av01'),
            'iloc' => "\0\0\0\0\x44\0\0\1".pack('nnnNN', 1, 0, 1, $at, strlen($picture)),
            ...$changes,
        ], fn (string $contents): bool => $contents !== 'none');

        return avifStart()
            .avifBox('meta', "\0\0\0\0", ...array_map(avifBox(...), array_keys($boxes), $boxes))
            .avifBox('mdat', $picture);
    };

    return $build(strlen($build(0)) - strlen($picture));
}

it('keeps the picture of an AVIF, and drops its previews, details and unknown items', function (): void {
    // The data comes first, so its places are known
    $data = 'AAbbCdddPREVIEWPRIVATEtileprivate';
    $at = strlen(avifStart()) + 8;

    // Each entry states a number, how its place is counted, and its parts from a shared start
    $location = function (int $id, int $method, int $base, array $parts): string {
        /** @var list<array{int, int}> $parts */
        $entry = pack('nnnNn', $id, 0x20 | $method, 0, $base, count($parts));

        foreach ($parts as [$offset, $length]) {
            $entry .= "\7\7".pack('NJ', $offset, $length);
        }

        return $entry;
    };

    $given = avifStart().avifBox('mdat', $data).avifBox('free', 'private').avifBox(
        'meta',
        "\0\0\0\0",
        avifBox('hdlr', str_repeat("\0", 8), 'pict', str_repeat("\0", 12), "A private program\0"),
        avifBox('pitm', "\0\0\0\0\0\1"),
        // A second one is not read
        avifBox('pitm', "\0\0\0\0\0\2"),
        avifBox(
            'iinf',
            "\0\0\0\0\0\x0A",
            avifItem(5, 'Exif'),
            avifItem(1, 'grid', 'A private name'),
            avifItem(2, 'av01'),
            avifItem(3, 'av01'),
            avifItem(4, 'av01'),
            avifItem(6, 'mime', "application/rdf+xml\0"),
            avifItem(7, 'grid'),
            avifItem(8, 'av01'),
            avifItem(10, 'abcd')
        ),
        avifBox(
            'iref',
            "\0\0\0\0",
            avifBox('dimg', pack('n4', 1, 2, 2, 3)),
            avifBox('thmb', pack('n3', 4, 1, 1)),
            avifBox('cdsc', pack('n3', 5, 1, 1)),
            // A preview made of three tiles: one the picture uses too, and one the list lacks
            avifBox('thmb', pack('n3', 7, 1, 1)),
            avifBox('dimg', pack('n5', 7, 3, 8, 3, 12)),
            avifBox('prem', pack('n3', 2, 1, 5)),
            avifBox('auxl', pack('n4', 2, 2, 5, 1))
        ),
        avifBox(
            'iprp',
            avifBox('junk', 'private'),
            avifBox('ipco', avifBox('udes', 'private'), avifBox('ispe', 'the size'), avifBox('uuid', 'private'), avifBox('pixi', 'the depth')),
            avifBox('ipma', "\0\0\0\0", pack('N', 4), "\0\5\1\1", "\0\1\2\x82\4", "\0\4\1\2", "\0\2\0")
        ),
        avifBox('idat', 'xxGRIDDATA'),
        avifBox('uuid', 'private'),
        avifBox('grpl', 'the groups'),
        avifBox(
            'iloc',
            "\1\0\0\0\x48\x42",
            pack('n', 8),
            $location(5, 0, $at, [[15, 7]]),
            $location(99, 0, $at, [[26, 7]]),
            $location(1, 1, 2, [[0, 4], [4, 4]]),
            $location(4, 0, $at, [[8, 7]]),
            $location(2, 0, $at + 2, [[0, 2], [2, 1]]),
            $location(8, 0, $at, [[22, 4]]),
            $location(3, 0, $at, [[5, 3]]),
            $location(10, 0, $at, [[26, 7]]),
        )
    );

    $references = [
        avifBox('dimg', pack('NnNN', 1, 2, 2, 3)),
        avifBox('auxl', pack('NnN', 2, 1, 1)),
    ];
    $clean = fn (string $item, string $location, string $reference, int $count): Closure => fn (int $at): array => [
        avifHandler(),
        avifBox('pitm', "\0\0\0\0\0\1"),
        avifBox('iinf', "\1\0\0\0", pack('N', $count), avifItem(1, 'grid'), avifItem(2, 'av01'), avifItem(3, 'av01'), $item),
        avifBox(
            'iprp',
            avifBox('ipco', avifBox('free'), avifBox('ispe', 'the size'), avifBox('free'), avifBox('pixi', 'the depth')),
            avifBox('ipma', "\0\0\0\0", pack('N', 2), "\0\1\2\x82\4", "\0\2\0")
        ),
        avifBox('grpl', 'the groups'),
        avifBox(
            'iloc',
            "\2\0\0\0\x44\0",
            pack('N', $count),
            pack('NnnnNN', 1, 0, 0, 1, $at, 8),
            pack('NnnnNN', 2, 0, 0, 1, $at + 8, 3),
            pack('NnnnNN', 3, 0, 0, 1, $at + 11, 3),
            $location === '' ? '' : pack('NnnnNN', 4, 0, 0, 1, $at + 14, strlen($location))
        ),
        avifBox('iref', "\1\0\0\0", ...$references, ...($reference === '' ? [] : [$reference])),
    ];

    expect(avifResult($given))->toBe(avifClean($clean('', '', '', 3), 'GRIDDATAbbCddd'))
        ->and(avifResult($given, 'kept'))->toBe(avifClean($clean(
            avifBox('infe', "\3\0\0\0", pack('Nn', 4, 0), "mime\0application/rdf+xml\0"),
            'kept',
            avifBox('cdsc', pack('NnN', 4, 1, 1)),
            4
        ), 'GRIDDATAbbCdddkept'));
});

it('reads the longer numbers of later versions', function (): void {
    $item = fn (int $id, string $type): string => avifBox('infe', "\3\0\0\0", pack('Nn', $id, 0), $type, "\0");
    // An offset of eight bytes, a length of none, and a start of four make an empty part
    expect(fn (): string => avifResult(avifStart().avifBox(
        'meta',
        "\0\0\0\0",
        avifBox('pitm', "\1\0\0\0", pack('N', 70000)),
        avifBox('iinf', "\1\0\0\0", pack('N', 1), $item(70000, 'av01')),
        avifBox('iloc', "\2\0\0\0\x80\x40", pack('N', 1), pack('NnnNn', 70000, 0, 0, 1, 1), pack('J', 9))
    )))->toThrow(RuntimeException::class, 'The AVIF is damaged.');

    $build = fn (int $at): string => avifStart().avifBox(
        'meta',
        "\0\0\0\0",
        avifBox('pitm', "\1\0\0\0", pack('N', 70000)),
        avifBox('iinf', "\1\0\0\0", pack('N', 3), $item(70000, 'av01'), $item(70001, 'av01'), $item(70002, 'Exif')),
        avifBox('iref', "\1\0\0\0", avifBox('auxl', pack('NnNN', 70001, 2, 70002, 70000))),
        avifBox('iprp', avifBox('ipco', avifBox('av1C', 'settings')), avifBox(
            'ipma',
            "\1\0\0\3",
            pack('N', 2),
            pack('NCn', 70002, 1, 1),
            pack('NCnn', 70000, 2, 1, 0x8001)
        )),
        avifBox(
            'iloc',
            "\2\0\0\0\x84\0",
            pack('N', 2),
            pack('NnnnJN', 70000, 0, 0, 1, $at, 7),
            pack('NnnnJN', 70001, 0, 0, 1, $at + 7, 5)
        )
    ).avifBox('mdat', 'pictureextra');

    expect(avifResult($build(strlen($build(0)) - 12)))->toBe(avifClean(fn (int $at): array => [
        avifBox('pitm', "\1\0\0\0", pack('N', 70000)),
        avifBox('iinf', "\1\0\0\0", pack('N', 2), $item(70000, 'av01'), $item(70001, 'av01')),
        avifBox('iprp', avifBox('ipco', avifBox('av1C', 'settings')), avifBox(
            'ipma',
            "\1\0\0\3",
            pack('N', 1),
            pack('NCnn', 70000, 2, 1, 0x8001)
        )),
        avifBox(
            'iloc',
            "\2\0\0\0\x44\0",
            pack('N', 2),
            pack('NnnnNN', 70000, 0, 0, 1, $at, 7),
            pack('NnnnNN', 70001, 0, 0, 1, $at + 7, 5)
        ),
        avifBox('iref', "\1\0\0\0", avifBox('auxl', pack('NnN', 70001, 1, 70000))),
    ], 'pictureextra'));
});

/**
 * The list of a clean file with one item.
 *
 * @return Closure(int): list<string>
 */
function avifSimpleList(int $length, string $type = 'av01'): Closure
{
    return fn (int $at): array => [
        avifBox('pitm', "\0\0\0\0\0\1"),
        avifBox('iinf', "\1\0\0\0", pack('N', 1), avifItem(1, $type)),
        avifBox('iloc', "\2\0\0\0\x44\0", pack('N', 1), pack('NnnnNN', 1, 0, 0, 1, $at, $length)),
    ];
}

it('keeps every kind of picture item', function (string $type): void {
    expect(avifResult(avifSimple(['iinf' => "\0\0\0\0\0\1".avifItem(1, $type)])))
        ->toBe(avifClean(avifSimpleList(7, $type), 'picture'));
})->with(['av01', 'grid', 'iovl', 'iden', 'tmap', 'sato']);

it('keeps a main picture that says it is a small copy of another', function (): void {
    expect(avifResult(avifSimple(['iref' => "\0\0\0\0".avifBox('thmb', pack('n3', 1, 1, 2))])))
        ->toBe(avifClean(fn (int $at): array => [
            ...avifSimpleList(7)($at),
            avifBox('iref', "\1\0\0\0", avifBox('thmb', pack('NnN', 1, 1, 2))),
        ], 'picture'));
});

it('keeps every property that says how a picture looks', function (): void {
    $properties = avifBox('ipco', ...array_map(fn (string $name): string => avifBox($name, "about {$name}"), [
        'ispe', 'pasp', 'colr', 'pixi', 'clap', 'irot', 'imir', 'auxC', 'av1C', 'a1op', 'a1lx', 'lsel',
        'clli', 'mdcv', 'cclv', 'amve', 'reve', 'ndwt',
    ]));

    expect(avifResult(avifSimple(['iprp' => $properties])))->toContain(bin2hex(avifBox('iprp', $properties)));
});

it('ignores the size of a number that the first version of the list does not have', function (): void {
    $bytes = avifSimple();

    // The last four bits, which later versions use
    expect(avifResult(str_replace("iloc\0\0\0\0\x44\0", "iloc\0\0\0\0\x44\4", $bytes)))->toBe(avifResult($bytes))
        ->and(avifResult($bytes))->toBe(avifClean(avifSimpleList(7), 'picture'));
});

it('reads the version of a list, and not the settings after it', function (): void {
    // Every list here is of the first version, whose numbers are short, and has all settings on
    $given = avifSimple([
        'pitm' => "\0\xFF\xFF\xFF\0\1",
        'iinf' => "\0\xFF\xFF\xFF\0\1".avifItem(1, 'av01'),
        'iref' => "\0\xFF\xFF\xFF".avifBox('thmb', pack('n3', 1, 1, 2)),
        'iprp' => avifBox('ipco', avifBox('ispe', 'size')).avifBox('ipma', "\0\xFF\xFF\xFE", pack('Nn', 1, 1), "\1\1"),
    ]);

    expect(avifResult($given))->toBe(avifClean(fn (int $at): array => [
        avifBox('pitm', "\0\xFF\xFF\xFF\0\1"),
        ...array_slice(avifSimpleList(7)($at), 1),
        avifBox('iprp', avifBox('ipco', avifBox('ispe', 'size')), avifBox('ipma', "\0\xFF\xFF\xFE", pack('Nn', 1, 1), "\1\1")),
        avifBox('iref', "\1\0\0\0", avifBox('thmb', pack('NnN', 1, 1, 2))),
    ], 'picture'));
});

it('reads the data of a list of the first version from the file', function (): void {
    // Only later versions can say that the data is in the list's own box
    expect(avifResult(avifSimple(['idat' => 'another'])))->toBe(avifClean(avifSimpleList(7), 'picture'));
});

it('reads places whose numbers have an odd length', function (): void {
    // A place in four bytes, and a length, a base and a number to skip in one each
    $with = fn (int $at): string => avifSimple([
        'iloc' => "\1\0\0\0\x41\x11\0\1".pack('nnnCnCNC', 1, 0, 0, 5, 1, 9, $at - 5, 7),
    ]);

    expect(avifResult($with(strlen($with(1)) - 7)))->toBe(avifClean(avifSimpleList(7), 'picture'));
});

it('reads a box whose length is stored another way', function (): void {
    $bytes = avifSimple();
    $start = strlen(avifStart());

    // Zero means that the last box runs to the end
    expect(avifResult(str_replace("\0\0\0\x0Fmdat", "\0\0\0\0mdat", $bytes)))->toBe(avifResult($bytes));

    // One means that a longer number follows the type, here in a box before the others
    $wide = "\0\0\0\1free".pack('J', 16);
    $build = fn (int $at): string => substr(avifSimple(['iloc' => "\0\0\0\0\x44\0\0\1".pack('nnnNN', 1, 0, 1, $at, 7)]), 0, $start)
        .$wide.substr(avifSimple(['iloc' => "\0\0\0\0\x44\0\0\1".pack('nnnNN', 1, 0, 1, $at, 7)]), $start);

    expect(avifResult($build(strlen($bytes) + 16 - 7)))->toBe(avifResult($bytes));
});

it('accepts data up to the end of the file and no further', function (): void {
    $size = strlen(avifSimple());
    $with = fn (string $parts, int $count): string => avifSimple(['iloc' => "\0\0\0\0\x44\0\0\1".pack('nnn', 1, 0, $count).$parts]);

    expect(avifResult($with(pack('NN', 0, $size), 1)))->toBe(avifClean(avifSimpleList($size), $with(pack('NN', 0, $size), 1)))
        ->and(avifResult($with(pack('NN', $size - 1, 1), 1)))->toBe(avifClean(avifSimpleList(1), 'e'))
        ->and(fn (): string => avifResult($with(pack('NN', 0, $size + 1), 1)))->toThrow(RuntimeException::class, 'The AVIF is damaged.')
        ->and(fn (): string => avifResult($with(pack('NN', 1, $size), 1)))->toThrow(RuntimeException::class, 'The AVIF is damaged.');

    // Two parts make the file eight bytes longer
    expect(fn (): string => avifResult($with(pack('N4', 0, $size + 8, 0, 1), 2)))->toThrow(RuntimeException::class, 'The AVIF is damaged.');
});

it('refuses a file it cannot clean', function (Closure $bytes, string $message): void {
    expect(fn (): string => avifResult(mustBeString($bytes(), 'the file')))->toThrow(RuntimeException::class, $message);
})->with([
    'an animation' => [fn (): string => avifSimple().avifBox('moov', 'frames'), 'An animated AVIF cannot be cleaned.'],
    'no list' => [fn (): string => avifStart(), 'The AVIF is damaged.'],
    'no items' => [fn (): string => avifSimple(['iinf' => 'none']), 'The AVIF breaks off.'],
    'no main picture named' => [fn (): string => avifSimple(['pitm' => 'none']), 'The AVIF breaks off.'],
    'no places' => [fn (): string => avifSimple(['iloc' => 'none']), 'The AVIF breaks off.'],
    'a main picture that is missing' => [fn (): string => avifSimple(['pitm' => "\0\0\0\0\0\2"]), 'The AVIF stores its picture in an unknown way.'],
    'a main picture of an unknown kind' => [
        fn (): string => avifSimple(['iinf' => "\0\0\0\0\0\1".avifItem(1, 'hvc1')]),
        'The AVIF stores its picture in an unknown way.',
    ],
    'an old kind of entry' => [
        fn (): string => avifSimple(['iinf' => "\0\0\0\0\0\1".avifBox('infe', "\1\0\0\0\0\1\0\0av01\0\0\0")]),
        'The AVIF lists its items in an unknown way.',
    ],
    'data inside another item' => [
        fn (): string => avifSimple(['iloc' => "\1\0\0\0\x44\0\0\1".pack('nnnnNN', 1, 2, 0, 1, 0, 7)]),
        'The AVIF stores its items in an unknown way.',
    ],
    'data kept in the list that runs past the end of the file' => [
        fn (): string => avifSimple(['idat' => 'data', 'iloc' => "\1\0\0\0\x44\0\0\1".pack('nnnnNN', 1, 1, 0, 1, 100, 7)]),
        'The AVIF is damaged.',
    ],
    'data at a place no file reaches' => [
        fn (): string => avifSimple(['iloc' => "\0\0\0\0\x84\0\0\1".pack('nnn', 1, 0, 1).str_repeat("\xFF", 8).pack('N', 7)]),
        'The AVIF is damaged.',
    ],
    'data in another file' => [
        fn (): string => avifSimple(['iloc' => "\0\0\0\0\x44\0\0\1".pack('nnnNN', 1, 1, 1, 0, 7)]),
        'The AVIF stores its items in an unknown way.',
    ],
    'a box shorter than its own start' => [fn (): string => avifSimple()."\0\0\0\7free", 'The AVIF is damaged.'],
    'a long box shorter than its own start' => [fn (): string => avifSimple()."\0\0\0\1free".pack('J', 15), 'The AVIF is damaged.'],
    'a box longer than any file' => [fn (): string => avifSimple()."\0\0\0\1free".str_repeat("\xFF", 8), 'The AVIF is damaged.'],
    'a box that runs past the end' => [fn (): string => avifSimple()."\0\0\0\x09free", 'The AVIF is damaged.'],
]);

it('tells an AVIF by the names in its first box', function (string $bytes, bool $isAvif): void {
    expect((new AvifFileCleaner)->recognizes($bytes))->toBe($isAvif);
})->with([
    'its first name' => [avifBox('ftyp', "avif\0\0\0\0"), true],
    'an animation' => [avifBox('ftyp', "avis\0\0\0\0"), true],
    'a later name' => [avifBox('ftyp', "mif1\0\0\0\0mif1avif"), true],
    'the last name it reads' => [avifBox('ftyp', "mif1\0\0\0\0", str_repeat('mif1', 59), 'avif'), true],
    'a name after that' => [avifBox('ftyp', "mif1\0\0\0\0", str_repeat('mif1', 60), 'avif'), false],
    'parts of two names' => [avifBox('ftyp', "mif1\0\0\0\0mmavifmm"), false],
    'a name after the box' => [avifBox('ftyp', "mif1\0\0\0\0").'avif', false],
    'a box too short for a name' => ["\0\0\0\4ftypavif", false],
    'another first box' => [avifBox('free', "avif\0\0\0\0"), false],
    'too little to tell' => ['abc', false],
]);
