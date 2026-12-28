<?php

declare(strict_types=1);

namespace App\Services\LinkHealth\Report;

use App\Services\LinkHealth\Dismissals\LinkFinding;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reads the Link Health report from what the last full scan stored (#174).
 *
 * Nothing here checks a link. Every read is limited to the sites passed in, so a caller cannot
 * leave the limit out, and pages are cut in the database, because a full scan of every site stores
 * tens of thousands of rows.
 */
final class LinkHealthReport
{
    /**
     * How many links one page shows.
     */
    public const int PER_PAGE = 25;

    /**
     * The last finished scan of everything, and the one it was compared with.
     *
     * A scan of one site, collection or entry is not the report, and neither is one that skipped
     * external links. The scan for the sections links name is a report of its own (#176).
     *
     * @param  bool  $sections  True for the scan that looked for sections.
     * @return array{id: int, completed_at: Carbon, previous_id: int|null}|null Null before the first one.
     */
    public function run(bool $sections = false): ?array
    {
        $runs = DB::table('link_health_runs')
            ->whereNull('scope_site')
            ->whereNull('scope_collection')
            ->whereNull('scope_entry')
            ->where('skipped_external', false)
            ->where('scope_anchors', $sections)
            ->whereNotNull('completed_at')
            ->orderByDesc('id')
            ->limit(2)
            ->pluck('completed_at', 'id')
            ->all();

        $ids = array_keys($runs);

        return $ids === [] ? null : [
            'id' => (int) $ids[0],
            'completed_at' => Carbon::parse(self::text($runs[$ids[0]])),
            'previous_id' => isset($ids[1]) ? (int) $ids[1] : null,
        ];
    }

    /**
     * One page of the links a run found, and how many match the filters.
     *
     * @param  list<string>  $sites  The sites the reader may see.
     * @return array{rows: list<ReportRow>, total: int, page: int, pages: int}
     */
    public function page(int $runId, array $sites, ReportFilters $filters, int $page): array
    {
        $query = $this->filtered($runId, $sites, $filters);
        $total = $query->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        // Links that just broke come first, then in the order of the content they are in
        $rows = $query
            ->orderByDesc('newly_broken')
            ->orderBy('site')
            ->orderBy('occurrence_key')
            ->orderBy('id')
            ->forPage($page, self::PER_PAGE)
            ->get();

        $found = [];

        foreach ($rows as $row) {
            $found[] = $this->row($row);
        }

        return [
            'rows' => $found,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * One reported link of a run, or null when it is not there or the reader may not see its site.
     *
     * @param  list<string>  $sites  The sites the reader may see.
     */
    public function find(int $runId, array $sites, int $rowId): ?ReportRow
    {
        $row = $this->reported($runId, $sites)->where('id', $rowId)->first();

        return $row === null ? null : $this->row($row);
    }

    /**
     * How many links of a run fall under each outcome, and how many broke since the scan before.
     *
     * @param  list<string>  $sites  The sites the reader may see.
     * @return array<string, int> By outcome filter, and `newly_broken`.
     */
    public function counts(int $runId, array $sites): array
    {
        $counts = array_fill_keys(array_column(ReportOutcome::cases(), 'value'), 0);
        $counts['newly_broken'] = 0;

        $groups = $this->reported($runId, $sites)
            ->groupBy('outcome', 'dismissed', 'newly_broken')
            ->selectRaw('outcome, dismissed, newly_broken, count(*) as links')
            ->get();

        foreach ($groups as $group) {
            $data = (array) $group;
            // Equivalent: adding a numeric string to a count gives the same whole number
            // @pest-mutate-ignore: RemoveIntegerCast
            $links = (int) self::text($data['links'] ?? null);
            $outcome = self::text($data['outcome'] ?? null);

            // A dismissed link is counted once, as dismissed
            // Equivalent: the column is selected above and is never null, so neither default is read
            // @pest-mutate-ignore: FalseToTrue
            $counts[$this->outcomeOf($outcome, (bool) ($data['dismissed'] ?? false))->value] += $links;
            // @pest-mutate-ignore: FalseToTrue
            $counts['newly_broken'] += ($data['newly_broken'] ?? false) ? $links : 0;
        }

        return $counts;
    }

    /**
     * The entries, global sets and terms with the most broken links, the most first.
     *
     * @param  list<string>  $sites  The sites the reader may see.
     * @return list<array{item_type: string, item_id: string, links: int}>
     */
    public function worst(int $runId, array $sites, int $limit): array
    {
        $rows = $this->filtered($runId, $sites, new ReportFilters(ReportOutcome::Broken))
            ->groupBy('item_type', 'item_id')
            ->selectRaw('item_type, item_id, count(*) as links')
            ->orderByDesc('links')
            ->orderBy('item_id')
            ->limit($limit)
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $data = (array) $row;
            $items[] = [
                'item_type' => self::text($data['item_type'] ?? null),
                'item_id' => self::text($data['item_id'] ?? null),
                'links' => (int) self::text($data['links'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * The collections a run found links in.
     *
     * @param  list<string>  $sites  The sites the reader may see.
     * @return list<string> Collection handles.
     */
    public function collections(int $runId, array $sites): array
    {
        $handles = $this->reported($runId, $sites)
            ->where('item_type', 'entry')
            ->distinct()
            ->orderBy('container')
            ->pluck('container');

        $collections = [];

        foreach ($handles as $handle) {
            $collections[] = self::text($handle);
        }

        return $collections;
    }

    /**
     * The places a run found links in on the given sites, out of those named.
     *
     * @param  list<string>  $sites  The sites the reader may see.
     * @param  list<string>  $keys  Occurrence keys.
     * @return list<string> Those of the keys the reader may see.
     */
    public function visibleKeys(int $runId, array $sites, array $keys): array
    {
        $visible = [];

        foreach (array_chunk($keys, 500) as $chunk) {
            $found = DB::table('link_health_occurrences')
                ->where('run_id', $runId)
                ->whereIn('site', $sites)
                ->whereIn('occurrence_key', $chunk)
                ->pluck('occurrence_key');

            foreach ($found as $key) {
                $visible[] = self::text($key);
            }
        }

        return $visible;
    }

    /**
     * Every link of a run that needs an editor's attention, on the given sites.
     *
     * @param  list<string>  $sites
     */
    private function reported(int $runId, array $sites): Builder
    {
        return DB::table('link_health_occurrences')
            ->where('run_id', $runId)
            ->whereIn('site', $sites)
            ->whereIn('outcome', ReportOutcome::reported());
    }

    /**
     * @param  list<string>  $sites
     */
    private function filtered(int $runId, array $sites, ReportFilters $filters): Builder
    {
        $query = $this->reported($runId, $sites)
            ->where('dismissed', $filters->outcome === ReportOutcome::Dismissed);

        if ($filters->outcome instanceof ReportOutcome) {
            $query->whereIn('outcome', $filters->outcome->stored());
        }

        if ($filters->kind instanceof ReportKind) {
            $query->whereIn('kind', $filters->kind->stored());
        }

        // Added to the limit on the reader's sites, so naming another site finds nothing
        if ($filters->site !== null) {
            $query->where('site', $filters->site);
        }

        if ($filters->collection !== null) {
            $query->where('item_type', 'entry')->where('container', $filters->collection);
        }

        if ($filters->newlyBroken) {
            $query->where('newly_broken', true);
        }

        return $query;
    }

    /**
     * The filter a stored outcome falls under.
     */
    private function outcomeOf(string $stored, bool $dismissed): ReportOutcome
    {
        if ($dismissed) {
            return ReportOutcome::Dismissed;
        }

        // Each other reported outcome has a filter of the same name; the rest are ways to be broken
        return ReportOutcome::tryFrom($stored) ?? ReportOutcome::Broken;
    }

    /**
     * Turn a stored row into a report row.
     */
    private function row(object $row): ReportRow
    {
        $data = (array) $row;
        $text = static fn (string $column): string => self::text($data[$column] ?? null);
        $orNull = static fn (string $column): ?string => isset($data[$column]) ? self::text($data[$column]) : null;
        $status = $orNull('status');

        return new ReportRow(
            (int) $text('id'),
            new LinkFinding(
                $text('occurrence_key'),
                $text('value'),
                $text('outcome'),
                $status === null ? null : (int) $status,
                $orNull('final_url'),
            ),
            $text('item_type'),
            $text('container'),
            $text('item_id'),
            $text('site'),
            $text('location'),
            $text('kind'),
            $orNull('reason'),
            // Equivalent: the column is never null
            // @pest-mutate-ignore: FalseToTrue
            (bool) ($data['newly_broken'] ?? false),
            $orNull('redirect_change'),
        );
    }

    /**
     * A database value as text. The query builder types every column as mixed.
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
