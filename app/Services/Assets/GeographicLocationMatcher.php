<?php

declare(strict_types=1);

namespace App\Services\Assets;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;

/**
 * Finds the geographic location that a place embedded in an image names exactly.
 *
 * A wider place than the one named is never used instead. A city needs its state too, because
 * many states have a Springdale or a Fayetteville.
 */
class GeographicLocationMatcher
{
    /**
     * Other ways to write the places on the list.
     *
     * @var array<string, string>
     */
    private const array SHORT_FORMS = [
        'ar' => 'arkansas',
        'us' => 'united states of america',
        'usa' => 'united states of america',
        'u.s.' => 'united states of america',
        'u.s.a.' => 'united states of america',
        'united states' => 'united states of america',
    ];

    /**
     * The country every listed place is in, which no record of a city or state gives.
     */
    private const string COUNTRY = 'united states of america';

    /**
     * Find the entry for a place.
     *
     * @param  string|null  $city  The city, if named.
     * @param  string|null  $state  The state or province, if named.
     * @param  string|null  $country  The country, if named.
     * @return string|null The entry's id, or null without an exact match.
     */
    public function match(?string $city, ?string $state, ?string $country): ?string
    {
        [$city, $state, $country] = array_map($this->name(...), [$city, $state, $country]);

        // Leave a place in another country
        if ($country !== '' && $country !== self::COUNTRY) {
            return null;
        }

        // Look for the most precise place named. A city must be in the state named, so a city
        // without a state matches nothing.
        $wanted = $city ?: $state ?: $country;
        $ids = [];

        foreach ($wanted === '' ? [] : EntryFacade::whereCollection('geographic_locations') as $entry) {
            if (
                // The query returns only entries; the check tells static analysis so
                // owner: @joshdaugherty, review: 2027-01-28
                // @pest-mutate-ignore: InstanceOfToTrue
                $entry instanceof Entry
                && $this->name($entry->value('title')) === $wanted
                && ($city === '' || $this->stateOf($entry) === $state)
            ) {
                $ids[] = $entry->id();
            }
        }

        // Two places with one name are no exact match
        return \count($ids) === 1 && \is_string($ids[0]) ? $ids[0] : null;
    }

    /**
     * The state a city is in, from the title of its record, such as "Lowell, Arkansas (City)".
     *
     * @param  Entry  $city  The city's entry.
     * @return string|null The state's name, or null when the title does not give one.
     */
    private function stateOf(Entry $city): ?string
    {
        $id = $city->get('schema_object');
        $record = \is_string($id) ? EntryFacade::find($id) : null;
        $title = $record instanceof Entry ? $record->value('title') : null;

        return \is_string($title) && preg_match('/, ([^,(]+) \(/', $title, $matches) === 1
            ? $this->name($matches[1])
            : null;
    }

    /**
     * Reduce a place name to the form that is compared.
     */
    private function name(mixed $name): string
    {
        $name = \is_string($name) ? mb_strtolower(trim($name)) : '';

        // Write every dash the same way, as in "Helena–West Helena". Lowercasing already made the
        // text valid UTF-8, so the replacement cannot fail; the cast is for static analysis.
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveStringCast
        $name = (string) preg_replace('/\p{Pd}/u', '-', $name);

        return self::SHORT_FORMS[$name] ?? $name;
    }
}
