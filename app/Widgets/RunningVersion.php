<?php

declare(strict_types=1);

namespace App\Widgets;

use App\Support\Deployment\RunningVersionResolver;
use Illuminate\View\View;
use Statamic\Auth\User;
use Statamic\Facades\User as UserFacade;
use Statamic\Widgets\Widget;

/**
 * CP dashboard widget naming the commit and release tag the site is running
 * (UAMS-Web/uams-statamic#2067), so a deployment can be checked without server access.
 *
 * Shown to super admins only; everyone else gets nothing. It reads git on each render through
 * {@see RunningVersionResolver}, so it never shows the commit from before an update.
 */
class RunningVersion extends Widget
{
    /**
     * Render the widget, or nothing for a user who is not a super admin.
     */
    #[\Override]
    public function html(): string|View
    {
        /** @var User|null $user */
        $user = UserFacade::current();

        if ($user === null || ! $user->isSuper()) {
            return '';
        }

        return view('widgets.running_version', [
            'title' => $this->config('title', __('Running version')),
            'version' => app(RunningVersionResolver::class)->resolve(),
        ]);
    }
}
