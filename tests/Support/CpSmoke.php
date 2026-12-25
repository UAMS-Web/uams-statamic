<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Control Panel browser-smoke helpers (issue UAMS-Web/uams-statamic-archive#852)
|--------------------------------------------------------------------------
|
| Reusable building blocks for headless CP smoke tests. A fieldtype smoke is
| then three steps: seed a CP user, render the field on a real CP page, and
| assert a clean console.
|
|   $user = seedCpSuperUser($email, $password);
|   $page = loginToCp($email, $password)
|       ->navigate('/cp/collections/<handle>/entries/create/default')
|       ->assertSee('My Field');
|   assertNoAppJavaScriptErrors($page);   // ignores benign browser noise
|
| These are plain global functions (not a trait) so they compose with the
| pest-plugin-browser `visit()` fluent API. Loaded via tests/Pest.php.
|
*/

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Pest\Browser\Api\ArrayablePendingAwaitablePage;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Api\Webpage;
use Pest\Browser\Playwright\Playwright;
use Statamic\Facades\Stache;
use Statamic\Facades\User;

/**
 * Console messages that are browser noise rather than application errors, and
 * so must not fail a smoke. The ResizeObserver "loop" message is emitted by
 * Chromium for virtually any app that observes element size (Statamic's CP
 * does) and signals nothing actionable — it is the canonical false positive.
 *
 * Add to this list only with a comment justifying why the message is benign.
 *
 * @return array<int, string> Substrings; a console error matching any is dropped.
 */
function benignConsolePatterns(): array
{
    return [
        // https://stackoverflow.com/q/49384120 — harmless ResizeObserver timing notice.
        'ResizeObserver loop',
    ];
}

/**
 * Seed a throwaway Control Panel super user and make it resolvable by the
 * in-process HTTP server (which shares this process but dispatches against a
 * Stache snapshot, so a refresh is required after writing the user file).
 *
 * The caller owns cleanup: `$user->delete()` in afterEach.
 *
 * @param  string  $email  Unique email for the user (use a per-test value).
 * @param  string  $password  Plain-text password to log in with.
 * @return Statamic\Contracts\Auth\User The saved user.
 */
function seedCpSuperUser(string $email, string $password)
{
    /** @var Statamic\Auth\User $user */
    $user = User::make();
    $user->email($email);
    $user->makeSuper();
    $user->password($password);
    $user->save();

    Stache::refresh();

    return $user;
}

/**
 * The `localStorage` key Statamic's LicensingAlert component reads when it mounts.
 * It holds the time in milliseconds until which the alert stays closed.
 */
const CP_LICENSING_ALERT_SNOOZE_KEY = 'statamic.snooze_license_banner';

/**
 * The script that snoozes the licensing alert for a day, through the key its Snooze
 * button writes (the button itself snoozes a day on a test domain). Run it on any Control Panel origin page before the page that would show the
 * alert loads, because the alert reads the key only once, when it mounts.
 *
 * @return string JavaScript for `$page->script()`.
 */
function cpLicensingAlertSnoozeScript(): string
{
    return 'localStorage.setItem('.json_encode(CP_LICENSING_ALERT_SNOOZE_KEY).', String(Date.now() + 86400000))';
}

/**
 * Lift Statamic's Control Panel login throttle for the rest of this test.
 *
 * Statamic sends `POST /cp/auth/login` through `throttle:statamic.cp.auth`, which allows four
 * attempts a minute from one IP address. Every browser test logs in from 127.0.0.1, and the
 * limiter's counter lives in the file cache the tests share, so a shard that logs in more than
 * four times in a minute (retries included) gets `ThrottleRequestsException: Too Many Attempts.`
 * from whichever test logs in next (#2262). Redefining the named limiter as unlimited removes
 * that dependence on timing. The test application is rebuilt for every test, so the change
 * lasts only for the test that calls this. No browser test exercises the throttle itself.
 */
function liftCpLoginThrottle(): void
{
    RateLimiter::for('statamic.cp.auth', static fn (): Limit => Limit::none());
}

/**
 * Drive the real CP login form and land on the dashboard. Returns the page so
 * the caller can navigate on to the surface under test.
 *
 * The CP login is a Vue component (Statamic's Login.vue) whose
 * `<form @submit.prevent>` submits the reactive `email`/`password` model — not
 * the raw POST body — so each value must reach the *bound* input, and the submit
 * must settle, before we assert. Two races made this flaky (UAMS-Web/uams-statamic-archive#1009), both guarded
 * here:
 *
 *  1. Field mis-targeting. The pest-plugin-browser fuzzy field guesser resolves
 *     `fill('password', …)` to `[name="password"]` only once Vue has rendered it;
 *     on a cold mount it raced and fell back to a text match, dropping the
 *     password into the autofocused email field (empty password ->
 *     "Authentication failed"). Explicit `input[name="…"]` selectors make
 *     Playwright auto-wait for the real input, so the value always lands in the
 *     bound field; a bounded retry covers any residual cold-mount miss.
 *  2. Redirect timing. press()/click() does not await the submit round-trip +
 *     redirect, and assertPathIs() reads the URL synchronously, so asserting the
 *     dashboard immediately races the redirect. cpReachedPath() waits for it.
 *
 * It also snoozes Statamic's trial-mode licensing alert before logging in, so no
 * Control Panel page this browser opens afterwards shows it (#507). The alert is
 * a modal that opens several seconds after a page loads; a fill() made while it
 * is open reports success and types into nothing, because focus is in the modal.
 *
 * Returns the page object this helper owns — the one visit() handed back —
 * rather than whatever the trailing assertion returns.
 *
 * pest-plugin-browser annotates PendingAwaitablePage as
 * `@mixin Webpage|AwaitableWebpage` while its fluent assertions actually hand
 * back an AwaitableWebpage, so PHPStan resolves those returns to Webpage and the
 * runtime value fails a declared `: Webpage`. This is NOT a 5.x change — v4.3.1
 * and v5.0.0 are byte-identical here; UAMS-Web/uams-statamic-archive#1623's typing sweep added a `: Webpage`
 * that could never be satisfied, and these four smokes threw
 * `TypeError: … AwaitableWebpage returned` from 2026-07-17 until it was fixed.
 * Nothing surfaced it because the browser suite runs in no active gate (see
 * UAMS-Web/uams-statamic-archive#1727). Do not "restore" the Webpage return type on a future typing pass:
 * not chaining off the assertion is what keeps the signature honest at both
 * the static and runtime levels.
 *
 * @param  string  $email  The seeded user's email.
 * @param  string  $password  The seeded user's plain-text password.
 */
function loginToCp(string $email, string $password): PendingAwaitablePage
{
    // Keep the shard's earlier logins from throttling this one (#2262)
    liftCpLoginThrottle();

    $page = visit('/cp/auth/login');

    // Snooze the licensing alert before any Control Panel page mounts it (#507)
    $page->script(cpLicensingAlertSnoozeScript());

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $page->fill('input[name="email"]', $email)
            ->fill('input[name="password"]', $password)
            ->press('Continue');

        if (cpReachedPath($page, '/cp/dashboard')) {
            break;
        }
        // Login didn't take (cold-mount race) — we're back on the login form; retry.
    }

    $page->assertPathIs('/cp/dashboard');

    return $page;
}

/**
 * Poll the live page URL until its path matches the target, returning whether it
 * did within the timeout.
 *
 * The browser, the in-process HTTP server, and the test all share one Amp event
 * loop, so each wait() both pauses *and* lets the loop serve the in-flight
 * request — which is what lets a post-submit redirect actually land. We poll
 * rather than assert synchronously (a synchronous read races the redirect, UAMS-Web/uams-statamic-archive#1009).
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page returned from visit()/navigate().
 */
function cpReachedPath($page, string $path, float $timeoutSeconds = 10.0): bool
{
    $interval = 0.1;

    for ($waited = 0.0; ; $waited += $interval) {
        if ((parse_url($page->url(), PHP_URL_PATH) ?? '') === $path) {
            return true;
        }

        if ($waited >= $timeoutSeconds) {
            return false;
        }

        $page->wait($interval);
    }
}

/**
 * Wait for the given text to appear on the page, then assert it.
 *
 * Control Panel fieldtypes are Vue components that mount and render their labels
 * *after* the page load event, so a bare assertSee() right after navigate() can
 * race that client render (e.g. the Leaflet-backed `gps` picker's "Paste
 * Coordinates"). Something has to retry.
 *
 * That retry is ALREADY the plugin's job, and this helper's only remaining
 * purpose is to bound it honestly. `$page` is an AwaitableWebpage, whose
 * __call() routes every method not in `nonAwaitableMethods` through
 * Execution::waitForExpectation() whenever Playwright::timeout() > 1000 — and
 * tests/Pest.php sets 30_000 for everything ->in('Browser'), so the gate is
 * open. waitForExpectation() re-runs the assertion until it passes or its window
 * closes, ticking the shared Amp event loop between attempts (Execution::tick()
 * is delay(0)) exactly as an explicit wait() would. So the component still gets
 * its chance to mount.
 *
 * We scope Playwright's timeout to $timeoutSeconds for the single call, making
 * that window BE the declared bound, and restore it afterwards.
 *
 * DO NOT reintroduce an outer polling loop here. The previous implementation
 * counted its own iterations against a fixed 0.1s interval, on the assumption —
 * stated in this docblock, and wrong — that "assertSee() is synchronous: it
 * checks the DOM once and fails immediately". That is true of Webpage::assertSee(),
 * but NOT at this call site, where AwaitableWebpage wraps it in the retry above.
 * Playwright's Frame.querySelector does not auto-wait (verified in the pinned
 * 1.61.1 coreBundle: it races a single selectors.query() rather than using
 * retryWithProgressAndBackoff), so a failing assertSee() throws in milliseconds
 * and waitForExpectation() simply spins on it for the whole 30s window. Each
 * iteration therefore cost ~30s, not ~0.1s, and reaching $waited >= 10.0 took
 * ~101 of them: a missing string was reported after roughly 50 MINUTES rather
 * than the declared ten seconds, which reads as a wedged run, not a failure (UAMS-Web/uams-statamic-archive#1854).
 *
 * A passing lookup is unaffected — measured on a quiet machine, all three call
 * sites hit on the first attempt in 0.63s / 0.84s / 2.37s, well inside the 10s
 * default.
 *
 * Note the plugin bypasses its retry entirely when the window is <= 1000ms, so a
 * $timeoutSeconds at or below 1.0 degrades to a single synchronous check. That is
 * still bounded, but it will race an async render — pass more than a second when
 * waiting on one.
 *
 * Returns nothing: the caller already holds the page, and returning the
 * assertion's own result would inherit the upstream type mismatch described on
 * loginToCp(). Chain further assertions off the page you passed in.
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page returned from visit()/navigate().
 * @param  float  $timeoutSeconds  Wall-clock bound for the whole lookup.
 */
function waitToSee($page, string $text, float $timeoutSeconds = 10.0): void
{
    $previousTimeout = Playwright::timeout();

    Playwright::setTimeout((int) round($timeoutSeconds * 1000));

    try {
        $page->assertSee($text);
    } finally {
        Playwright::setTimeout($previousTimeout);
    }
}

/**
 * Drop known-benign browser noise (see benignConsolePatterns) from a list of
 * JavaScript error messages, keeping every other message in its order.
 *
 * @param  list<string>  $messages  Error messages, as pageJavaScriptErrorMessages() returns them.
 * @return list<string> The messages that matched no benign pattern.
 */
function withoutBenignConsoleMessages(array $messages): array
{
    $patterns = benignConsolePatterns();

    return array_values(array_filter(
        $messages,
        static fn (string $message): bool => ! array_any(
            $patterns,
            static fn (string $pattern): bool => str_contains($message, $pattern),
        ),
    ));
}

/**
 * Every JavaScript error message the browser plugin collected for the page.
 *
 * Read from `Page::javaScriptErrors()`, the list the plugin's own
 * assertNoJavaScriptErrors() reads. Since pest-plugin-browser 5.3.0 the plugin
 * collects errors on the PHP side, so the in-page `window.__pestBrowser.jsErrors`
 * buffer earlier versions kept is no longer filled and must not be read.
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page returned from visit()/navigate().
 * @return list<string> The collected messages, in the order they were reported.
 *
 * @throws InvalidArgumentException When $page is a wrapper that exposes no single page.
 */
function pageJavaScriptErrorMessages($page): array
{
    if (! $page instanceof AwaitableWebpage && ! $page instanceof PendingAwaitablePage) {
        throw new InvalidArgumentException(sprintf(
            'pageJavaScriptErrorMessages() needs the page from visit() or a chained call on it, got %s.',
            get_debug_type($page),
        ));
    }

    return array_values(array_map(
        static fn (array $error): string => $error['message'],
        $page->page()->javaScriptErrors(),
    ));
}

/**
 * Assert the page logged no JavaScript errors, ignoring known-benign browser
 * noise (see benignConsolePatterns). Any other error still fails the test,
 * and the failure names every message that was not ignored.
 *
 * @param  AwaitableWebpage|Webpage|PendingAwaitablePage|ArrayablePendingAwaitablePage  $page  The page returned from visit()/navigate().
 */
function assertNoAppJavaScriptErrors($page): void
{
    $errors = withoutBenignConsoleMessages(pageJavaScriptErrorMessages($page));

    expect($errors)->toBeEmpty(sprintf(
        'Expected no JavaScript errors on the page, ignoring benign browser notices, but found %d: %s',
        count($errors),
        implode(', ', $errors),
    ));
}
