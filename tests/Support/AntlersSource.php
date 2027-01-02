<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;

/**
 * Reads an Antlers template for a test that checks its source.
 */
final class AntlersSource
{
    /**
     * The template at a path, without its Antlers comments.
     *
     * A template often describes its own markup in a comment, so a check on the
     * whole file can pass after the code it names is gone.
     *
     * @param  string  $path  The template's full path.
     * @return string The source that Antlers runs or prints.
     */
    public static function withoutComments(string $path): string
    {
        $source = File::get($path);

        return preg_replace('/\{\{#.*?#\}\}/s', '', $source) ?? $source;
    }
}
