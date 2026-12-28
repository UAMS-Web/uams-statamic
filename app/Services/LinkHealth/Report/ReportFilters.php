<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Report;

use Illuminate\Http\Request;

/**
 * How one view of the Link Health report is narrowed (#174). Every filter applies together.
 */
final readonly class ReportFilters
{
    /**
     * @param  ReportOutcome|null  $outcome  Null for every link that is not dismissed.
     * @param  ReportKind|null  $kind  Null for every classification.
     * @param  string|null  $site  Null for every site the reader may see.
     * @param  string|null  $collection  Null for every collection, and for globals and terms.
     * @param  bool  $newlyBroken  True for only the links that broke since the scan before.
     * @param  bool  $sections  True to read the scan that looked for the sections links name (#176).
     */
    public function __construct(
        public ?ReportOutcome $outcome = null,
        public ?ReportKind $kind = null,
        public ?string $site = null,
        public ?string $collection = null,
        public bool $newlyBroken = false,
        public bool $sections = false,
    ) {}

    /**
     * Read the filters from a query string, ignoring a value that names no filter.
     */
    public static function fromRequest(Request $request): self
    {
        $text = static function (string $key) use ($request): ?string {
            $value = $request->query($key);

            return is_string($value) && $value !== '' ? $value : null;
        };

        return new self(
            ReportOutcome::tryFrom((string) $text('outcome')),
            ReportKind::tryFrom((string) $text('kind')),
            $text('site'),
            $text('collection'),
            $request->boolean('newly_broken'),
            $request->boolean('sections'),
        );
    }

    /**
     * The filters as the page's own state.
     *
     * @return array{outcome: string|null, kind: string|null, site: string|null, collection: string|null, newly_broken: bool, sections: bool}
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome?->value,
            'kind' => $this->kind?->value,
            'site' => $this->site,
            'collection' => $this->collection,
            'newly_broken' => $this->newlyBroken,
            'sections' => $this->sections,
        ];
    }
}
