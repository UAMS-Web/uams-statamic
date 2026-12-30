<?php

declare(strict_types=1);

// cspell:ignore iloc ipco ipma iprp irot mdat

namespace Tests\Support;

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

        // The picture has moved by as much. Change that only in the list of positions, since the
        // picture can hold the same four bytes, and changing those damages it
        $data = self::place($bytes, 'mdat') + 8;
        $place = self::place($bytes, 'iloc');
        $size = self::number($bytes, $place);
        $positions = str_replace(pack('N', $data - $length - 1), pack('N', $data), substr($bytes, $place, $size));

        return substr_replace($bytes, $positions, $place, $size);
    }

    /**
     * Where the first box of a type starts, which is at its length, four bytes before its name.
     */
    private static function place(string $bytes, string $type): int
    {
        return (int) strpos($bytes, $type) - 4;
    }

    /**
     * Read a number of four bytes.
     */
    private static function number(string $bytes, int $at): int
    {
        return (int) hexdec(bin2hex(substr($bytes, $at, 4)));
    }
}
