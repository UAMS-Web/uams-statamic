<?php

declare(strict_types=1);

// cspell:ignore PLTE IEND ALPH BNETSCAPE BANIMEXTS BXMP acTL ANIM ANMF bKGD cHRM cICP cLLI eXIf fcTL fdAT gAMA hIST ICCP iCCP IDAT IHDR iTXt JFIF JFXX mDCV pHYs sBIT sPLT sRGB tRNS NETSCAPE ANIMEXTS

namespace App\Services\Assets;

use RuntimeException;

/**
 * Removes every embedded detail from an image file and writes the ones to keep back.
 *
 * It copies the parts that make up the picture, so the pixels are never compressed again. A
 * part it does not know is left out: anything a camera or an editing program adds is
 * private until shown otherwise. The color profile stays.
 */
class ImageFileCleaner
{
    /**
     * The chunks of a PNG that say how the picture looks. Every other chunk is left out.
     *
     * @var list<string>
     */
    private const array PNG_CHUNKS = [
        'IHDR', 'PLTE', 'IDAT', 'IEND',
        'tRNS', 'cHRM', 'gAMA', 'iCCP', 'sBIT', 'sRGB', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'hIST', 'pHYs', 'sPLT',
        'acTL', 'fcTL', 'fdAT',
    ];

    /**
     * The chunks of a WebP that say how the picture looks. Every other chunk is left out.
     *
     * @var list<string>
     */
    private const array WEBP_CHUNKS = ['VP8X', 'ICCP', 'ANIM', 'ANMF', 'ALPH', 'VP8 ', 'VP8L'];

    /**
     * The longest XMP packet one JPEG segment holds.
     */
    private const int JPEG_XMP_LIMIT = 65502;

    /**
     * Create the cleaner.
     *
     * @param  AvifFileCleaner  $avif  Cleans an AVIF, whose structure is unlike the others.
     */
    public function __construct(
        private readonly AvifFileCleaner $avif
    ) {}

    /**
     * Write a copy of an image that holds the picture and the given details, and nothing else.
     *
     * The format is told from the contents, whatever the file is named.
     *
     * @param  string  $source  Absolute path of the image to read. It is not changed.
     * @param  string  $target  Absolute path to write the clean copy to.
     * @param  string|null  $xmp  The details to keep, as an XMP packet.
     * @param  int  $orientation  The EXIF orientation a JPEG still needs to be shown upright.
     * @return bool Whether a copy was written. False means the format is not one it cleans.
     *
     * @throws RuntimeException When the file is damaged, or cannot be read or written.
     */
    public function clean(string $source, string $target, ?string $xmp, int $orientation = 1): bool
    {
        $bytes = file_get_contents($source);

        // Report a file that cannot be read
        if ($bytes === false) {
            throw new RuntimeException('The image could not be read.');
        }

        // Name the parts to keep, by the format the first bytes show
        $parts = match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => $this->jpegParts($bytes, $xmp, $orientation),
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => $this->pngParts($bytes, $xmp),
            str_starts_with($bytes, 'GIF8') => $this->gifParts($bytes, $xmp),
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => $this->webpParts($bytes, $xmp),
            $this->avif->recognizes($bytes) => $this->avif->parts($bytes, $xmp),
            default => null,
        };

        // Leave every other format alone
        if ($parts === null) {
            return false;
        }

        $this->write($target, $bytes, $parts);

        return true;
    }

    /**
     * Write the parts one after another, without building the whole file in memory.
     *
     * @param  string  $target  Absolute path to write to.
     * @param  string  $bytes  The image the ranges point into.
     * @param  list<string|array{int, int}>  $parts  New bytes, or the offset and length of old ones.
     */
    private function write(string $target, string $bytes, array $parts): void
    {
        $file = fopen($target, 'wb');

        // Report a copy that cannot be made
        if ($file === false) {
            throw new RuntimeException('The clean copy could not be created.');
        }

        try {
            foreach ($parts as $part) {
                [$from, $offset, $length] = \is_string($part) ? [$part, 0, \strlen($part)] : [$bytes, ...$part];

                // Copy a megabyte at a time
                for ($end = $offset + $length; $offset < $end; $offset += $size) {
                    $size = min(1048576, $end - $offset);

                    // Report a disk that is full
                    if (fwrite($file, substr($from, $offset, $size)) !== $size) {
                        throw new RuntimeException('The clean copy could not be written.');
                    }
                }
            }
        } finally {
            fclose($file);
        }

        // Read the new file's size afresh, since PHP remembers file sizes
        clearstatcache(true, $target);
    }

    /**
     * Name the parts of a JPEG to keep.
     *
     * @param  string  $bytes  The image.
     * @param  string|null  $xmp  The details to write back.
     * @param  int  $orientation  The orientation to write back, where it is not 1.
     * @return list<string|array{int, int}>
     */
    private function jpegParts(string $bytes, ?string $xmp, int $orientation): array
    {
        $jfif = [];
        $kept = [];
        $at = 2;

        while (true) {
            $start = $at;

            // Every segment opens with one or more of these bytes
            while (($bytes[$at] ?? '') === "\xFF") {
                $at++;
            }

            // Report a file that breaks off or is out of step
            if ($at === $start || ! isset($bytes[$at])) {
                throw new RuntimeException('The JPEG is damaged.');
            }

            $marker = \ord($bytes[$at++]);

            // Everything after the picture is left out: previews, second pictures and maker's data
            if ($marker === 0xD9) {
                $kept[] = "\xFF\xD9";

                break;
            }

            $length = $this->integer('n', $bytes, $at);
            $segment = [$at - 1, $length + 1];

            // Report a segment that runs past the end
            if ($length < 2 || $at + $length > \strlen($bytes)) {
                throw new RuntimeException('The JPEG is damaged.');
            }

            // Keep the header without its preview, and any part that is not a program's own
            if ($marker === 0xE0 && substr($bytes, $at + 2, 5) === "JFIF\0") {
                $jfif = ["\xFF\xE0".pack('n', 16).substr($bytes, $at + 2, 12)."\0\0"];
            } elseif ($this->isPictureSegment($marker, substr($bytes, $at + 2, 12))) {
                $kept[] = "\xFF";
                $kept[] = $segment;
            }

            $at += $length;

            // The compressed picture follows this one, up to the next marker that is not part of it
            if ($marker === 0xDA) {
                $found = preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $match, PREG_OFFSET_CAPTURE, $at);
                $end = $found === 1 ? $match[0][1] : \strlen($bytes);
                $kept[] = [$at, $end - $at];
                $at = $end;

                // Keep a picture that breaks off, which browsers still show
                if ($found !== 1) {
                    break;
                }
            }
        }

        return ["\xFF\xD8", ...$jfif, ...$this->jpegDetails($xmp, $orientation), ...$kept];
    }

    /**
     * Whether a JPEG segment is part of the picture.
     *
     * @param  int  $marker  The segment's marker.
     * @param  string  $start  The first bytes of its data.
     */
    private function isPictureSegment(int $marker, string $start): bool
    {
        return match (true) {
            // The color profile
            $marker === 0xE2 => $start === "ICC_PROFILE\0",
            // How the colors are stored, without which some files show the wrong ones
            $marker === 0xEE => str_starts_with($start, 'Adobe'),
            // Every other application segment, and comments
            $marker >= 0xE0 && $marker <= 0xEF, $marker === 0xFE => false,
            default => true,
        };
    }

    /**
     * Build the segments that hold a JPEG's kept details.
     *
     * @param  string|null  $xmp  The XMP packet.
     * @param  int  $orientation  The EXIF orientation.
     * @return list<string>
     */
    private function jpegDetails(?string $xmp, int $orientation): array
    {
        $segments = [];

        // Write an EXIF block that holds the orientation alone
        if ($orientation !== 1) {
            $exif = "Exif\0\0MM\0*".pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
            $segments[] = "\xFF\xE1".pack('n', \strlen($exif) + 2).$exif;
        }

        if ($xmp !== null) {
            // Report details too long to write rather than cutting a license short
            if (\strlen($xmp) > self::JPEG_XMP_LIMIT) {
                throw new RuntimeException('The details to keep are too long for a JPEG.');
            }

            $segments[] = "\xFF\xE1".pack('n', \strlen($xmp) + 31)."http://ns.adobe.com/xap/1.0/\0".$xmp;
        }

        return $segments;
    }

    /**
     * Name the parts of a PNG to keep.
     *
     * @param  string  $bytes  The image.
     * @param  string|null  $xmp  The details to write back.
     * @return list<string|array{int, int}>
     */
    private function pngParts(string $bytes, ?string $xmp): array
    {
        $parts = [[0, 8]];
        $at = 8;

        do {
            // Count the length, the name and the checksum with the data
            $length = $this->integer('N', $bytes, $at) + 12;
            $name = substr($bytes, $at + 4, 4);

            // Report a chunk that runs past the end
            if ($at + $length > \strlen($bytes)) {
                throw new RuntimeException('The PNG is damaged.');
            }

            if (\in_array($name, self::PNG_CHUNKS, true)) {
                $parts[] = [$at, $length];
            }

            // Write the details straight after the header, where every reader finds them
            if ($name === 'IHDR' && $xmp !== null) {
                $chunk = "iTXtXML:com.adobe.xmp\0\0\0\0\0".$xmp;
                $parts[] = pack('N', \strlen($chunk) - 4).$chunk.pack('N', crc32($chunk));
            }

            $at += $length;
        } while ($name !== 'IEND');

        return $parts;
    }

    /**
     * Name the parts of a WebP to keep.
     *
     * @param  string  $bytes  The image.
     * @param  string|null  $xmp  The details to write back.
     * @return list<string|array{int, int}>
     */
    private function webpParts(string $bytes, ?string $xmp): array
    {
        $header = null;
        $parts = [];
        $size = 4;

        for ($at = 12; $at + 8 <= \strlen($bytes); $at += $length) {
            $name = substr($bytes, $at, 4);
            $length = $this->integer('V', $bytes, $at + 4) + 8;

            // Report a chunk that runs past the end
            if ($at + $length > \strlen($bytes)) {
                throw new RuntimeException('The WebP is damaged.');
            }

            // Count the byte that pads a chunk of odd length, which some writers forget at the end
            $length += $length % 2;

            // Hold back the header, whose flags say which details follow
            if ($name === 'VP8X') {
                $header = substr($bytes, $at, 18);
            } elseif (\in_array($name, self::WEBP_CHUNKS, true)) {
                $header ??= $xmp === null ? '' : $this->webpHeader($bytes, $at);
                $available = min($length, \strlen($bytes) - $at);
                $parts[] = [$at, $available];
                $parts[] = str_repeat("\0", $length - $available);
                $size += $length;
            }
        }

        // Report a file with no picture in it
        if ($parts === [] || $header === null) {
            throw new RuntimeException('The WebP is damaged.');
        }

        // Turn off the EXIF flag, and set the XMP one to match what is written
        if ($header !== '') {
            $header[8] = \chr(\ord($header[8]) & ~0x0C | ($xmp === null ? 0 : 0x04));
        }

        $details = $xmp === null
            ? ''
            : 'XMP '.pack('V', \strlen($xmp)).$xmp.str_repeat("\0", \strlen($xmp) % 2);

        return ['RIFF'.pack('V', $size + \strlen($header) + \strlen($details)).'WEBP'.$header, ...$parts, $details];
    }

    /**
     * Build the extended header a WebP needs before it can hold details.
     *
     * @param  string  $bytes  The image.
     * @param  int  $at  Where its one picture chunk starts.
     */
    private function webpHeader(string $bytes, int $at): string
    {
        $alpha = 0;

        // Read the size from the picture itself, which the two kinds store differently
        if (substr($bytes, $at, 4) === 'VP8L') {
            $packed = $this->integer('V', $bytes, $at + 9);
            $width = ($packed & 0x3FFF) + 1;
            $height = ($packed >> 14 & 0x3FFF) + 1;
            $alpha = ($packed >> 28 & 1) * 0x10;
        } else {
            $width = $this->integer('v', $bytes, $at + 14) & 0x3FFF;
            $height = $this->integer('v', $bytes, $at + 16) & 0x3FFF;
        }

        return 'VP8X'.pack('VV', 10, $alpha)
            .substr(pack('V', $width - 1), 0, 3).substr(pack('V', $height - 1), 0, 3);
    }

    /**
     * Name the parts of a GIF to keep.
     *
     * @param  string  $bytes  The image.
     * @param  string|null  $xmp  The details to write back.
     * @return list<string|array{int, int}>
     */
    private function gifParts(string $bytes, ?string $xmp): array
    {
        // Keep the header and the shared colors that may follow it
        $at = 13 + $this->gifColorTable($bytes, 10);
        $parts = [[0, $at]];
        $trailer = ';';

        while (($bytes[$at] ?? ';') !== ';') {
            $start = $at;
            $keep = true;

            if ($bytes[$at] === '!') {
                // Keep the timing of each frame, and how often an animation repeats
                $keep = ($bytes[$at + 1] ?? '') === "\xF9"
                    || \in_array(substr($bytes, $at + 1, 13), ["\xFF\x0BNETSCAPE2.0", "\xFF\x0BANIMEXTS1.0"], true);
                $at += 2;
            } elseif ($bytes[$at] === ',') {
                // Step over the frame's position, its own colors and the size of its codes
                $at += 11 + $this->gifColorTable($bytes, $at + 9);
            } else {
                throw new RuntimeException('The GIF is damaged.');
            }

            // Step over the run of data that follows either, which an empty piece ends
            do {
                // Report a run that breaks off
                if (! isset($bytes[$at])) {
                    throw new RuntimeException('The GIF is damaged.');
                }

                $length = \ord($bytes[$at]);
                $at += $length + 1;
            } while ($length !== 0);

            if ($keep) {
                $parts[] = [$start, $at - $start];
            }
        }

        // End the packet with the bytes that let a reader which expects a run of pieces step over it
        if ($xmp !== null) {
            $trailer = "\x21\xFF\x0BXMP DataXMP".$xmp."\x01".implode('', array_map(\chr(...), range(255, 0)))."\0;";
        }

        return [...$parts, $trailer];
    }

    /**
     * Read the size of a GIF's color table from the byte that describes it.
     *
     * @param  string  $bytes  The image.
     * @param  int  $at  Where the byte is.
     * @return int The size in bytes, which is 0 where there is no table.
     */
    private function gifColorTable(string $bytes, int $at): int
    {
        $flags = \ord($bytes[$at] ?? "\0");

        return ($flags & 0x80) === 0 ? 0 : 3 * 2 ** (($flags & 7) + 1);
    }

    /**
     * Read a whole number from the image.
     *
     * @param  'n'|'N'|'v'|'V'  $format  How it is stored, as `unpack()` names it.
     * @param  string  $bytes  The image.
     * @param  int  $at  Where the number starts.
     */
    private function integer(string $format, string $bytes, int $at): int
    {
        $size = strtolower($format) === $format ? 2 : 4;
        $data = substr($bytes, $at, $size);

        // Report a file that breaks off
        if (\strlen($data) !== $size) {
            throw new RuntimeException('The image breaks off.');
        }

        /** @var array{1: int} $number */
        $number = unpack($format, $data);

        return $number[1];
    }
}
