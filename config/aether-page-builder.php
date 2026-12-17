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
| that shows an allowed form gets that origin in `frame-src`; every other page
| keeps the policy `config/security-headers.php` builds. The frame resizer is
| published to this site by the add-on, so `script-src` needs nothing added.
|
*/

return [

    'embedded_forms' => [

        'csp_allowances' => true,

    ],

];
