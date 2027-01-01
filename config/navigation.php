<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Area of expertise section menu
    |--------------------------------------------------------------------------
    |
    | Whether an area of expertise page replaces the main menu with that area's
    | own section menu. Off until after launch, so those pages show the main
    | site menu as WordPress does (UAMS-Web/uams-statamic#2863, #2864).
    |
    */

    'aoe_section_menu' => (bool) env('AOE_SECTION_MENU', false),

];
