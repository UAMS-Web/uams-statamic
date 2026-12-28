<?php

declare(strict_types=1);

namespace App\Widgets;

use App\Http\Controllers\CP\LinkHealth\LinkHealthController;
use App\Services\LinkHealth\Report\LinkHealthReport;
use App\Services\LinkHealth\Report\ReportItemLinker;
use App\Services\LinkHealth\Report\ReportOutcome;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Statamic\Auth\User;
use Statamic\Facades\Site;
use Statamic\Facades\User as UserFacade;
use Statamic\Sites\Site as SiteItem;
use Statamic\Widgets\Widget;

/**
 * CP dashboard widget: the broken links of the site the user is working in (#175).
 *
 * It reads what the last full scan stored, so showing it checks no link and starts no scan. Every
 * site together is the Link Health utility's job (#174), and this links to it for the rest.
 */
class LinkHealth extends Widget
{
    /**
     * How many entries the widget lists.
     */
    public const int ITEMS = 5;

    /**
     * Render the widget, or nothing for a user who may not see this site's findings.
     */
    #[\Override]
    public function html(): string|View
    {
        $user = UserFacade::current();
        $site = Site::selected();

        // Asked on every view and never cached, so a withdrawn permission takes effect at once
        if (! $user instanceof User
            || ! $site instanceof SiteItem
            || ! $user->can('access '.LinkHealthController::UTILITY.' utility')
            || ! $user->can('view', $site)) {
            return '';
        }

        /** @var string $handle */
        $handle = $site->handle();
        /** @var string $name */
        $name = $site->name();
        $run = app(LinkHealthReport::class)->run();
        $staleAfter = config()->integer('link_health.widget.stale_after_days');

        return view('widgets.link_health', [
            'title' => $this->config('title', __('Link Health')),
            'site' => $name,
            'completed_at' => $run['completed_at'] ?? null,
            'stale' => $run !== null && $run['completed_at']->lt(now()->subDays($staleAfter)),
            'stale_after' => $staleAfter,
            'findings' => $run === null ? null : $this->findings($run['id'], $handle, $user),
            'url' => cp_route('utilities.link-health', ['outcome' => ReportOutcome::Broken->value, 'site' => $handle]),
        ]);
    }

    /**
     * What a run found on a site, as one user may see it.
     *
     * The key names the user and the site, because an entry's edit link depends on both
     * (UAMS-Web/uams-statamic-archive#860). It names the run too, so a new scan shows at once.
     *
     * @return array{broken: int, newly_broken: int, items: list<array{title: string, edit_url: string|null, links: int}>}
     */
    private function findings(int $runId, string $site, User $user): array
    {
        $id = $user->getAuthIdentifier();
        $key = 'link_health_widget:'.hash('sha256', serialize([$runId, $site, $id]));

        return Cache::remember(
            $key,
            config()->integer('link_health.widget.cache_ttl'),
            static function () use ($runId, $site, $user): array {
                $report = app(LinkHealthReport::class);
                $linker = app(ReportItemLinker::class);
                $counts = $report->counts($runId, [$site]);

                return [
                    'broken' => $counts[ReportOutcome::Broken->value],
                    'newly_broken' => $counts['newly_broken'],
                    'items' => array_map(
                        static fn (array $item): array => [
                            ...$linker->describe($item['item_type'], $item['item_id'], $site, $user),
                            'links' => $item['links'],
                        ],
                        $report->worst($runId, [$site], self::ITEMS),
                    ),
                ];
            },
        );
    }
}
