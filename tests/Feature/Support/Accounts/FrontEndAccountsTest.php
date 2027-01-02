<?php

declare(strict_types=1);

use App\Http\Middleware\CloseFrontEndAccounts;
use App\Support\Accounts\FrontEndAccounts;
use App\Tags\FrontEndAccounts as FrontEndAccountsTag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Statamic\Entries\Entry as StatamicEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Token;
use Statamic\Facades\User;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Tokens\FileToken;
use Statamic\Tokens\Handlers\LivePreview;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ContentSubmodule;
use Tests\TestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\get;
use function Pest\Laravel\withoutVite;
use function Pest\Laravel\withServerVariables;

uses(TestCase::class);

covers([FrontEndAccounts::class, FrontEndAccountsTag::class, CloseFrontEndAccounts::class]);

/**
 * UAMS-Web/uams-statamic#2947: a site has front-end accounts only when
 * `front_end_accounts.sites` names it.
 *
 * @command  php artisan test --compact tests/Feature/Support/Accounts/FrontEndAccountsTest.php
 */

/**
 * The header's account links, as the current site prints them.
 *
 * @param  bool  $signedIn  Whether someone is signed in.
 */
function headerAccountLinks(bool $signedIn): string
{
    return (string) Antlers::parse('{{ partial:layout/header/navbar/account }}', [
        'logged_in' => $signedIn,
        'logged_out' => ! $signedIn,
        'current_user' => ['name' => 'Montgomery Scott'],
    ], true);
}

/**
 * A page's HTML without the values that differ on every request.
 *
 * @param  string  $address  The page's address.
 */
function steadyPage(string $address): string
{
    withoutVite();
    $html = (string) get($address)->assertOk()->getContent();

    // A schema `@id` ends in a count of its template, and a cached node keeps the count of the page that first built it
    return (string) preg_replace(
        ['/nonce="[^"]*"/', '/\b[A-Za-z0-9]{40}\b/', '/(#[0-9a-f-]{36})-\d+"/'],
        ['nonce=""', 'TOKEN', '$1"'],
        $html
    );
}

beforeEach(function (): void {
    // Give each test its own rate-limit bucket
    withServerVariables(['REMOTE_ADDR' => '198.51.'.random_int(0, 255).'.'.random_int(1, 254)]);
});

it('ships with accounts off on every site', function (): void {
    expect(config('front_end_accounts.sites'))->toBe([])
        ->and(FrontEndAccounts::onAnySite())->toBeFalse();
});

it('has accounts only on a site that is named', function (string $site, bool $on): void {
    config(['front_end_accounts.sites' => ['inside_classifieds', 'nursing']]);
    Site::setCurrent($site);

    expect(FrontEndAccounts::onAnySite())->toBeTrue()
        ->and(FrontEndAccounts::onCurrentSite())->toBe($on)
        ->and(trim((string) Antlers::parse('{{ if {front_end_accounts} }}on{{ else }}off{{ /if }}', [], true)))
        ->toBe($on ? 'on' : 'off');
})->with([
    'a named site' => ['inside_classifieds', true],
    'the health site' => ['health', false],
    'the main site' => ['default', false],
]);

it('prints no account links where accounts are off, signed in or not', function (string $site): void {
    Site::setCurrent($site);

    expect(trim(headerAccountLinks(true)))->toBe('')
        ->and(trim(headerAccountLinks(false)))->toBe('');
})->with(['health', 'health_nicu', 'default']);

it('prints the account links where accounts are on, the health site included', function (string $site): void {
    config(['front_end_accounts.sites' => [$site]]);
    Site::setCurrent($site);

    expect(headerAccountLinks(true))->toContain('>Montgomery Scott</a>')->toContain('>Log out</a>')
        ->and(headerAccountLinks(false))->toContain('>Log in</a>');
})->with(['health', 'default']);

it('serves a member the page a guest gets where accounts are off', function (string $site, string $address): void {
    /** @var EntryQueryBuilder $query */
    $query = Entry::query();
    $query->where('site', $site);
    $query->where('uri', '/');
    $home = $query->first();

    if (! $home instanceof StatamicEntry) {
        ContentSubmodule::reportMissing("the {$site} site's home page");
    }

    $guest = steadyPage($address);

    /** @var Statamic\Auth\File\User $member */
    $member = User::make();
    $member->id('zz-accounts-member');
    $member->email('montgomery.scott@example.com');
    $member->set('name', 'Montgomery Scott');
    actingAs($member);

    expect(steadyPage($address))->toBe($guest)
        ->and($guest)->toContain('id="site-header"')
        ->and($guest)->not->toContain('site-header__account');
})->with([
    'the health site' => ['health', '/health/'],
    'the main site' => ['default', '/'],
]);

it('closes the shared account addresses while no site has accounts', function (string $address): void {
    call('POST', $address, ['email' => 'montgomery.scott@example.com'])->assertNotFound();
})->with([
    'sign in' => ['/!/auth/login'],
    'register' => ['/!/auth/register'],
    'profile' => ['/!/auth/profile'],
    'change a password' => ['/!/auth/password'],
    'ask for a reset' => ['/!/auth/password/email'],
    'reset' => ['/!/auth/password/reset'],
    'sign in with a passkey' => ['/!/auth/passkeys/auth'],
    'enroll in a course' => ['/!/aether-lms/enroll/warp-theory'],
    'complete a lesson' => ['/!/aether-lms/complete/warp-theory'],
    'take a quiz' => ['/!/aether-lms/quiz/warp-theory'],
]);

it('closes the passkey options while no site has accounts', function (): void {
    get('/!/auth/passkeys/options')->assertNotFound();
});

it('opens the shared account addresses once a site has accounts', function (string $address): void {
    config(['front_end_accounts.sites' => ['inside_classifieds']]);

    // An empty submission reaches the handler, which answers with its validation errors
    call('POST', $address)->assertRedirect();
})->with([
    'sign in' => ['/!/auth/login'],
    'ask for a reset' => ['/!/auth/password/email'],
]);

it('sends an emailed reset link on to the Control Panel while no site has accounts', function (): void {
    get('/!/auth/password/reset/reset-token-1?email=scott%40example.com')
        ->assertRedirect(route('statamic.cp.password.reset', ['email' => 'scott@example.com', 'token' => 'reset-token-1']));
});

it('leaves the sign-out address and the Control Panel sign-in open', function (): void {
    get('/!/auth/logout')->assertRedirect();
    get('/cp/auth/login')->assertOk();
});

it('closes the classifieds posting pages unless their own site has accounts', function (array $sites, int $status): void {
    config(['front_end_accounts.sites' => $sites]);

    get('/inside/classifieds/my-listings')->assertStatus($status);
})->with([
    'no site' => [[], 404],
    'another site' => [['health'], 404],
    'the classifieds site' => [['inside_classifieds'], 302],
]);

it('opens no account page where accounts are off', function (): void {
    Site::setCurrent('health');

    foreach (['pages/account_login', 'pages/account_register', 'pages/account_profile', 'pages/account_forgot_password'] as $page) {
        expect(fn (): string => View::make($page)->render())->toThrow(NotFoundHttpException::class);
    }
});

it('shows an account page in live preview, and where accounts are on', function (array $sites, bool $preview): void {
    config(['front_end_accounts.sites' => $sites]);
    Site::setCurrent('health');

    if ($preview) {
        Token::shouldReceive('find')->andReturn(new FileToken('preview-1', LivePreview::class));
        app()->instance('request', Request::create('/health/login?token=preview-1'));
    }

    expect(request()->isLivePreview())->toBe($preview)
        ->and(View::make('pages/account_forgot_password')->render())->toContain('<form');
})->with([
    'live preview' => [[], true],
    'accounts on' => [['health'], false],
]);
