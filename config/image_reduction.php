<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Containers
    |--------------------------------------------------------------------------
    |
    | Handles of the asset containers whose oversized images are reduced when
    | they are uploaded, replaced or imported. An image in any other container
    | is stored exactly as it arrives.
    |
    */

    'containers' => ['images'],

    /*
    |--------------------------------------------------------------------------
    | Size to cover
    |--------------------------------------------------------------------------
    |
    | An image is reduced until it only just covers this width and height, in
    | pixels. This is not a box the image is fitted inside: a 10000 x 4000
    | image becomes 9600 x 3840. An image that is already at or below either
    | dimension is not touched.
    |
    | These are the largest width and height any view asks Glide for, so raise
    | them when a view needs a larger image.
    |
    */

    'width' => 5120,
    'height' => 3840,

    /*
    |--------------------------------------------------------------------------
    | Quality
    |--------------------------------------------------------------------------
    |
    | The quality, from 1 to 100, a reduced JPEG or WebP image is saved at.
    | PNG is lossless and does not use it.
    |
    */

    'quality' => 85,

];
