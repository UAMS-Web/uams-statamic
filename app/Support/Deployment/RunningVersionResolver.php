<?php

declare(strict_types=1);

namespace App\Support\Deployment;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;

/**
 * Reads which commit and release tag the application's checkout is running
 * (UAMS-Web/uams-statamic#2067).
 *
 * It asks git on every call and caches nothing, so the answer follows a deployment's update
 * the moment the checkout moves, with no cache to clear. `git describe` names the newest tag
 * reachable from `HEAD` and the commits since it, which covers a branch and a detached `HEAD`
 * alike. Without a reachable release tag (a shallow clone without tags, say) it falls back to
 * the commit alone, and without a readable repository it returns null.
 */
class RunningVersionResolver
{
    /**
     * The release tags `git describe` may name: `v` followed by a digit, pre-releases included.
     */
    public const string TAG_PATTERN = 'v[0-9]*';

    /**
     * Seconds a single git call may take before the version reads as unknown.
     */
    public const int TIMEOUT_SECONDS = 5;

    /**
     * The checkout's root directory.
     */
    private readonly string $path;

    /**
     * @param  string|null  $path  The checkout's root; defaults to the application's base path.
     * @param  int  $timeoutSeconds  Seconds a single git call may take; a test running git under load passes more.
     */
    public function __construct(?string $path = null, private readonly int $timeoutSeconds = self::TIMEOUT_SECONDS)
    {
        $this->path = $path ?? base_path();
    }

    /**
     * Resolve the running commit and release, or null when git cannot read the checkout.
     */
    public function resolve(): ?RunningVersion
    {
        // Name the newest reachable release tag and the commits since it, as <tag>-<n>-g<hash>
        $described = $this->git(['describe', '--tags', '--long', '--abbrev=7', '--match', self::TAG_PATTERN, 'HEAD']);

        // The tag may itself hold hyphens (v1.0.0-rc.2), so anchor on the last two fields
        if ($described !== null && preg_match('/^(?<tag>.+)-(?<ahead>\d+)-g(?<commit>[0-9a-f]{7,})$/', $described, $match) === 1) {
            return new RunningVersion(substr($match['commit'], 0, 7), $match['tag'], (int) $match['ahead']);
        }

        // No reachable release tag: report the commit alone
        $commit = $this->git(['rev-parse', '--short=7', 'HEAD']);

        if ($commit !== null && preg_match('/^[0-9a-f]{7,}$/', $commit) === 1) {
            return new RunningVersion(substr($commit, 0, 7));
        }

        return null;
    }

    /**
     * Run one read-only git command in the checkout and return its trimmed output, or null on failure.
     *
     * `GIT_CEILING_DIRECTORIES` stops git from climbing above the checkout, so a deploy without a
     * `.git` directory reads as unknown rather than as whatever repository encloses it. The
     * `safe.directory` setting lets the web server's user read a checkout another user owns.
     *
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): ?string
    {
        try {
            $result = Process::path($this->path)
                ->env(['GIT_CEILING_DIRECTORIES' => dirname($this->path)])
                ->timeout($this->timeoutSeconds)
                ->run(['git', '-c', 'safe.directory='.$this->path, ...$arguments]);
        } catch (ProcessRuntimeException $processRuntimeException) {
            // Git missing or too slow: the version is unknown, and the log says why
            Log::warning('Could not run git to read the running version.', [
                'path' => $this->path,
                'arguments' => $arguments,
                'error' => $processRuntimeException->getMessage(),
            ]);

            return null;
        }

        // A non-zero exit is an expected state (no tags, no repository), not an error
        return $result->successful() ? trim($result->output()) : null;
    }
}
