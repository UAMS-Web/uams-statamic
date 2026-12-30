<?php

declare(strict_types=1);

// cspell:ignore BXMP ftyp IEND iinf iloc infe idat iTXt zTXt gzuncompress ISOBMFF

namespace App\Services\Assets;

use Generator;
use RuntimeException;
use Throwable;

/**
 * The XMP, IPTC and EXIF blocks embedded in an image file, as they are stored.
 *
 * It reads the file's own structure, because nothing already installed covers the formats:
 * getID3, called through Statamic, cannot open a JPEG on a disk, and ImageMagick returns no
 * profiles from a PNG or WebP header.
 *
 * | Format | XMP | IPTC | EXIF |
 * | --- | --- | --- | --- |
 * | JPEG | yes | yes | yes |
 * | PNG | yes | yes | yes |
 * | WebP, AVIF | yes | cannot hold it | yes |
 * | GIF | yes | not read | cannot hold it |
 *
 * A JPEG can continue its XMP in further segments, which writers use for editing history and
 * other large values. Those segments are not read.
 */
final readonly class EmbeddedMetadataBlocks
{
    /**
     * The largest block that is read, in bytes. A larger one is treated as absent.
     */
    private const int MAX_BLOCK_BYTES = 8 * 1024 * 1024;

    /**
     * How much of a GIF is searched for its packet, in bytes.
     */
    private const int MAX_GIF_BYTES = 32 * 1024 * 1024;

    /**
     * The marker before an EXIF block in a JPEG, and by mistake in some other files.
     */
    private const string EXIF_HEADER = "Exif\0\0";

    /**
     * The marker before an XMP packet in a JPEG.
     */
    private const string XMP_HEADER = "http://ns.adobe.com/xap/1.0/\0";

    /**
     * The marker before Photoshop's resources, which hold the IPTC block.
     */
    private const string PHOTOSHOP_HEADER = "Photoshop 3.0\0";

    /**
     * Create the set of blocks.
     *
     * @param  string|null  $xmp  The XMP packet.
     * @param  string|null  $iptc  The IPTC data sets, without the Photoshop wrapper.
     * @param  string|null  $exif  The EXIF data, from its TIFF header on.
     */
    public function __construct(
        public ?string $xmp = null,
        public ?string $iptc = null,
        public ?string $exif = null
    ) {}

    /**
     * Read the blocks from a file, whatever its name says it is.
     *
     * @param  resource  $file  The file, open and able to go back and forth.
     * @return self Blocks that are absent or unreadable are null. It never throws.
     */
    public static function fromStream($file): self
    {
        /** @var array{xmp?: string, iptc?: string, exif?: string} $blocks */
        $blocks = [];

        try {
            rewind($file);
            $start = self::read($file, 12);

            // Tell the format from the first bytes, and collect as far as the file is sound
            if (str_starts_with($start, "\xFF\xD8")) {
                self::readJpeg($file, $blocks);
            } elseif (str_starts_with($start, "\x89PNG\r\n\x1A\n")) {
                self::readPng($file, $blocks);
            } elseif (str_starts_with($start, 'RIFF') && substr($start, 8) === 'WEBP') {
                self::readWebp($file, $blocks);
            } elseif (str_starts_with($start, 'GIF8')) {
                self::readGif($file, $blocks);
            } elseif (substr($start, 4, 4) === 'ftyp') {
                self::readAvif($file, $blocks);
            }
        } catch (Throwable) {
            // Keep what was read before the damage
        }

        return new self(
            self::presentOrNull($blocks['xmp'] ?? ''),
            self::presentOrNull($blocks['iptc'] ?? ''),
            self::presentOrNull(self::withoutExifHeader($blocks['exif'] ?? ''))
        );
    }

    /**
     * Collect the blocks from a JPEG's segments, up to the image data.
     *
     * @param  resource  $file  The open file.
     * @param  array{xmp?: string, iptc?: string, exif?: string}  $blocks  The blocks found so far.
     */
    private static function readJpeg($file, array &$blocks): void
    {
        fseek($file, 2);
        $photoshop = '';

        try {
            while (self::read($file, 1) === "\xFF") {
                // Any number of fill bytes may come before the marker
                do {
                    $marker = self::read($file, 1);
                } while ($marker === "\xFF");

                // The image data starts here, or the file ends
                if ($marker === "\xDA" || $marker === "\xD9") {
                    break;
                }

                $length = self::integer(self::read($file, 2)) - 2;

                // Only two segments hold what is wanted
                if ($marker !== "\xE1" && $marker !== "\xED") {
                    fseek($file, $length, SEEK_CUR);

                    continue;
                }

                $data = self::read($file, $length);

                // Sort the segment by the header it opens with
                if (str_starts_with($data, self::EXIF_HEADER)) {
                    $blocks['exif'] ??= $data;
                } elseif (str_starts_with($data, self::XMP_HEADER)) {
                    $blocks['xmp'] ??= substr($data, \strlen(self::XMP_HEADER));
                } elseif (str_starts_with($data, self::PHOTOSHOP_HEADER)) {
                    // Photoshop's resources can run over several segments
                    $photoshop .= substr($data, \strlen(self::PHOTOSHOP_HEADER));
                }
            }
        } finally {
            // Use the resources collected, even from a file that breaks off
            $blocks['iptc'] = self::iptcFromPhotoshop($photoshop);
        }
    }

    /**
     * Collect the blocks from a PNG's chunks, which can follow the image data.
     *
     * @param  resource  $file  The open file.
     * @param  array{xmp?: string, iptc?: string, exif?: string}  $blocks  The blocks found so far.
     */
    private static function readPng($file, array &$blocks): void
    {
        fseek($file, 8);

        while (true) {
            $length = self::integer(self::read($file, 4));
            $name = self::read($file, 4);

            // Nothing follows the last chunk
            if ($name === 'IEND') {
                return;
            }

            // Step over the chunk and its checksum when it cannot hold a block. Every name is a word,
            // which no other text loosely equals.
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: TrueToFalse
            if (! \in_array($name, ['iTXt', 'tEXt', 'zTXt', 'eXIf'], true) || $length > self::MAX_BLOCK_BYTES) {
                fseek($file, $length + 4, SEEK_CUR);

                continue;
            }

            $data = self::read($file, $length);
            fseek($file, 4, SEEK_CUR);

            // The EXIF chunk is the block itself
            if ($name === 'eXIf') {
                $blocks['exif'] = $data;

                continue;
            }

            [$keyword, $text] = self::pngText($name, $data);

            // The other blocks are text chunks known by their keyword
            match ($keyword) {
                'XML:com.adobe.xmp' => $blocks['xmp'] = $text,
                'Raw profile type xmp' => $blocks['xmp'] ??= self::pngRawProfile($text),
                'Raw profile type exif', 'Raw profile type APP1' => self::addPngApp1($text, $blocks),
                'Raw profile type iptc', 'Raw profile type 8bim' => $blocks['iptc'] ??= self::iptcFromPhotoshop(self::pngRawProfile($text)),
                default => null,
            };
        }
    }

    /**
     * Collect the blocks from a WebP's chunks.
     *
     * @param  resource  $file  The open file.
     * @param  array{xmp?: string, iptc?: string, exif?: string}  $blocks  The blocks found so far.
     */
    private static function readWebp($file, array &$blocks): void
    {
        // Go on after the twelve bytes already read, until the file ends, since both chunks follow the image data
        for (; ;) {
            $key = ['XMP ' => 'xmp', 'EXIF' => 'exif'][self::read($file, 4)] ?? null;
            $length = self::littleEndian(self::read($file, 4));

            // Read the chunk, or step over it
            if ($key !== null && $length <= self::MAX_BLOCK_BYTES) {
                $blocks[$key] ??= self::read($file, $length);
            } else {
                fseek($file, $length, SEEK_CUR);
            }

            // A chunk of odd length is padded
            fseek($file, $length % 2, SEEK_CUR);
        }
    }

    /**
     * Collect the XMP packet from a GIF, which holds it as plain text.
     *
     * @param  resource  $file  The open file.
     * @param  array{xmp?: string, iptc?: string, exif?: string}  $blocks  The blocks found so far.
     */
    private static function readGif($file, array &$blocks): void
    {
        rewind($file);

        // Take the text between the block's header and the bytes that close it
        $pattern = '/\x21\xFF\x0BXMP DataXMP(.*?)\x01\xFF\xFE\xFD/s';

        // Leave out a packet that is absent or cut short
        if (preg_match($pattern, self::readUpTo($file, self::MAX_GIF_BYTES), $matches) === 1) {
            $blocks['xmp'] = $matches[1];
        }
    }

    /**
     * Collect the blocks from an AVIF, which stores them as items listed in its `meta` box.
     *
     * @param  resource  $file  The open file.
     * @param  array{xmp?: string, iptc?: string, exif?: string}  $blocks  The blocks found so far.
     */
    private static function readAvif($file, array &$blocks): void
    {
        $meta = self::avifMetaBox($file);

        // The box opens with a version and flags, then holds further boxes
        $boxes = iterator_to_array(self::boxes(substr($meta, 4)));
        $locations = self::avifItemLocations(self::box($boxes, 'iloc'));

        foreach (self::avifItems(self::box($boxes, 'iinf')) as $id => $key) {
            if (! isset($locations[$id])) {
                continue;
            }

            [$inMetaBox, $extents] = $locations[$id];
            $data = '';

            // Put the item together from its parts
            foreach ($extents as [$offset, $length]) {
                // Stop at an item too large to be a block
                if ($length > self::MAX_BLOCK_BYTES - \strlen($data)) {
                    continue 2;
                }

                // An item is either beside its description or elsewhere in the file
                if ($inMetaBox) {
                    $data .= substr(self::box($boxes, 'idat'), $offset, $length);
                } else {
                    fseek($file, $offset);
                    $data .= self::read($file, $length);
                }
            }

            // An EXIF item starts with the distance to its TIFF header
            $blocks[$key] ??= $key === 'exif'
                ? substr($data, 4 + self::integer(substr($data, 0, 4)))
                : $data;
        }
    }

    /**
     * Find an AVIF file's `meta` box among its outermost boxes.
     *
     * @param  resource  $file  The open file.
     * @return string The contents of the box.
     *
     * @throws RuntimeException When there is no such box, or it is too large.
     */
    private static function avifMetaBox($file): string
    {
        rewind($file);

        while (true) {
            $length = self::integer(self::read($file, 4));
            $type = self::read($file, 4);
            $headerLength = 8;

            // A length of 1 means the real length follows as eight bytes
            if ($length === 1) {
                $length = self::integer(self::read($file, 8));
                $headerLength = 16;
            }

            $length -= $headerLength;

            // Stop at a box that runs to the end of the file, or at a damaged one
            if ($length < 0) {
                throw new RuntimeException('A box is shorter than its header.');
            }

            if ($type !== 'meta') {
                fseek($file, $length, SEEK_CUR);

                continue;
            }

            if ($length > self::MAX_BLOCK_BYTES) {
                throw new RuntimeException('The box is too large.');
            }

            return self::read($file, $length);
        }
    }

    /**
     * Split a run of boxes, one at a time.
     *
     * @param  string  $data  One box after another.
     * @return Generator<string, string> Each box's contents, by its type.
     *
     * @throws RuntimeException When a box is damaged.
     */
    private static function boxes(string $data): Generator
    {
        for ($at = 0; $at < \strlen($data); $at += $length) {
            $length = self::integer(substr($data, $at, 4));

            if ($length < 8) {
                throw new RuntimeException('A box is shorter than its header.');
            }

            yield substr($data, $at + 4, 4) => substr($data, $at + 8, $length - 8);
        }
    }

    /**
     * Get the contents of a box that has to be there.
     *
     * @param  array<string, string>  $boxes  Contents by type.
     * @param  string  $type  The box's type.
     *
     * @throws RuntimeException When there is no such box.
     */
    private static function box(array $boxes, string $type): string
    {
        return $boxes[$type] ?? throw new RuntimeException("There is no {$type} box.");
    }

    /**
     * Pick the EXIF and XMP items out of an AVIF's item list.
     *
     * @param  string  $data  The contents of the `iinf` box.
     * @return array<int, 'exif'|'xmp'> The block each item holds, by item number.
     */
    private static function avifItems(string $data): array
    {
        $items = [];

        // Skip the version, the flags and a count that is two bytes long in version 0
        $entries = substr($data, ord($data[0] ?? "\0") === 0 ? 6 : 8);

        foreach (self::boxes($entries) as $entry) {
            // The item number is four bytes long from version 3 on, and two protection bytes follow
            $idLength = ord($entry[0] ?? "\0") >= 3 ? 4 : 2;
            $id = self::integer(substr($entry, 4, $idLength));
            $type = substr($entry, 6 + $idLength, 4);

            // An XMP item is one of the type `mime`, told apart by the content type
            if ($type === 'Exif') {
                $items[$id] = 'exif';
            } elseif ($type === 'mime' && str_contains($entry, "\0application/rdf+xml\0")) {
                $items[$id] = 'xmp';
            }
        }

        return $items;
    }

    /**
     * Read where each of an AVIF's items is stored.
     *
     * @param  string  $data  The contents of the `iloc` box.
     * @return array<int, array{bool, list<array{int, int}>}> By item number: whether it is in the
     *                                                        `meta` box, and each part's offset and length.
     */
    private static function avifItemLocations(string $data): array
    {
        $at = 4;

        // Take the next number of the given length
        $next = function (int $bytes) use ($data, &$at): int {
            $value = substr($data, $at, $bytes);
            $at += $bytes;

            // Stop when the list ends before its numbers do
            if (\strlen($value) !== $bytes) {
                throw new RuntimeException('The list of locations ends too early.');
            }

            return self::integer($value);
        };

        $version = ord($data[0] ?? "\0");

        // Four sizes come first, in half a byte each
        $sizes = $next(2);
        $offsetSize = $sizes >> 12;
        $lengthSize = $sizes >> 8 & 15;
        $baseOffsetSize = $sizes >> 4 & 15;
        $indexSize = $version === 0 ? 0 : $sizes & 15;

        // Without lengths, the parts take up no space, so a small list could hold any number of them.
        // Only the memory they take tells the two apart.
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: DecrementInteger
        if ($lengthSize === 0) {
            throw new RuntimeException('The items have no length.');
        }

        $locations = [];

        for ($count = $next($version < 2 ? 2 : 4); $count > 0; $count--) {
            $id = $next($version < 2 ? 2 : 4);
            $inMetaBox = $version > 0 && ($next(2) & 15) === 1;

            // Step over the number of the file the item is in, which is always this one
            $at += 2;
            $base = $next($baseOffsetSize);
            $extents = [];

            for ($parts = $next(2); $parts > 0; $parts--) {
                $at += $indexSize;
                $extents[] = [$base + $next($offsetSize), $next($lengthSize)];
            }

            $locations[$id] = [$inMetaBox, $extents];
        }

        return $locations;
    }

    /**
     * Take the IPTC block out of Photoshop's list of resources.
     *
     * @param  string  $data  The resources, with or without their header, or the block itself.
     * @return string The block, or an empty string.
     */
    private static function iptcFromPhotoshop(string $data): string
    {
        // Drop the header, which some files repeat
        if (str_starts_with($data, self::PHOTOSHOP_HEADER)) {
            $data = substr($data, \strlen(self::PHOTOSHOP_HEADER));
        }

        // Some writers store the block with no list around it
        if (str_starts_with($data, "\x1C")) {
            return $data;
        }

        $at = 0;

        while (substr($data, $at, 4) === '8BIM') {
            $id = substr($data, $at + 4, 2);

            // The name and its length take up an even number of bytes, and so does the content
            $nameLength = ord($data[$at + 6] ?? "\0") + 1;
            $at += 6 + $nameLength + $nameLength % 2;
            $length = self::integer(substr($data, $at, 4));

            // Resource 1028 is the IPTC block
            if ($id === "\x04\x04") {
                return substr($data, $at + 4, $length);
            }

            $at += 4 + $length + $length % 2;
        }

        return '';
    }

    /**
     * Read a PNG text chunk.
     *
     * @param  string  $name  The chunk's type.
     * @param  string  $data  The chunk's contents.
     * @return array{string, string} The keyword and the text, expanded where it is compressed.
     */
    private static function pngText(string $name, string $data): array
    {
        $keywordLength = strcspn($data, "\0");
        $keyword = substr($data, 0, $keywordLength);
        $text = substr($data, $keywordLength + 1);
        $compressed = $name === 'zTXt';

        // The international chunk says whether it is compressed, and has two more fields
        if ($name === 'iTXt') {
            $compressed = str_starts_with($text, "\1");
            $text = explode("\0", substr($text, 2), 3)[2] ?? '';
        } elseif ($compressed) {
            $text = substr($text, 1);
        }

        return [
            $keyword,
            // Limit the expanded size, so a small chunk cannot fill the memory
            $compressed ? (string) @gzuncompress($text, self::MAX_BLOCK_BYTES) : $text,
        ];
    }

    /**
     * Decode a block that ImageMagick or ExifTool wrote to a PNG as text.
     *
     * The text is the block's name, its length, and its bytes in hexadecimal.
     *
     * @param  string  $text  The text of the chunk.
     * @return string The block, or an empty string.
     */
    private static function pngRawProfile(string $text): string
    {
        // Split off the name and the length
        if (preg_match('/^\s*\S+\s+\d+\s+([0-9a-f\s]+)$/iD', $text, $matches) !== 1) {
            return '';
        }

        // The match holds only digits and spaces, so the replacement cannot fail
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveStringCast
        $digits = (string) preg_replace('/\s+/', '', $matches[1]);

        return (string) @hex2bin($digits);
    }

    /**
     * Add an EXIF or XMP block that a PNG holds as text, whichever of the two it turns out to be.
     *
     * @param  string  $text  The text of the chunk.
     * @param  array{xmp?: string, iptc?: string, exif?: string}  $blocks  The blocks found so far.
     */
    private static function addPngApp1(string $text, array &$blocks): void
    {
        $data = self::pngRawProfile($text);

        // Both kinds go by the same name, and the header tells them apart
        if (str_starts_with($data, self::XMP_HEADER)) {
            $blocks['xmp'] ??= substr($data, \strlen(self::XMP_HEADER));
        } else {
            $blocks['exif'] ??= $data;
        }
    }

    /**
     * Remove the marker that comes before an EXIF block in a JPEG.
     *
     * @param  string  $data  An EXIF block.
     */
    private static function withoutExifHeader(string $data): string
    {
        return str_starts_with($data, self::EXIF_HEADER)
            ? substr($data, \strlen(self::EXIF_HEADER))
            : $data;
    }

    /**
     * Read an exact number of bytes.
     *
     * @param  resource  $file  The open file.
     * @param  int  $length  How many bytes to read.
     *
     * @throws RuntimeException When the file ends first.
     *
     * @phpstan-impure  Each call moves on in the file.
     */
    private static function read($file, int $length): string
    {
        $data = self::readUpTo($file, $length);

        // Report a file that is cut short
        if (\strlen($data) !== $length) {
            throw new RuntimeException('The file ends too early.');
        }

        return $data;
    }

    /**
     * Read a number of bytes, or as many as are left.
     *
     * @param  resource  $file  The open file.
     * @param  int  $length  How many bytes to read.
     *
     * @phpstan-impure  Each call moves on in the file.
     */
    private static function readUpTo($file, int $length): string
    {
        // Reading an open file gives a text, if an empty one; the cast is for static analysis
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveStringCast
        return (string) stream_get_contents($file, $length);
    }

    /**
     * Read a whole number stored with its largest byte first.
     *
     * @param  string  $bytes  Up to eight bytes. None at all is zero.
     *
     * @throws RuntimeException When PHP has no whole number that large.
     */
    private static function integer(string $bytes): int
    {
        $number = hexdec(bin2hex($bytes));

        // Refuse a number that PHP can only round, since only a damaged file has one
        if (! \is_int($number)) {
            throw new RuntimeException('The number is too large.');
        }

        return $number;
    }

    /**
     * Read a whole number stored with its smallest byte first.
     *
     * @param  string  $bytes  Up to eight bytes.
     */
    private static function littleEndian(string $bytes): int
    {
        return self::integer(strrev($bytes));
    }

    /**
     * Turn an empty block into null.
     *
     * @param  string  $data  A block.
     */
    private static function presentOrNull(string $data): ?string
    {
        return trim($data) === '' ? null : $data;
    }
}
