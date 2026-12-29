<?php

declare(strict_types=1);

namespace App\Services\Assets;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Imagick;
use Spatie\ImageOptimizer\Image;
use Spatie\ImageOptimizer\Optimizer;
use Spatie\ImageOptimizer\OptimizerChain;
use Spatie\ImageOptimizer\Optimizers\Gifsicle;
use Spatie\ImageOptimizer\Optimizers\Jpegoptim;
use Spatie\ImageOptimizer\Optimizers\Optipng;
use Spatie\ImageOptimizer\Optimizers\Pngquant;
use Symfony\Component\Process\Exception\ProcessFailedException;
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
     * The codes `pngquant` ends with when it leaves an image alone: the result would be larger,
     * or would look worse than the lowest quality allows.
     *
     * @var list<int>
     */
    private const array PNGQUANT_DECLINED = [98, 99];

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
     * @param  string  $path  Absolute path of the image, which is overwritten.
     * @param  int  $quality  The highest quality a JPEG may keep.
     * @param  string  $asset  The asset's ID, to name in a warning.
     */
    public function optimize(string $path, int $quality, string $asset): void
    {
        $copy = "{$path}-optimized";

        try {
            $optimizers = $this->optimizers($path, $quality);

            // Leave a format with no program alone
            if ($optimizers === []) {
                return;
            }

            // Work on a copy, so a program that stops halfway cannot leave a broken file
            $chain = new OptimizerChain;
            $chain->setOptimizers($optimizers);
            $chain->setTimeout(Config::integer('image_optimization.timeout'));
            $chain->throws(fn (Throwable $throwable, Optimizer $optimizer) => $this->report($throwable, $optimizer, $asset));
            $chain->optimize($path, $copy);

            clearstatcache();

            // Use the copy only when it is smaller, and still an image of the same size
            if (
                filesize($copy) < filesize($path)
                && \array_slice(@getimagesize($copy) ?: [], 0, 3) === \array_slice(@getimagesize($path) ?: [], 0, 3)
            ) {
                rename($copy, $path);
                clearstatcache();
            }
        } catch (Throwable $throwable) {
            Log::warning('An uploaded image could not be optimized, so it is stored without that.', [
                'asset' => $asset,
                'error' => $throwable->getMessage(),
            ]);
        } finally {
            // Remove a copy that was not used
            if (is_file($copy)) {
                unlink($copy);
            }
        }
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
        $optimizers = match ((new Image($path))->mime()) {
            'image/jpeg' => [new Jpegoptim([
                // The order matters: what is kept is named after everything is dropped
                '--strip-all', '--keep-icc', '--all-progressive', '--quiet',
                // Without a limit the same pixels are stored in less room
                ...($this->jpegQuality($path) > $quality ? ["--max={$quality}"] : []),
            ])],
            'image/png' => $this->pngOptimizers($path),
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
     * Choose the programs for a PNG.
     *
     * @param  string  $path  Absolute path of the image.
     * @return list<Optipng|Pngquant>
     */
    private function pngOptimizers(string $path): array
    {
        // Neither program keeps an animation
        if ($this->normalizer->isAnimatedPng($path)) {
            return [];
        }

        $lossless = new Optipng(['-o2', '-quiet']);

        // An image that has a palette already has no colors to lose
        if (file_get_contents($path, offset: 25, length: 1) === "\x03") {
            return [$lossless];
        }

        return [
            new Pngquant(['--force', '--skip-if-larger', '--quality='.Config::string('image_optimization.png_quality')]),
            $lossless,
        ];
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
     * Log a program that is missing or failed, unless it only declined the image.
     *
     * @param  Throwable  $throwable  What went wrong.
     * @param  Optimizer  $optimizer  The program that ran.
     * @param  string  $asset  The asset's ID.
     */
    private function report(Throwable $throwable, Optimizer $optimizer, string $asset): void
    {
        $code = $throwable instanceof ProcessFailedException ? $throwable->getProcess()->getExitCode() : null;

        // An image that keeps its colors is the setting doing its work
        if ($optimizer instanceof Pngquant && \in_array($code, self::PNGQUANT_DECLINED, true)) {
            return;
        }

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
