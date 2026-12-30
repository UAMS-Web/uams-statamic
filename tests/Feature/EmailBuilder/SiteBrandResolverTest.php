<?php

declare(strict_types=1);

use App\Services\EmailBuilder\Policy\SendingPolicy;
use App\Services\EmailBuilder\SiteBrandResolver;
use Illuminate\Support\Facades\File;
use Statamic\Assets\AssetContainer as ConcreteAssetContainer;
use Statamic\Auth\File\User as ConcreteUser;
use Statamic\Contracts\Assets\Asset;
use Statamic\Contracts\Entries\CollectionRepository;
use Statamic\Entries\Entry as ConcreteEntry;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Globals\GlobalSet as ConcreteGlobalSet;
use Statamic\Globals\Variables;
use Tests\Support\AssetReferenceSweep;
use Tests\Support\StacheIsolatedTestCase;
use Tests\Support\ThrowawayRoot;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandValues;
use UAMSWeb\Aether\EmailBuilder\Compiler\CampaignCompiler;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplate;
use UAMSWeb\Aether\EmailBuilder\Templates\EmailTemplateRegistry;
use UAMSWeb\Aether\MultisiteIdentities\Support\IdentityGlobalSet;
use UAMSWeb\Aether\MultisiteIdentities\Support\Imaging\BrandLogoRasterizer;

/**
 * Campaign emails carry each site's lockup and postal address from its identity global
 * (#2341): a newsletter compiled for a site of each `subject` kind shows that site's own
 * lockup, a sub-entity's parent lockup, the site's own mailing address and the unsubscribe
 * placeholder.
 *
 * @command php artisan test --compact tests/Feature/EmailBuilder/SiteBrandResolverTest.php
 */
uses(StacheIsolatedTestCase::class);
covers(SiteBrandResolver::class);

const EMAIL_BRAND_CONTAINER = 'email_brand_logos_probe';
const EMAIL_BRAND_DISK = 'email_brand_logos_probe_disk';
const EMAIL_BRAND_URL = 'http://localhost/email-brand-logos';

/**
 * The probe disk's root, inside this worker's throwaway testing directory.
 */
function emailBrandDiskRoot(): string
{
    return storage_path('framework/testing/email-brand/'.ThrowawayRoot::segment().'/'.EMAIL_BRAND_DISK);
}

/**
 * A logo group whose horizontal dark variant is the given file.
 *
 * @return array{horizontal: array{dark: string}}
 */
function emailBrandLogo(string $file): array
{
    return ['horizontal' => ['dark' => $file]];
}

beforeEach(function (): void {
    // Four sites in one chain: a root brand, a college under it, a department under the
    // college and a program under the department
    Site::setSites([
        'kirk' => ['name' => 'Kirk Health', 'url' => 'http://localhost/', 'locale' => 'en_US'],
        'spock' => ['name' => 'Spock College', 'url' => 'http://localhost/spock/', 'locale' => 'en_US'],
        'uhura' => ['name' => 'Uhura Department', 'url' => 'http://localhost/spock/uhura/', 'locale' => 'en_US'],
        'sulu' => ['name' => 'Sulu Program', 'url' => 'http://localhost/sulu/', 'locale' => 'en_US'],
    ]);

    // A logo container whose disk has a public address, so each logo has an absolute one
    config(['filesystems.disks.'.EMAIL_BRAND_DISK => [
        'driver' => 'local',
        'root' => emailBrandDiskRoot(),
        'url' => EMAIL_BRAND_URL,
        'visibility' => 'public',
    ]]);
    config(['aether-multisite-identities.logo_container' => EMAIL_BRAND_CONTAINER]);
    File::ensureDirectoryExists(emailBrandDiskRoot());

    $container = AssetContainer::make(EMAIL_BRAND_CONTAINER);
    if (! $container instanceof ConcreteAssetContainer) {
        throw new RuntimeException('AssetContainer::make() did not return a container.');
    }

    $container->disk(EMAIL_BRAND_DISK);
    $container->title('Email Brand Logos Probe');
    $container->save();
    foreach (['kirk.png', 'spock.png', 'uhura.png'] as $file) {
        File::put(emailBrandDiskRoot().'/'.$file, 'png probe');
        $container->makeAsset($file)->save();
    }

    // The identity global, localized down the chain
    $set = GlobalSet::make(IdentityGlobalSet::handle());
    if (! $set instanceof ConcreteGlobalSet) {
        throw new RuntimeException('GlobalSet::make() did not return a global set.');
    }

    $set->title('UAMS Multisite Settings');
    $set->sites(['kirk' => null, 'spock' => 'kirk', 'uhura' => 'spock', 'sulu' => 'uhura']);
    $set->save();

    $data = [
        'kirk' => [
            'subject' => 'root',
            'global_header_logo' => emailBrandLogo('kirk.png'),
            'mailing_address' => emailBrandAddress(),
        ],
        'spock' => ['subject' => 'major_entity', 'global_footer_logo' => emailBrandLogo('spock.png'), 'mailing_address' => emailBrandAddress()],
        'uhura' => ['subject' => 'sub_entity', 'global_footer_logo' => emailBrandLogo('uhura.png'), 'mailing_address' => emailBrandAddress()],
        'sulu' => ['subject' => 'non_entity', 'mailing_address' => emailBrandAddress()],
    ];
    foreach ($data as $handle => $values) {
        $variables = $set->makeLocalization($handle);
        if (! $variables instanceof Variables) {
            throw new RuntimeException("makeLocalization({$handle}) did not return variables.");
        }

        $variables->data($values);
        $variables->save();
    }
});

afterEach(function (): void {
    $container = AssetContainer::find(EMAIL_BRAND_CONTAINER);

    // Delete without the reference sweep, which walks every entry, term and global per delete
    AssetReferenceSweep::withoutSweep(function () use ($container): void {
        foreach (['kirk.png', 'spock.png', 'uhura.png'] as $file) {
            $container?->asset($file)?->delete();
        }

        $container?->delete();
    });

    $set = GlobalSet::findByHandle(IdentityGlobalSet::handle());
    if ($set instanceof ConcreteGlobalSet) {
        $set->delete();
    }
    File::deleteDirectory(emailBrandDiskRoot());
});

/**
 * A mailing address as the address fieldtype stores it.
 *
 * @return array<string, string>
 */
function emailBrandAddress(): array
{
    return ['street_address' => '4301 W. Markham St.', 'address_line_2' => 'Slot 600', 'city' => 'Little Rock', 'state_province_region' => 'AR', 'postal_code' => '72205', 'preset' => 'american'];
}

/**
 * A registered email template.
 */
function emailBrandTemplate(string $handle): EmailTemplate
{
    $template = app(EmailTemplateRegistry::class)->find($handle);
    if (! $template instanceof EmailTemplate) {
        throw new RuntimeException("The {$handle} template is not registered.");
    }

    return $template;
}

/**
 * The brand values the bound resolver gives a site, on the newsletter unless another template is named.
 */
function emailBrandFor(string $site, string $template = 'newsletter'): BrandValues
{
    $resolved = Site::get($site);
    if (! $resolved instanceof Statamic\Sites\Site) {
        throw new RuntimeException("No site '{$site}'.");
    }

    return app(BrandResolver::class)->resolve($resolved, emailBrandTemplate($template));
}

/**
 * Change identity values on one site's localization of the identity global.
 *
 * @param  array<string, mixed>  $values  Values to set; a null value removes the key.
 */
function emailBrandSet(string $site, array $values): void
{
    $variables = GlobalSet::findByHandle(IdentityGlobalSet::handle())?->in($site);
    if (! $variables instanceof Variables) {
        throw new RuntimeException("The site '{$site}' has no identity variables.");
    }

    foreach ($values as $key => $value) {
        $value === null ? $variables->remove($key) : $variables->set($key, $value);
    }

    $variables->save();
}

/**
 * A one-heading newsletter compiled for a site.
 */
function emailBrandCompile(string $site): string
{
    return app(CampaignCompiler::class)->compileBlocks(
        emailBrandTemplate('newsletter'),
        [['type' => 'email_heading', 'text' => 'Bridge report', 'level' => 'h2']],
        emailBrandFor($site),
        'Bridge report',
    )->html->html;
}

it('compiles a newsletter for each subject kind with its lockup, the postal address and the unsubscribe placeholder', function (string $site, ?string $logo, ?string $parent, ?string $parentLogo): void {
    $html = emailBrandCompile($site);

    // The site's own lockup, or its name alone as text
    if ($logo === null) {
        expect($html)->not->toContain('class="aeb-logo"')
            ->toMatch('/class="aeb-site-name"[^>]*>Sulu Program<\/p>/');
    } else {
        expect($html)->toContain('src="'.EMAIL_BRAND_URL.'/'.$logo.'"');
    }

    // A sub-entity names its parent entity with that entity's lockup; no other kind has one
    if ($parent === null) {
        expect($html)->not->toContain('class="aeb-parent"');
    } else {
        expect($html)->toContain('class="aeb-parent"')
            ->toContain('src="'.EMAIL_BRAND_URL.'/'.$parentLogo.'" alt="'.$parent.'"');
    }

    // The site's own mailing address, and the unsubscribe placeholder
    expect($html)->toContain('4301 W. Markham St., Slot 600')
        ->toContain('Little Rock, AR 72205')
        ->toContain('[unsubscribe]');
})->with([
    'root' => ['kirk', 'kirk.png', null, null],
    'major entity' => ['spock', 'spock.png', null, null],
    'sub-entity' => ['uhura', 'uhura.png', 'Spock College', 'spock.png'],
    'non-entity' => ['sulu', null, null, null],
]);

it('shows the site name as text, and still compiles, when the site sets no logo of its own', function (): void {
    $variables = GlobalSet::findByHandle(IdentityGlobalSet::handle())?->in('spock');
    if (! $variables instanceof Variables) {
        throw new RuntimeException('The major-entity site has no identity variables.');
    }

    $variables->remove('global_footer_logo');
    $variables->save();

    $html = emailBrandCompile('spock');

    // No inherited lockup stands in for it
    expect(emailBrandFor('spock')->logoUrl)->toBeNull()
        ->and($html)->not->toContain('class="aeb-logo"')
        ->toMatch('/class="aeb-site-name"[^>]*>Spock College<\/p>/');
});

it('leaves the postal address out, naming where to set it, when the site has no mailing address of its own', function (): void {
    $variables = GlobalSet::findByHandle(IdentityGlobalSet::handle())?->in('uhura');
    if (! $variables instanceof Variables) {
        throw new RuntimeException('The sub-entity site has no identity variables.');
    }

    $variables->remove('mailing_address');
    $variables->save();

    $brand = emailBrandFor('uhura');

    // No ancestor's address stands in for it, though every ancestor has one
    expect($brand->hasPostalAddress())->toBeFalse()
        ->and($brand->postalAddressSource)->toContain('Mailing Address')
        ->and(emailBrandCompile('uhura'))->not->toContain('Markham')
        ->and(emailBrandFor('spock')->hasPostalAddress())->toBeTrue();
});

it('names the root site as the parent when no major entity sits between', function (): void {
    emailBrandSet('spock', ['subject' => 'sub_entity']);

    $brand = emailBrandFor('uhura');

    // The college is now a sub-entity too, so the walk passes it and stops at the root
    expect($brand->parentName)->toBe('Kirk Health')
        ->and($brand->parentLogoUrl)->toBe(EMAIL_BRAND_URL.'/kirk.png');
});

it('gives a sub-entity no parent when no ancestor is the root or a major entity', function (): void {
    emailBrandSet('kirk', ['subject' => 'non_entity']);
    emailBrandSet('spock', ['subject' => 'non_entity']);

    $brand = emailBrandFor('uhura');

    expect($brand->parentName)->toBeNull()
        ->and($brand->parentLogoUrl)->toBeNull()
        ->and($brand->logoUrl)->toBe(EMAIL_BRAND_URL.'/uhura.png');
});

it('rasterizes the lockup at the email height and makes a rooted address absolute', function (): void {
    $this->mock(BrandLogoRasterizer::class)
        ->shouldReceive('fallbackUrl')
        ->once()
        ->withArgs(fn (mixed $asset, mixed $height): bool => $asset instanceof Asset && $asset->basename() === 'kirk.png' && $height === 100)
        ->andReturn('/raster/kirk.png');

    expect(emailBrandFor('kirk')->logoUrl)->toBe('http://localhost/raster/kirk.png');
});

it('carries the fundraising opt-out language on the fundraising template only', function (): void {
    app()->instance(SendingPolicy::class, new SendingPolicy(['fundraising_notices' => ['Reply to opt out.']]));

    expect(emailBrandFor('kirk', 'fundraising')->notices)->toBe(['Reply to opt out.'])
        ->and(emailBrandFor('kirk')->notices)->toBe([]);
});

it('gives a site with no identity global only its name', function (): void {
    $set = GlobalSet::findByHandle(IdentityGlobalSet::handle());
    if ($set instanceof ConcreteGlobalSet) {
        $set->delete();
    }

    $brand = emailBrandFor('spock');

    expect($brand->siteName)->toBe('Spock College')
        ->and($brand->logoUrl)->toBeNull()
        ->and($brand->parentName)->toBeNull()
        ->and($brand->hasPostalAddress())->toBeFalse()
        ->and($brand->postalAddressSource)->toContain('Mailing Address');
});

it('authors and previews a campaign on a site of each subject kind in the shipped collection', function (string $site, string $name, ?string $logo): void {
    // The add-on ships the campaigns collection on every site; this site creates none. It makes
    // the collection once, on first use, from the sites configured then; a site's sites are fixed
    // at boot, but this test sets its own after boot, so it resolves the repository afresh
    app()->forgetInstance(CollectionRepository::class);
    Collection::clearResolvedInstance(CollectionRepository::class);
    $collection = Collection::findByHandle('campaigns');
    if (! $collection instanceof Statamic\Entries\Collection) {
        throw new RuntimeException('No campaigns collection.');
    }

    expect($collection->sites())->toContain($site);

    $entry = Entry::make();
    if (! $entry instanceof ConcreteEntry) {
        throw new RuntimeException('Statamic made no entry.');
    }

    $entry->id('email-brand-campaign-'.$site);
    $entry->collection('campaigns');
    $entry->blueprint('newsletter');
    $entry->locale($site);
    $entry->slug('bridge-report-'.$site);
    $entry->data(['title' => 'Bridge report', 'subject' => 'Bridge report', 'email_builder' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'All decks report ready.']]]]]);
    $entry->save();

    // The Control Panel's preview of it shows the site's own name, lockup and address
    $user = User::make();
    if (! $user instanceof ConcreteUser) {
        throw new RuntimeException('Statamic made no user.');
    }

    $user->id('email-brand-previewer');
    $user->email('uhura@example.test');
    $user->makeSuper();
    $preview = cp_route('aether-email-builder.preview.email', ['id' => 'email-brand-campaign-'.$site]);
    if (! is_string($preview)) {
        throw new RuntimeException('There is no preview route.');
    }

    $html = (string) $this->actingAs($user)->get($preview)->assertOk()->getContent();
    expect($html)->toContain('All decks report ready.')
        ->toMatch('/class="aeb-site-name"[^>]*>'.preg_quote($name, '/').'<\\/p>/')
        ->toContain('4301 W. Markham St., Slot 600');
    $logo === null
        ? expect($html)->not->toContain('class="aeb-logo"')
        : expect($html)->toContain('src="'.EMAIL_BRAND_URL.'/'.$logo.'"');
})->with([
    'root' => ['kirk', 'Kirk Health', 'kirk.png'],
    'major entity' => ['spock', 'Spock College', 'spock.png'],
    'sub-entity' => ['uhura', 'Uhura Department', 'uhura.png'],
    'non-entity' => ['sulu', 'Sulu Program', null],
]);
