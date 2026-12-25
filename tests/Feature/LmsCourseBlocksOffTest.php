<?php

declare(strict_types=1);

use Tests\TestCase;
use UAMSWeb\Aether\PageBuilder\BlockRegistry;

/**
 * The `aether-lms` course blocks stay out of the page builder until the LMS
 * collections exist in this site's content (#2331).
 *
 * The Course Progress block's fieldset names the `lms_courses` collection, so
 * registering the blocks while that collection is missing makes the Control
 * Panel's new-entry form for every page builder collection throw
 * `CollectionNotFoundException`. `config/aether-lms.php` turns them off.
 */
uses(TestCase::class);

it('leaves the LMS course blocks out of the page builder', function (): void {
    $registry = mustBe(BlockRegistry::class, app(BlockRegistry::class), 'the page-builder block registry');

    expect(config('aether-lms.features.blocks'))->toBeFalse()
        ->and($registry->handles(BlockRegistry::BLOCK))
        ->not->toContain('uamsweb_block_lms_course_list')
        ->not->toContain('uamsweb_block_lms_course_progress');
})->coversNothing();
