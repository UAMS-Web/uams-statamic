<?php

declare(strict_types=1);

use App\Scopes\EntriesByClinicalServiceLine;
use Statamic\Facades\Scope;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The clinical service line pickers in `aether-clinical`'s `uamsweb_common_fad`
 * fieldset name `entries_by_clinical_service_line`. Statamic skips a handle it
 * cannot find, so an unregistered scope would leave both pickers offering every
 * organization.
 *
 * @covers \App\Scopes\EntriesByClinicalServiceLine
 *
 * @command  php artisan test --compact tests/Feature/Scopes/EntriesByClinicalServiceLineRegistrationTest.php
 */
it('registers the handle the clinical service line pickers name', function () {
    expect(Scope::find('entries_by_clinical_service_line'))->toBeInstanceOf(EntriesByClinicalServiceLine::class);
});
