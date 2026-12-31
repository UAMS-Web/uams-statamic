<?php

declare(strict_types=1);

use App\Support\Redirects\DeletedEntryRedirectCapture;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Tests\Support\ContentSubmodule;
use Tests\Support\EntriesTermsAndTreesIsolatedTestCase;
use Tests\Support\NullDeletedEntryRedirectCapture;

use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;

/**
 * Where a person's contact email shows (#272): on the general profile only after someone
 * answers yes, and never on the clinical profile. Each case requests the whole page, so an
 * address in the head or the structured data is found too.
 *
 * @command  php artisan test --compact tests/Feature/People/ContactEmailVisibilityTest.php
 */
uses(EntriesTermsAndTreesIsolatedTestCase::class);

const CONTACT_EMAIL_ADDRESS = 'leonard.mccoy@example.com';

beforeEach(function (): void {
    if (! Collection::findByHandle('clinical_locations')?->mount()) {
        ContentSubmodule::reportMissing('the profile pages');
    }

    app()->instance(DeletedEntryRedirectCapture::class, new NullDeletedEntryRedirectCapture);
    withoutVite();
});

/**
 * Save an entry quietly, with its slug as its id.
 *
 * @param  array<string, mixed>  $data
 */
function saveContactEmailEntry(string $collection, string $blueprint, string $site, string $slug, array $data): void
{
    /** @var EntryInstance $entry */
    $entry = Entry::make();
    $entry->id($slug);
    $entry->collection($collection);
    $entry->blueprint($blueprint);
    $entry->locale($site);
    $entry->slug($slug);
    $entry->data($data);
    $entry->saveQuietly();
}

/** A profile page of a provider who has a contact email, with the given answer about showing it. */
function contactEmailPage(string $address, ?bool $answer): string
{
    saveContactEmailEntry('clinical_locations', 'location', 'health', 'sickbay', ['title' => 'Sickbay']);
    saveContactEmailEntry('people', 'person', 'default', 'leonard-mccoy', [
        'title' => 'Leonard McCoy',
        'searchable' => true,
        'uams_worker_query' => true,
        'uams_worker_subtype' => 'employee',
        'uams_employee_subtype' => 'regular',
        'trainee_type' => 'none',
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'clinical_locations' => ['sickbay'],
        'credentials' => ['m-d'],
        'email' => CONTACT_EMAIL_ADDRESS,
        ...($answer === null ? [] : ['email_public_query' => $answer]),
    ]);

    $html = mustBeString(get($address)->assertOk()->getContent(), $address);
    expect($html)->toContain('Leonard McCoy');

    return html_entity_decode($html);
}

it('shows the contact email on the general profile after a yes', function (): void {
    expect(contactEmailPage('/people/leonard-mccoy', true))->toContain('mailto:'.CONTACT_EMAIL_ADDRESS);
})->coversNothing();

it('keeps the contact email off the general profile until someone answers yes', function (?bool $answer): void {
    expect(contactEmailPage('/people/leonard-mccoy', $answer))->not->toContain(CONTACT_EMAIL_ADDRESS);
})->with(['no answer' => [null], 'no' => [false]])->coversNothing();

it('never shows the contact email on the clinical profile', function (?bool $answer): void {
    expect(contactEmailPage('/health/provider/leonard-mccoy', $answer))->not->toContain(CONTACT_EMAIL_ADDRESS);
})->with(['no answer' => [null], 'no' => [false], 'yes' => [true]])->coversNothing();
