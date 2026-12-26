<?php

declare(strict_types=1);

namespace App\Providers;

use Closure;
use Illuminate\Support\ServiceProvider;
use JackSleight\StatamicBardMutator\Facades\Mutator;
use UAMSWeb\Aether\EmailBuilder\Fieldtypes\EmailContent;
use UAMSWeb\Aether\PageBuilder\Fieldtypes\ArticleWithSets;

// Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves this class out (#1851) until tests name it (#255).
// @pest-mutate-ignore: BooleanAndToBooleanOr, CoalesceRemoveLeft, IdenticalToNotIdentical, IfNegated, RemoveMethodCall
/**
 * Service provider for registering Statamic Bard Mutator configurations.
 *
 * This provider handles the setup of Bard Mutator plugins to customize the
 * rendering of Bard fieldtype content, such as modifying HTML output for specific
 * node types.
 */
class BardMutatorServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[\Override]
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * Registers Bard Mutator plugins to modify Bard field rendering.
     */
    public function boot(): void
    {
        // Statamic keys fieldtype hooks by the exact class, so the Bard Mutator's hooks on
        // Bard never run for a Bard subclass: aether-page-builder's and aether-email-builder's
        // campaign content. Register the same two on each, or a campaign paragraph reaches the
        // plugin below with no node info and compiling the campaign fails (#2341)
        // (not static: Statamic binds each hook closure to the fieldtype instance)
        $injectRoot = fn (mixed $value, Closure $next): mixed => $next(Mutator::injectRoot($value));
        ArticleWithSets::hook('augment', $injectRoot);
        ArticleWithSets::hook('pre-process-index', $injectRoot);
        EmailContent::hook('augment', $injectRoot);
        EmailContent::hook('pre-process-index', $injectRoot);

        // Register paragraph HTML plugin so we can strip <p> only inside list items
        Mutator::html(
            'paragraph',
            function ($value, object $info): mixed {
                // Strip the paragraph wrapper when the paragraph is inside a list item
                $parent = $info->parent ?? null;
                if (is_object($parent) && (($parent->type ?? null) === 'listItem')) {
                    // Return null so no <p> tag is rendered; content is still output
                    return null;
                }

                // Leave the default HTML value unchanged so <p>...</p> is rendered
                return $value;
            }
        );
    }
}
