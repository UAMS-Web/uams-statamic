<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\CP\Podcasts\HealthTalkSyncController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Statamic\Facades\Permission;
use Statamic\Statamic;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: ConcatRemoveLeft, ConcatRemoveRight, ConcatSwitchSides, RemoveArrayItem, RemoveMethodCall
/**
 * Registers the permission to run the UAMS Health Talk sync (UAMS-Web/uams-statamic-archive#1803)
 * on demand, and the Control Panel route the dashboard widget's "Run sync now"
 * button posts to. The sync itself is `uams-web/aether-media-embeds`'s (#2329).
 */
class HealthTalkServiceProvider extends ServiceProvider
{
    /**
     * The permission required to run the sync from the Control Panel.
     */
    public const string PERMISSION = 'run uams health talk sync';

    /**
     * Register the permission and the Control Panel route.
     */
    public function boot(): void
    {
        Permission::group('podcasts', 'Podcasts', function (): void {
            Permission::register(self::PERMISSION)
                ->label(__('Run the UAMS Health Talk sync'));
        });

        Statamic::pushCpRoutes(function (): void {
            Route::post('podcasts/health-talk/sync', HealthTalkSyncController::class)->name('health-talk.sync');
        });
    }
}
