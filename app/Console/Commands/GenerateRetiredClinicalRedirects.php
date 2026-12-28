<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Redirects\RetiredClinicalRedirects;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Writes the redirects from the retired WordPress condition and treatment addresses to
 * their areas of expertise (#159).
 *
 * Run it after the clinical content is imported, with `--dry-run` first. An address that
 * already has a rule is skipped, so it is safe to run again after another import.
 *
 * @command php artisan content:generate-retired-clinical-redirects
 */
#[Description('Redirect retired WordPress condition and treatment addresses to their areas of expertise')]
#[Signature('content:generate-retired-clinical-redirects
                            {--dry-run : Report the redirects that would be written without writing them}')]
class GenerateRetiredClinicalRedirects extends Command
{
    /**
     * Plan the redirects, write them unless this is a dry run, and report the entries
     * that need attention.
     */
    public function handle(RetiredClinicalRedirects $redirects): int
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

        foreach ($plan['without_area'] as $entry) {
            $this->warn("No published area of expertise, sent to the expertise index: {$entry}");
        }

        foreach ($plan['without_address'] as $entry) {
            $this->warn("No WordPress address of the expected form, no redirect: {$entry}");
        }

        $this->info(sprintf(
            '%s %d redirects. %d addresses already had one.',
            $dryRun ? 'Would write' : 'Wrote',
            \count($plan['rows']),
            $plan['existing'],
        ));

        return self::SUCCESS;
    }
}
