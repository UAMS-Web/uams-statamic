<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\LinkHealth\AnchorChecker;
use App\Services\LinkHealth\AnchorFinding;
use App\Services\LinkHealth\Dismissals\DismissalStore;
use App\Services\LinkHealth\Dismissals\FindingDismissal;
use App\Services\LinkHealth\Dismissals\LinkFinding;
use App\Services\LinkHealth\ExternalProber;
use App\Services\LinkHealth\HostThrottle;
use App\Services\LinkHealth\InternalResolver;
use App\Services\LinkHealth\LinkExtractor;
use App\Services\LinkHealth\LinkKind;
use App\Services\LinkHealth\LinkOccurrence;
use App\Services\LinkHealth\LinkTarget;
use App\Services\LinkHealth\NewlyBrokenDiff;
use App\Services\LinkHealth\PageRenderer;
use App\Services\LinkHealth\ProbeOutcome;
use App\Services\LinkHealth\RedirectChange;
use App\Services\LinkHealth\Resolution;
use App\Services\LinkHealth\ResolutionState;
use App\Services\LinkHealth\RunStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scan content for broken links and report what broke since the last run (UAMS-Web/uams-statamic-archive#1766).
 *
 * Internal targets resolve in-process through `InternalResolver` (UAMS-Web/uams-statamic-archive#1765); external ones are
 * probed over HTTP through `ExternalProber`, which routes every request through the outbound
 * guard. The run is persisted so the next one can be diffed against it, because a standing list
 * of every broken link is ignored within a week and "what broke since Tuesday" is not.
 *
 * With `--anchors` it checks only the links that name a section of a page, reads each page and looks
 * for the section (#176). That costs a whole page rather than a `HEAD`, so it is a run of its own
 * with its own schedule and its own history, and a run without the option never reads a page.
 *
 * A finding someone dismissed is recorded with the run like any other and left out of the report,
 * until its state changes or the dismissal is revoked (#173).
 */
#[Description('Scan content for broken links and report what broke since the last run')]
#[Signature('link-health:scan
    {--site= : Restrict the scan to one site handle}
    {--collection= : Restrict the scan to one collection handle}
    {--entry= : Restrict the scan to one entry id}
    {--skip-external : Resolve internal targets only, issuing no outbound requests}
    {--anchors : Check only the links to a section of a page, and look for the section}')]
final class LinkHealthScan extends Command
{
    /**
     * Run a scan and report it.
     */
    public function handle(
        LinkExtractor $extractor,
        InternalResolver $resolver,
        ExternalProber $prober,
        HostThrottle $throttle,
        RunStore $store,
        PageRenderer $renderer,
        DismissalStore $dismissals,
    ): int {
        $site = $this->stringOption('site');
        $collection = $this->stringOption('collection');
        $entryId = $this->stringOption('entry');
        $lookForAnchors = $this->option('anchors') === true;

        $this->info('Collecting link occurrences...');

        // Scoped in the query. `entriesLoaded()` is what makes that assertable, and it is
        // reported here so an operator can see the scope took effect rather than trusting it.
        $occurrences = $extractor->extractScoped($site, $collection, $entryId);

        $this->line(sprintf(
            '  %d occurrence(s) across %d %s.',
            \count($occurrences),
            $extractor->entriesLoaded(),
            $extractor->entriesLoaded() === 1 ? 'entry' : 'entries',
        ));

        if ($lookForAnchors) {
            $occurrences = array_filter($occurrences, AnchorChecker::applies(...));
            $this->line(sprintf('  %d of them name a section of a page.', \count($occurrences)));
        }

        $anchors = new AnchorChecker($prober, $resolver, $renderer, $throttle);
        $outcomes = [];
        $values = [];
        $targets = [];
        $places = [];
        $findings = [];
        $bar = $this->output->createProgressBar(\count($occurrences));

        foreach ($occurrences as $occurrence) {
            $key = $this->keyFor($occurrence);
            $places[$key] = $occurrence;
            $values[$key] = $occurrence->value;
            [$outcomes[$key], $target] = $this->check($occurrence, $resolver, $prober, $throttle);

            // Equivalent: a stored null is read the same way as an absent target.
            // @pest-mutate-ignore: InstanceOfToTrue
            if ($target instanceof LinkTarget) {
                $targets[$key] = $target;
            }

            $finding = $lookForAnchors ? $anchors->check($occurrence, $outcomes[$key], $target) : null;

            if ($finding instanceof AnchorFinding) {
                $outcomes[$key] = $finding->outcome;
                $findings[$key] = $finding->reason;
            }

            $bar->advance();
        }

        // The last advance has already drawn the bar at its maximum, and with no occurrences
        // there is nothing to draw, so finish() changes no output.
        // @pest-mutate-ignore: RemoveMethodCall
        $bar->finish();
        $this->newLine(2);

        // Read the predecessor BEFORE recording this run, so the run being written is never its
        // own baseline.
        $skipped = $this->option('skip-external') === true;
        $reasons = [...$this->reasonsFor($values, $prober), ...$findings];
        $runId = $store->record($outcomes, $values, $site, $collection, $reasons, $entryId, $targets, $places, $skipped, $lookForAnchors);
        $previousRaw = $store->previousOutcomes($runId, $site, $collection, $entryId, $skipped, $lookForAnchors);

        // The run above keeps every outcome, so revoking a dismissal needs nothing undone. Only what
        // is reported leaves the accepted findings out.
        $covered = $dismissals->cover($this->findings($outcomes, $values, $targets));
        $suppressed = array_filter($covered, static fn (FindingDismissal $dismissal): bool => $dismissal->suppressed);
        $reported = array_diff_key($outcomes, $suppressed);

        $newly = NewlyBrokenDiff::between($this->rehydrate($previousRaw), $reported);
        $store->complete($runId, $newly, $covered);

        return $this->report($reported, $values, $targets, $reasons, $newly, $prober, $suppressed, array_diff_key($covered, $suppressed));
    }

    /**
     * Resolve or probe one occurrence, whichever its kind calls for.
     *
     * @return array{0: ProbeOutcome|ResolutionState, 1: LinkTarget|null} What became of the link,
     *                                                                    and where checking it ended.
     */
    private function check(
        LinkOccurrence $occurrence,
        InternalResolver $resolver,
        ExternalProber $prober,
        HostThrottle $throttle,
    ): array {
        $external = $occurrence->kind === LinkKind::External
            || $occurrence->kind === LinkKind::FirstPartyOther;

        if (! $external) {
            return $this->internalResult($occurrence, $resolver->resolve($occurrence));
        }

        if ($this->option('skip-external') === true) {
            return [ProbeOutcome::Refused, null];
        }

        // Reserve before every outbound request, including the ones answered from the prober's
        // own cache — cheap, and it keeps the bound honest if the cache is ever removed.
        $throttle->reserve($occurrence->value);

        return [$prober->probe($occurrence->value), $prober->targetFor($occurrence->value)];
    }

    /**
     * An internal link's outcome, with the address its redirect rules lead to (#172).
     *
     * @return array{0: ResolutionState, 1: LinkTarget|null}
     */
    private function internalResult(LinkOccurrence $occurrence, Resolution $resolution): array
    {
        if ($resolution->state !== ResolutionState::Redirected || $resolution->detail === null) {
            return [$resolution->state, null];
        }

        $target = LinkTarget::reached($occurrence->value, $resolution->detail, $resolution->hops);

        return [
            $target->isReportedRedirect(config()->boolean('link_health.redirects.report_cosmetic', true))
                ? ResolutionState::Redirected
                : ResolutionState::Ok,
            $target,
        ];
    }

    /**
     * The identity the diff keys on: the item, its site, and the location within it.
     *
     * Not the URL. The same URL in two entries is two occurrences with two independent histories,
     * and collapsing them would report a link as newly broken the moment it appears elsewhere.
     */
    private function keyFor(LinkOccurrence $occurrence): string
    {
        return implode(':', [
            $occurrence->itemType->value,
            $occurrence->container,
            $occurrence->id,
            $occurrence->site,
            $occurrence->location(),
        ]);
    }

    /**
     * Turn stored outcome strings back into the enums the diff compares.
     *
     * A value matching neither enum is dropped rather than guessed at: it can only come from a
     * run recorded by a different version, and treating it as healthy would invent a transition.
     *
     * @param  array<string, string>  $raw
     * @return array<string, ProbeOutcome|ResolutionState>
     */
    private function rehydrate(array $raw): array
    {
        $out = [];

        foreach ($raw as $key => $value) {
            $outcome = ProbeOutcome::tryFrom($value) ?? ResolutionState::tryFrom($value);

            if ($outcome !== null) {
                $out[$key] = $outcome;
            }
        }

        return $out;
    }

    /**
     * The links a dismissal can cover: those the report brings to an editor's attention (#173).
     *
     * A link that works now is not among them, so an old dismissal is never shown against it.
     * Neither is an external link under `--skip-external`: it is recorded as refused without being
     * checked, which would otherwise read as a change to the state someone accepted.
     *
     * @param  array<string, ProbeOutcome|ResolutionState>  $outcomes
     * @param  array<string, string>  $values  The stored value by occurrence key.
     * @param  array<string, LinkTarget>  $targets  Where each check ended, by occurrence key.
     * @return list<LinkFinding>
     */
    private function findings(array $outcomes, array $values, array $targets): array
    {
        $advisory = [ProbeOutcome::Redirected, ResolutionState::Redirected, ProbeOutcome::Unverifiable];

        if ($this->option('skip-external') !== true) {
            $advisory[] = ProbeOutcome::Refused;
        }

        $findings = [];

        foreach ($outcomes as $key => $outcome) {
            // Equivalent: an enum case equals only itself, loosely compared or strictly.
            // owner: @joshdaugherty, review: 2027-01-27
            // @pest-mutate-ignore: TrueToFalse
            if ($outcome->isBroken() || \in_array($outcome, $advisory, true)) {
                $target = $targets[$key] ?? null;
                $findings[] = new LinkFinding($key, $values[$key], $outcome->value, $target?->status, $target?->finalUrl);
            }
        }

        return $findings;
    }

    /**
     * Print the summary and choose the exit code.
     *
     * @param  array<string, ProbeOutcome|ResolutionState>  $outcomes  Every outcome but those of dismissed findings.
     * @param  array<string, string>  $values  The stored value by occurrence key.
     * @param  array<string, LinkTarget>  $targets  Where each check ended, by occurrence key.
     * @param  array<string, string>  $reasons  Why a link was not reached or is broken, by occurrence key.
     * @param  list<string>  $newly
     * @param  array<string, FindingDismissal>  $dismissed  The findings left out, by occurrence key.
     * @param  array<string, FindingDismissal>  $changed  Findings reported again because their state
     *                                                    is no longer the accepted one.
     */
    private function report(
        array $outcomes,
        array $values,
        array $targets,
        array $reasons,
        array $newly,
        ExternalProber $prober,
        array $dismissed,
        array $changed,
    ): int {
        $broken = array_filter($outcomes, static fn (ProbeOutcome|ResolutionState $o): bool => $o->isBroken());

        // Counted apart from `Broken` and from each other, because each means something different
        // to an editor: a refusal is a host this install may never fetch, and an unverifiable
        // link is an intranet host the scan could not reach from where it ran (UAMS-Web/uams-statamic-archive#1768).
        $refused = array_filter($outcomes, static fn (ProbeOutcome|ResolutionState $o): bool => $o === ProbeOutcome::Refused);
        $unverifiable = array_filter($outcomes, static fn (ProbeOutcome|ResolutionState $o): bool => $o === ProbeOutcome::Unverifiable);

        // Counted apart from `Broken` too: these links work, and only need repointing (#172).
        $redirected = array_intersect_key($targets, array_filter(
            $outcomes,
            static fn (ProbeOutcome|ResolutionState $o): bool => $o === ProbeOutcome::Redirected || $o === ResolutionState::Redirected,
        ));
        $cosmetic = array_filter($redirected, static fn (LinkTarget $target): bool => $target->change === RedirectChange::Cosmetic);

        $this->line(sprintf('Occurrences:   %d', \count($outcomes) + \count($dismissed)));
        $this->line(sprintf('Probed:        %d unique external URL(s)', $prober->probedCount()));
        $this->line(sprintf('Broken:        %d', \count($broken)));
        $this->line(sprintf('Refused:       %d', \count($refused)));
        $this->line(sprintf('Unverifiable:  %d', \count($unverifiable)));
        $this->line(sprintf('Redirected:    %d (%d cosmetic)', \count($redirected), \count($cosmetic)));
        $this->line(sprintf('Dismissed:     %d', \count($dismissed)));
        $this->line(sprintf('Newly broken:  %d', \count($newly)));

        foreach (\array_slice($newly, 0, 20) as $key) {
            $this->line('  '.$key);
        }

        $this->reportChanged($changed, $outcomes);
        $this->reportRedirected(array_diff_key($redirected, $cosmetic), $values);
        $this->reportWithReasons(
            ProbeOutcome::MissingAnchor,
            array_filter($outcomes, static fn (ProbeOutcome|ResolutionState $o): bool => $o === ProbeOutcome::MissingAnchor),
            $values,
            $reasons,
        );
        $this->reportWithReasons(ProbeOutcome::Unverifiable, $unverifiable, $values, $reasons);

        // A scan that found broken links is not a failed scan — it did its job. Exiting non-zero
        // would make every scheduled run look like a tooling failure.
        return self::SUCCESS;
    }

    /**
     * The recorded reason for every occurrence whose target was not reached, by occurrence key.
     *
     * Persisted with the run because the printed report is discarded by every production entry
     * point, and an `unverifiable` outcome without its reason reads as a fault in the checker.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private function reasonsFor(array $values, ExternalProber $prober): array
    {
        $reasons = [];

        foreach ($values as $key => $url) {
            $reason = $prober->reasonFor($url);

            if ($reason !== null) {
                $reasons[$key] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * List each finding that came back after someone dismissed it, with who did and when (#173).
     *
     * @param  array<string, FindingDismissal>  $changed  By occurrence key.
     * @param  array<string, ProbeOutcome|ResolutionState>  $outcomes
     */
    private function reportChanged(array $changed, array $outcomes): void
    {
        if ($changed === []) {
            return;
        }

        $this->newLine();
        $this->line('These links were dismissed before, and have changed since:');

        foreach (\array_slice($changed, 0, 20) as $key => $covered) {
            $dismissal = $covered->dismissal;

            $this->line(sprintf(
                '  %s is now %s (dismissed as %s by %s on %s%s)',
                $key,
                $outcomes[$key]->value,
                $dismissal->outcome,
                $dismissal->dismissedByName,
                $dismissal->dismissedAt->toDateString(),
                $dismissal->reason === null ? '' : ': '.$dismissal->reason,
            ));
        }
    }

    /**
     * List each link to repoint once, with its new address and the number of hops to it (#172).
     *
     * Cosmetic redirects are counted and not listed, so they never crowd out a target that moved.
     *
     * @param  array<string, LinkTarget>  $redirected  The substantive redirects, by occurrence key.
     * @param  array<string, string>  $values
     */
    private function reportRedirected(array $redirected, array $values): void
    {
        if ($redirected === []) {
            return;
        }

        $this->newLine();
        $this->line(ProbeOutcome::Redirected->explanation());

        $lines = [];

        foreach ($redirected as $key => $target) {
            $lines[] = sprintf('  %s -> %s (hops: %d)', $values[$key], $target->finalUrl, $target->hops);
        }

        foreach (\array_slice(array_unique($lines), 0, 20) as $line) {
            $this->line($line);
        }
    }

    /**
     * List each URL with one outcome once, with what the outcome means and the reason for it.
     *
     * Without the reason an unverifiable link reads as a fault in the checker, and without its
     * explanation a missing section sends an editor after one that a script adds (#176).
     *
     * @param  ProbeOutcome  $outcome  The outcome every listed link has.
     * @param  array<string, ProbeOutcome|ResolutionState>  $links  Those links, by occurrence key.
     * @param  array<string, string>  $values
     * @param  array<string, string>  $reasons
     */
    private function reportWithReasons(ProbeOutcome $outcome, array $links, array $values, array $reasons): void
    {
        if ($links === []) {
            return;
        }

        $this->newLine();
        $this->line($outcome->explanation());

        $lines = [];

        foreach (array_keys($links) as $key) {
            $lines[] = sprintf('  %s — %s', $values[$key], $reasons[$key]);
        }

        foreach (\array_slice(array_unique($lines), 0, 20) as $line) {
            $this->line($line);
        }
    }

    /** An option as a non-empty string, or null. */
    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
