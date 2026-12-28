<?php

declare(strict_types=1);

use App\Services\LinkHealth\LinkTarget;
use App\Services\LinkHealth\RedirectChange;

covers(LinkTarget::class);

/**
 * Where checking one link ended (UAMS-Web/uams-statamic#172).
 *
 * @command  php artisan test --compact tests/Unit/Services/LinkHealth/LinkTargetTest.php
 */
it('carries where the redirects ended, how many there were and what they changed', function (): void {
    expect(LinkTarget::reached('/a', '/b', 2, 200))
        ->toEqual(new LinkTarget(200, '/b', 2, RedirectChange::Substantive));
});

it('carries the status alone when the address did not change', function (): void {
    expect(LinkTarget::reached('/a', '/a', 2, 200))->toEqual(new LinkTarget(200, null, null, null));
});

it('reports a cosmetic redirect only when those are reported', function (?RedirectChange $change, bool $reportCosmetic, bool $expected): void {
    expect((new LinkTarget(change: $change))->isReportedRedirect($reportCosmetic))->toBe($expected);
})->with([
    'substantive, cosmetic reported' => [RedirectChange::Substantive, true, true],
    'substantive, cosmetic not reported' => [RedirectChange::Substantive, false, true],
    'cosmetic, reported' => [RedirectChange::Cosmetic, true, true],
    'cosmetic, not reported' => [RedirectChange::Cosmetic, false, false],
    'no redirect, cosmetic reported' => [null, true, false],
    'no redirect, cosmetic not reported' => [null, false, false],
]);
