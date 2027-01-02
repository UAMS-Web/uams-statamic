# Composer vendor patches

Shared vendor patches ship in `uams-web/patches-*` packages, required from Packagist with no `repositories` entry in `composer.json` (#2117). The patch lock records each path and its `sha256` (#642, #638). Update or retire a shared patch in the package that ships it.

The lifecycle those patches move through (write it, report it upstream, offer the fix, retire it when a release carries it, and the ticket chain that tracks the wait) lives in the [`upstream-patch-lifecycle`](../.claude/skills/upstream-patch-lifecycle/SKILL.md) skill. Read it before adopting a package release or retiring a patch: the removal order is load-bearing, because updating a package before its patch comes out fails `composer install` for everyone under `composer-exit-on-patch-failure: true`.

## Where each set comes from

| Upstream package | Patch package | Required in | Registered by |
| --- | --- | --- | --- |
| `statamic/cms` | [`uams-web/patches-statamic-cms`](https://github.com/UAMS-Web/patches-statamic-cms) | `require` | the package's own `extra.patches` |
| `loupe/loupe` | [`uams-web/patches-loupe-php-loupe`](https://github.com/UAMS-Web/patches-loupe-php-loupe) | `require` | the package's own `extra.patches` |
| `pestphp/pest-plugin-mutate` | [`uams-web/patches-pest-plugin-mutate`](https://github.com/UAMS-Web/patches-pest-plugin-mutate) | `require-dev` | the root `extra.patches` in [`composer.json`](../composer.json) |

**Run `composer patches-relock` and `composer patches-repatch` on a dev install.** An install from the committed lock, which is what a deploy runs, applies the `statamic/cms` and `loupe/loupe` patches with or without `--no-dev`. The `pest-plugin-mutate` patches apply only on a dev install, because a `--no-dev` install has neither that package nor its patches (#1797). A release that adds or drops one also changes the list in `composer.json`.

`loupe/loupe` moves only together with its patch package, which pins one exact release. A search limited to one site loses matches without the patch (#967).

Each package's `README.md` lists its patches in application order and names the ticket that tracks each upstream fix.

## Guard tests

The guard tests stay in this repository and read the vendored source, so each goes red if a package stops applying its patch. A patch with no row here has no guard test.

| Patch | Tracked by | Guard test |
| --- | --- | --- |
| `loupe-count-filtered-documents.patch` | `UAMS-Web/patches-loupe-php-loupe#5` | `tests/Feature/Search/LoupeSiteSearchTest.php` |
| `pest-plugin-mutate-mutant-process-launch.patch` | `UAMS-Web/uams-statamic-archive#2322` | `tests/Feature/Config/MutantProcessLaunchPatchTest.php` |
| `pest-plugin-mutate-annotation-parsing.patch` | `UAMS-Web/uams-statamic-archive#2327` | `tests/Feature/Config/MutateIgnorePatchTest.php` |
| `pest-plugin-mutate-windows-mutant-child.patch` | `UAMS-Web/uams-statamic-archive#2524` | `tests/Feature/Config/MutantWindowsChildPatchTest.php` |
| `pest-plugin-mutate-drop-run-filter.patch` | `UAMS-Web/uams-statamic-archive#2570` | `tests/Feature/Config/MutantRunFilterPatchTest.php` |
| `pest-plugin-mutate-windows-filter-length.patch` | `UAMS-Web/uams-statamic-archive#2578`, `UAMS-Web/uams-statamic-archive#3114` | `tests/Feature/Config/MutantFilterLengthPatchTest.php` |
| `pest-plugin-mutate-write-mutated-source.patch` | `UAMS-Web/uams-statamic-archive#2812` | `tests/Feature/Config/MutantModifiedSourceWritePatchTest.php` |
| `pest-plugin-mutate-drop-parallel-runner-options.patch` | `UAMS-Web/uams-statamic-archive#2926`, `UAMS-Web/uams-statamic-archive#2947` | `tests/Feature/Config/MutantParallelRunnerOptionsPatchTest.php` |

## History

The per-patch write-ups this file carried (what each patch fixes, the measurements behind it, and its retirement condition) are in this file's history. For the `statamic/cms` and `pest-plugin-browser` patches, and the snippet sources and `app:generate-statamic-*-patch` commands that generated the Statamic ones, read the commit before #642: `git show 38c79391f:patches/README.md`. For the `pest-plugin-mutate` patches, read the commit before #638: `git show 4551ce289:patches/README.md`. The generators were removed in #642 because their output path no longer exists here and the package repository does not carry them.
