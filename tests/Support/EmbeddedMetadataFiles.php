<?php

declare(strict_types=1);

// cspell:ignore avifmif BXMP Cehi ftyp Hzre Tczkc xpacket iinf iloc infe idat iTXt mdat Nnnn nnnn xmpmeta

namespace Tests\Support;

use Imagick;
use InvalidArgumentException;

/**
 * Builds small image files that carry embedded XMP, IPTC and EXIF blocks.
 *
 * Each block is put together byte by byte, so the tests do not depend on a program that
 * writes such blocks. Every value is invented.
 */
final class EmbeddedMetadataFiles
{
    /**
     * A file of the given format with the blocks that format can hold.
     *
     * @param  string  $format  `jpeg`, `png`, `webp`, `gif` or `avif`.
     */
    public static function build(string $format, ?string $xmp = null, ?string $iptc = null, ?string $exif = null): string
    {
        return match ($format) {
            'jpeg' => self::jpeg($xmp, $iptc, $exif),
            'png' => self::png($xmp, $iptc, $exif),
            'webp' => self::webp($xmp, $exif),
            'gif' => self::gif((string) $xmp),
            'avif' => self::avif($xmp, $exif),
            default => throw new InvalidArgumentException("There is no builder for {$format}."),
        };
    }

    /**
     * An XMP packet around the given properties.
     *
     * @param  string  $properties  Elements for one `rdf:Description`.
     * @param  string  $attributes  Attributes for the same element.
     */
    public static function xmp(string $properties, string $attributes = ''): string
    {
        return '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?>'
            .'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            .'<rdf:Description rdf:about=""'
            .' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            .' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
            .' xmlns:exif="http://ns.adobe.com/exif/1.0/"'
            .' xmlns:xmpRights="http://ns.adobe.com/xap/1.0/rights/"'
            .' xmlns:Iptc4xmpCore="http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/"'
            .' xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"'
            .' xmlns:plus="http://ns.useplus.org/ldf/xmp/1.0/"'
            .' xmlns:cc="http://creativecommons.org/ns#"'
            .' xmlns:GettyImagesGIFT="http://xmp.gettyimages.com/gift/1.0/"'
            ." {$attributes}>{$properties}</rdf:Description></rdf:RDF></x:xmpmeta>"
            .'<?xpacket end="w"?>';
    }

    /**
     * One XMP property holding a default text.
     *
     * @param  string  $name  The property's prefixed name.
     * @param  string  $text  The text.
     */
    public static function xmpText(string $name, string $text): string
    {
        return "<{$name}><rdf:Alt><rdf:li xml:lang=\"x-default\">{$text}</rdf:li></rdf:Alt></{$name}>";
    }

    /**
     * One XMP property holding a list.
     *
     * @param  string  $name  The property's prefixed name.
     * @param  list<string>  $items  The contents of each item.
     */
    public static function xmpList(string $name, array $items): string
    {
        return "<{$name}><rdf:Bag><rdf:li>".implode('</rdf:li><rdf:li>', $items)."</rdf:li></rdf:Bag></{$name}>";
    }

    /**
     * An IPTC block.
     *
     * @param  array<int, string|list<string>>  $values  The value or values of each data set in record 2.
     */
    public static function iptc(array $values): string
    {
        $block = '';

        foreach ($values as $number => $texts) {
            foreach ((array) $texts as $text) {
                $block .= "\x1C\x02".chr($number).pack('n', strlen($text)).$text;
            }
        }

        return $block;
    }

    /**
     * An EXIF block, from its TIFF header on.
     *
     * @param  array<int, string>  $main  Texts for the main directory, by tag number.
     * @param  string|null  $taken  When the photo was taken, such as `2026:05:04 10:30:00`.
     * @param  array{string|null, list<array{int, int}>, string, list<array{int, int}>}|null  $gps
     *                                                                                              The latitude's direction, or null to leave it out, and fractions, then the longitude's.
     */
    public static function exif(array $main = [], ?string $taken = null, ?array $gps = null): string
    {
        // Each entry is its tag, type, count and packed value
        $text = fn (int $tag, string $value): array => [$tag, 2, strlen($value) + 1, "{$value}\0"];
        $fractions = fn (int $tag, array $values): array => [
            $tag, 5, count($values), implode('', array_map(fn (array $value): string => pack('NN', ...$value), $values)),
        ];

        $entries = [];

        foreach ($main as $tag => $value) {
            $entries[$tag] = $text($tag, $value);
        }

        // The two further directories follow the main one, which points to them
        $children = array_filter([
            0x8769 => $taken === null ? null : [$text(0x9003, $taken)],
            0x8825 => $gps === null ? null : [
                ...($gps[0] === null ? [] : [$text(1, $gps[0])]),
                $fractions(2, $gps[1]), $text(3, $gps[2]), $fractions(4, $gps[3]),
            ],
        ]);

        foreach (array_keys($children) as $tag) {
            $entries[$tag] = [$tag, 4, 1, pack('N', 0)];
        }

        ksort($entries);

        // Lay the main directory out once to learn its length, then again with the real positions
        $end = 8 + strlen(self::directory(array_values($entries), 8));
        $rest = '';

        foreach ($children as $tag => $child) {
            $entries[$tag] = [$tag, 4, 1, pack('N', $end + strlen($rest))];
            $rest .= self::directory($child, $end + strlen($rest));
        }

        return "MM\0*".pack('N', 8).self::directory(array_values($entries), 8).$rest;
    }

    /**
     * A JPEG with the given blocks.
     */
    public static function jpeg(?string $xmp = null, ?string $iptc = null, ?string $exif = null): string
    {
        $segment = fn (string $marker, string $data): string => "\xFF{$marker}".pack('n', strlen($data) + 2).$data;
        $image = self::image('jpeg');

        return substr($image, 0, 2)
            .($exif === null ? '' : $segment("\xE1", "Exif\0\0{$exif}"))
            .($iptc === null ? '' : $segment("\xED", "Photoshop 3.0\0".self::photoshop($iptc)))
            .($xmp === null ? '' : $segment("\xE1", "http://ns.adobe.com/xap/1.0/\0{$xmp}"))
            .substr($image, 2);
    }

    /**
     * A PNG with the given blocks. The IPTC block is stored as text, the way ImageMagick does it.
     */
    public static function png(?string $xmp = null, ?string $iptc = null, ?string $exif = null): string
    {
        $chunks = $xmp === null ? '' : self::pngChunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0{$xmp}");
        $chunks .= $exif === null ? '' : self::pngChunk('eXIf', $exif);
        $chunks .= $iptc === null ? '' : self::pngChunk('zTXt', "Raw profile type iptc\0\0".gzcompress(
            self::rawProfile('iptc', self::photoshop($iptc))
        ));

        // The last chunk is always the same twelve bytes
        $image = self::image('png');

        return substr($image, 0, -12).$chunks.substr($image, -12);
    }

    /**
     * One PNG chunk.
     */
    public static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /**
     * A block as the text ImageMagick and ExifTool store it as in a PNG.
     */
    public static function rawProfile(string $name, string $block): string
    {
        return "\n{$name}\n".str_pad((string) strlen($block), 8, ' ', STR_PAD_LEFT)."\n"
            .chunk_split(bin2hex($block), 72, "\n");
    }

    /**
     * A WebP with the given blocks. The format cannot hold an IPTC block.
     */
    public static function webp(?string $xmp = null, ?string $exif = null): string
    {
        $body = substr(self::image('webp'), 12);

        foreach (['EXIF' => $exif, 'XMP ' => $xmp] as $name => $block) {
            $body .= $block === null ? '' : $name.pack('V', strlen($block)).$block.(strlen($block) % 2 === 1 ? "\0" : '');
        }

        return 'RIFF'.pack('V', strlen($body) + 4)."WEBP{$body}";
    }

    /**
     * A GIF with an XMP packet, the only block it can hold.
     */
    public static function gif(string $xmp): string
    {
        // Bytes counting down from 255 let a program that cannot read the packet step over it
        $trailer = "\x01".implode('', array_map(chr(...), range(255, 0)))."\0";

        return substr(self::image('gif'), 0, -1)."\x21\xFF\x0BXMP DataXMP{$xmp}{$trailer};";
    }

    /**
     * The boxes of an AVIF that hold the given blocks, without a picture.
     *
     * @param  bool  $inMetaBox  Whether the blocks are stored beside their description.
     */
    public static function avif(?string $xmp = null, ?string $exif = null, bool $inMetaBox = false): string
    {
        $box = fn (string $type, string $data): string => pack('N', strlen($data) + 8).$type.$data;
        $blocks = array_filter([1 => $exif === null ? null : pack('N', 6)."Exif\0\0{$exif}", 2 => $xmp]);
        $start = $box('ftyp', "avif\0\0\0\0avifmif1");

        $items = pack('Nn', 0, count($blocks));

        foreach (array_keys($blocks) as $id) {
            $items .= $box('infe', "\x02\0\0\0".pack('nn', $id, 0).($id === 1 ? "Exif\0" : "mime\0application/rdf+xml\0"));
        }

        // Lay the box out once to learn its length, then again with the real positions
        $meta = function (int $offset) use ($blocks, $box, $inMetaBox, $items): string {
            $locations = "\x01\0\0\0\x44\0".pack('n', count($blocks));

            foreach ($blocks as $id => $block) {
                $locations .= pack('nnnnNN', $id, $inMetaBox ? 1 : 0, 0, 1, $offset, strlen($block));
                $offset += strlen($block);
            }

            return $box('meta', "\0\0\0\0".$box('iinf', $items).$box('iloc', $locations)
                .($inMetaBox ? $box('idat', implode('', $blocks)) : ''));
        };

        return $inMetaBox
            ? $start.$meta(0)
            : $start.$meta(strlen($start.$meta(0)) + 8).$box('mdat', implode('', $blocks));
    }

    /**
     * Photoshop's list of resources, with another resource before the IPTC block.
     */
    private static function photoshop(string $iptc): string
    {
        return "8BIM\x04\x0A\0\0".pack('N', 1)."\0\0"
            ."8BIM\x04\x04\0\0".pack('N', strlen($iptc)).$iptc.(strlen($iptc) % 2 === 1 ? "\0" : '');
    }

    /**
     * One directory of an EXIF block, followed by the values too long to fit in it.
     *
     * @param  list<array{int, int, int, string}>  $entries  Each entry's tag, type, count and packed value.
     * @param  int  $offset  Where the directory starts in the block.
     */
    private static function directory(array $entries, int $offset): string
    {
        $directory = pack('n', count($entries));
        $values = '';
        $valuesAt = $offset + 2 + 12 * count($entries) + 4;

        foreach ($entries as [$tag, $type, $count, $value]) {
            $directory .= pack('nnN', $tag, $type, $count);

            // A value of up to four bytes is stored in the entry itself
            if (strlen($value) <= 4) {
                $directory .= str_pad($value, 4, "\0");

                continue;
            }

            $directory .= pack('N', $valuesAt + strlen($values));
            $values .= strlen($value) % 2 === 1 ? "{$value}\0" : $value;
        }

        return $directory.pack('N', 0).$values;
    }

    /**
     * A small plain picture.
     */
    private static function image(string $format): string
    {
        $image = new Imagick;
        $image->newImage(24, 32, 'steelblue');
        $image->setImageFormat($format);
        $image->stripImage();

        return $image->getImageBlob();
    }
}
