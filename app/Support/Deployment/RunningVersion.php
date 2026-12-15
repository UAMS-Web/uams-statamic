<?php

declare(strict_types=1);

namespace App\Support\Deployment;

/**
 * The commit and release a checkout is running, as {@see RunningVersionResolver} read it
 * (UAMS-Web/uams-statamic#2067).
 *
 * Three shapes: on a release (`$tag` set, `$ahead` 0), past a release (`$tag` set, `$ahead`
 * above 0), and commit only (`$tag` null), for a checkout with no reachable release tag. A
 * checkout whose commit cannot be read at all is represented by no instance.
 */
final readonly class RunningVersion
{
    /**
     * @param  string  $commit  The first seven characters of the running commit's hash.
     * @param  string|null  $tag  The newest release tag reachable from the commit, or null when none is.
     * @param  int  $ahead  How many commits the running commit is past `$tag`; 0 without a tag.
     */
    public function __construct(
        public string $commit,
        public ?string $tag = null,
        public int $ahead = 0,
    ) {}

    /**
     * Whether the running commit is the one the release tag points to.
     */
    public function isOnRelease(): bool
    {
        return $this->tag !== null && $this->ahead === 0;
    }
}
