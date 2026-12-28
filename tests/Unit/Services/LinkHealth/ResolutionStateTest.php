<?php

declare(strict_types=1);

use App\Services\LinkHealth\ResolutionState;

covers(ResolutionState::class);

/**
 * Which internal outcomes are broken links (UAMS-Web/uams-statamic#172).
 *
 * @command  php artisan test --compact tests/Unit/Services/LinkHealth/ResolutionStateTest.php
 */
it('marks exactly the states where a visitor reaches no page as broken', function (): void {
    $broken = array_values(array_filter(
        ResolutionState::cases(),
        static fn (ResolutionState $state): bool => $state->isBroken(),
    ));

    expect($broken)->toBe([
        ResolutionState::Missing,
        ResolutionState::Unpublished,
        ResolutionState::MissingFile,
        ResolutionState::RedirectLoop,
    ]);
});
