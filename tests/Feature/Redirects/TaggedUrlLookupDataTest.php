<?php

declare(strict_types=1);

use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Entry;
use Tests\TestCase;
use UAMSWeb\Aether\Redirects\Services\TaggedUrlLookupReader;
use UAMSWeb\Aether\Redirects\Support\LookupOption;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlComposer;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlLookup;
use UAMSWeb\Aether\Redirects\Support\TaggedUrlRequest;

/**
 * The tagged URL lookup data loaded from the source spreadsheet (#587), read the way the
 * request form's builder reads it. A list with no options is a step the requester fills
 * with a custom value, which is how the spreadsheet's generic tables work.
 *
 * The Display Advertising source count pins a known gap: the builder cannot exclude
 * member options, so it includes the options the spreadsheet leaves out. When
 * exclusions ship and are loaded, the count drops and that test needs its new value.
 *
 * @invertsOn UAMS-Web/aether-redirects#235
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

    expect($values)->toHaveCount(139)
        ->and($values)->toContain('google');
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

    expect($walks)->toBe(515);
})->coversNothing();
