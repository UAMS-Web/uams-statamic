<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Containers
    |--------------------------------------------------------------------------
    |
    | Handles of the asset containers whose images are converted to sRGB,
    | optimized and cleaned of private embedded details when they are uploaded,
    | replaced or imported. `config/image_reduction.php` says which of them
    | have their size limited too.
    |
    */

    'containers' => ['images', 'portraits', 'portraits_wide'],

    /*
    |--------------------------------------------------------------------------
    | Program directory
    |--------------------------------------------------------------------------
    |
    | The directory that holds `jpegoptim`, `optipng` and `gifsicle`. Leave it
    | empty where the web server finds them on its own path. A program that is
    | missing is skipped with a logged warning.
    |
    */

    'program_directory' => env('IMAGE_PROGRAM_DIRECTORY', ''),

    /*
    |--------------------------------------------------------------------------
    | Time limit
    |--------------------------------------------------------------------------
    |
    | How many seconds each program may take on one image before it is stopped
    | and the image is stored without it.
    |
    */

    'timeout' => 60,

];
