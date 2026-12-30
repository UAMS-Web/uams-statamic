<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Tests\TestCase;
use UAMSWeb\Aether\Lms\Certificates\CertificateDocument;
use UAMSWeb\Aether\Lms\Certificates\Certificates;
use UAMSWeb\Aether\Lms\Records\IssuedCertificate;

/**
 * The site's course certificate settings (#2572).
 *
 * `config/aether-lms.php` replaces the add-on's whole `certificates` group,
 * because Laravel merges only the top level, so a setting left out is lost.
 */
uses(TestCase::class);

/**
 * The certificate settings a configuration file gives, with one environment value set while it is read.
 *
 * @param  string  $file  The file, from the application's root.
 * @param  string|null  $timezone  `AETHER_LMS_CERTIFICATE_TIMEZONE`, or null for none.
 * @return array<string, mixed> The settings, keyed in dot notation.
 */
function lmsCertificateSettings(string $file, ?string $timezone = null): array
{
    $name = 'AETHER_LMS_CERTIFICATE_TIMEZONE';
    $server = $_SERVER[$name] ?? null;
    $env = $_ENV[$name] ?? null;
    $process = getenv($name);

    try {
        // Laravel reads the server values first, then the environment's, then the process's
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
        if ($timezone !== null) {
            $_SERVER[$name] = $timezone;
        }

        $config = mustBeArray(require base_path($file), $file);

        return mustBeStringKeyed(Arr::dot(mustBeArray($config['certificates'] ?? null, 'the certificate settings')), 'the certificate settings');
    } finally {
        // Put back what was there, so no later test in this process sees the change
        unset($_SERVER[$name]);
        if ($server !== null) {
            $_SERVER[$name] = $server;
        }
        if ($env !== null) {
            $_ENV[$name] = $env;
        }
        if ($process !== false) {
            putenv("{$name}={$process}");
        }
    }
}

it('dates an evening completion on the day it happened in Central time', function (): void {
    config(['aether-lms.certificates.timezone' => lmsCertificateSettings('config/aether-lms.php')['timezone']]);

    // 7:00 PM Central time on March 3 is already March 4 in UTC
    $certificate = (new IssuedCertificate)->forceFill([
        'completed_at' => CarbonImmutable::parse('2027-03-03 19:00', 'America/Chicago')->utc(),
        'timezone' => Certificates::timezone(),
    ]);

    expect(CertificateDocument::date($certificate, 'en'))->toBe('March 3, 2027');
})->coversNothing();

it('lets the environment name another time zone', function (): void {
    expect(lmsCertificateSettings('config/aether-lms.php', 'America/Denver')['timezone'])->toBe('America/Denver');
})->coversNothing();

it('keeps every other certificate setting the add-on ships', function (): void {
    $site = lmsCertificateSettings('config/aether-lms.php');
    $addOn = lmsCertificateSettings('vendor/uams-web/aether-lms/config/aether-lms.php');

    expect($addOn)->toHaveKey('timezone')
        ->and(Arr::except($site, 'timezone'))->toBe(Arr::except($addOn, 'timezone'));
})->coversNothing();
