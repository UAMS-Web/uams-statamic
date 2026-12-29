<?php

declare(strict_types=1);

// cspell:ignore Addl AIMLTRAINING datamining DCIM Descr exif fdiv ldf licensor Organisation useplus xap xmlns

namespace App\Services\Assets;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Reads the details people embed in an image, such as its photographer and usage terms.
 *
 * Where the three kinds of block disagree, XMP is preferred, then IPTC, then EXIF. A value
 * that is only spaces counts as absent. Damaged blocks give no details; they never throw.
 *
 * Details that no asset field holds, such as contact details and serial numbers, are not read.
 *
 * @phpstan-type Details array{
 *     title?: string,
 *     headline?: string,
 *     description?: string,
 *     alt_text?: string,
 *     extended_description?: string,
 *     creators?: list<string>,
 *     credit_line?: string,
 *     source?: string,
 *     copyright_notice?: string,
 *     copyright_owners?: list<string>,
 *     usage_terms?: string,
 *     license_url?: string,
 *     licensors?: list<string>,
 *     licensor_url?: string,
 *     suppliers?: list<string>,
 *     other_restrictions?: string,
 *     data_mining?: string,
 *     digital_source_type?: string,
 *     ai_system?: string,
 *     ai_system_version?: string,
 *     date_taken?: string,
 *     city?: string,
 *     state?: string,
 *     country?: string,
 *     coordinates?: string,
 *     keywords?: list<string>,
 *     stock_photo_number?: string,
 *     people_shown?: list<string>,
 *     model_ages?: list<string>,
 *     model_information?: string,
 *     minor_age?: string,
 *     model_release_status?: string,
 *     model_release_numbers?: list<string>,
 *     property_release_status?: string,
 *     property_release_numbers?: list<string>,
 *     artwork?: list<array{title?: string, artist?: string, copyright?: string}>
 * }
 */
class EmbeddedImageDetailsReader
{
    /**
     * The prefix used here for each XMP namespace. A file may use any prefix of its own.
     *
     * @var array<string, string>
     */
    private const array NAMESPACES = [
        'http://purl.org/dc/elements/1.1/' => 'dc',
        'http://ns.adobe.com/photoshop/1.0/' => 'photoshop',
        'http://ns.adobe.com/exif/1.0/' => 'exif',
        'http://ns.adobe.com/xap/1.0/rights/' => 'xmpRights',
        'http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/' => 'core',
        'http://iptc.org/std/Iptc4xmpExt/2008-02-29/' => 'ext',
        'http://ns.useplus.org/ldf/xmp/1.0/' => 'plus',
        'http://creativecommons.org/ns#' => 'cc',
        'http://xmp.gettyimages.com/gift/1.0/' => 'getty',
    ];

    /**
     * The namespace of the elements that give XMP its structure.
     */
    private const string RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

    /**
     * Descriptions that cameras write by themselves, which describe nothing.
     */
    private const string CAMERA_DESCRIPTION = '/^(?:(?:\w+ ){0,2}DIGITAL CAMERA|SONY DSC|DCIM\W.*|EXIF_JPEG_\w+)$/i';

    /**
     * Read the details from an image's embedded blocks.
     *
     * @param  EmbeddedMetadataBlocks  $blocks  The blocks found in the file.
     * @return array<string, mixed> The details that are present, by name.
     *
     * @phpstan-return Details
     */
    public function read(EmbeddedMetadataBlocks $blocks): array
    {
        $xmp = $this->fromXmp($this->xmpProperties((string) $blocks->xmp));
        $iptc = $this->fromIptc((string) $blocks->iptc);
        $place = array_flip(['city', 'state', 'country']);

        // Take the place from one block, so that a city never meets another place's state
        if (array_intersect_key($xmp, $place) !== []) {
            $iptc = array_diff_key($iptc, $place);
        }

        // Merge the rest field by field, the preferred kind of block first
        /** @var Details $details */
        $details = $xmp + $iptc + $this->fromExif((string) $blocks->exif);

        return $details;
    }

    /**
     * Name the details in an image's XMP properties.
     *
     * @param  array<string, mixed>  $xmp  The properties by prefixed name.
     * @return array<string, mixed>
     */
    private function fromXmp(array $xmp): array
    {
        // Prefer the newer description of the place over the three older properties
        $place = $this->structures($xmp['ext:LocationCreated'] ?? null)[0] ?? [];
        $place = $this->present([
            'city' => $this->text($place['ext:City'] ?? null),
            'state' => $this->text($place['ext:ProvinceState'] ?? null),
            'country' => $this->text($place['ext:CountryName'] ?? null),
        ]) ?: $this->present([
            'city' => $this->text($xmp['photoshop:City'] ?? null),
            'state' => $this->text($xmp['photoshop:State'] ?? null),
            'country' => $this->text($xmp['photoshop:Country'] ?? null),
        ]);

        $licensors = $xmp['plus:Licensor'] ?? null;

        return $place + $this->present([
            'title' => $this->text($xmp['dc:title'] ?? null),
            'headline' => $this->text($xmp['photoshop:Headline'] ?? null),
            'description' => $this->description($this->text($xmp['dc:description'] ?? null)),
            'alt_text' => $this->text($xmp['core:AltTextAccessibility'] ?? null),
            'extended_description' => $this->text($xmp['core:ExtDescrAccessibility'] ?? null),
            'creators' => $this->texts($xmp['dc:creator'] ?? null),
            'credit_line' => $this->text($xmp['photoshop:Credit'] ?? null),
            'source' => $this->text($xmp['photoshop:Source'] ?? null),
            'copyright_notice' => $this->text($xmp['dc:rights'] ?? null),
            'copyright_owners' => $this->names($xmp['plus:CopyrightOwner'] ?? null, 'plus:CopyrightOwnerName')
                ?: $this->texts($xmp['xmpRights:Owner'] ?? null),
            'usage_terms' => $this->text($xmp['xmpRights:UsageTerms'] ?? null),
            'license_url' => $this->url($xmp['xmpRights:WebStatement'] ?? null)
                ?? $this->url($xmp['cc:license'] ?? null),
            'licensors' => $this->names($licensors, 'plus:LicensorName'),
            'licensor_url' => $this->url($this->names($licensors, 'plus:LicensorURL')),
            'suppliers' => $this->names($xmp['plus:ImageSupplier'] ?? null, 'plus:ImageSupplierName'),
            'other_restrictions' => $this->text($xmp['plus:OtherConstraints'] ?? null),
            'data_mining' => $this->code($xmp['plus:DataMining'] ?? null),
            'digital_source_type' => $this->code($xmp['ext:DigitalSourceType'] ?? null),
            'ai_system' => $this->text($xmp['ext:AISystemUsed'] ?? null),
            'ai_system_version' => $this->text($xmp['ext:AISystemVersionUsed'] ?? null),
            'date_taken' => $this->date($xmp['photoshop:DateCreated'] ?? null)
                ?? $this->date($xmp['exif:DateTimeOriginal'] ?? null),
            'coordinates' => $this->coordinates(
                $this->xmpDegrees($xmp['exif:GPSLatitude'] ?? null),
                $this->xmpDegrees($xmp['exif:GPSLongitude'] ?? null)
            ),
            'keywords' => $this->unique([
                ...$this->texts($xmp['dc:subject'] ?? null),
                ...$this->texts($xmp['ext:Event'] ?? null),
                ...$this->texts($xmp['ext:OrganisationInImageName'] ?? null),
                ...$this->names($xmp['ext:ProductInImage'] ?? null, 'ext:ProductName'),
            ]),
            'stock_photo_number' => $this->text($xmp['plus:ImageSupplierImageID'] ?? null)
                ?? $this->text($xmp['getty:AssetID'] ?? null),
            'people_shown' => $this->unique([
                ...$this->texts($xmp['ext:PersonInImage'] ?? null),
                ...$this->names($xmp['ext:PersonInImageWDetails'] ?? null, 'ext:PersonName'),
            ]),
            'model_ages' => $this->texts($xmp['ext:ModelAge'] ?? null),
            'model_information' => $this->text($xmp['ext:AddlModelInfo'] ?? null),
            'minor_age' => $this->code($xmp['plus:MinorModelAgeDisclosure'] ?? null),
            'model_release_status' => $this->code($xmp['plus:ModelReleaseStatus'] ?? null),
            'model_release_numbers' => $this->texts($xmp['plus:ModelReleaseID'] ?? null),
            'property_release_status' => $this->code($xmp['plus:PropertyReleaseStatus'] ?? null),
            'property_release_numbers' => $this->texts($xmp['plus:PropertyReleaseID'] ?? null),
            'artwork' => array_values(array_filter(array_map(
                fn (array $work): array => $this->present([
                    'title' => $this->text($work['ext:AOTitle'] ?? null),
                    'artist' => implode('; ', $this->texts($work['ext:AOCreator'] ?? null)),
                    'copyright' => $this->text($work['ext:AOCopyrightNotice'] ?? null),
                ]),
                $this->structures($xmp['ext:ArtworkOrObject'] ?? null)
            ))),
        ]);
    }

    /**
     * Name the details in an image's IPTC block.
     *
     * @param  string  $iptc  The data sets.
     * @return array<string, mixed>
     */
    private function fromIptc(string $iptc): array
    {
        // A block that is absent or damaged gives no data sets
        $parsed = @iptcparse($iptc) ?: [];

        // Read each data set as UTF-8, whatever the file used
        $get = fn (string $number): array => array_map($this->utf8(...), $parsed["2#{$number}"] ?? []);

        return $this->present([
            'title' => $this->text($get('005')),
            'headline' => $this->text($get('105')),
            'description' => $this->description($this->text($get('120'))),
            'creators' => $this->texts($get('080')),
            'credit_line' => $this->text($get('110')),
            'source' => $this->text($get('115')),
            'copyright_notice' => $this->text($get('116')),
            'date_taken' => $this->date($get('055')),
            'city' => $this->text($get('090')),
            'state' => $this->text($get('095')),
            'country' => $this->text($get('101')),
            'keywords' => $this->unique($this->texts($get('025'))),
        ]);
    }

    /**
     * Name the details in an image's EXIF block.
     *
     * @param  string  $exif  The block from its TIFF header on.
     * @return array<string, mixed>
     */
    private function fromExif(string $exif): array
    {
        // Give the block to PHP as the small TIFF file it is
        $file = Utils::tryFopen('php://memory', 'w+b');
        fwrite($file, $exif);

        // A block that is absent or damaged gives no directories
        $parsed = @exif_read_data($file, null, true) ?: [];

        $main = \is_array($parsed['IFD0'] ?? null) ? $parsed['IFD0'] : [];
        $camera = \is_array($parsed['EXIF'] ?? null) ? $parsed['EXIF'] : [];
        $gps = \is_array($parsed['GPS'] ?? null) ? $parsed['GPS'] : [];
        $artist = $main['Artist'] ?? null;
        $copyright = $main['Copyright'] ?? null;

        return $this->present([
            'description' => $this->description($this->text($this->utf8($main['ImageDescription'] ?? null))),
            // Several names share the one value, between semicolons
            'creators' => \is_string($artist) ? $this->texts(explode(';', $this->utf8($artist))) : [],
            // A second notice, for the editor, can follow the photographer's
            'copyright_notice' => \is_string($copyright)
                ? implode('; ', $this->texts(explode("\0", $this->utf8($copyright))))
                : null,
            'date_taken' => $this->date($camera['DateTimeOriginal'] ?? null),
            'coordinates' => $this->coordinates(
                $this->exifDegrees($gps['GPSLatitude'] ?? null, $gps['GPSLatitudeRef'] ?? null),
                $this->exifDegrees($gps['GPSLongitude'] ?? null, $gps['GPSLongitudeRef'] ?? null)
            ),
        ]);
    }

    /**
     * Read the properties from an XMP packet.
     *
     * @param  string  $xmp  The packet.
     * @return array<string, mixed> Each property's text, list or structure, by prefixed name.
     */
    private function xmpProperties(string $xmp): array
    {
        // Some writers pad the packet with bytes that XML does not allow
        $xmp = trim($xmp, "\0 \r\n\t");

        // Leave out anything that declares entities, which no real packet does
        if ($xmp === '' || stripos($xmp, '<!DOCTYPE') !== false) {
            return [];
        }

        // A damaged packet leaves the document empty, so it gives no descriptions
        $document = new DOMDocument;
        @$document->loadXML($xmp, LIBXML_NONET);

        $properties = [];

        // The properties are spread over any number of top-level descriptions
        foreach ($document->getElementsByTagNameNS(self::RDF, 'RDF') as $root) {
            foreach ($this->elements($root) as $description) {
                $properties += $this->xmpStructure($description);
            }
        }

        return $properties;
    }

    /**
     * Read an element's properties, from its attributes and its children.
     *
     * @param  DOMElement  $element  A description, or a value made up of named parts.
     * @return array<string, mixed>
     */
    private function xmpStructure(DOMElement $element): array
    {
        $properties = [];

        // A short value can be written as an attribute
        foreach ($element->attributes as $attribute) {
            /** @var DOMAttr $attribute */
            $name = $this->prefixedName($attribute);

            if ($name !== null) {
                $properties[$name] = $attribute->value;
            }
        }

        foreach ($this->elements($element) as $child) {
            $name = $this->prefixedName($child);

            if ($name !== null) {
                $properties[$name] = $this->xmpValue($child);
            }
        }

        return $properties;
    }

    /**
     * The name of a property, with the prefix used here for its namespace.
     *
     * @param  DOMNode  $node  The property's element or attribute.
     * @return string|null The name, or null when nothing here reads that namespace.
     */
    private function prefixedName(DOMNode $node): ?string
    {
        // A name without a namespace has null here, which PHP 8.4 still takes as an empty key
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveStringCast
        $prefix = self::NAMESPACES[(string) $node->namespaceURI] ?? null;

        return $prefix === null ? null : "{$prefix}:{$node->localName}";
    }

    /**
     * The elements directly inside another, without the text between them.
     *
     * @param  DOMElement  $parent  The element that holds them.
     * @return list<DOMElement>
     */
    private function elements(DOMElement $parent): array
    {
        $elements = [];

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * Read one property's value.
     *
     * @param  DOMElement  $element  The property, or one item of a list.
     * @return array<array-key, mixed>|string A text, a list, or a structure by prefixed name.
     */
    private function xmpValue(DOMElement $element): array|string
    {
        // A link is written as an attribute
        if ($element->hasAttributeNS(self::RDF, 'resource')) {
            return $element->getAttributeNS(self::RDF, 'resource');
        }

        foreach ($this->elements($element) as $child) {
            // The element from RDF says what kind of value this is
            if ($child->namespaceURI === self::RDF) {
                return match ($child->localName) {
                    'Alt' => $this->xmpAlternative($child),
                    'Bag', 'Seq' => array_map($this->xmpValue(...), $this->elements($child)),
                    'Description' => $this->xmpStructure($child),
                    default => '',
                };
            }
        }

        // The rest is a structure written without a description, or plain text
        return $this->xmpStructure($element) ?: $element->textContent;
    }

    /**
     * Pick one text out of a set of translations.
     *
     * @param  DOMElement  $element  The set.
     * @return array<array-key, mixed>|string The default text, else the English one, else the first.
     */
    private function xmpAlternative(DOMElement $element): array|string
    {
        $values = [];

        foreach ($this->elements($element) as $item) {
            $language = strtolower($item->getAttribute('xml:lang'));
            $value = $this->xmpValue($item);

            // Pass over a translation that is only spaces
            if ($this->text($value) !== null) {
                $values[$language === 'x-default' ? $language : substr($language, 0, 2)] ??= $value;
            }
        }

        return $values['x-default'] ?? $values['en'] ?? Arr::first($values) ?? '';
    }

    /**
     * The structures in a value that holds one or a list of them.
     *
     * @param  mixed  $value  A property's value.
     * @return list<array<string, mixed>>
     */
    private function structures(mixed $value): array
    {
        if (! \is_array($value)) {
            return [];
        }

        /** @var list<array<string, mixed>> $structures */
        $structures = array_values(array_filter(array_is_list($value) ? $value : [$value], is_array(...)));

        return $structures;
    }

    /**
     * One named part of each structure in a value.
     *
     * @param  mixed  $value  A property's value.
     * @param  string  $part  The part's prefixed name.
     * @return list<string>
     */
    private function names(mixed $value, string $part): array
    {
        return $this->texts(array_map(
            fn (array $structure): ?string => $this->text($structure[$part] ?? null),
            $this->structures($value)
        ));
    }

    /**
     * A value as one text.
     *
     * @param  mixed  $value  A text, or a list whose first text is taken.
     * @return string|null The trimmed text, or null when it is absent or only spaces.
     */
    private function text(mixed $value): ?string
    {
        return $this->texts($value)[0] ?? null;
    }

    /**
     * A value as a list of texts.
     *
     * @param  mixed  $value  A text or a list.
     * @return list<string> The trimmed texts, without those that are only spaces.
     */
    private function texts(mixed $value): array
    {
        $texts = [];

        foreach (\is_array($value) ? $value : [$value] as $item) {
            // Trim every kind of space, and the null bytes that pad fixed-length values
            // Only a date can still hold text that is not UTF-8, and a null is no date either
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: RemoveStringCast
            $text = \is_string($item) ? (string) preg_replace('/^[\s\p{Z}\0]+|[\s\p{Z}\0]+$/u', '', $item) : '';

            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Remove repeats from a list, ignoring capital letters.
     *
     * @param  list<string>  $texts  The list.
     * @return list<string>
     */
    private function unique(array $texts): array
    {
        $unique = [];

        foreach ($texts as $text) {
            $unique[mb_strtolower($text)] ??= $text;
        }

        return array_values($unique);
    }

    /**
     * Leave out a description that the camera wrote.
     *
     * @param  string|null  $description  The description.
     */
    private function description(?string $description): ?string
    {
        return $description === null || preg_match(self::CAMERA_DESCRIPTION, $description) === 1
            ? null
            : $description;
    }

    /**
     * A value as a web address.
     *
     * @param  mixed  $value  A text, or a list whose first text is taken.
     * @return string|null The address, or null when it is not a complete `http` or `https` one.
     */
    private function url(mixed $value): ?string
    {
        $url = $this->text($value);

        return Str::isUrl($url, ['http', 'https']) ? $url : null;
    }

    /**
     * The code at the end of a term from a published list, which is written as an address.
     *
     * @param  mixed  $value  An address, or the code alone.
     */
    private function code(mixed $value): ?string
    {
        // Take what follows the last slash or colon
        return preg_match('~[^/:]+$~', $this->text($value) ?? '', $matches) === 1 ? $matches[0] : null;
    }

    /**
     * A value as a day.
     *
     * @param  mixed  $value  A date that starts with four, two and two digits.
     * @return string|null The day as `YYYY-MM-DD`, or null when it is incomplete or not a real one.
     */
    private function date(mixed $value): ?string
    {
        // The formats separate the parts by a hyphen, a colon or nothing
        if (
            preg_match('/^(\d{4})[-:]?(\d{2})[-:]?(\d{2})(?!\d)/', (string) $this->text($value), $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            return null;
        }

        return "{$parts[1]}-{$parts[2]}-{$parts[3]}";
    }

    /**
     * A latitude and longitude as one text.
     *
     * @param  float|null  $latitude  Degrees north of the equator.
     * @param  float|null  $longitude  Degrees east of Greenwich.
     * @return string|null Both to six decimal places, or null when either is absent or impossible.
     */
    private function coordinates(?float $latitude, ?float $longitude): ?string
    {
        // Zero for both is what a device writes when it does not know where it is
        if (
            $latitude === null
            || $longitude === null
            || abs($latitude) > 90
            || abs($longitude) > 180
            || ($latitude === 0.0 && $longitude === 0.0)
        ) {
            return null;
        }

        return \sprintf('%.6F, %.6F', $latitude, $longitude);
    }

    /**
     * Read an XMP coordinate, such as `34,44.7820N`.
     *
     * @param  mixed  $value  Degrees and minutes, with optional seconds, and a direction.
     */
    private function xmpDegrees(mixed $value): ?float
    {
        $pattern = '/^(\d+),(\d+(?:\.\d+)?)(?:,(\d+(?:\.\d+)?))?([NSEW])$/i';

        if (preg_match($pattern, (string) $this->text($value), $parts) !== 1) {
            return null;
        }

        return $this->degrees(array_map(floatval(...), \array_slice($parts, 1, -1)), $parts[4]);
    }

    /**
     * Read an EXIF coordinate.
     *
     * @param  mixed  $value  Degrees, minutes and seconds, each a fraction such as `4478/100`.
     * @param  mixed  $direction  `N`, `S`, `E` or `W`.
     */
    private function exifDegrees(mixed $value, mixed $direction): ?float
    {
        if (! \is_array($value) || ! \is_string($direction) || preg_match('/^[NSEW]/i', $direction) !== 1) {
            return null;
        }

        $numbers = [];

        foreach ($value as $fraction) {
            // A fraction over zero is how an unknown value is written
            if (! \is_string($fraction) || preg_match('~^\d+/0*[1-9]\d*$~', $fraction) !== 1) {
                return null;
            }

            $numbers[] = fdiv(...array_map(floatval(...), explode('/', $fraction)));
        }

        return $this->degrees($numbers, $direction);
    }

    /**
     * Combine degrees, minutes and seconds.
     *
     * @param  list<float>  $numbers  Degrees, then minutes and seconds where given.
     * @param  string  $direction  `N`, `S`, `E` or `W`.
     */
    private function degrees(array $numbers, string $direction): float
    {
        $degrees = 0.0;

        // Each number is a sixtieth of the one before it
        foreach ($numbers as $place => $number) {
            $degrees += $number / 60 ** $place;
        }

        // South and west are below zero
        return preg_match('/^[SW]/i', $direction) === 1 ? -$degrees : $degrees;
    }

    /**
     * A value as UTF-8.
     *
     * @param  mixed  $value  A text in UTF-8 or, from older programs, Windows-1252.
     * @return string The text, or an empty string when the value is not one.
     */
    private function utf8(mixed $value): string
    {
        if (! \is_string($value)) {
            return '';
        }

        return mb_check_encoding($value, 'UTF-8')
            ? $value
            : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    /**
     * Leave out the details that are absent.
     *
     * @param  array<string, mixed>  $details  The details by name.
     * @return array<string, mixed>
     */
    private function present(array $details): array
    {
        // A detail is a text or a list, and no other text or list loosely equals one of these
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: TrueToFalse
        return array_filter($details, fn (mixed $value): bool => ! \in_array($value, [null, '', []], true));
    }
}
