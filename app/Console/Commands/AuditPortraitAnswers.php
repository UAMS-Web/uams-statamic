<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Statamic\Eloquent\Assets\Asset;
use Generator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Statamic\Assets\AssetContainer as StatamicAssetContainer;
use Statamic\Facades\AssetContainer;

/**
 * List the portraits that lack an answer to a required portrait question (UAMS-Web/uams-statamic#2672).
 *
 * The questions are required in the Control Panel, and an import does not answer them, so this is
 * how an editor finds what is left. It reads only, and exits zero however many are listed.
 *
 * @command php artisan portraits:audit-answers
 */
#[Description('List the portraits that lack an answer to a required portrait question')]
#[Signature('portraits:audit-answers')]
class AuditPortraitAnswers extends Command
{
    /**
     * The containers that ask the questions.
     */
    private const array CONTAINERS = ['portraits', 'portraits_wide'];

    /**
     * Execute the console command.
     *
     * @return int SUCCESS, or FAILURE when a container is absent and so was not looked at.
     */
    public function handle(): int
    {
        $portraits = 0;
        $unanswered = 0;
        $absent = [];

        foreach (self::CONTAINERS as $handle) {
            $container = AssetContainer::find($handle);

            if (! $container instanceof StatamicAssetContainer) {
                $absent[] = $handle;

                continue;
            }

            foreach ($this->portraits($container) as $id => $asset) {
                $portraits++;
                $missing = $this->missingAnswers($asset);

                if ($missing !== []) {
                    $unanswered++;
                    $this->line(\sprintf('  %s: %s', $id, implode(', ', $missing)));
                }
            }
        }

        $this->info(\sprintf('%d of %d portraits are missing answers.', $unanswered, $portraits));

        // A count that left a container out is not a clean report
        if ($absent !== []) {
            $this->error(\sprintf('Not looked at, because the container does not exist: %s.', implode(', ', $absent)));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * List a container's images, going by the files, since a file can be stored with no record.
     *
     * @param  StatamicAssetContainer  $container  The container to read.
     * @return Generator<string, Asset> Each image, by its ID.
     */
    private function portraits(StatamicAssetContainer $container): Generator
    {
        $disk = $container->diskHandle();

        foreach (\is_string($disk) ? Storage::disk($disk)->allFiles() : [] as $path) {
            /** @var Asset $asset */
            $asset = $container->makeAsset($path);

            if ($asset->isImage()) {
                yield "{$container->handle()}::{$path}" => $asset;
            }
        }
    }

    /**
     * Name the required questions a portrait has no answer to.
     *
     * The background question is asked only of a studio portrait. A "no" is an answer.
     *
     * @param  Asset  $asset  The portrait.
     * @return array<int, string> The field handles, in the order the form asks them.
     */
    private function missingAnswers(Asset $asset): array
    {
        $isStudio = filter_var($asset->get('studio_query'), FILTER_VALIDATE_BOOLEAN);
        $questions = ['date_taken', 'studio_query', ...($isStudio ? ['background_query'] : []), 'direction_query'];

        // A save drops an empty text, but a row copied from a metadata file can hold one
        return array_filter(
            $questions,
            static fn (string $handle): bool => \in_array($asset->get($handle), [null, ''], true),
        );
    }
}
