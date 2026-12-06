<?php

declare(strict_types=1);

use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use UAMSWeb\Aether\Classifieds\Jobs\UnpublishExpiredClassifieds;
use UAMSWeb\Aether\Clinical\Jobs\RefreshProviderEligibilityForDatedLocations;

/**
 * Tests that a unique job's lock holds during a run and expires after one that never finished (#488).
 *
 * A faked queue never runs the job, so nothing releases the lock, which is the state a killed worker
 * leaves. The array store keeps the lock inside this process, so a parallel worker cannot see it.
 *
 * @covers \UAMSWeb\Aether\Clinical\Jobs\RefreshProviderEligibilityForDatedLocations
 * @covers \UAMSWeb\Aether\Classifieds\Jobs\UnpublishExpiredClassifieds
 *
 * @command  php artisan test --compact tests/Feature/Jobs/UniqueJobLockExpiryTest.php
 */
uses(TestCase::class);

beforeEach(function (): void {
    Config::set('cache.default', 'array');
    Cache::setDefaultDriver('array');
    Queue::fake();
});

/**
 * Read the seconds a job gives its lock, from its `uniqueFor()` method or else its `UniqueFor` attribute.
 *
 * @param  object  $job  The job under test.
 * @return int The lock's seconds.
 */
function uniqueLockSeconds(object $job): int
{
    // The classifieds job declares the lock through a method, which the queue reads ahead of the attribute
    if ($job instanceof UnpublishExpiredClassifieds) {
        return $job->uniqueFor();
    }

    return (new ReflectionClass($job))->getAttributes(UniqueFor::class)[0]->newInstance()->uniqueFor;
}

dataset('unique jobs', [
    'expired classifieds' => [fn (): UnpublishExpiredClassifieds => new UnpublishExpiredClassifieds],
    'dated locations' => [fn (): RefreshProviderEligibilityForDatedLocations => new RefreshProviderEligibilityForDatedLocations],
]);

it('drops a second dispatch while the lock is held', function (UnpublishExpiredClassifieds|RefreshProviderEligibilityForDatedLocations $job): void {
    $job::dispatch();

    $this->travel(uniqueLockSeconds($job) - 1)->seconds();

    $job::dispatch();

    Queue::assertPushed($job::class, 1);
})->with('unique jobs');

it('accepts a dispatch once the lock from a lost run has expired', function (UnpublishExpiredClassifieds|RefreshProviderEligibilityForDatedLocations $job): void {
    $job::dispatch();

    $this->travel(uniqueLockSeconds($job) + 1)->seconds();

    $job::dispatch();

    Queue::assertPushed($job::class, 2);
})->with('unique jobs');

it('outlasts the time the queue gives a run', function (UnpublishExpiredClassifieds|RefreshProviderEligibilityForDatedLocations $job): void {
    expect(uniqueLockSeconds($job))->toBeGreaterThan(config()->integer('queue.connections.database.retry_after'));
})->with('unique jobs');
