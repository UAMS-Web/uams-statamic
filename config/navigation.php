<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Area of expertise subsection
    |--------------------------------------------------------------------------
    |
    | Whether an area of expertise is a subsection of the site. On, its pages
    | show the area's own section menu in place of the main menu and its name
    | under the logo, and the area has pages for its providers, locations and
    | the like (`aether-clinical.expertise_section_pages`, which reads the same
    | variable). Off until after launch, so an area is one page with the main
    | menu, as on WordPress (UAMS-Web/uams-statamic#2863, #2864, #2945).
    |
    */

    'aoe_section_menu' => (bool) env('AOE_SECTION_MENU', false),

];
