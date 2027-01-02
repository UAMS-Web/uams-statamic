<?php

declare(strict_types=1);

// ---
// Shared attribute definition for the 'id' field used across multiple text style
// attributes
// ---
$idAttribute = [
    'type' => 'text',
    'display' => 'ID',
    'default' => null,
    'rendered' => true,
];

// ---
// Looks that the WordPress import sets and the site prints
// (UAMS-Web/uams-statamic#2962)
//
// The attributes panel shows an attribute that names styles only where one of
// them is active. No style has this name, so editors see no control for these
// looks, and the text keeps them.
// ---
$importedOnly = ['imported_only'];

$centeredAttribute = [
    'type' => 'toggle',
    'display' => 'Center the text',
    'default' => null,
    'rendered' => 'class',
    'values' => [
        'true' => 'text-center',
    ],
    'styles' => $importedOnly,
];

return [

    /*
    |--------------------------------------------------------------------------
    | Styles
    |--------------------------------------------------------------------------
    |
    | List of styles.
    |
    */

    'styles' => [

        // 'title' => [
        //     'type' => 'heading_1',
        //     'name' => 'Title',
        //     'ident' => 'T',
        //     'icon' => null,
        //     'class' => 'title',
        //     'cp_css' => 'text-decoration: underline; text-underline-offset: 0.1em; text-decoration-color: #c5ccd4',
        //     'cp_badge' => false,
        // ],

        // 'lead' => [
        //     'type' => 'paragraph',
        //     'name' => 'Lead',
        //     'ident' => 'L',
        //     'icon' => null,
        //     'class' => 'lead',
        //     'cp_css' => 'font-size: 1.25em; margin-top: -0.5em',
        //     'cp_badge' => false,
        // ],

        // 'brand' => [
        //     'type' => 'span',
        //     'name' => 'Brand Text',
        //     'ident' => 'B',
        //     'icon' => null,
        //     'class' => 'brand-text',
        //     'cp_css' => 'color: #ff269e; font-weight: 700',
        //     'cp_badge' => false,
        // ],

        // 'action' => [
        //     'type' => 'link',
        //     'name' => 'Action',
        //     'ident' => 'A',
        //     'icon' => null,
        //     'class' => 'action',
        //     'cp_css' => 'background: #737f8d; color: white; padding: 0.2em 0.5em; border-radius: 4px',
        //     'cp_badge' => false,
        // ],

        // 'square_list' => [
        //     'type' => 'unordered_list',
        //     'name' => 'Square List',
        //     'ident' => '■',
        //     'icon' => null,
        //     'class' => 'square-list',
        //     'cp_css' => 'list-style-type: square',
        //     'cp_badge' => false,
        // ],

        // 'roman_list' => [
        //     'type' => 'ordered_list',
        //     'name' => 'Roman List',
        //     'ident' => 'IV',
        //     'icon' => null,
        //     'class' => 'roman-list',
        //     'cp_css' => [
        //         '&' => 'list-style-type: upper-roman',
        //         '& ol' => 'list-style-type: lower-roman',
        //     ],
        //     'cp_badge' => false,
        // ],

        // 'two_columns' => [
        //     'type' => 'div',
        //     'name' => 'Two Columns',
        //     'ident' => '❙ ❙',
        //     'icon' => null,
        //     'class' => 'two-columns',
        //     'cp_css' => 'column-count: 2; column-gap: 16px',
        //     'cp_badge' => true,
        // ],

        // 'three_columns' => [
        //     'type' => 'div',
        //     'name' => 'Three Columns',
        //     'ident' => '❙❙❙',
        //     'icon' => null,
        //     'class' => 'three-columns',
        //     'cp_css' => 'column-count: 3; column-gap: 16px',
        //     'cp_badge' => true,
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Pins (pro only)
    |--------------------------------------------------------------------------
    |
    | List of pins.
    |
    */

    'pins' => [

        // 'icon' => [
        //     'display' => 'Icon',
        //     'icon' => 'fire-flame-burn-hot',
        //     'instructions' => 'An icon graphic.',
        //     'fields' => [
        //         'src' => [
        //             'display' => 'Icon',
        //             'type' => 'assets',
        //             'max_files' => 1,
        //             'mode' => 'list',
        //         ],
        //     ],
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Pins Path (pro only)
    |--------------------------------------------------------------------------
    |
    | The default view path for pin templates. Individual pins can override
    | this by setting their own "view" key in the pin configuration.
    |
    */

    'pins_path' => 'partials/pins',

    /*
    |--------------------------------------------------------------------------
    | Attributes (pro only)
    |--------------------------------------------------------------------------
    |
    | The attributes that can be edited through the attributes panel.
    |
    | @see https://jacksleight.dev/docs/bard-texstyle/attributes
    |
    */

    'attributes' => [

        'heading' => [
            'clearboth' => [
                'type' => 'toggle',
                'display' => 'Start below left- or right-aligned elements',
                'default' => null,
                'rendered' => 'class',
                'values' => [
                    'true' => 'clearboth',
                ],
            ],
            'centered' => $centeredAttribute,
            // The size of another level, which the WordPress import brings.
            // `classes` maps the stored value to the printed class, so any
            // other value prints none (UAMS-Web/uams-statamic#2977)
            'size' => [
                'type' => 'select',
                'display' => 'Text size',
                'default' => null,
                'rendered' => 'class',
                'options' => [
                    'h1' => 'Size of a level 1 heading',
                    'h2' => 'Size of a level 2 heading',
                    'h3' => 'Size of a level 3 heading',
                    'h4' => 'Size of a level 4 heading',
                    'h5' => 'Size of a level 5 heading',
                    'h6' => 'Size of a level 6 heading',
                ],
                'classes' => [
                    'h1' => 'h1',
                    'h2' => 'h2',
                    'h3' => 'h3',
                    'h4' => 'h4',
                    'h5' => 'h5',
                    'h6' => 'h6',
                ],
                'clearable' => true,
                'styles' => $importedOnly,
            ],
            'id' => $idAttribute,
        ],

        // 'heading_1' => [
        //     // ...
        // ],

        // 'heading_2' => [
        //     // ...
        // ],

        // 'heading_3' => [
        //     // ...
        // ],

        // 'heading_4' => [
        //     // ...
        // ],

        // 'heading_5' => [
        //     // ...
        // ],

        // 'heading_6' => [
        //     // ...
        // ],

        'paragraph' => [
            'centered' => $centeredAttribute,
            'lead' => [
                'type' => 'toggle',
                'display' => 'Larger lead text',
                'default' => null,
                'rendered' => 'class',
                'values' => [
                    'true' => 'lead',
                ],
                'styles' => $importedOnly,
            ],
            // The red box around a notice. `classes` maps the stored value to
            // the printed classes, so any other value prints none
            // (UAMS-Web/uams-statamic#2975)
            'alert' => [
                'type' => 'toggle',
                'display' => 'Red alert box',
                'default' => null,
                'rendered' => 'class',
                'values' => [
                    'true' => 'danger',
                ],
                'classes' => [
                    'danger' => 'alert alert-danger',
                ],
                'styles' => $importedOnly,
            ],
            'id' => $idAttribute,
        ],

        'unordered_list' => [
            'id' => $idAttribute,
        ],

        'ordered_list' => [
            'start' => [
                'type' => 'text',
                'display' => 'Start',
                'default' => null,
                'rendered' => true,
            ],
            'reversed' => [
                'type' => 'toggle',
                'display' => 'Reversed',
                'default' => null,
                'rendered' => true,
            ],
            'list_style' => [
                'type' => 'select',
                'display' => 'List Style',
                'default' => null,
                'rendered' => 'class',
                'options' => [
                    'decimal' => 'Number',
                    'upper-alpha' => 'Uppercase Letter',
                    'lower-alpha' => 'Lowercase Letter',
                    'upper-roman' => 'Uppercase Roman Numeral',
                    'lower-roman' => 'Lowercase Roman Numeral',
                    'outline' => 'Outline',
                ],
                'clearable' => true,
            ],
            'id' => $idAttribute,
        ],

        // 'link' => [
        //     // ...
        // ],

        'blockquote' => [
            'id' => $idAttribute,
        ],

        // 'bold' => [
        //     // ...
        // ],

        'code_block' => [
            'id' => $idAttribute,
        ],

        // 'code' => [
        //     // ...
        // ],

        'horizontal_rule' => [
            'clearboth' => [
                'type' => 'toggle',
                'display' => 'Start below left- or right-aligned elements',
                'default' => null,
                'rendered' => 'class',
                'values' => [
                    'true' => 'clearboth',
                ],
            ],
            'id' => $idAttribute,
        ],

        'image' => [
            'id' => $idAttribute,
        ],

        // 'italic' => [
        //     // ...
        // ],

        'list_item' => [
            'id' => $idAttribute,
        ],

        // 'small' => [
        //     // ...
        // ],

        // 'strike' => [
        //     // ...
        // ],

        // 'subscript' => [
        //     // ...
        // ],

        // 'superscript' => [
        //     // ...
        // ],

        // 'table_cell' => [
        //     // ...
        // ],

        // 'table_header' => [
        //     // ...
        // ],

        // 'table_row' => [
        //     // ...
        // ],

        'table' => [
            'id' => $idAttribute,
        ],

        // 'underline' => [
        //     // ...
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    |
    | Default styles that will be applied to elements with no style set. It's
    | also possible configure multiple sets of defaults to use with different
    | Bard fields, refer to the docs for more info.
    |
    */

    'defaults' => [

        // 'heading_1' => [
        //     'class' => 'heading-1',
        //     'cp_css' => null,
        //     'cp_badge' => false,
        // ],
        // 'heading_2' => [
        //     'class' => 'heading-2',
        //     'cp_css' => null,
        //     'cp_badge' => false,
        // ],
        // 'paragraph' => [
        //     'class' => 'paragraph',
        //     'cp_css' => null,
        //     'cp_badge' => false,
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    |
    | By default the class names are saved to your content. If you would prefer
    | to save the style keys instead you can change this option to "key".
    |
    */

    'store' => 'class',

];
