<?php

declare(strict_types=1);

namespace App\Http\Controllers\CP\LinkHealth;

use App\Jobs\ScanLinkHealth;
use App\Services\LinkHealth\ContentItemType;
use App\Services\LinkHealth\Dismissals\DismissalScope;
use App\Services\LinkHealth\Dismissals\DismissalStore;
use App\Services\LinkHealth\Dismissals\LinkDismissal;
use App\Services\LinkHealth\Dismissals\LinkFinding;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\RedirectChange;
use App\Services\LinkHealth\Report\LinkHealthReport;
use App\Services\LinkHealth\Report\ReportFilters;
use App\Services\LinkHealth\Report\ReportRow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Auth\User;
use Statamic\Entries\Entry as EntryItem;
use Statamic\Facades\CP\Toast;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Term;
use Statamic\Facades\User as UserFacade;
use Statamic\Globals\GlobalSet as GlobalSetItem;
use Statamic\Globals\Variables;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Sites\Site as SiteItem;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Term as TermItem;

/**
 * The Link Health utility: what the last full scan found on every site, in one list (#174).
 *
 * Statamic puts the utility behind its own permission. Within it, a reader sees only the sites they
 * may open in the Control Panel. Whatever reaches further than that, which is dismissing an address
 * everywhere and starting a scan, needs every site.
 *
 * No page here checks a link: each reads what a scan stored.
 */
final class LinkHealthController extends CpController
{
    /**
     * The utility's handle, which also names its permission: `access link_health utility`.
     */
    public const string UTILITY = 'link_health';

    /**
     * How many dismissals one page shows.
     */
    private const int DISMISSALS_PER_PAGE = 25;

    public function __construct(
        Request $request,
        private readonly LinkHealthReport $report,
        private readonly DismissalStore $dismissals,
    ) {
        parent::__construct($request);
    }

    /**
     * Show one page of the report.
     */
    public function index(Request $request): Response
    {
        $sites = $this->sites();
        $handles = array_keys($sites);
        $filters = ReportFilters::fromRequest($request);
        $run = $this->report->run($filters->sections);
        $page = $run === null ? null : $this->report->page($run['id'], $handles, $filters, $request->integer('page', 1));

        return Inertia::render('uams::LinkHealth', [
            'run' => $run === null ? null : [
                'completed_at' => $run['completed_at']->toIso8601String(),
                'counts' => $this->report->counts($run['id'], $handles),
                'previous' => $run['previous_id'] === null ? null : $this->report->counts($run['previous_id'], $handles),
            ],
            'list' => $page === null ? null : [...$page, 'rows' => $this->rows($page['rows'], $sites)],
            'filters' => $filters->toArray(),
            'explanation' => $filters->sections ? ProbeOutcome::MissingAnchor->explanation() : null,
            'sites' => $sites,
            'collections' => $run === null ? [] : $this->report->collections($run['id'], $handles),
            'can' => [
                'dismiss' => $this->user()->can(DismissalStore::PERMISSION),
                'everywhere' => $this->seesEverySite(),
            ],
            'urls' => [
                'index' => cp_route('utilities.link-health'),
                'sections' => cp_route('utilities.link-health', ['sections' => 1]),
                'dismissals' => cp_route('utilities.link-health.dismissals'),
                'dismiss' => cp_route('utilities.link-health.dismiss'),
                'scan' => cp_route('utilities.link-health.scan'),
            ],
        ]);
    }

    /**
     * Show one page of the dismissals that stand.
     */
    public function dismissals(Request $request): Response
    {
        $visible = $this->visibleDismissals();
        $pages = max(1, (int) ceil(count($visible) / self::DISMISSALS_PER_PAGE));
        $page = min(max(1, $request->integer('page', 1)), $pages);

        return Inertia::render('uams::LinkHealthDismissals', [
            'list' => [
                'rows' => array_map(
                    static fn (LinkDismissal $dismissal): array => [
                        'id' => $dismissal->id,
                        'everywhere' => $dismissal->scope === DismissalScope::Url,
                        'place' => $dismissal->occurrenceKey,
                        'value' => $dismissal->value,
                        'outcome' => $dismissal->outcome,
                        'status' => $dismissal->status,
                        'final_url' => $dismissal->finalUrl,
                        'by' => $dismissal->dismissedByName,
                        'at' => $dismissal->dismissedAt->toIso8601String(),
                        'reason' => $dismissal->reason,
                    ],
                    array_slice($visible, ($page - 1) * self::DISMISSALS_PER_PAGE, self::DISMISSALS_PER_PAGE),
                ),
                'total' => count($visible),
                'page' => $page,
                'pages' => $pages,
            ],
            'can' => ['revoke' => $this->user()->can(DismissalStore::PERMISSION)],
            'urls' => [
                'index' => cp_route('utilities.link-health.dismissals'),
                'report' => cp_route('utilities.link-health'),
                'revoke' => cp_route('utilities.link-health.revoke'),
            ],
        ]);
    }

    /**
     * Dismiss one reported link, in its place or wherever its address appears.
     *
     * The link is named by its stored row and its state is read from there, so a request can only
     * accept what a scan found.
     */
    public function dismiss(Request $request): RedirectResponse
    {
        $request->validate([
            'id' => ['required', 'integer'],
            'scope' => ['required', Rule::enum(DismissalScope::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $scope = DismissalScope::from($request->string('scope')->toString());

        // An address dismissed everywhere is hidden on sites this user may not see
        abort_if($scope === DismissalScope::Url && ! $this->seesEverySite(), 403);

        // A row is in one of the two reports: the scan of every link, or the scan for sections
        $row = null;
        foreach ([false, true] as $sections) {
            $run = $this->report->run($sections);
            $row ??= $run === null ? null : $this->report->find($run['id'], array_keys($this->sites()), $request->integer('id'));
        }

        // A scan that finished while the page was open replaced its rows. A row on a site this user may
        // not see gets the same answer, so it does not tell them the row exists
        if (! $row instanceof ReportRow) {
            Toast::error(__('That link is not in the latest scan, so nothing was dismissed. The list now shows the latest scan.'));

            return back();
        }

        $this->dismissals->dismiss($row->finding, $scope, $this->user(), $request->string('reason')->toString());
        Toast::success(__('Link dismissed. It leaves the report after the next scan.'));

        return back();
    }

    /**
     * Withdraw a dismissal, so that the next scan reports its link again.
     */
    public function revoke(Request $request): RedirectResponse
    {
        $request->validate(['id' => ['required', 'integer']]);
        $id = $request->integer('id');

        $ids = array_map(static fn (LinkDismissal $dismissal): int => $dismissal->id, $this->visibleDismissals());
        abort_unless(in_array($id, $ids, true), 404);

        $this->dismissals->revoke($id, $this->user());
        Toast::success(__('Dismissal withdrawn. The next scan reports the link again.'));

        return back();
    }

    /**
     * Queue a scan of every site, and return without waiting for it.
     */
    public function scan(): RedirectResponse
    {
        abort_unless($this->seesEverySite(), 403);

        ScanLinkHealth::dispatch();
        // One already waiting or running keeps a second from being queued
        Toast::success(__('A scan is queued or already running. The report changes when it finishes.'));

        return back();
    }

    /**
     * The rows as the page shows them, each with a link to its item where the user may open it.
     *
     * @param  list<ReportRow>  $rows
     * @param  array<string, string>  $sites  Site names by handle.
     * @return list<array<string, mixed>>
     */
    private function rows(array $rows, array $sites): array
    {
        // Read now, not from the scan, so a link dismissed a moment ago says so
        $covered = $this->dismissals->cover(array_map(static fn (ReportRow $row): LinkFinding => $row->finding, $rows));

        $everySite = $this->seesEverySite();

        return array_map(function (ReportRow $row) use ($sites, $covered, $everySite): array {
            $finding = $row->finding;
            $dismissal = $covered[$finding->occurrenceKey] ?? null;
            // Who dismissed an address everywhere, and why, may concern a site this user may not see
            $shown = $dismissal?->dismissal->scope === DismissalScope::Occurrence || $everySite;
            $item = $this->item($row);

            return [
                'id' => $row->id,
                'value' => $finding->value,
                'outcome' => $finding->outcome,
                'status' => $finding->status,
                'final_url' => $finding->finalUrl,
                'cosmetic_redirect' => $row->redirectChange === RedirectChange::Cosmetic->value,
                'reason' => $row->reason,
                'kind' => $row->kind,
                'site' => $sites[$row->site] ?? $row->site,
                'container' => $row->container,
                'location' => $row->location,
                'title' => $item['title'] ?? $row->itemId,
                'edit_url' => $item['edit_url'] ?? null,
                'newly_broken' => $row->newlyBroken,
                'dismissal' => $dismissal === null ? null : [
                    'stands' => $dismissal->suppressed,
                    'by' => $shown ? $dismissal->dismissal->dismissedByName : null,
                    'at' => $dismissal->dismissal->dismissedAt->toIso8601String(),
                    'reason' => $shown ? $dismissal->dismissal->reason : null,
                ],
            ];
        }, $rows);
    }

    /**
     * The title of the item a link is in and its edit screen, or null when the item is gone.
     *
     * @return array{title: string, edit_url: string|null}|null
     */
    private function item(ReportRow $row): ?array
    {
        $item = match ($row->itemType) {
            ContentItemType::Entry->value => $this->localizedEntry($row),
            ContentItemType::Global->value => $this->localizedGlobal($row),
            ContentItemType::Term->value => $this->localizedTerm($row),
            default => null,
        };

        if ($item === null) {
            return null;
        }

        // A title may be one of a draft, so it needs the same permission as the item
        if (! $this->user()->can('view', $item)) {
            return null;
        }

        $title = $item instanceof EntryItem ? $item->value('title') : $item->title();
        $url = $item->editUrl();

        return [
            'title' => is_string($title) && $title !== '' ? $title : $row->itemId,
            'edit_url' => is_string($url) ? $url : null,
        ];
    }

    private function localizedEntry(ReportRow $row): ?EntryItem
    {
        $entry = Entry::find($row->itemId);
        $localized = $entry instanceof EntryItem ? $entry->in($row->site) : null;

        return $localized instanceof EntryItem ? $localized : null;
    }

    private function localizedGlobal(ReportRow $row): ?Variables
    {
        $set = GlobalSet::findByHandle($row->itemId);
        $localized = $set instanceof GlobalSetItem ? $set->in($row->site) : null;

        return $localized instanceof Variables ? $localized : null;
    }

    private function localizedTerm(ReportRow $row): ?LocalizedTerm
    {
        $term = Term::find($row->itemId);
        $localized = $term instanceof TermItem || $term instanceof LocalizedTerm ? $term->in($row->site) : null;

        return $localized instanceof LocalizedTerm ? $localized : null;
    }

    /**
     * The standing dismissals this user may see, newest first.
     *
     * One that covers an address everywhere belongs to every site, so it needs every site. One for a
     * single place is shown when that place is on a site the user may see.
     *
     * @return list<LinkDismissal>
     */
    private function visibleDismissals(): array
    {
        $standing = $this->dismissals->list(standing: true);

        if ($this->seesEverySite()) {
            return $standing;
        }

        $run = $this->report->run();
        $keys = array_values(array_filter(array_map(
            static fn (LinkDismissal $dismissal): ?string => $dismissal->occurrenceKey,
            $standing,
        )));
        $visible = $run === null ? [] : $this->report->visibleKeys($run['id'], array_keys($this->sites()), $keys);

        return array_values(array_filter(
            $standing,
            static fn (LinkDismissal $dismissal): bool => in_array($dismissal->occurrenceKey, $visible, true),
        ));
    }

    /**
     * The sites this user may see.
     *
     * @return array<string, string> Names by handle.
     */
    private function sites(): array
    {
        $sites = [];
        /** @var Collection<array-key, SiteItem> $authorized */
        $authorized = Site::authorized();

        foreach ($authorized as $site) {
            /** @var string $handle */
            $handle = $site->handle();
            /** @var string $name */
            $name = $site->name();
            $sites[$handle] = $name;
        }

        return $sites;
    }

    private function seesEverySite(): bool
    {
        /** @var Collection<array-key, SiteItem> $every */
        $every = Site::all();

        return count($this->sites()) === $every->count();
    }

    /**
     * The signed-in user, whom the Control Panel's own middleware has already required.
     */
    private function user(): User
    {
        $user = UserFacade::current();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
