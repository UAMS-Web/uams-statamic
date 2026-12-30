<?php

declare(strict_types=1);

use App\Support\Deployment\RunningVersion;
use App\Support\Deployment\RunningVersionResolver;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

uses(TestCase::class);

covers(RunningVersionResolver::class, RunningVersion::class);

/**
 * UAMS-Web/uams-statamic#2067: the resolver reads the running commit and release tag from git.
 * Each case builds a real repository in a fresh temporary directory, so the commands run are
 * the ones a deployed checkout runs, and nothing is shared between workers.
 *
 * @command  php artisan test --compact tests/Feature/Support/Deployment/RunningVersionResolverTest.php
 */
beforeEach(function (): void {
    $this->runningVersionRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'running-version-'.bin2hex(random_bytes(6));
    $this->runningVersionRepo = $this->runningVersionRoot.DIRECTORY_SEPARATOR.'site';
    mkdir($this->runningVersionRepo, 0777, true);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->runningVersionRoot);
});

/**
 * Run git in a test repository with a fixed identity, failing the test on a non-zero exit.
 *
 * @param  list<string>  $arguments
 */
function runningVersionGit(string $repo, array $arguments): string
{
    $process = new SymfonyProcess(['git', '-c', 'user.name=James T. Kirk', '-c', 'user.email=kirk@enterprise.test', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false', ...$arguments], $repo);
    $process->mustRun();

    return trim($process->getOutput());
}

/**
 * Initialize a repository and make the given number of empty commits.
 */
function runningVersionCommits(string $repo, int $count, bool $init = true): void
{
    if ($init) {
        runningVersionGit($repo, ['init', '--quiet']);
    }

    for ($i = 0; $i < $count; $i++) {
        runningVersionGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'Captain\'s log '.$i]);
    }
}

/**
 * A resolver for a real repository, with a time limit a loaded runner cannot reach. Measured on
 * Windows 11 with eight of these repositories at once, `git describe` took up to 5.7 seconds, past
 * the five seconds a deployment allows it (#2100).
 */
function runningVersionResolver(string $repo): RunningVersionResolver
{
    return new RunningVersionResolver($repo, timeoutSeconds: 60);
}

it('reports the tag and commit, with no commits ahead, on a release tag', function (): void {
    runningVersionCommits($this->runningVersionRepo, 2);
    runningVersionGit($this->runningVersionRepo, ['tag', 'v0.52.0']);
    $head = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);

    $version = runningVersionResolver($this->runningVersionRepo)->resolve();

    expect($version)->toEqual(new RunningVersion(substr($head, 0, 7), 'v0.52.0', 0))
        ->and($version?->isOnRelease())->toBeTrue();
});

it('reports the commit, the commits ahead and the tag past a release', function (): void {
    runningVersionCommits($this->runningVersionRepo, 1);
    runningVersionGit($this->runningVersionRepo, ['tag', '-a', 'v0.52.0', '-m', 'Release']);
    runningVersionCommits($this->runningVersionRepo, 3, init: false);
    $head = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);

    $version = runningVersionResolver($this->runningVersionRepo)->resolve();

    expect($version)->toEqual(new RunningVersion(substr($head, 0, 7), 'v0.52.0', 3))
        ->and($version?->isOnRelease())->toBeFalse();
});

it('reports the newest reachable tag, a pre-release with hyphens included', function (): void {
    runningVersionCommits($this->runningVersionRepo, 1);
    runningVersionGit($this->runningVersionRepo, ['tag', 'v0.52.0']);
    runningVersionCommits($this->runningVersionRepo, 1, init: false);
    runningVersionGit($this->runningVersionRepo, ['tag', 'v0.53.0-rc.2']);
    runningVersionCommits($this->runningVersionRepo, 1, init: false);
    $head = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);

    expect(runningVersionResolver($this->runningVersionRepo)->resolve())
        ->toEqual(new RunningVersion(substr($head, 0, 7), 'v0.53.0-rc.2', 1));
});

it('reports a detached HEAD left by checking out a tag', function (): void {
    runningVersionCommits($this->runningVersionRepo, 1);
    runningVersionGit($this->runningVersionRepo, ['tag', 'v0.51.0']);
    $tagged = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);
    runningVersionCommits($this->runningVersionRepo, 2, init: false);
    runningVersionGit($this->runningVersionRepo, ['checkout', '--quiet', 'v0.51.0']);

    expect(runningVersionGit($this->runningVersionRepo, ['rev-parse', '--abbrev-ref', 'HEAD']))->toBe('HEAD')
        ->and(runningVersionResolver($this->runningVersionRepo)->resolve())
        ->toEqual(new RunningVersion(substr($tagged, 0, 7), 'v0.51.0', 0));
});

it('ignores a tag that is not a release tag', function (): void {
    runningVersionCommits($this->runningVersionRepo, 1);
    runningVersionGit($this->runningVersionRepo, ['tag', 'v0.50.0']);
    runningVersionCommits($this->runningVersionRepo, 1, init: false);
    runningVersionGit($this->runningVersionRepo, ['tag', 'deployed-staging']);
    $head = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);

    expect(runningVersionResolver($this->runningVersionRepo)->resolve())
        ->toEqual(new RunningVersion(substr($head, 0, 7), 'v0.50.0', 1));
});

it('reports the commit alone when no release tag is reachable', function (): void {
    runningVersionCommits($this->runningVersionRepo, 2);
    $head = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);

    $version = runningVersionResolver($this->runningVersionRepo)->resolve();

    expect($version)->toEqual(new RunningVersion(substr($head, 0, 7)))
        ->and($version?->ahead)->toBe(0)
        ->and($version?->isOnRelease())->toBeFalse();
});

it('follows the checkout as it moves, with nothing cached', function (): void {
    runningVersionCommits($this->runningVersionRepo, 1);
    runningVersionGit($this->runningVersionRepo, ['tag', 'v0.52.0']);
    $resolver = runningVersionResolver($this->runningVersionRepo);
    $first = $resolver->resolve();

    runningVersionCommits($this->runningVersionRepo, 1, init: false);
    $head = runningVersionGit($this->runningVersionRepo, ['rev-parse', 'HEAD']);

    expect($first?->ahead)->toBe(0)
        ->and($resolver->resolve())->toEqual(new RunningVersion(substr($head, 0, 7), 'v0.52.0', 1));
});

it('returns null for a directory with no repository, even inside one', function (): void {
    // The enclosing directory is a repository with a release tag; the site directory is not
    runningVersionCommits($this->runningVersionRoot, 1);
    runningVersionGit($this->runningVersionRoot, ['tag', 'v9.9.9']);

    expect(runningVersionResolver($this->runningVersionRepo)->resolve())->toBeNull();
});

it('returns null and logs when git times out', function (): void {
    $log = Log::spy();
    $timedOut = new SymfonyTimedOutException(new SymfonyProcess(['git']), SymfonyTimedOutException::TYPE_GENERAL);
    Process::fake(function () use ($timedOut): never {
        throw new ProcessTimedOutException($timedOut, new FakeProcessResult);
    });

    expect((new RunningVersionResolver($this->runningVersionRepo))->resolve())->toBeNull();

    // Each warning names the git command that ran out of time and why
    foreach (['describe', 'rev-parse'] as $command) {
        $log->shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'Could not run git to read the running version.'
                && $context['path'] === $this->runningVersionRepo
                && \is_array($context['arguments'] ?? null) && ($context['arguments'][0] ?? null) === $command
                && ($context['error'] ?? null) === $timedOut->getMessage())
            ->once();
    }
});

it('runs git in the checkout with a ceiling above it and a five second limit', function (): void {
    Process::fake(['*' => Process::result('v0.52.0-0-g1701170')]);

    expect((new RunningVersionResolver($this->runningVersionRepo))->resolve())
        ->toEqual(new RunningVersion('1701170', 'v0.52.0', 0));

    Process::assertRan(fn (PendingProcess $process): bool => $process->path === $this->runningVersionRepo
        && $process->timeout === 5
        && $process->environment === ['GIT_CEILING_DIRECTORIES' => $this->runningVersionRoot]
        && $process->command === ['git', '-c', 'safe.directory='.$this->runningVersionRepo, 'describe', '--tags', '--long', '--abbrev=7', '--match', 'v[0-9]*', 'HEAD']);
});

it('shortens a longer hash git prints to seven characters', function (): void {
    // git lengthens an abbreviated hash past --abbrev when seven characters are ambiguous
    Process::fake(['*' => Process::result('v0.52.0-3-g1701170abc')]);

    expect((new RunningVersionResolver($this->runningVersionRepo))->resolve())
        ->toEqual(new RunningVersion('1701170', 'v0.52.0', 3));
});

it('reads git output with a line ending, a Windows one included', function (string $ending): void {
    Process::fake([
        '*describe*' => Process::result("v0.52.0-0-g1701170{$ending}"),
        '*rev-parse*' => Process::result("1701170{$ending}"),
    ]);

    expect((new RunningVersionResolver($this->runningVersionRepo))->resolve())
        ->toEqual(new RunningVersion('1701170', 'v0.52.0', 0));
})->with([
    'a line feed' => ["\n"],
    'a carriage return and line feed' => ["\r\n"],
]);

it('runs git with the time limit it was given', function (): void {
    Process::fake(['*' => Process::result('v0.52.0-0-g1701170')]);

    (new RunningVersionResolver($this->runningVersionRepo, timeoutSeconds: 60))->resolve();

    Process::assertRan(fn (PendingProcess $process): bool => $process->timeout === 60);
    Process::assertNotRan(fn (PendingProcess $process): bool => $process->timeout !== 60);
});

it('falls back to the commit when describe prints something unexpected, and to null when rev-parse does', function (): void {
    Process::fake([
        '*describe*' => Process::result('not a description'),
        '*rev-parse*' => Process::result('abcdef0123'),
    ]);

    expect((new RunningVersionResolver($this->runningVersionRepo))->resolve())->toEqual(new RunningVersion('abcdef0'));

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['git', '-c', 'safe.directory='.$this->runningVersionRepo, 'rev-parse', '--short=7', 'HEAD']);

    Process::fake([
        '*describe*' => Process::result('', exitCode: 128),
        '*rev-parse*' => Process::result('fatal: not a git repository'),
    ]);

    expect((new RunningVersionResolver($this->runningVersionRepo))->resolve())->toBeNull();
});
