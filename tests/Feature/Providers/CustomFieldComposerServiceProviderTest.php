<?php

declare(strict_types=1);

use App\Http\View\Composers\CustomFieldComposer;
use App\Providers\CustomFieldComposerServiceProvider;
use Illuminate\Support\Facades\View;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Http\View\Composers\JavascriptComposer;
use Tests\TestCase;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(CustomFieldComposerServiceProvider::class);

/**
 * The provider attaches CustomFieldComposer to the views Statamic's JavascriptComposer composes.
 *
 * Mutation: the #1411 record measured one mutant, the `View::composer()` call, uncovered (#870).
 * What the composer does is covered in tests/Feature/Http/View/Composers/CustomFieldComposerTest.php.
 *
 * @command  php artisan test --compact tests/Feature/Providers/CustomFieldComposerServiceProviderTest.php
 */
it('attaches the custom field composer to the Control Panel script views when it boots', function (): void {
    View::shouldReceive('composer')
        ->once()
        ->with(JavascriptComposer::VIEWS, CustomFieldComposer::class);

    new CustomFieldComposerServiceProvider(app())->boot();
});
