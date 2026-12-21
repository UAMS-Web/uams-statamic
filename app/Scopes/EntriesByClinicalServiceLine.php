<?php

declare(strict_types=1);

namespace App\Scopes;

use Statamic\Query\Builder;
use Statamic\Query\Scopes\Scope;

/**
 * Entry query scope for the clinical service line pickers.
 *
 * Offers `organizations` entries whose role is `service_line`, plus any other
 * organization an editor has marked selectable as a clinical service line with
 * `clinical_service_line_selectable_query` (UAMS-Web/aether-people#387). The
 * `service_line` and `service_line_multiple` fields in `aether-clinical`'s
 * `uamsweb_common_fad` fieldset name this handle (UAMS-Web/aether-clinical#283);
 * Statamic skips a handle it cannot find, so without this class both pickers
 * would offer every organization.
 */
class EntriesByClinicalServiceLine extends Scope
{
    /**
     * Scope handle the pickers name.
     *
     * @var string
     */
    protected static $handle = 'entries_by_clinical_service_line';

    /**
     * Keep service lines and organizations marked selectable as one.
     *
     * @param  Builder  $query  Entry query builder
     * @param  array<string, mixed>  $values  Request values
     */
    public function apply(
        $query,
        $values
    ): void {
        $query->where(static function (Builder $nested): void {
            $nested->where('organization_role', 'service_line');
            $nested->orWhere('clinical_service_line_selectable_query', true);
        });
    }
}
