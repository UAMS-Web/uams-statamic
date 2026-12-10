<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;
use Tests\TestCase;
use UAMSWeb\Aether\Shared\Http\OutboundUrlGuard;
use UAMSWeb\Aether\Shared\Rules\BaseValidationRule;

uses(TestCase::class);

/**
 * `OutboundUrlGuard` and `BaseValidationRule` are served by the `aether-shared` add-on, not the site (UAMS-Web/uams-statamic#1926).
 *
 * The site's copies were deleted when every call site moved to the add-on's namespaces. These fail
 * the moment a copy of either class is declared under `app/` again, or a file names the site's
 * old namespace, so the two homes cannot drift apart. The declaration scan is first shown finding
 * a class that does live in the site, since a scan that finds nothing would pass either way.
 *
 * @command  php artisan test --compact tests/Feature/Addons/SharedGuardAndRuleHomeTest.php
 */

/**
 * The site files under `app/` that declare a class, interface, trait or enum with the given short name.
 *
 * @return list<string> Paths relative to the site root, with forward slashes.
 */
function sharedHomeDeclarationsOf(string $shortName): array
{
    $found = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php')->contains($shortName) as $file) {
        $tokens = token_get_all($file->getContents());

        foreach ($tokens as $index => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }

            // The next non-whitespace token is the declared name
            $next = $tokens[$index + 1] ?? null;
            $name = is_array($next) && $next[0] === T_WHITESPACE ? ($tokens[$index + 2] ?? null) : $next;

            if (is_array($name) && $name[0] === T_STRING && $name[1] === $shortName) {
                $found[] = str_replace('\\', '/', substr((string) $file->getRealPath(), strlen(base_path()) + 1));
            }
        }
    }

    return $found;
}

it('finds a class the site does declare, so an empty scan means absence', function (): void {
    expect(sharedHomeDeclarationsOf('OutboundUrlEgressGuard'))->toBe(['app/Support/Http/OutboundUrlEgressGuard.php']);
})->coversNothing();

it('declares neither class anywhere under app/', function (string $shortName): void {
    expect(sharedHomeDeclarationsOf($shortName))->toBe([]);
})->with(['OutboundUrlGuard', 'BaseValidationRule'])->coversNothing();

it('loads each class from the aether-shared add-on, and nothing from the site\'s old namespace', function (string $shared, string $old): void {
    if (! class_exists($shared)) {
        throw new RuntimeException("The add-on's {$shared} does not autoload.");
    }

    $file = (string) (new ReflectionClass($shared))->getFileName();

    expect(str_replace('\\', '/', $file))->toContain('/vendor/uams-web/aether-shared/src/')
        ->and(class_exists($old))->toBeFalse();
})->with([
    'the guard' => [OutboundUrlGuard::class, 'App\\Support\\Http\\OutboundUrlGuard'],
    'the rule' => [BaseValidationRule::class, 'App\\Rules\\BaseRules\\BaseValidationRule'],
])->coversNothing();

it('names neither class by the site\'s old namespace in any site or test file', function (): void {
    $old = ['App\\Support\\Http\\OutboundUrlGuard', 'App\\Rules\\BaseRules\\BaseValidationRule'];
    $hits = [];

    $directories = array_map(base_path(...), ['app', 'bootstrap', 'config', 'database', 'routes', 'tests']);

    foreach (Finder::create()->files()->in($directories)->name('*.php') as $file) {
        // Collapse a doubled backslash so a name written inside a PHP string counts too
        $contents = str_replace('\\\\', '\\', $file->getContents());

        foreach ($old as $name) {
            if (preg_match('/'.preg_quote($name, '/').'(?![A-Za-z0-9_])/', $contents) === 1) {
                $hits[] = str_replace('\\', '/', substr((string) $file->getRealPath(), strlen(base_path()) + 1));
            }
        }
    }

    // This file names both on purpose, as the strings it searches for, so it is the scan's control
    $self = 'tests/Feature/Addons/SharedGuardAndRuleHomeTest.php';

    expect($hits)->toBe([$self, $self]);
})->coversNothing();
