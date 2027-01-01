<?php

declare(strict_types=1);

namespace Scripts\SearchUpdateProxy;

/**
 * Tell whether a store directory is under the application's content, whichever separator spells it.
 */
final class ContentDirectory
{
    /**
     * The part of a directory below the content root.
     *
     * @param  string  $directory  A store's directory
     * @param  string  $content  The content root
     * @return string|null The remainder with `/` separators, or null when the directory is elsewhere
     */
    public static function below(string $directory, string $content): ?string
    {
        $directory = str_replace('\\', '/', $directory);
        $content = str_replace('\\', '/', $content);

        return str_starts_with($directory, $content) ? substr($directory, strlen($content)) : null;
    }
}
