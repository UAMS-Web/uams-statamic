<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Punctuation
    |--------------------------------------------------------------------------
    |
    | The places on a page where WordPress sets the punctuation of a text (#2859):
    | curled quotes and apostrophes, dashes, and an ellipsis. It does so for the
    | title of a post and its content, and prints a text field as it was typed.
    |
    | A place is an element, as `tag.class` or `tag.#id`, or an element inside
    | others, with spaces between them. `true` sets its text and `false` leaves
    | it. An element in no place follows the element around it. Where an element
    | is in two places, the later one decides.
    |
    */

    'punctuation' => [

        // Titles
        'ol.breadcrumb' => true,
        'hgroup.entry-title' => true,
        'header.sr-only h1' => true,
        '.graphic-title-heading' => true,
        'a.nav-link' => true,
        'a.mobile-nav-link' => true,

        // Content, without the blocks and lists inside it
        '.entry-content' => true,
        '.uams-module' => false,
        '.card' => false,

        // The rich text of a block
        '.module-body' => true,
        '.cta-body' => true,
        '.call-out-body' => true,
        '.item-text' => true,
        '.provider-list .module-description' => true,
        '.btn-container' => false,

        // The title and the excerpt of an entry in a block or a list
        'h2.card-title' => true,
        'article.card h3.card-title' => true,
        'div.card-text' => true,
        '.link-list a.stretched-link' => true,
        '.location-name' => true,
        '.location-table th' => true,
        '.aoe-areas-within .module-title' => true,
        '.location-list h3.card-title' => true,
        '.profile-locations h3.card-title' => true,
        '.#related-resources h3' => true,
        '.#related-resources .more .lead' => true,
        '.#related-expertise h3' => true,
        '.#related-news h3' => true,

    ],

];
