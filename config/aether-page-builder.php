<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Aether Page Builder settings
|--------------------------------------------------------------------------
|
| What the `uams-web/aether-page-builder` add-on needs from this application:
| the Embedded Form content security policy entries (#1969). Laravel merges this
| file over the add-on's at the top level only, so `embedded_forms` here replaces
| the add-on's default whole, and each of its keys is restated.
|
| The allowed form origins are the add-on's Control Panel setting, saved in
| `resources/addons/aether-page-builder.yaml`. With `csp_allowances` on, a page
| that shows an allowed form gets that origin in `frame-src` and `resizer_src`
| in `script-src`; every other page keeps the policy `config/security-headers.php`
| builds. The script source is the pinned file, never the bare host:
| `cdn.jsdelivr.net` serves any npm package.
|
*/

return [

    'embedded_forms' => [

        'resizer_src' => 'https://cdn.jsdelivr.net/npm/@iframe-resizer/parent@5.5.9/index.umd.js',
        'resizer_integrity' => 'sha384-V7Ws2OLvmVX9OHhKQE7gpeas2BOreYvhdNBge/zgsKG5JX1jm8dgoJ/l9kd9V/cB',

        'csp_allowances' => true,

    ],

];
