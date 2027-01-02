<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Redirects\ClinicalAddressRedirects;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Writes the redirects from the WordPress provider addresses to the clinical profiles, and
 * from the three WordPress clinical lists to theirs (#2774).
 *
 * Run it after the clinical content is imported and before
 * `content:generate-migration-redirects`, with `--dry-run` first. That command would
 * otherwise send each provider address to the university profile, and an address that has a
 * rule is skipped here. It is safe to run again after another import.
 *
 * @command php artisan content:generate-clinical-address-redirects
 */
#[Description('Redirect WordPress provider and clinical list addresses to their pages on the health site')]
#[Signature('content:generate-clinical-address-redirects
                            {--dry-run : Report the redirects that would be written without writing them}')]
class GenerateClinicalAddressRedirects extends Command
{
    /**
     * Plan the redirects, write them unless this is a dry run, and report the counts.
     */
    public function handle(ClinicalAddressRedirects $redirects): int
    {
        $dryRun = $this->option('dry-run') === true;

        try {
            $plan = $redirects->plan();

            if (! $dryRun) {
                $redirects->write($plan['rows']);
            }
        } catch (RuntimeException $runtimeException) {
            $this->error($runtimeException->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s %d redirects. %d addresses already had one. %d people have no clinical profile, so content:generate-migration-redirects plans their address.',
            $dryRun ? 'Would write' : 'Wrote',
            \count($plan['rows']),
            $plan['existing'],
            $plan['without_profile'],
        ));

        return self::SUCCESS;
    }
}
