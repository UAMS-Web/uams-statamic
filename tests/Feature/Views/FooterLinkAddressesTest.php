<?php

declare(strict_types=1);

use Statamic\Facades\Antlers;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards the footer addresses that must match WordPress's (UAMS-Web/aether-submodule-content#200).
 *
 * The expected addresses are the ones `lib/footer.php` prints in UAMS-Web/uams-2020.
 *
 * @command  php artisan test --compact tests/Feature/Views/FooterLinkAddressesTest.php
 */

/**
 * The committed multisite settings of one site.
 */
function footerSettings(string $site): Variables
{
    $settings = GlobalSet::find('uams_multisite_settings')?->in($site);

    if (! $settings instanceof Variables) {
        ContentSubmodule::reportMissing("the {$site} site's settings");
    }

    return $settings;
}

it('points the policy links at the WordPress pages in a new tab', function (string $text, string $address): void {
    $html = (string) Antlers::parse('{{ partial:layout/footer/navigation/resource }}', [
        'uams_multisite_settings' => [
            'global_footer_resource_navigation' => footerSettings('default')->get('global_footer_resource_navigation'),
        ],
    ], true);

    expect($html)->toMatch('#<a [^>]*href="'.preg_quote($address, '#').'" target="_blank"[^>]*>'.$text.'#');
})->with([
    ['Terms of Use', 'https://web.uams.edu/terms-of-use/'],
    ['Privacy Statement', 'https://web.uams.edu/privacy/'],
])->coversNothing();

it('links to the same social address as WordPress', function (string $site, string $platform, string $address): void {
    $html = (string) Antlers::parse('{{ partial:layout/footer/navigation/social/link-item :platform="platform" }}', [
        'platform' => footerSettings($site)->get($platform),
    ], true);

    expect($html)->toContain('href="'.$address.'"');
})->with([
    ['default', 'social_instagram', 'https://www.instagram.com/uamshealth/'],
    ['cancer', 'social_instagram', 'https://www.instagram.com/uamscancer/'],
    ['community_health', 'social_instagram', 'https://www.instagram.com/uams.communityhealth/'],
    ['giving', 'social_instagram', 'https://www.instagram.com/uamsgiving/'],
    ['health_literacy', 'social_instagram', 'https://www.instagram.com/uams_chl/'],
    ['health_professions', 'social_instagram', 'https://www.instagram.com/uamschp'],
    ['medicine', 'social_instagram', 'https://www.instagram.com/uams_com/'],
    ['medicine_otolaryngology', 'social_instagram', 'https://www.instagram.com/uams.ent/'],
    ['pharmacy', 'social_instagram', 'https://www.instagram.com/uamspharmacy/'],
    ['pri', 'social_instagram', 'https://www.instagram.com/uamspri/'],
    ['default', 'social_linkedin', 'https://www.linkedin.com/school/uams/'],
    ['health', 'social_linkedin', 'https://www.linkedin.com/company/uams/'],
    ['community_health', 'social_linkedin', 'https://www.linkedin.com/showcase/uams-ichi/'],
])->coversNothing();
