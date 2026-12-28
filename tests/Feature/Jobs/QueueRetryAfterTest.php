<?php

declare(strict_types=1);

use Illuminate\Queue\Attributes\Timeout;
use Tests\TestCase;
use UAMSWeb\Aether\MediaEmbeds\Jobs\SyncHealthTalkEpisodes;
use UAMSWeb\Aether\People\ListingsManagement\Import\ImportReviews;
use UAMSWeb\Aether\People\ListingsManagement\Performance\SyncMetrics;
use UAMSWeb\Aether\People\ListingsManagement\Replies\RetryReviewReply;

/**
 * Tests that the queue waits longer than any job's limit before it hands the job out again (#2531).
 *
 * Past `retry_after` a second worker takes up a job that is still running. The upper bound, the
 * scheduled jobs' unique locks, is checked for the database connection in `UniqueJobLockExpiryTest`.
 *
 * @command  php artisan test --compact tests/Feature/Jobs/QueueRetryAfterTest.php
 */
uses(TestCase::class);

dataset('connections that hand a job out again', ['database', 'beanstalkd', 'redis']);

it('waits longer than the longest limit a job sets', function (string $connection): void {
    $limits = [
        (new ReflectionClass(SyncHealthTalkEpisodes::class))->getAttributes(Timeout::class)[0]->newInstance()->timeout,
        (new ReflectionClass(RetryReviewReply::class))->getAttributes(Timeout::class)[0]->newInstance()->timeout,
        (new ImportReviews)->timeout,
        (new SyncMetrics)->timeout,
    ];

    // Each of these jobs sets more than 90 seconds, so a limit that was not read cannot pass unseen
    expect(min($limits))->toBeGreaterThan(90)
        ->and(config()->integer("queue.connections.{$connection}.retry_after"))->toBeGreaterThan(max($limits));
})->with('connections that hand a job out again')->coversNothing();

it('stays shorter than the unique lock of a scheduled job', function (string $connection): void {
    expect(config()->integer("queue.connections.{$connection}.retry_after"))->toBeLessThan(3600);
})->with('connections that hand a job out again')->coversNothing();

it('takes the value from the environment', function (string $connection, string $variable): void {
    $before = $_SERVER[$variable] ?? null;
    $_SERVER[$variable] = '45';

    try {
        $queue = require config_path('queue.php');
    } finally {
        if ($before === null) {
            unset($_SERVER[$variable]);
        } else {
            $_SERVER[$variable] = $before;
        }
    }

    expect(data_get($queue, "connections.{$connection}.retry_after"))->toBe(45);
})->with([
    ['database', 'DB_QUEUE_RETRY_AFTER'],
    ['beanstalkd', 'BEANSTALKD_QUEUE_RETRY_AFTER'],
    ['redis', 'REDIS_QUEUE_RETRY_AFTER'],
])->coversNothing();
