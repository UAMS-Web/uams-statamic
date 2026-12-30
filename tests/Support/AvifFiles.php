<?php

declare(strict_types=1);

// cspell:ignore iloc ipco ipma iprp irot

namespace Tests\Support;

use RuntimeException;

/**
 * Changes AVIF files byte by byte, to state what the encoder on a machine may not write.
 */
final class AvifFiles
{
    /**
     * Add a property to an AVIF, and give it to its first item.
     *
     * @param  string  $bytes  The file, with its picture after its lists.
     * @param  string  $property  The whole box, such as `irot`, which turns the picture.
     */
    public static function withProperty(string $bytes, string $property): string
    {
        // Count the properties there are, to give the new one the next number
        $at = self::place($bytes, 'ipco') + 8;
        $end = $at + self::number($bytes, $at - 8) - 8;
        $number = 1;

        for ($next = $at; $next < $end; $next += self::number($bytes, $next)) {
            $number++;
        }

        // Add to the end of the first item's list, then to each length around it, from the back
        $list = self::place($bytes, 'ipma') + 16;
        $count = \ord($bytes[$list + 2]);
        $bytes = substr_replace($bytes, \chr($count + 1), $list + 2, 1);
        $bytes = substr_replace($bytes, \chr(0x80 | $number), $list + 3 + $count, 0);
        $bytes = substr_replace($bytes, $property, $end, 0);

        $length = \strlen($property);

        foreach (['ipma' => 1, 'ipco' => $length, 'iprp' => $length + 1, 'meta' => $length + 1] as $type => $added) {
            $place = self::place($bytes, $type);
            $bytes = substr_replace($bytes, pack('N', self::number($bytes, $place) + $added), $place, 4);
        }

        return self::movePositions($bytes, $length + 1);
    }

    /**
     * Add to each position in the `iloc` box, which lists where the file holds each item.
     *
     * It goes field by field, since a length in the list can be the same number as a position
     * (#2741), and so can four bytes of the picture (#2704).
     *
     * @param  string  $bytes  The file.
     * @param  int  $added  How far the items have moved.
     */
    private static function movePositions(string $bytes, int $added): string
    {
        // The size of each kind of field comes first, half a byte for each
        $at = self::place($bytes, 'iloc') + 8;
        $version = \ord($bytes[$at]);
        [$positionSize, $lengthSize] = [\ord($bytes[$at + 4]) >> 4, \ord($bytes[$at + 4]) & 15];
        [$baseSize, $indexSize] = [\ord($bytes[$at + 5]) >> 4, $version > 0 ? \ord($bytes[$at + 5]) & 15 : 0];

        // Fail loudly rather than leaving the positions as they were
        if ($positionSize !== 4) {
            throw new RuntimeException("The positions in the AVIF have {$positionSize} bytes each, not 4.");
        }

        // An item has its number, from version 1 on where its data is kept, a source and a base
        $numberSize = $version < 2 ? 2 : 4;
        $items = self::number($bytes, $at + 6, $numberSize);
        $at += 6 + $numberSize;

        for ($item = 0; $item < $items; $item++) {
            $isInFile = $version === 0 || (self::number($bytes, $at + $numberSize, 2) & 15) === 0;
            $at += $numberSize + ($version > 0 ? 2 : 0) + 2 + $baseSize;
            $parts = self::number($bytes, $at, 2);
            $at += 2;

            // Then come its parts, each with a position and a length
            for ($part = 0; $part < $parts; $part++) {
                $at += $indexSize;

                if ($isInFile) {
                    $bytes = substr_replace($bytes, pack('N', self::number($bytes, $at) + $added), $at, 4);
                }

                $at += $positionSize + $lengthSize;
            }
        }

        return $bytes;
    }

    /**
     * Where the first box of a type starts, which is at its length, four bytes before its name.
     */
    private static function place(string $bytes, string $type): int
    {
        return (int) strpos($bytes, $type) - 4;
    }

    /**
     * Read a number of four bytes, or of another size.
     */
    private static function number(string $bytes, int $at, int $size = 4): int
    {
        return (int) hexdec(bin2hex(substr($bytes, $at, $size)));
    }
}
