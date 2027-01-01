<?php

declare(strict_types=1);

namespace App\Services\People;

use Statamic\Entries\Entry;
use Statamic\Fields\Blueprint;
use UAMSWeb\Aether\IncompleteEntries\Services\EntryValidation\EntryValidator;
use UAMSWeb\Aether\People\Contracts\PublishingReadiness;
use UnexpectedValueException;

/**
 * Tells `uams-web/aether-people` whether a person holds everything publishing requires (#2489).
 *
 * The answer is {@see EntryValidator}'s, the check behind the site's incomplete entries list: the
 * entry against its own blueprint, counting only the fields the Control Panel shows for its values.
 * The add-on asks before it emails a person for the information their profile lacks.
 */
final readonly class BlueprintPublishingReadiness implements PublishingReadiness
{
    /**
     * Take the validator that checks an entry against a blueprint.
     */
    public function __construct(private EntryValidator $validator) {}

    /**
     * Whether the entry passes its blueprint's validation, counting only the fields an editor would see.
     *
     * @param  Entry  $entry  The entry to check. It is not saved.
     *
     * @throws UnexpectedValueException When the entry has no blueprint to be checked against.
     */
    #[\Override]
    public function isReady(Entry $entry): bool
    {
        $blueprint = $entry->blueprint();

        // Neither answer would be true of an entry nothing can check
        if (! $blueprint instanceof Blueprint) {
            throw new UnexpectedValueException('The entry has no blueprint to be checked against.');
        }

        return $this->validator->validate($entry, $blueprint)->passes();
    }
}
