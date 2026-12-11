<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Statamic\Facades\Addon;
use Statamic\Facades\Antlers;
use Tests\TestCase;

use function Pest\Laravel\get;

/**
 * Pin what this site supplies for the Embedded Form content security policy entries (#1969).
 *
 * `uams-web/aether-page-builder` adds the entries on a response that renders an allowed
 * form. This site supplies the data: the option turned on, the pinned iframe-resizer
 * script, and the allowed form origins in the add-on's settings. The requests run through
 * the whole kernel, because the add-on widens the policy on `RequestHandled`, after
 * `SecurityHeaders` has written it.
 *
 * Each test declares `coversNothing()`: what it pins is configuration and the add-on's
 * behavior on it, and `SecurityHeaders` has its own suite.
 *
 * @command  php artisan test --compact tests/Feature/Http/EmbeddedFormContentSecurityPolicyTest.php
 */
uses(TestCase::class);

/** The iframe-resizer parent script the policy allows, pinned to one file. */
const EMBEDDED_FORM_CSP_TEST_RESIZER = 'https://cdn.jsdelivr.net/npm/@iframe-resizer/parent@5.5.9/index.umd.js';

/** The one form origin allowed today, read from the WordPress network setting (#1969). */
const EMBEDDED_FORM_CSP_TEST_ORIGIN = 'https://forms.appcloud.uams.edu';

beforeEach(function (): void {
    // A page that renders an Embedded Form for the given address, and a page with none. The
    // template is parsed as trusted, as a page template is: untrusted parsing runs only the
    // tags in `allowedContentTags`, which leaves `aether_embedded_form` out and renders nothing
    $probes = [
        Route::middleware(SecurityHeaders::class)->get(
            '/__embedded_form_csp_probe/form',
            fn (): string => (string) Antlers::parse(
                '{{ aether_embedded_form :url="form_url" }}{{ embed_src }}{{ /aether_embedded_form }}',
                ['form_url' => request()->query('url', '')],
                true
            )
        ),
        Route::middleware(SecurityHeaders::class)->get(
            '/__embedded_form_csp_probe/plain',
            fn (): string => 'no form here'
        ),
    ];

    // Put the probes before Statamic's already-registered catch-all route, which would
    // otherwise answer both paths with its own page
    $routes = new RouteCollection;
    foreach ($probes as $probe) {
        $routes->add($probe);
    }

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        if (! in_array($route, $probes, true)) {
            $routes->add($route);
        }
    }

    app('router')->setRoutes($routes);
});

/**
 * The response's policy with its per-request nonces replaced, so two responses compare.
 *
 * @param  string  $path  The probe path to request
 * @return string The `Content-Security-Policy-Report-Only` header, nonces normalized
 */
function embeddedFormCspTestPolicy(string $path): string
{
    // Read the report-only policy, the mode this site's configuration defaults to
    $policy = (string) get($path)->headers->get('Content-Security-Policy-Report-Only');

    // Normalize the nonces, which differ on every response
    return (string) preg_replace("/'nonce-[A-Za-z0-9+\\/=]+'/", "'nonce-x'", $policy);
}

/**
 * One directive of a policy, as its list of sources.
 *
 * @param  string  $policy  The semicolon-separated policy
 * @param  string  $name  The directive name, such as `frame-src`
 * @return list<string> The directive's sources, or an empty list when it is absent
 */
function embeddedFormCspTestSources(string $policy, string $name): array
{
    // Find the directive by its first word
    foreach (explode(';', $policy) as $part) {
        $words = preg_split('/\s+/', trim($part), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        if (($words[0] ?? null) === $name) {
            return array_slice($words, 1);
        }
    }

    return [];
}

it('turns the policy entries on, with the pinned resizer script and the allowed origin', function (): void {
    // The data this site supplies to the add-on
    expect(config('aether-page-builder.embedded_forms.csp_allowances'))->toBeTrue()
        ->and(config('aether-page-builder.embedded_forms.resizer_src'))->toBe(EMBEDDED_FORM_CSP_TEST_RESIZER)
        ->and(config('aether-page-builder.embedded_forms.resizer_integrity'))->toStartWith('sha384-')
        ->and(Addon::get('uams-web/aether-page-builder')->setting('allowed_origins'))->toBe(['forms.appcloud.uams.edu']);
})->coversNothing();

it('adds the form origin and the pinned script to a page that shows an allowed form', function (): void {
    $path = '/__embedded_form_csp_probe/form?url='.urlencode(EMBEDDED_FORM_CSP_TEST_ORIGIN.'/forms/contact');

    // The probe renders the form's frame address, so the tag ran on this page
    get($path)->assertSeeHtml(EMBEDDED_FORM_CSP_TEST_ORIGIN.'/forms/contact?embedded');

    $policy = embeddedFormCspTestPolicy($path);

    expect(embeddedFormCspTestSources($policy, 'frame-src'))->toContain(EMBEDDED_FORM_CSP_TEST_ORIGIN)
        ->and(embeddedFormCspTestSources($policy, 'script-src'))->toContain(EMBEDDED_FORM_CSP_TEST_RESIZER);

    // The script source is the one file, never the bare host, which serves any npm package
    expect(embeddedFormCspTestSources($policy, 'script-src'))->not->toContain('https://cdn.jsdelivr.net')
        ->and($policy)->not->toContain('https://cdn.jsdelivr.net;')
        ->and($policy)->not->toContain('https://cdn.jsdelivr.net ');
})->coversNothing();

it('leaves the policy of a page without an allowed form as it was', function (string $path): void {
    // The probe answers, rather than the site's own page for an unknown address
    get('/__embedded_form_csp_probe/plain')->assertOk()->assertSeeText('no form here');

    $baseline = embeddedFormCspTestPolicy('/__embedded_form_csp_probe/plain');

    // A page with no form, or with a form whose address is off the list, gains nothing
    expect($baseline)->not->toBeEmpty()
        ->and($baseline)->not->toContain(EMBEDDED_FORM_CSP_TEST_ORIGIN)
        ->and($baseline)->not->toContain(EMBEDDED_FORM_CSP_TEST_RESIZER)
        ->and(embeddedFormCspTestPolicy($path))->toBe($baseline);
})->with([
    'no form' => ['/__embedded_form_csp_probe/plain'],
    'a form off the allowed list' => ['/__embedded_form_csp_probe/form?url='.urlencode('https://forms.example.org/contact')],
    'an http form address' => ['/__embedded_form_csp_probe/form?url='.urlencode('http://forms.appcloud.uams.edu/contact')],
])->coversNothing();

it('leaves the next request narrow after a page with a form', function (): void {
    $baseline = embeddedFormCspTestPolicy('/__embedded_form_csp_probe/plain');

    // The recorded origin belongs to one response and must not leak into the next
    embeddedFormCspTestPolicy('/__embedded_form_csp_probe/form?url='.urlencode(EMBEDDED_FORM_CSP_TEST_ORIGIN.'/forms/contact'));

    expect(embeddedFormCspTestPolicy('/__embedded_form_csp_probe/plain'))->toBe($baseline);
})->coversNothing();
