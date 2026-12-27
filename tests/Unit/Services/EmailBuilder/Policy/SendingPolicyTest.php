<?php

declare(strict_types=1);

use App\Services\EmailBuilder\Policy\SendingPolicy;

/**
 * The campaign email policy reads a missing or malformed value as the stricter side (#2418),
 * so a gap in the config blocks a send and never allows one.
 *
 * @command  php artisan test --compact tests/Unit/Services/EmailBuilder/Policy/SendingPolicyTest.php
 */
covers(SendingPolicy::class);

it('answers with the stricter side for a missing or malformed value', function (array $values): void {
    $policy = new SendingPolicy($values);

    expect($policy->provenances())->toBe([])
        ->and($policy->purposes())->toBe([])
        ->and($policy->needsAuthorization('self_signup'))->toBeTrue()
        ->and($policy->permits('marketing', 'self_signup'))->toBeFalse()
        ->and($policy->fundraisingNotices())->toBe([])
        ->and($policy->isPatientFacing('newsletter'))->toBeTrue();
})->with([
    'nothing set' => [[]],
    'every section empty' => [['provenances' => [], 'purposes' => [], 'permitted' => [], 'fundraising_notices' => [], 'not_patient_facing_templates' => []]],
    'every section text' => [['provenances' => 'self_signup', 'purposes' => 'marketing', 'permitted' => 'marketing', 'fundraising_notices' => 'Opt out.', 'not_patient_facing_templates' => 'newsletter']],
    'every value malformed' => [[
        'provenances' => ['self_signup' => 'Self-signup', 'public_press' => ['label' => null]],
        'purposes' => ['marketing' => ['Marketing']],
        'permitted' => ['marketing' => 'self_signup'],
        'fundraising_notices' => ['', '   ', null],
        'not_patient_facing_templates' => [['newsletter']],
    ]],
]);

it('excuses from an authorization basis only a provenance recorded as not patient-derived', function (mixed $patientDerived, bool $needed): void {
    $policy = new SendingPolicy(['provenances' => ['scanned' => ['label' => 'Scanned', 'patient_derived' => $patientDerived]]]);

    expect($policy->needsAuthorization('scanned'))->toBe($needed);
})->with([
    'not patient-derived' => [false, false],
    'patient-derived' => [true, true],
    'not classified' => [null, true],
    'zero' => [0, true],
]);

it('permits only a listed combination of a known purpose and a known provenance', function (string $purpose, string $provenance, bool $permitted): void {
    $policy = new SendingPolicy([
        'provenances' => ['self_signup' => ['label' => 'Self-signup'], 'public_press' => ['label' => 'Press']],
        'purposes' => ['marketing' => 'Marketing', 'treatment' => 'Treatment'],
        'permitted' => ['marketing' => ['self_signup', 'retired_provenance'], 'retired_purpose' => ['self_signup']],
    ]);

    expect($policy->permits($purpose, $provenance))->toBe($permitted);
})->with([
    'listed' => ['marketing', 'self_signup', true],
    'provenance not listed for the purpose' => ['marketing', 'public_press', false],
    'purpose with nothing listed' => ['treatment', 'self_signup', false],
    'listed provenance that no longer exists' => ['marketing', 'retired_provenance', false],
    'listed purpose that no longer exists' => ['retired_purpose', 'self_signup', false],
]);

it('takes a handle only as it is written, not a true that would match every one', function (): void {
    $policy = new SendingPolicy([
        'provenances' => ['self_signup' => ['label' => 'Self-signup']],
        'purposes' => ['marketing' => 'Marketing'],
        'permitted' => ['marketing' => [true]],
        'not_patient_facing_templates' => [true],
    ]);

    expect($policy->permits('marketing', 'self_signup'))->toBeFalse()
        ->and($policy->isPatientFacing('newsletter'))->toBeTrue();
});

it('reads the labels, the opt-out paragraphs and the templates', function (): void {
    $policy = new SendingPolicy([
        'provenances' => ['self_signup' => ['label' => 'Self-signup']],
        'purposes' => ['marketing' => 'Marketing'],
        'fundraising_notices' => [' ', 'First.', 'Second.'],
        'not_patient_facing_templates' => ['newsletter'],
    ]);

    expect($policy->provenances())->toBe(['self_signup' => 'Self-signup'])
        ->and($policy->purposes())->toBe(['marketing' => 'Marketing'])
        ->and($policy->fundraisingNotices())->toBe(['First.', 'Second.'])
        ->and($policy->isPatientFacing('newsletter'))->toBeFalse()
        ->and($policy->isPatientFacing('fundraising'))->toBeTrue();
});
