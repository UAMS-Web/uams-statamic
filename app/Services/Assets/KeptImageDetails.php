<?php

declare(strict_types=1);

// cspell:ignore xmpmeta xpacket FEFF Cehi Hzre Tczkc tdmrep useplus

namespace App\Services\Assets;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNameSpaceNode;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\Log;
use XMLWriter;

/**
 * Builds the small block of details that stays in a public image file.
 *
 * It holds who made the picture, who owns it, on what terms it may be used, and whether it
 * was made with AI. Contact details inside those are left out. Each value is read out of the
 * original and written anew, so nothing else in the original can come along with it.
 */
class KeptImageDetails
{
    /**
     * The namespaces of the properties, by the prefix each is written with.
     *
     * @var array<string, string>
     */
    private const array NAMESPACES = [
        'dc' => 'http://purl.org/dc/elements/1.1/',
        'xmpRights' => 'http://ns.adobe.com/xap/1.0/rights/',
        'plus' => 'http://ns.useplus.org/ldf/xmp/1.0/',
        'cc' => 'http://creativecommons.org/ns#',
        'Iptc4xmpExt' => 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/',
        'tdm' => 'http://www.w3.org/ns/tdmrep/',
    ];

    /**
     * The namespace of the elements that give the block its structure.
     */
    private const string RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

    /**
     * The properties to keep, and how each is written.
     *
     * A link, a true or false answer and a single word are kept only when they are one. A list of
     * names means the property describes people or companies, and only those parts of each are
     * kept. PLUS also allows an address, phone numbers and an email there.
     *
     * @var array<string, 'Alt'|'Bag'|'Seq'|'answer'|'link'|'resource'|'word'|list<string>>
     */
    private const array PROPERTIES = [
        'dc:creator' => 'Seq',
        'dc:rights' => 'Alt',
        'xmpRights:Marked' => 'answer',
        'xmpRights:Owner' => 'Bag',
        'xmpRights:UsageTerms' => 'Alt',
        'xmpRights:WebStatement' => 'link',
        'cc:license' => 'resource',
        'plus:CopyrightOwner' => ['CopyrightOwnerName', 'CopyrightOwnerID'],
        'plus:Licensor' => ['LicensorName', 'LicensorID', 'LicensorURL'],
        'plus:ImageSupplier' => ['ImageSupplierName', 'ImageSupplierID'],
        'plus:OtherConstraints' => 'Alt',
        'plus:DataMining' => 'word',
        'tdm:reservation' => 'word',
        'tdm:policy' => 'link',
        'Iptc4xmpExt:DigitalSourceType' => 'word',
    ];

    /**
     * The longest packet every format can hold, which is what one segment of a JPEG has room for.
     */
    private const int LIMIT = 65502;

    /**
     * What a value has to look like, for the kinds that are not free text.
     *
     * @var array<string, string>
     */
    private const array PATTERNS = [
        'answer' => '/^(?:true|false)$/i',
        'link' => '~^(?:https?://|www\.)\S+$~i',
        'resource' => '~^(?:https?://|www\.)\S+$~i',
        'word' => '~^[\w:/.#-]+$~',
    ];

    /**
     * Build the block for an image.
     *
     * @param  string|null  $xmp  The XMP packet the image carries.
     * @param  list<string>  $creators  Who made the picture, from whichever block says so.
     * @param  string|null  $copyrightNotice  The copyright notice, from whichever block has one.
     * @return string|null An XMP packet, or null when there is nothing to keep.
     */
    public function packet(?string $xmp, array $creators, ?string $copyrightNotice): ?string
    {
        $values = $this->read($xmp);

        // Fall back to the older blocks, which can hold these two when the packet does not
        $values['dc:creator'] = ($values['dc:creator'] ?? []) ?: $this->clean($creators);
        $values['dc:rights'] = ($values['dc:rights'] ?? []) ?: $this->clean(['x-default' => $copyrightNotice ?? '']);
        $values = array_filter($values);

        // Drop the longest value rather than cutting a license short, until the packet fits
        while ($values !== []) {
            $packet = $this->write($values);

            if (\strlen($packet) <= self::LIMIT) {
                return $packet;
            }

            $lengths = array_map(fn (array $value): int => \strlen(json_encode($value, JSON_THROW_ON_ERROR)), $values);

            // One of the lengths is always the largest, so the cast only narrows the type
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: RemoveStringCast
            $longest = (string) array_search(max($lengths), $lengths, true);
            unset($values[$longest]);

            Log::warning('A detail embedded in an image was too long to keep in the file.', ['detail' => $longest]);
        }

        return null;
    }

    /**
     * Read the properties to keep from a packet.
     *
     * @param  string|null  $xmp  The packet.
     * @return array<string, array<int|string, string|array<string, string>>> The values of each property found.
     */
    private function read(?string $xmp): array
    {
        $document = $this->parse($xmp);

        // A packet that is missing or damaged has nothing to keep
        if (! $document instanceof DOMDocument) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('rdf', self::RDF);

        foreach (self::NAMESPACES as $prefix => $namespace) {
            $xpath->registerNamespace($prefix, $namespace);
        }

        $values = [];

        foreach (self::PROPERTIES as $property => $kind) {
            // A property is an element of the image's description, or an attribute of it
            $found = $this->nodes($xpath, "//rdf:RDF/rdf:Description/{$property} | //rdf:RDF/rdf:Description/@{$property}");
            $values[$property] = [];

            // Take the first one, as other readers do
            $node = $found[0] ?? null;

            if ($node instanceof DOMAttr) {
                $values[$property] = \is_array($kind) ? [] : $this->clean([$node->value]);
            } elseif ($node instanceof DOMElement) {
                $values[$property] = \is_array($kind)
                    ? $this->parties($xpath, $node, $kind)
                    : $this->texts($xpath, $node, $kind === 'Alt');
            }

            // Drop a value that is not what the property is for, such as an email address as a link
            if (\is_string($kind) && isset(self::PATTERNS[$kind])) {
                $values[$property] = array_filter(
                    $values[$property],
                    fn (string|array $value): bool => \is_string($value) && preg_match(self::PATTERNS[$kind], $value) === 1
                );
            }
        }

        return $values;
    }

    /**
     * Parse a packet, without following anything it points to.
     *
     * @param  string|null  $xmp  The packet.
     */
    private function parse(?string $xmp): ?DOMDocument
    {
        // Packets are padded, and some writers leave zero bytes at the end
        $xmp = trim((string) $xmp, " \n\r\t\0");

        // Refuse a packet that defines entities, which no real one does
        if ($xmp === '' || stripos($xmp, '<!DOCTYPE') !== false) {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            // Look again once it is parsed, since the check above cannot read every encoding
            return $document->loadXML($xmp, LIBXML_NONET) && ! $document->doctype instanceof \DOMDocumentType ? $document : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Find nodes in a packet.
     *
     * @param  DOMXPath  $xpath  Finds nodes in the packet.
     * @param  string  $query  What to find.
     * @param  DOMElement|null  $within  The element to look in, or null for the whole packet.
     * @return array<int, DOMNameSpaceNode|DOMNode>
     */
    private function nodes(DOMXPath $xpath, string $query, ?DOMElement $within = null): array
    {
        $found = $xpath->query($query, $within);

        // Only a malformed query gives false, and none here is, so this only narrows the type
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: FalseToTrue
        return $found === false ? [] : iterator_to_array($found);
    }

    /**
     * Find elements in a packet.
     *
     * @param  DOMXPath  $xpath  Finds nodes in the packet.
     * @param  string  $query  What to find, which names elements only.
     * @param  DOMElement  $within  The element to look in.
     * @return list<DOMElement>
     */
    private function elements(DOMXPath $xpath, string $query, DOMElement $within): array
    {
        $elements = [];

        foreach ($this->nodes($xpath, $query, $within) as $node) {
            // The query finds nothing else, so this only narrows the type
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * Read the text of a property, whether it is a single value or a list.
     *
     * @param  DOMXPath  $xpath  Finds elements in the packet.
     * @param  DOMElement  $element  The property.
     * @param  bool  $byLanguage  Whether each value is for one language, which is then its key.
     * @return array<int|string, string>
     */
    private function texts(DOMXPath $xpath, DOMElement $element, bool $byLanguage): array
    {
        $texts = [];

        foreach ($this->elements($xpath, '*/rdf:li', $element) ?: [$element] as $item) {
            // Take a value of its own only, not the text of anything nested in it
            if ($item->childElementCount > 0) {
                continue;
            }

            $text = $item->getAttributeNS(self::RDF, 'resource') ?: $item->textContent;

            if ($byLanguage) {
                // Take only a real language code, such as `en-US`
                $language = $item->getAttribute('xml:lang');
                $isLanguage = \strlen($language) <= 35 && preg_match('/^[a-z]{1,8}(?:-[a-z0-9]{1,8})*$/i', $language) === 1;
                $texts[$isLanguage ? $language : 'x-default'] ??= $text;
            } else {
                $texts[] = $text;
            }
        }

        return $this->clean($texts);
    }

    /**
     * Read the named parts of each person or company a property lists.
     *
     * @param  DOMXPath  $xpath  Finds elements in the packet.
     * @param  DOMElement  $element  The property.
     * @param  list<string>  $parts  The names of the parts to keep.
     * @return array<int, array<string, string>>
     */
    private function parties(DOMXPath $xpath, DOMElement $element, array $parts): array
    {
        $parties = [];

        // Each one is a list item that holds its parts, directly or in a description of their own
        foreach ($this->elements($xpath, 'rdf:Seq/rdf:li | rdf:Bag/rdf:li', $element) as $item) {
            $party = [];

            foreach ($parts as $part) {
                $found = $this->nodes($xpath, "plus:{$part} | @plus:{$part} | rdf:Description/plus:{$part} | rdf:Description/@plus:{$part}", $item);
                $node = $found[0] ?? null;
                $party[$part] = $node instanceof DOMElement
                    ? ($node->getAttributeNS(self::RDF, 'resource') ?: $node->textContent)
                    : (string) $node?->nodeValue;

                // Leave out anything nested in the name, and a link that is an email address
                if (
                    ($node instanceof DOMElement && $node->childElementCount > 0)
                    || (str_ends_with($part, 'URL') && preg_match(self::PATTERNS['link'], trim($party[$part])) !== 1)
                ) {
                    $party[$part] = '';
                }
            }

            $parties[] = $this->clean($party);
        }

        return array_filter($parties);
    }

    /**
     * Trim values, and drop the ones that are empty or are not text.
     *
     * @template TKey of int|string
     *
     * @param  array<TKey, string>  $values  The values.
     * @return array<TKey, string>
     */
    private function clean(array $values): array
    {
        // Drop the characters XML cannot hold; a value that is not UTF-8 becomes empty
        return array_filter(
            array_map(fn (string $value): string => trim((string) preg_replace('/(?:[^\P{Cc}\n\t]|[\x{FFFE}\x{FFFF}])+/u', '', $value)), $values),
            fn (string $value): bool => $value !== ''
        );
    }

    /**
     * Write the values as a packet. The same values always give the same bytes.
     *
     * @param  array<string, array<int|string, string|array<string, string>>>  $values  The values of each property.
     */
    private function write(array $values): string
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startElement('x:xmpmeta');
        $xml->writeAttribute('xmlns:x', 'adobe:ns:meta/');
        $xml->startElement('rdf:RDF');
        $xml->writeAttribute('xmlns:rdf', self::RDF);
        $xml->startElement('rdf:Description');
        $xml->writeAttribute('rdf:about', '');

        foreach (self::NAMESPACES as $prefix => $namespace) {
            // Name only the vocabularies in use
            if (array_any(array_keys($values), fn (string $property): bool => str_starts_with($property, "{$prefix}:"))) {
                $xml->writeAttribute("xmlns:{$prefix}", $namespace);
            }
        }

        // Follow the order of the list above, not the order the original had
        foreach (self::PROPERTIES as $property => $kind) {
            if (! isset($values[$property])) {
                continue;
            }

            $xml->startElement($property);
            $this->writeValues($xml, $values[$property], $kind);
            $xml->endElement();
        }

        $xml->endElement();
        $xml->endElement();
        $xml->endElement();

        // Mark where the packet starts and ends, for programs that search a file for it
        return "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>".$xml->outputMemory().'<?xpacket end="r"?>';
    }

    /**
     * Write the values of one property.
     *
     * @param  XMLWriter  $xml  Receives them.
     * @param  array<int|string, string|array<string, string>>  $values  The values.
     * @param  string|list<string>  $kind  How the property is written.
     */
    private function writeValues(XMLWriter $xml, array $values, string|array $kind): void
    {
        // Write a single value on its own
        if (\is_string($kind) && isset(self::PATTERNS[$kind])) {
            $value = array_first($values);

            // The kinds written this way hold text only, so this only narrows the type
            // owner: @joshdaugherty, review: 2027-01-28
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $value = \is_string($value) ? $value : '';

            if ($kind === 'resource') {
                $xml->writeAttribute('rdf:resource', $value);
            } else {
                $xml->text($value);
            }

            return;
        }

        $xml->startElement(\is_array($kind) ? 'rdf:Seq' : "rdf:{$kind}");

        foreach ($values as $key => $value) {
            $xml->startElement('rdf:li');

            if (\is_array($value)) {
                // Write a person or company as its parts
                $xml->writeAttribute('rdf:parseType', 'Resource');

                foreach ($value as $part => $text) {
                    $xml->writeElement("plus:{$part}", $text);
                }
            } else {
                if ($kind === 'Alt') {
                    // A language is never a number, so the cast only narrows the type
                    // owner: @joshdaugherty, review: 2027-01-28
                    // @pest-mutate-ignore: RemoveStringCast
                    $xml->writeAttribute('xml:lang', (string) $key);
                }

                $xml->text($value);
            }

            $xml->endElement();
        }

        $xml->endElement();
    }
}
