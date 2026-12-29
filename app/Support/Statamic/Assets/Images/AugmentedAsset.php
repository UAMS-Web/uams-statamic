<?php

declare(strict_types=1);

namespace App\Support\Statamic\Assets\Images;

use Statamic\Fields\Value;
use UAMSWeb\Aether\Shared\Assets\GenericAugmentedAssetWithCredit;

/**
 * Augmented asset for the image containers, which hides the fields only editors may see.
 *
 * Pages, structured data and API responses all read an asset through this class. The Control
 * Panel reads the stored values directly, so editors still see and change these fields.
 */
class AugmentedAsset extends GenericAugmentedAssetWithCredit
{
    /**
     * The containers whose images carry the fields below.
     *
     * @var list<string>
     */
    public const array CONTAINERS = ['images', 'portraits', 'portraits_wide'];

    /**
     * The fields the public never sees.
     *
     * @var list<string>
     */
    public const array PRIVATE_FIELDS = [
        'coordinates',
        'people_shown',
        'model_ages',
        'model_information',
        'minor_age',
        'model_release_status',
        'model_release_numbers',
        'property_release_status',
        'property_release_numbers',
    ];

    /**
     * Get one value, or an empty one for a field the public never sees.
     *
     * The field stays in the list of keys on purpose. The structured data starts from the stored
     * values and lays these over them, so a field missing here would keep its stored value there.
     *
     * @param  string  $handle  The field's handle.
     */
    #[\Override]
    public function get($handle): Value
    {
        // A handle is always a string, and so is every entry in the list, so a loose comparison
        // gives the same answer.
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: TrueToFalse
        return \in_array($handle, self::PRIVATE_FIELDS, true)
            ? new Value(null, $handle, null, $this->data)
            : parent::get($handle);
    }
}
