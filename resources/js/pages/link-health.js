/**
 * The words the Link Health pages use for stored values (UAMS-Web/uams-statamic#174).
 *
 * `outcomes` and `kinds` are the filters, from `App\Services\LinkHealth\Report\ReportOutcome` and
 * `ReportKind`. `states` names what a scan stores for one link.
 */
export const outcomes = [
    { value: 'broken', label: 'Broken' },
    { value: 'redirected', label: 'Redirected' },
    { value: 'unverifiable', label: 'Could not be checked' },
    { value: 'refused', label: 'Not allowed to check' },
    { value: 'dismissed', label: 'Dismissed' },
];

export const kinds = [
    { value: 'external', label: 'Another site' },
    { value: 'first_party_other', label: 'Another of our hosts' },
    { value: 'internal', label: 'A path on this site' },
    { value: 'reference', label: 'A chosen entry, term or file' },
    { value: 'relation', label: 'A related entry' },
];

export const states = {
    broken: 'Broken',
    unreachable: 'No answer',
    missing: 'Page not found',
    unpublished: 'Not published',
    missing_file: 'File missing',
    missing_anchor: 'Section not found',
    redirect_loop: 'Redirects in a loop',
    redirected: 'Redirected',
    unverifiable: 'Could not be checked',
    refused: 'Not allowed to check',
};
