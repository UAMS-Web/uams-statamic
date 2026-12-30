<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Contracts\Query\Builder;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Entry;
use Statamic\Fields\Value;
use Statamic\Tags\Parameters;
use Statamic\Tags\Tags;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContextRuntimeStack;

/**
 * Antlers tag: emit a provider's hospital affiliations as JSON-LD values for the
 * `hospitalAffiliation` property (UAMS-Web/uams-statamic#2670).
 *
 * Each `affiliations_hospital` term gives one value, from the first of these it has:
 *
 *   1. its location profile, as a `Hospital` with the location's name and URL;
 *   2. its schema object, as that object's own node;
 *   3. its own name, as a `Hospital`.
 *
 * That is the order of the term's form, where each choice hides the ones below it. A
 * location profile that is missing or not published is passed over. A term with none
 * of the three gives no value: its title is for the Control Panel only.
 *
 * Output is empty when no hospital resolves, which omits the property.
 *
 * Example:
 *   {{ schema_hospital_affiliations :hospitals="clinical_hospital_affiliation" }}
 *
 * @property Parameters $params
 */
class SchemaHospitalAffiliations extends Tags
{
    /**
     * Registered Antlers handle `{{ schema_hospital_affiliations }}`.
     *
     * @var string
     */
    protected static $handle = 'schema_hospital_affiliations';

    /**
     * Schema.org type URI of the values this tag builds itself.
     */
    private const string HOSPITAL_TYPE = 'https://schema.org/Hospital';

    /**
     * Build the JSON array of hospital values.
     *
     * @return string JSON array, or empty string when no hospital resolves
     */
    public function index(): string
    {
        // Collect one value per hospital, in the order chosen
        $values = [];

        foreach ($this->terms($this->params->get('hospitals')) as $term) {
            $value = $this->fromLocation($term)
                ?? $this->fromSchemaObject($term)
                ?? $this->fromName($term);

            if ($value !== null) {
                $values[] = $value;
            }
        }

        // Omit the property when no hospital resolved
        if ($values === []) {
            return '';
        }

        $json = json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Leave the property out when the values cannot be encoded
        return $json === false ? '' : $json;
    }

    /**
     * Read the taxonomy terms from the field value.
     *
     * @param  mixed  $raw  A terms field value, its query, one term or a list of terms
     * @return list<LocalizedTerm>
     */
    private function terms(mixed $raw): array
    {
        // Unwrap an augmented field, then run its query
        if ($raw instanceof Value) {
            $raw = $raw->value();
        }

        if ($raw instanceof Builder) {
            $raw = $raw->get();
        }

        // Treat a single term as a list of one
        $items = is_iterable($raw) ? $raw : [$raw];

        // Keep the terms only
        $terms = [];

        foreach ($items as $item) {
            if ($item instanceof Term) {
                $item = $item->inDefaultLocale();
            }

            if ($item instanceof LocalizedTerm) {
                $terms[] = $item;
            }
        }

        return $terms;
    }

    /**
     * Build the value from the term's location profile.
     *
     * @param  LocalizedTerm  $term  Hospital term
     * @return array<string, string>|null Null without a published, named location
     */
    private function fromLocation(LocalizedTerm $term): ?array
    {
        $id = $this->firstId($term, 'associated_location_profile');
        $location = $id === null ? null : Entry::find($id);

        // A location visitors cannot open is not named to search engines either
        if (! $location instanceof EntryInstance || $location->status() !== 'published') {
            return null;
        }

        $name = $this->text($location->value('title'));

        if ($name === null) {
            return null;
        }

        // The same address the location's own structured data gives
        $url = $this->text($location->value('external_website_url')) ?? $this->text($location->absoluteUrl());

        return array_filter([
            '@type' => self::HOSPITAL_TYPE,
            'name' => $name,
            'url' => $url,
        ]);
    }

    /**
     * Build the value from the schema object chosen on the term.
     *
     * @param  LocalizedTerm  $term  Hospital term
     * @return array<array-key, mixed>|null Null without a schema object that builds
     */
    private function fromSchemaObject(LocalizedTerm $term): ?array
    {
        $id = $this->firstId($term, 'schema_object');

        if ($id === null) {
            return null;
        }

        // Share the graph's record of nodes already printed, so a repeated one is a reference
        $node = json_decode(
            app(SchemaOutputService::class)->buildSchemaTemplateNodeJsonForTag(
                [$id],
                SchemaTemplateEmitContextRuntimeStack::peek()
            ),
            true
        );

        return \is_array($node) && $node !== [] ? $node : null;
    }

    /**
     * Build the value from the term's own name.
     *
     * @param  LocalizedTerm  $term  Hospital term
     * @return array<string, string>|null Null without a name
     */
    private function fromName(LocalizedTerm $term): ?array
    {
        $name = $this->text($term->value('name'));

        return $name === null ? null : [
            '@type' => self::HOSPITAL_TYPE,
            'name' => $name,
        ];
    }

    /**
     * Read the first entry id stored in a relationship field.
     *
     * @param  LocalizedTerm  $term  Hospital term
     * @param  string  $handle  Relationship field handle
     */
    private function firstId(LocalizedTerm $term, string $handle): ?string
    {
        $stored = $term->value($handle);

        return $this->text(\is_array($stored) ? reset($stored) : $stored);
    }

    /**
     * Read plain text, or null when there is none.
     *
     * @param  mixed  $value  Stored value
     */
    private function text(mixed $value): ?string
    {
        $text = \is_string($value) ? trim(strip_tags($value)) : '';

        return $text === '' ? null : $text;
    }
}
