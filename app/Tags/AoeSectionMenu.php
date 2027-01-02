<?php

declare(strict_types=1);

namespace App\Tags;

use Statamic\Tags\Tags;

/**
 * The {{ aoe_section_menu }} tag: whether an area of expertise page prints its
 * section menu instead of the main menu (`navigation.aoe_section_menu`,
 * UAMS-Web/uams-statamic#2863).
 */
class AoeSectionMenu extends Tags
{
    /** Whether the section menu is switched on. */
    public function index(): bool
    {
        return config()->boolean('navigation.aoe_section_menu');
    }
}
