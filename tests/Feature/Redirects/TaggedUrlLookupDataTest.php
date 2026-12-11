<?php

declare(strict_types=1);

use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\Redirects\Services\TaggedUrlLookupReader;
use UAMSWeb\Aether\Redirects\Support\LookupOption;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlComposer;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlLookup;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlParameter;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlRequest;

/**
 * The tagged URL lookup data loaded from the source spreadsheet (#587), read the way the
 * request form's builder reads it. A list with no options is a step the requester fills
 * with a custom value, which is how the spreadsheet's generic tables work.
 *
 * A composed source list leaves out the option values its spreadsheet exclusion table
 * names, and campaign and organizational unit are list parameters whose choices can
 * name the Term and Content lists (#1932).
 */
uses(TestCase::class);

/**
 * The builder's composer over the loaded lookup data.
 */
function lookupDataComposer(): TaggedUrlComposer
{
    return app(TaggedUrlLookupReader::class)->composer();
}

/**
 * How many published entries a lookup collection holds.
 */
function lookupDataEntryCount(string $collection): int
{
    return Entry::whereCollection($collection)
        ->filter(static fn (mixed $entry): bool => $entry instanceof StatamicEntry && $entry->published())
        ->count();
}

/**
 * The option a channel's label names.
 */
function lookupDataChannel(string $label): LookupOption
{
    foreach (lookupDataComposer()->channelOptions() as $option) {
        if ($option->label === $label) {
            return $option;
        }
    }

    throw new RuntimeException("No channel is labelled {$label}.");
}

/**
 * The id of the lookup list a title names.
 */
function lookupDataListId(string $title): string
{
    $entry = Entry::whereCollection(TaggedUrlLookup::LISTS_COLLECTION)
        ->first(static fn (mixed $entry): bool => $entry instanceof StatamicEntry && $entry->get('title') === $title);

    if (! $entry instanceof StatamicEntry) {
        throw new RuntimeException("No lookup list is titled {$title}.");
    }

    return mustBeString($entry->id(), "the {$title} list id");
}

/**
 * The option of a list that carries a value.
 */
function lookupDataOption(string $listTitle, string $value): LookupOption
{
    foreach (lookupDataComposer()->optionsOfList(lookupDataListId($listTitle)) as $option) {
        if ($option->value === $value) {
            return $option;
        }
    }

    throw new RuntimeException("The {$listTitle} list has no option valued {$value}.");
}

/**
 * The values a list offers, its members' included.
 *
 * @return list<string>
 */
function lookupDataValues(string $listTitle): array
{
    return array_map(static fn (LookupOption $option): string => $option->value, lookupDataComposer()->optionsOfList(lookupDataListId($listTitle)));
}

it('loads every lookup table that was not left out, and every non-blank row', function (): void {
    expect(lookupDataEntryCount(TaggedUrlLookup::LISTS_COLLECTION))->toBe(250)
        ->and(lookupDataEntryCount(TaggedUrlLookup::OPTIONS_COLLECTION))->toBe(2877);
})->coversNothing();

it('offers the 24 marketing channels', function (): void {
    $labels = array_map(static fn (LookupOption $option): string => $option->label, lookupDataComposer()->channelOptions());

    expect($labels)->toHaveCount(24)
        ->and($labels)->toContain('Display Advertising', 'Print Publications', 'UAMS News Release');
})->coversNothing();

it('sets a generic fallback list for every cascade step', function (): void {
    $composer = lookupDataComposer();
    $request = new TaggedUrlRequest('https://uams.edu/');

    foreach (TaggedUrlLookup::steps() as $step) {
        expect($composer->listFor($step, $request))->not->toBeNull("the {$step} step has no generic list");
    }
})->coversNothing();

it('composes a member source list from its member tables', function (): void {
    $composer = lookupDataComposer();
    $request = new TaggedUrlRequest('https://uams.edu/', lookupDataChannel('Display Advertising')->id);

    $values = array_map(static fn (LookupOption $option): string => $option->value, $composer->optionsFor('source', $request));

    expect($values)->toHaveCount(113)
        ->and($values)->toContain('google')
        ->and($values)->not->toContain('general-audio', 'youtube', 'general-print-periodicals');
})->coversNothing();

it('leaves each composed list\'s excluded values out while their own lists still offer them', function (string $composed, int $count): void {
    $list = mustBe(StatamicEntry::class, Entry::find(lookupDataListId($composed)), "the {$composed} list");
    $excluded = array_map(static fn (mixed $value): string => mustBeString($value, 'an excluded value'), (array) $list->get('excluded_values'));
    $memberValues = [];

    foreach ((array) $list->get('members') as $memberId) {
        foreach (lookupDataComposer()->optionsOfList(mustBeString($memberId, 'a member list id')) as $option) {
            $memberValues[] = $option->value;
        }
    }

    expect($excluded)->toHaveCount(26)
        ->and(lookupDataValues($composed))->toHaveCount($count)
        ->and(array_intersect($excluded, lookupDataValues($composed)))->toBe([])
        ->and(array_diff($excluded, $memberValues))->toBe([]);
})->with([
    'Display Advertising' => ['Source: Display Advertising', 113],
    'General Source List' => ['Source: General Source List', 108],
])->coversNothing();

it('offers an excluded option in its own list', function (): void {
    expect(lookupDataValues('Source: Video, Paid (Third-Party)'))->toContain('youtube', 'hulu', 'general-video');
})->coversNothing();

it('sets campaign and organizational unit up as list parameters, campaign first', function (): void {
    $parameters = array_map(
        static fn (TaggedUrlParameter $parameter): array => [$parameter->name, $parameter->source],
        lookupDataComposer()->listParameters(),
    );

    expect($parameters)->toBe([
        ['utm_campaign', lookupDataListId('Campaign')],
        ['utm_org_unit', lookupDataListId('Organizational Unit')],
    ]);
})->coversNothing();

it('offers the Term and Content lists a campaign choice names', function (): void {
    $campaign = lookupDataOption('Campaign', 'clinical-location_testimonial');
    $request = new TaggedUrlRequest('https://uams.edu/', lists: [lookupDataListId('Campaign') => $campaign->id]);

    expect(lookupDataComposer()->listFor('term', $request))->toBe(lookupDataListId('Term: Promote Clinical Locations'))
        ->and(lookupDataComposer()->listFor('content', $request))->toBe(lookupDataListId('Content: Promote Clinical > Patient Testimonial'));
})->coversNothing();

it('applies the organizational unit\'s Term list only when the campaign choice names none', function (): void {
    $campaignList = lookupDataListId('Campaign');
    $unitList = lookupDataListId('Organizational Unit');
    $unit = lookupDataOption('Organizational Unit', 'cancer-institute_myeloma-center');
    $unitTerm = lookupDataListId('Term: Winthrop P. Rockefeller Cancer Institute');

    $withoutPointer = new TaggedUrlRequest('https://uams.edu/', lists: [
        $campaignList => lookupDataOption('Campaign', 'brand_sponsor_little-rock-open')->id,
        $unitList => $unit->id,
    ]);
    $withPointer = new TaggedUrlRequest('https://uams.edu/', lists: [
        $campaignList => lookupDataOption('Campaign', 'clinical-location_testimonial')->id,
        $unitList => $unit->id,
    ]);

    expect(lookupDataComposer()->listFor('term', $withoutPointer))->toBe($unitTerm)
        ->and(lookupDataComposer()->listFor('term', $withPointer))->toBe(lookupDataListId('Term: Promote Clinical Locations'));
})->coversNothing();

it('resolves a list for every step after each channel and source', function (): void {
    $composer = lookupDataComposer();
    $walks = 0;

    foreach ($composer->channelOptions() as $channel) {
        $sources = $composer->optionsFor('source', new TaggedUrlRequest('https://uams.edu/', $channel->id));

        expect($sources)->not->toBeEmpty("the {$channel->label} channel offers no source");

        foreach ($sources as $source) {
            $steps = ['source' => $source->id];
            $walks++;

            foreach (array_slice(TaggedUrlLookup::steps(), 1) as $step) {
                $request = new TaggedUrlRequest('https://uams.edu/', $channel->id, $steps);

                expect($composer->listFor($step, $request))->not->toBeNull("{$channel->label} > {$source->label} has no {$step} list");

                // Follow the first option, as a requester picking down the cascade would
                $options = $composer->optionsFor($step, $request);
                if ($options !== []) {
                    $steps[$step] = $options[0]->id;
                }
            }
        }
    }

    // 515 channel and source pairs before #1932; the Display Advertising channel's source list now leaves out its 26 excluded values
    expect($walks)->toBe(489);
})->coversNothing();
