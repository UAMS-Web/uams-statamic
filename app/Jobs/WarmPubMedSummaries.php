<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\PubMed\PubMedEsummaryService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Support\Facades\Log;

/**
 * Warms the PubMed E-summary cache for a batch of PMIDs out of band so the
 * request-time `research_publication_select` computed field can read cache-only
 * and never block a render on PubMed HTTP or pacing sleeps (UAMS-Web/uams-statamic-archive#865).
 *
 * Dispatched by the `pubmed:warm` command (scheduled). Each PMID is fetched
 * through {@see PubMedEsummaryService::rememberSummaryRow()}, which paces every
 * fetch against the application-wide E-utilities limiter. A missing record is
 * cached, so it is not re-fetched on every warm; a failed request is not, so the
 * next warm asks again.
 *
 * It may run for 80 seconds: above the worker's default of 60, and below the
 * `retry_after` of every queue connection in config/queue.php, past which a
 * second worker would take the job up while the first still runs it.
 */
#[Timeout(
    // WarmPubMedSummariesTest pins the value, and still no run can kill these two mutants: the
    // line of an attribute is never counted as covered, so no test is run against them.
    // owner: @joshdaugherty, review: 2027-01-26
    // @pest-mutate-ignore: DecrementInteger, IncrementInteger
    80
)]
final class WarmPubMedSummaries implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $pmids  PubMed identifier strings to warm
     */
    public function __construct(
        public array $pmids
    ) {}

    /**
     * Fetch and cache each PMID's E-summary row, pacing between network calls.
     *
     * Each PMID is isolated: a network failure (e.g. a thrown ConnectionException
     * when NCBI times out or resets a rate-limited call) is logged and skipped so
     * it neither leaves the rest of the batch cold nor — under the `sync` queue,
     * where this runs inline in the `pubmed:warm` command — aborts the remaining
     * chunks. The next scheduled warm retries the cold PMID.
     */
    public function handle(PubMedEsummaryService $pubMedEsummaryService): void
    {
        foreach ($this->pmids as $pmid) {
            try {
                $pubMedEsummaryService->rememberSummaryRow($pmid);
            } catch (\Throwable $throwable) {
                Log::warning('WarmPubMedSummaries: failed to warm PMID', [
                    'pmid' => $pmid,
                    'message' => PubMedEsummaryService::messageForLog($throwable),
                ]);
            }
        }
    }
}
