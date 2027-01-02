<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Controllers\CP\LinkHealth\LinkHealthController;
use App\Policies\CustomUserPolicy;
use App\Services\EmailBuilder\SiteBrandResolver;
use App\Services\LinkHealth\Dismissals\DismissalStore;
use App\Services\LinkHealth\LinkClassifier;
use App\Services\Seo\PaginatedCanonical;
use App\Support\Accounts\FrontEndAccounts;
use App\Support\Forms\MultisiteSubmissionSite;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable; // Added by studio1902/statamic-peak
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Statamic\CP\Utilities\Utility as UtilityItem;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Permission;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Facades\Utility;
use Statamic\Policies\UserPolicy;
use Statamic\Sites\Site;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Statamic;
use UAMSWeb\Aether\EmailBuilder\Brand\BrandResolver;
use UAMSWeb\Aether\Forms\Settings\Contracts\SubmissionSite;
use UAMSWeb\Aether\Publishing\ScheduledPublishingCollections;
use UAMSWeb\Aether\Seo\Canonical\CanonicalUrl;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: BooleanAndToBooleanOr, DecrementInteger, ForeachEmptyIterable, IfNegated, IncrementInteger, NotIdenticalToIdentical, RemoveArrayItem, RemoveMethodCall, RemoveNullSafeOperator, TernaryNegated, TrueToFalse, UnwrapArrayKeys, UnwrapStrtolower
// Added by studio1902/statamic-peak

/**
 * Application Service Provider
 *
 * This is Laravel's default application service provider that has been modified
 * by studio1902/statamic-peak to include additional functionality.
 *
 * Modifications sourced from studio1902/statamic-peak:
 * - https://statamic.com/starter-kits/studio1902/peak
 * - https://peak.1902.studio/
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * Added by studio1902/statamic-peak.
     */
    public const string HOME = '/home';

    /**
     * Register any application services.
     */
    #[\Override]
    public function register(): void
    {
        // Added by studio1902/statamic-peak: Bind custom user policy
        $this->app->bind(
            UserPolicy::class,
            CustomUserPolicy::class
        );

        // Name a submission's site as the multisite forms add-on records it, for the
        // form settings add-on's submission metadata and request context (#265)
        $this->app->bind(
            SubmissionSite::class,
            MultisiteSubmissionSite::class
        );

        // Campaign emails take each site's lockup and postal address from its identity global,
        // not from the email add-on's config (#2341)
        $this->app->bind(BrandResolver::class, SiteBrandResolver::class);

        // Schedule `pages` on `publish_at` and `unpublish_at`. No add-on registers it with the job
        // (UAMS-Web/uams-statamic-archive#2564, #2003); `people` is registered by
        // `PeopleCollectionServiceProvider`
        $this->app->make(ScheduledPublishingCollections::class)->register('pages');

        // Link-health classification needs two facts the container cannot infer: which hosts
        // this install serves, and which entry ids exist. Bound lazily so the cost — a walk of
        // every site and every entry id — is paid only by a scan that asks for it, never on an
        // ordinary request boot (UAMS-Web/uams-statamic-archive#1766).
        $this->app->bind(static function (): LinkClassifier {
            /** @var Collection<int|string, Site> $sites */
            $sites = SiteFacade::all();

            $hosts = [];

            foreach ($sites as $site) {
                $url = $site->absoluteUrl();
                $host = \is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

                // Equivalent: parse_url() gives false, never '', for a URL with no
                // host, so the empty-string test cannot change the outcome.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                if (\is_string($host) && $host !== '') {
                    // Equivalent: only the keys are read, through array_keys() below.
                    // @pest-mutate-ignore: TrueToFalse
                    $hosts[strtolower($host)] = true;
                }
            }

            // The ids come from the Stache's own key index through `pluck('id')`, which hydrates no
            // entry. `get()` loaded every entry on every site to read one field from each, so a
            // one-entry scan cost as much as a full one (UAMS-Web/uams-statamic#2214).
            /** @var EntryQueryBuilder $query */
            $query = EntryFacade::query();
            /** @var Collection<int, mixed> $plucked */
            $plucked = $query->pluck('id');
            $ids = [];

            foreach ($plucked as $id) {
                if (\is_string($id)) {
                    $ids[$id] = true;
                }
            }

            return new LinkClassifier(array_keys($hosts), $ids);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register CP Vite bundle (fieldtypes) with hot file and build directory
        Statamic::vite(
            'app',
            [
                'input' => [
                    'resources/js/cp.js',
                    'resources/css/tailwind/cp.css',
                ],
                'hotFile' => public_path('cp-hot'),
                'buildDirectory' => 'vendor/app',
            ]
        );

        // Custom route booting (API rate limiting).
        $this->bootRoute();

        // Register the resource permission gating the field-trigger activate
        // endpoint (UAMS-Web/uams-statamic-archive#863)
        $this->bootPermissions();
        $this->bootUtilities();
        $this->bootAccountPages();

        // Page 2 of a listing is its own canonical page (#2591)
        $this->app->make(CanonicalUrl::class)->register(new PaginatedCanonical);
    }

    /**
     * Keep the account pages from opening on a site without front-end accounts (#2947).
     *
     * An entry chooses one of these templates by name, so its address is not known here.
     * An editor's live preview still shows the page.
     */
    public function bootAccountPages(): void
    {
        View::composer(
            ['pages/account_login', 'pages/account_register', 'pages/account_profile', 'pages/account_forgot_password'],
            function (): void {
                abort_unless(FrontEndAccounts::onCurrentSite() || request()->isLivePreview(), 404);
            }
        );
    }

    /**
     * Register the CP permissions for field triggers and for dismissing link-health findings.
     *
     * `activate field triggers` gates `POST /!/trigger/activate`.
     *
     * Without this, the endpoint was reachable by any CP user holding bare
     * `access cp` (e.g. the `editor` and `marketeer` roles), letting them drive
     * every registered `TriggerActivated` listener with attacker-controlled
     * values. The route now requires `activate field triggers`, which no default
     * role carries (super users still bypass via Statamic's gate).
     */
    public function bootPermissions(): void
    {
        Permission::group('field_triggers', 'Field Triggers', function (): void {
            Permission::register('activate field triggers')
                ->label(__('Activate field triggers'));
        });

        // Accepting a broken link, and withdrawing that, which no default role may do (#173)
        Permission::group('link_health_findings', 'Link Health', function (): void {
            Permission::register(DismissalStore::PERMISSION)
                ->label(__('Dismiss link health findings'));
        });
    }

    /**
     * Register the Control Panel utilities. Each is behind the permission Statamic makes for it.
     */
    public function bootUtilities(): void
    {
        // What the last link scan found on every site (#174)
        Utility::extend(function (): void {
            /** @var UtilityItem $utility */
            $utility = Utility::register(LinkHealthController::UTILITY);
            $utility->title(__('Link Health'));
            $utility->description(__('Find and review broken, redirected and unchecked links on every site.'));
            $utility->icon('link');
            $utility->action([LinkHealthController::class, 'index']);
            $utility->routes(function (Router $router): void {
                $router->get('dismissals', [LinkHealthController::class, 'dismissals'])->name('dismissals');
                $router->post('dismiss', [LinkHealthController::class, 'dismiss'])->name('dismiss');
                $router->post('revoke', [LinkHealthController::class, 'revoke'])->name('revoke');
                $router->post('scan', [LinkHealthController::class, 'scan'])->name('scan');
            });
        });
    }

    /**
     * Configure route-specific services.
     *
     * Added by studio1902/statamic-peak to implement API rate limiting.
     */
    public function bootRoute(): void
    {
        RateLimiter::for(
            'api',
            function (Request $request) {
                /** @var Authenticatable|null $user */
                $user = $request->user();

                return Limit::perMinute(60)->by($user?->getAuthIdentifier() ?: $request->ip());
            }
        );

    }
}
