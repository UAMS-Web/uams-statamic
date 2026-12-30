<?php

declare(strict_types=1);

// cspell:ignore amve auxC avif avis cclv cdsc clap clli colr dimg ftyp grpl hdlr iden iinf iloc imir infe iovl ipco ipma iprp iref irot ispe idat lsel mdat mdcv moov ndwt pasp pict pitm pixi reve sato thmb tmap

namespace App\Services\Assets;

use RuntimeException;

/**
 * Removes the embedded details and previews from an AVIF without compressing it again.
 *
 * An AVIF stores its picture and its details as numbered items. The `meta` box lists them
 * and says where in the file each is, so taking one out means writing those lists again.
 */
class AvifFileCleaner
{
    /**
     * The types of item that hold a picture, or say how to put one together. Every other item is left out.
     *
     * @var list<string>
     */
    private const array PICTURE_TYPES = ['av01', 'grid', 'iovl', 'iden', 'tmap', 'sato'];

    /**
     * The properties that say how a picture looks. The rest are emptied, such as a title.
     *
     * @var list<string>
     */
    private const array PROPERTIES = [
        'ispe', 'pasp', 'colr', 'pixi', 'clap', 'irot', 'imir', 'auxC', 'av1C', 'a1op', 'a1lx', 'lsel',
        'clli', 'mdcv', 'cclv', 'amve', 'reve', 'ndwt',
    ];

    /**
     * Whether a file is an AVIF.
     *
     * @param  string  $bytes  The file.
     */
    public function recognizes(string $bytes): bool
    {
        // Read no more of the box than this. A byte more holds no more whole names
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: IncrementInteger
        $limit = 256;

        // The first box names the formats the file can be read as, four letters each
        return substr($bytes, 4, 4) === 'ftyp'
            && preg_match('/^.{8}(?:.{4})*?avi[fs]/s', substr($bytes, 0, min($limit, $this->integer($bytes, 0, 4)))) === 1;
    }

    /**
     * Name the parts that make up a clean copy.
     *
     * @param  string  $bytes  The image.
     * @param  string|null  $xmp  The details to write back, as an XMP packet.
     * @return list<string|array{int, int}> New bytes, or the offset and length of old ones.
     *
     * @throws RuntimeException When the file is damaged, or is an animation.
     */
    public function parts(string $bytes, ?string $xmp): array
    {
        $outer = $this->boxes($bytes, 0, \strlen($bytes));
        $metaAt = $this->find($outer, 'meta');

        // An animation lists its frames elsewhere, by positions this would make wrong
        if ($this->find($outer, 'moov') !== null) {
            throw new RuntimeException('An animated AVIF cannot be cleaned.');
        }

        // Report a file with no list of its items
        if ($metaAt === null) {
            throw new RuntimeException('The AVIF is damaged.');
        }

        [, $offset, $length] = $outer[$metaAt];
        $boxes = $this->boxes($bytes, $offset + 4, $offset + $length);
        $contents = [];

        // Hold the lists themselves; they are small beside the picture
        foreach ($boxes as [$type, $boxOffset, $boxLength]) {
            $contents[$type] ??= substr($bytes, $boxOffset, $boxLength);
        }

        $items = $this->items($contents['iinf'] ?? '');
        $references = $this->references($contents['iref'] ?? '');
        $main = $this->mainItem($contents['pitm'] ?? '');
        $removed = $this->itemsToRemove($items, $references, $main);

        // Report a main picture that is missing, or of an unknown kind
        if (! isset($items[$main]) || isset($removed[$main])) {
            throw new RuntimeException('The AVIF stores its picture in an unknown way.');
        }

        // Point each remaining item at its data, wherever that is now
        $locations = [];
        $data = [];
        $total = 0;

        foreach ($this->locations($contents['iloc'] ?? '') as $id => [$inMeta, $extents]) {
            // Leave out the data of an item that is gone or was never listed
            if (isset($removed[$id]) || ! isset($items[$id])) {
                continue;
            }

            // Bring the data of an item that was kept in the list out into the file
            $base = $inMeta ? $this->find($boxes, 'idat') : null;
            $shift = $base === null ? 0 : $boxes[$base][1];
            $locations[$id] = 0;

            foreach ($extents as [$from, $size]) {
                $total += $size;

                // Report a part that is empty or runs past the end, and parts that repeat the same data
                if ($size < 1 || $from + $shift + $size > \strlen($bytes) || $total > \strlen($bytes)) {
                    throw new RuntimeException('The AVIF is damaged.');
                }

                $data[] = [$from + $shift, $size];
                $locations[$id] += $size;
            }
        }

        $items = array_diff_key($items, $removed);

        // Drop these before the details are added, whose item can get the number of one that is gone
        $references = $this->remainingReferences($references, $removed);

        // Add the details as an item that describes the main picture
        if ($xmp !== null) {
            $id = max($main, ...array_keys($items)) + 1;
            $items[$id] = $this->box('infe', "\3\0\0\0".pack('Nn', $id, 0)."mime\0application/rdf+xml\0");
            $locations[$id] = \strlen($xmp);
            $references[] = ['cdsc', $id, [$main]];
            $data[] = $xmp;
        }

        $first = $outer[0][1] + $outer[0][2];
        $build = fn (int $start): string => $this->box('meta', substr($bytes, $offset, 4).implode('', $this->metaBoxes(
            $boxes,
            $contents,
            $items,
            $locations,
            $references,
            $removed,
            $start
        )));

        // The positions take the same room whatever they are, so build once to learn the length
        $start = $first + \strlen($build($first)) + 8;

        return [[0, $first], $build($start), pack('N', array_sum($locations) + 8).'mdat', ...$data];
    }

    /**
     * Pick the items that hold details or a preview, or that are of an unknown kind.
     *
     * @param  array<int, string>  $items  Each item's entry, by its number.
     * @param  list<array{string, int, array<int, int>}>  $references  How the items refer to each other.
     * @param  int  $main  The number of the main picture.
     * @return array<int, int> The numbers of the items, as the keys.
     */
    private function itemsToRemove(array $items, array $references, int $main): array
    {
        $removed = [];

        foreach ($items as $id => $entry) {
            // The type follows the number, which is longer from version 3 on
            $type = substr($entry, \ord($entry[8]) >= 3 ? 18 : 16, 4);

            // No type in the list is a number, so a loose comparison gives the same answer
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: TrueToFalse
            $isPicture = \in_array($type, self::PICTURE_TYPES, true);

            if (! $isPicture) {
                $removed[$id] = $id;
            }
        }

        // A preview is an item that says which picture it is a small copy of
        foreach ($references as [$type, $from]) {
            if ($type === 'thmb' && $from !== $main) {
                $removed[$from] = $from;
            }
        }

        // A large preview can be put together from tiles, which go with it
        foreach ($references as [$type, $from, $to]) {
            if ($type === 'dimg' && isset($removed[$from])) {
                $removed += array_flip($to);
            }
        }

        // Keep the tiles a picture that stays is put together from
        foreach ($references as [$type, $from, $to]) {
            if ($type === 'dimg' && ! isset($removed[$from])) {
                $removed = array_diff_key($removed, array_flip($to));
            }
        }

        return $removed;
    }

    /**
     * Drop the references from or to an item that is gone.
     *
     * @param  list<array{string, int, array<int, int>}>  $references  The references.
     * @param  array<int, int>  $removed  The numbers of the items that are gone, as the keys.
     * @return list<array{string, int, array<int, int>}>
     */
    private function remainingReferences(array $references, array $removed): array
    {
        $remaining = [];

        foreach ($references as [$type, $from, $to]) {
            $to = array_filter($to, fn (int $id): bool => ! isset($removed[$id]));

            if (! isset($removed[$from]) && $to !== []) {
                $remaining[] = [$type, $from, $to];
            }
        }

        return $remaining;
    }

    /**
     * Write the boxes inside the `meta` box again.
     *
     * @param  list<array{string, int, int}>  $boxes  The boxes it held, in order.
     * @param  array<string, string>  $contents  What each held.
     * @param  array<int, string>  $items  The entry of each remaining item.
     * @param  array<int, int>  $lengths  The length of each remaining item's data.
     * @param  list<array{string, int, array<int, int>}>  $references  The remaining references.
     * @param  array<int, int>  $removed  The numbers of the items that are gone, as the keys.
     * @param  int  $start  Where the first item's data starts in the new file.
     * @return array<string>
     */
    private function metaBoxes(
        array $boxes,
        array $contents,
        array $items,
        array $lengths,
        array $references,
        array $removed,
        int $start
    ): array {
        $written = [];

        foreach ($boxes as [$type]) {
            $written[$type] = match ($type) {
                // Say that the box describes a picture, without the name of the program that wrote it
                'hdlr' => $this->box('hdlr', str_repeat("\0", 8).'pict'.str_repeat("\0", 13)),
                'pitm', 'grpl' => $this->box($type, $contents[$type]),
                'iinf' => $this->box('iinf', "\1\0\0\0".pack('N', \count($items)).implode('', $items)),
                'iloc' => $this->locationBox($lengths, $start),
                'iprp' => $this->box('iprp', $this->properties($contents['iprp'], $removed)),
                // The items' data now follows the box, and nothing else in it is part of the picture
                default => '',
            };
        }

        // Write the references last, since a file without any may need some now
        $written[] = $references === [] ? '' : $this->referenceBox($references);

        return $written;
    }

    /**
     * Write the box that says where each item's data is.
     *
     * @param  array<int, int>  $lengths  The length of each item's data, in the order it is stored.
     * @param  int  $start  Where the first one starts.
     */
    private function locationBox(array $lengths, int $start): string
    {
        $entries = '';

        foreach ($lengths as $id => $length) {
            $entries .= pack('NnnnNN', $id, 0, 0, 1, $start, $length);
            $start += $length;
        }

        return $this->box('iloc', "\2\0\0\0\x44\0".pack('N', \count($lengths)).$entries);
    }

    /**
     * Write the box that says how the items refer to each other.
     *
     * @param  list<array{string, int, array<int, int>}>  $references  The references.
     */
    private function referenceBox(array $references): string
    {
        $entries = array_map(
            fn (array $reference): string => $this->box(
                $reference[0],
                pack('Nn', $reference[1], \count($reference[2])).pack('N*', ...$reference[2])
            ),
            $references
        );

        return $this->box('iref', "\1\0\0\0".implode('', $entries));
    }

    /**
     * Drop the items that are gone from the lists of which properties belong to which item, and
     * empty the properties that do not say how a picture looks.
     *
     * @param  string  $data  The contents of the `iprp` box.
     * @param  array<int, int>  $removed  The numbers of the items that are gone, as the keys.
     */
    private function properties(string $data, array $removed): string
    {
        $written = '';

        foreach ($this->boxes($data, 0, \strlen($data)) as [$type, $offset, $length]) {
            $content = substr($data, $offset, $length);

            if ($type === 'ipco') {
                $content = '';

                // Leave an empty box for one that goes, since the lists count their places
                foreach ($this->boxes($data, $offset, $offset + $length) as [$property, $at, $size]) {
                    // No name in the list is a number, so a loose comparison gives the same answer
                    // owner: @joshdaugherty, review: 2027-01-28
                    // @pest-mutate-ignore: TrueToFalse
                    $content .= \in_array($property, self::PROPERTIES, true)
                        ? $this->box($property, substr($data, $at, $size))
                        : $this->box('free', '');
                }
            } elseif ($type !== 'ipma') {
                // Nothing else belongs here
                continue;
            } else {
                $idSize = $this->integer($content, 0, 1) === 0 ? 2 : 4;
                $propertySize = 1 + ($this->integer($content, 3, 1) & 1);
                $kept = [];

                // Read each item's entry, and keep it unless the item is gone
                for ($at = 8, $left = $this->integer($content, 4, 4); $left > 0; $left--) {
                    $id = $this->integer($content, $at, $idSize);
                    $size = $idSize + 1 + $propertySize * $this->integer($content, $at + $idSize, 1);

                    if (! isset($removed[$id])) {
                        $kept[] = substr($content, $at, $size);
                    }

                    $at += $size;
                }

                $content = substr($content, 0, 4).pack('N', \count($kept)).implode('', $kept);
            }

            $written .= $this->box($type, $content);
        }

        return $written;
    }

    /**
     * Read each item's entry from the `iinf` box.
     *
     * @param  string  $data  The contents of the box.
     * @return array<int, string> The whole entry, by the item's number.
     */
    private function items(string $data): array
    {
        $items = [];

        // The count before the entries is two bytes long in version 0
        $start = $this->integer($data, 0, 1) === 0 ? 6 : 8;

        foreach ($this->boxes($data, $start, \strlen($data)) as [, $offset]) {
            $version = $this->integer($data, $offset, 1);

            // Report the first two versions, which AVIF does not use
            if ($version < 2) {
                throw new RuntimeException('The AVIF lists its items in an unknown way.');
            }

            $id = $this->integer($data, $offset + 4, $version === 2 ? 2 : 4);

            // Keep the number, protection and type, but not the name, which can say anything
            $items[$id] = $this->box('infe', substr($data, $offset, $version === 2 ? 12 : 14)."\0");
        }

        return $items;
    }

    /**
     * Read where each item's data is from the `iloc` box.
     *
     * @param  string  $data  The contents of the box.
     * @return array<int, array{bool, list<array{int, int}>}> By number: whether the data is in the
     *                                                        `meta` box, and each part's offset and length.
     */
    private function locations(string $data): array
    {
        $version = $this->integer($data, 0, 1);
        $sizes = $this->integer($data, 4, 2);
        [$offsetSize, $lengthSize, $baseSize, $indexSize] = [
            $sizes >> 12, $sizes >> 8 & 15, $sizes >> 4 & 15, $version === 0 ? 0 : $sizes & 15,
        ];
        $idSize = $version < 2 ? 2 : 4;
        $at = 6 + $idSize;
        $locations = [];

        for ($left = $this->integer($data, 6, $idSize); $left > 0; $left--) {
            $id = $this->integer($data, $at, $idSize);
            $at += $idSize;
            $method = null;

            // Later versions say whether the data is in the file or in the box
            if ($version > 0) {
                $method = $this->integer($data, $at, 2) & 15;
                $at += 2;
            }

            // Report data stored inside another item, or in another file
            if ($method > 1 || $this->integer($data, $at, 2) !== 0) {
                throw new RuntimeException('The AVIF stores its items in an unknown way.');
            }

            $base = $this->integer($data, $at + 2, $baseSize);
            $at += 2 + $baseSize;
            $extents = [];

            for ($parts = $this->integer($data, $at, 2), $at += 2; $parts > 0; $parts--) {
                $at += $indexSize;
                $extents[] = [
                    $base + $this->integer($data, $at, $offsetSize),
                    $this->integer($data, $at + $offsetSize, $lengthSize),
                ];
                $at += $offsetSize + $lengthSize;
            }

            $locations[$id] = [$method === 1, $extents];
        }

        return $locations;
    }

    /**
     * Read how the items refer to each other from the `iref` box.
     *
     * @param  string  $data  The contents of the box, which a file may lack.
     * @return list<array{string, int, array<int, int>}> The kind of reference, and the items it is from and to.
     */
    private function references(string $data): array
    {
        // A file whose one item is the picture has no references
        if ($data === '') {
            return [];
        }

        $idSize = $this->integer($data, 0, 1) === 0 ? 2 : 4;
        $references = [];

        foreach ($this->boxes($data, 4, \strlen($data)) as [$type, $offset]) {
            $to = [];

            for ($number = 0; $number < $this->integer($data, $offset + $idSize, 2); $number++) {
                $to[] = $this->integer($data, $offset + $idSize + 2 + $number * $idSize, $idSize);
            }

            $references[] = [$type, $this->integer($data, $offset, $idSize), $to];
        }

        return $references;
    }

    /**
     * Read the number of the main picture from the `pitm` box.
     *
     * @param  string  $data  The contents of the box.
     */
    private function mainItem(string $data): int
    {
        return $this->integer($data, 4, $this->integer($data, 0, 1) === 0 ? 2 : 4);
    }

    /**
     * Find the first box of a type.
     *
     * @param  list<array{string, int, int}>  $boxes  The boxes.
     * @param  string  $type  The type to find.
     * @return int|null Its place in the list.
     */
    private function find(array $boxes, string $type): ?int
    {
        $found = array_search($type, array_column($boxes, 0), true);

        return $found === false ? null : $found;
    }

    /**
     * List the boxes in part of the file.
     *
     * @param  string  $data  The bytes that hold them.
     * @param  int  $at  Where the first one starts.
     * @param  int  $end  Where the last one ends.
     * @return list<array{string, int, int}> The type, and the offset and length of the contents.
     */
    private function boxes(string $data, int $at, int $end): array
    {
        $boxes = [];

        while ($at < $end) {
            $length = $this->integer($data, $at, 4);
            $header = 8;

            // The length can follow the type, or be left out for a box that runs to the end
            if ($length === 1) {
                $length = $this->integer($data, $at + 8, 8);
                $header = 16;
            } elseif ($length === 0) {
                $length = $end - $at;
            }

            // Report a box that is shorter than its header or runs past the end
            if ($length < $header || $length > $end - $at) {
                throw new RuntimeException('The AVIF is damaged.');
            }

            $boxes[] = [substr($data, $at + 4, 4), $at + $header, $length - $header];
            $at += $length;
        }

        return $boxes;
    }

    /**
     * Write a box.
     *
     * @param  string  $type  Its four-letter type.
     * @param  string  $contents  What it holds.
     */
    private function box(string $type, string $contents): string
    {
        return pack('N', \strlen($contents) + 8).$type.$contents;
    }

    /**
     * Read a whole number, stored with its largest part first.
     *
     * @param  string  $data  The bytes.
     * @param  int  $at  Where the number starts.
     * @param  int  $size  How many bytes it takes, which can be none.
     */
    private function integer(string $data, int $at, int $size): int
    {
        $bytes = substr($data, $at, $size);

        // Report a file that breaks off
        if (\strlen($bytes) !== $size) {
            throw new RuntimeException('The AVIF breaks off.');
        }

        $number = hexdec(bin2hex($bytes));

        // Report a number too large for PHP, which no file is big enough to need
        if (! \is_int($number)) {
            throw new RuntimeException('The AVIF is damaged.');
        }

        return $number;
    }
}
