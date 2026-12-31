<?php

declare(strict_types=1);

namespace App\Services\Assets;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Imagick;
use Spatie\ImageOptimizer\Image;
use Spatie\ImageOptimizer\Optimizer;
use Spatie\ImageOptimizer\Optimizers\Gifsicle;
use Spatie\ImageOptimizer\Optimizers\Jpegoptim;
use Spatie\ImageOptimizer\Optimizers\Optipng;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Makes an image file smaller with the program for its format.
 *
 * The settings are the app's own. The package's defaults remove the copyright notice and the
 * color profile, and reduce every PNG to 256 colors.
 */
class ImageOptimizer
{
    /**
     * Create the optimizer.
     *
     * @param  ImageNormalizer  $normalizer  Tells an animated PNG from a still one.
     */
    public function __construct(
        private readonly ImageNormalizer $normalizer
    ) {}

    /**
     * Make an image smaller where it can be. It never throws.
     *
     * WebP, AVIF and SVG files are left alone: the first two would lose quality again, and the
     * program for SVG removes descriptions and can break a file.
     *
     * @param  string  $path  Absolute path of the image, which is overwritten. A copy can stay beside
     *                        it, so the caller removes the directory.
     * @param  int  $quality  The highest quality a JPEG may keep.
     * @param  string  $asset  The asset's ID, to name in a warning.
     * @return list<string> The programs that were stopped because they took too long.
     */
    public function optimize(string $path, int $quality, string $asset): array
    {
        $stopped = [];

        try {
            foreach ($this->optimizers($path, $quality) as $optimizer) {
                if (! $this->run($optimizer, $path, $asset)) {
                    $stopped[] = $optimizer->binaryName();
                }
            }
        } catch (Throwable $throwable) {
            Log::warning('An uploaded image could not be optimized, so it is stored without that.', [
                'asset' => $asset,
                'error' => $throwable->getMessage(),
            ]);
        }

        return $stopped;
    }

    /**
     * Run one program on a copy, and use the copy when it is whole and smaller.
     *
     * @param  Optimizer  $optimizer  The program.
     * @param  string  $path  Absolute path of the image, which a good copy replaces.
     * @param  string  $asset  The asset's ID, to name in a warning.
     * @return bool False when the program was stopped because it took too long.
     */
    private function run(Optimizer $optimizer, string $path, string $asset): bool
    {
        $copy = "{$path}-optimized";
        copy($path, $copy);
        $optimizer->setImagePath($copy);

        // Put the program in the place of the shell that starts it, or stopping it on time stops only
        // the shell and the program runs on. Windows has no such command, and stops both
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $start = PHP_OS_FAMILY === 'Windows' ? '' : 'exec ';

        // The package's own runner cannot do that, so only its commands are used
        $process = Process::fromShellCommandline($start.$optimizer->getCommand());

        // Nobody waits for a command as a person waits for an upload
        $process->setTimeout(Config::integer(
            App::runningInConsole() ? 'image_optimization.console_timeout' : 'image_optimization.timeout'
        ));

        try {
            $process->mustRun();
        } catch (Throwable $throwable) {
            $this->report($throwable, $optimizer, $asset);

            // What it leaves can be a smaller file that is only part of the picture
            return ! $throwable instanceof ProcessTimedOutException;
        }

        // Read the size the program left, not one PHP remembers. PHP remembers one file at a time,
        // so whether this matters depends on what was looked at last
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: RemoveFunctionCall
        clearstatcache();

        // Use a copy that is smaller and still the same kind and size of picture
        if (
            filesize($copy) < filesize($path)
            && \array_slice(@getimagesize($copy) ?: [], 0, 3) === \array_slice(@getimagesize($path) ?: [], 0, 3)
        ) {
            rename($copy, $path);
        }

        return true;
    }

    /**
     * Choose the programs for an image, in the order they run.
     *
     * @param  string  $path  Absolute path of the image.
     * @param  int  $quality  The highest quality a JPEG may keep.
     * @return list<Optimizer>
     */
    private function optimizers(string $path, int $quality): array
    {
        $optimizers = match (new Image($path)->mime()) {
            'image/jpeg' => [new Jpegoptim([
                // The order matters: what is kept is named after everything is dropped
                '--strip-all', '--keep-icc', '--all-progressive', '--quiet',
                // Without a limit the same pixels are stored in less room
                ...($this->jpegQuality($path) > $quality ? ["--max={$quality}"] : []),
            ])],
            // Only a lossless program, and none for an animation, which it does not keep
            'image/png' => $this->normalizer->isAnimatedPng($path) ? [] : [new Optipng(['-o2', '-quiet'])],
            'image/gif' => [new Gifsicle(['--optimize=3', '--no-warnings'])],
            default => [],
        };

        // Look for the programs where the settings say they are
        foreach ($optimizers as $optimizer) {
            $optimizer->setBinaryPath(Config::string('image_optimization.program_directory'));
        }

        return $optimizers;
    }

    /**
     * Estimate the quality a JPEG was saved at, which the file does not record.
     *
     * @param  string  $path  Absolute path of the image.
     */
    private function jpegQuality(string $path): int
    {
        $header = new Imagick;
        $header->pingImage("jpeg:{$path}");

        return $header->getImageCompressionQuality();
    }

    /**
     * Log a program that is missing or failed.
     *
     * @param  Throwable  $throwable  What went wrong.
     * @param  Optimizer  $optimizer  The program that ran.
     * @param  string  $asset  The asset's ID.
     */
    private function report(Throwable $throwable, Optimizer $optimizer, string $asset): void
    {
        $code = $throwable instanceof ProcessFailedException ? $throwable->getProcess()->getExitCode() : null;

        Log::warning('An image program is missing or failed, so an image is stored without it.', [
            'program' => $optimizer->binaryName(),
            'asset' => $asset,
            'exit_code' => $code,
            'error' => $throwable instanceof ProcessFailedException
                ? trim($throwable->getProcess()->getErrorOutput())
                : $throwable->getMessage(),
        ]);
    }
}
