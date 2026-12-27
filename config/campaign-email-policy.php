<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Campaign email health-privacy policy (#2418)
|--------------------------------------------------------------------------
|
| The values the site's preflight rules for campaign email read: see
| App\Services\EmailBuilder\Policy\HealthPrivacyRules. They are UAMS privacy
| policy, so a value is set here only once the privacy office has confirmed it.
| A value that is missing blocks the send it bears on; it never allows one.
|
*/

return [

    // Where a list's addresses came from, by handle. `patient_derived` says whether they came
    // from patient records, which need a recorded authorization basis. Only `false` excuses a
    // list from it: null, for one not yet classified, is held to the same requirement.
    'provenances' => [
        'self_signup' => ['label' => 'Self-signup', 'patient_derived' => false],
        'public_press' => ['label' => 'Public or press', 'patient_derived' => false],
        'employee_directory' => ['label' => 'Employee directory', 'patient_derived' => false],
        'patient_derived' => ['label' => 'Patient-derived', 'patient_derived' => true],
        'business_associate' => ['label' => 'Business associate', 'patient_derived' => null],
    ],

    // What a campaign is for, by handle, with the name an editor picks.
    'purposes' => [
        'treatment' => 'Treatment',
        'health_care_operations' => 'Health care operations',
        'marketing' => 'Marketing',
        'fundraising' => 'Fundraising',
        'public_information' => 'Public information',
    ],

    // The provenances each purpose may be sent to, such as:
    //
    //     'public_information' => ['self_signup', 'public_press'],
    //
    // A combination not listed is blocked, so while this is empty no campaign can be sent.
    'permitted' => [],

    // The fundraising opt-out paragraphs (45 CFR 164.514(f)) that the footer of every campaign
    // on the fundraising template carries. While this is empty no fundraising campaign can be sent.
    'fundraising_notices' => [],

    // The handles of the templates that are not patient-facing, so may use per-recipient
    // tracking. Every other template is treated as patient-facing and may not.
    'not_patient_facing_templates' => [],

];
