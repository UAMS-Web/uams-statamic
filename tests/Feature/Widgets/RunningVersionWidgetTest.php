<?php

declare(strict_types=1);

use App\Support\Deployment\RunningVersion as RunningVersionValue;
use App\Support\Deployment\RunningVersionResolver;
use App\Widgets\RunningVersion;
use Illuminate\View\View;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Statamic\Auth\User;
use Statamic\Facades\User as UserFacade;
use Tests\TestCase;

uses(TestCase::class, MockeryPHPUnitIntegration::class);

covers(RunningVersion::class);

/**
 * UAMS-Web/uams-statamic#2067: the dashboard widget naming the running commit and release
 * shows to super admins only, and renders each state the resolver can return.
 *
 * @command  php artisan test --compact tests/Feature/Widgets/RunningVersionWidgetTest.php
 */

/**
 * Sign in a mocked user whose super-admin flag is the given value.
 */
function runningVersionWidgetUser(bool $super): void
{
    $user = Mockery::mock(User::class);
    $user->shouldReceive('isSuper')->andReturn($super);
    UserFacade::shouldReceive('current')->andReturn($user);
}

/**
 * Bind a resolver that returns the given version without running git.
 */
function runningVersionWidgetResolves(?RunningVersionValue $version): void
{
    $resolver = Mockery::mock(RunningVersionResolver::class);
    $resolver->shouldReceive('resolve')->andReturn($version);
    app()->instance(RunningVersionResolver::class, $resolver);
}

it('is listed on the Control Panel dashboard', function (): void {
    expect(config('statamic.cp.widgets'))->toContain('running_version');
});

it('shows nothing when no user is signed in', function (): void {
    UserFacade::shouldReceive('current')->andReturn(null);
    runningVersionWidgetResolves(new RunningVersionValue('abc1234', 'v0.52.0'));

    expect((new RunningVersion)->html())->toBe('');
});

it('shows nothing to a user who is not a super admin, and never asks git', function (): void {
    runningVersionWidgetUser(false);
    $resolver = Mockery::mock(RunningVersionResolver::class);
    $resolver->shouldNotReceive('resolve');
    app()->instance(RunningVersionResolver::class, $resolver);

    expect((new RunningVersion)->html())->toBe('');
});

it('renders each state for a super admin', function (?RunningVersionValue $version, string $state, string $text): void {
    runningVersionWidgetUser(true);
    runningVersionWidgetResolves($version);

    $view = (new RunningVersion)->html();

    // Narrow by control flow: a super admin always gets the view
    if (! $view instanceof View) {
        throw new UnexpectedValueException('Expected the widget view for a super admin.');
    }

    expect($view->name())->toBe('widgets.running_version')
        ->and($view->getData()['title'])->toBe(__('Running version'))
        ->and($view->render())->toContain('data-running-version-state="'.$state.'"')
        ->toContain($text);
})->with([
    'on a release' => [new RunningVersionValue('abc1234', 'v0.52.0', 0), 'on-release', 'Release v0.52.0, commit abc1234.'],
    'one commit past a release' => [new RunningVersionValue('abc1234', 'v0.52.0', 1), 'past-release', 'Commit abc1234, 1 commit past v0.52.0.'],
    'several commits past a pre-release' => [new RunningVersionValue('abc1234', 'v0.53.0-rc.2', 4), 'past-release', 'Commit abc1234, 4 commits past v0.53.0-rc.2.'],
    'no reachable release tag' => [new RunningVersionValue('abc1234'), 'commit-only', 'Commit abc1234. No release tag is reachable from it.'],
    'git unavailable' => [null, 'unknown', 'The running version is unknown: git could not read this checkout.'],
]);

it('takes its title from the widget config', function (): void {
    runningVersionWidgetUser(true);
    runningVersionWidgetResolves(null);

    $widget = new RunningVersion;
    $widget->setConfig(['title' => 'Deployed code']);
    $view = $widget->html();

    expect($view instanceof View ? $view->getData()['title'] : null)->toBe('Deployed code');
});
