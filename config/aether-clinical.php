<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Area of expertise section pages
    |--------------------------------------------------------------------------
    |
    | Whether an area of expertise has pages of its own for its providers,
    | locations and the like. It follows the same switch as the area's section
    | menu and header sub-brand, so the three are on or off together (see
    | `config/navigation.php`, UAMS-Web/uams-statamic#2945).
    |
    */

    'expertise_section_pages' => (bool) env('AOE_SECTION_MENU', false),

];
