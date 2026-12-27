<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * One occurrence's resolution outcome, with whatever the state needs to be actionable (UAMS-Web/uams-statamic-archive#1765).
 */
final class Resolution
{
    /**
     * @param  ResolutionState  $state  What became of the target.
     * @param  string|null  $detail  The state's supporting fact: the redirect target for
     *                               `Redirected`, as the site serves it, the container for `MissingFile`, the id that
     *                               resolved nothing for `Missing`. Null when the state needs no
     *                               qualifier.
     * @param  int  $hops  How many redirect rules were followed; 0 unless `Redirected` (#172).
     */
    public function __construct(
        public ResolutionState $state,
        public ?string $detail = null,
        public int $hops = 0,
    ) {}

    /**
     * Whether this outcome needs an editor's attention.
     *
     * `Redirected` is deliberately NOT broken: the link works today, and is reported on its own as
     * advice to repoint it (#172).
     */
    public function isBroken(): bool
    {
        return $this->state->isBroken();
    }
}
