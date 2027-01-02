The site keeps its Statamic content, user accounts, form configurations and asset files in five git submodules, so each can be versioned and deployed on its own.

## The submodules

| Submodule | Path | Holds |
| --- | --- | --- |
| `UAMS-Web/aether-submodule-content` | `content/` | Statamic collections, taxonomies, globals, navigation and asset container settings |
| `UAMS-Web/aether-submodule-users` | `users/` | Statamic user accounts. Roles and user groups are in the site repository, in `resources/users/` |
| `UAMS-Web/aether-submodule-form-definitions` | `resources/forms/` | Each form's settings and, in `blueprints/`, its fields |
| `UAMS-Web/aether-submodule-assets-public` | `public/assets/` | Public asset containers (images, files) |
| `UAMS-Web/aether-submodule-assets-private` | `app/private/assets/` | Private asset containers (form uploads and table spreadsheets) |

## Cloning and updating

- **Clone with the submodules:** `git clone --recurse-submodules <repository-url>`
- **Fetch them into a clone made without them:** `git submodule update --init --recursive`
- **Move them to the commits the site repository records:** `git submodule update --init --recursive`. Both [deploy scripts](Deploying.md) run this after `git pull`, so a server stays in step with the site repository.

## Changing what a submodule holds

A change to content, users, forms or assets is a commit in the submodule's own repository. The site repository only records which commit of each submodule belongs to it, so the change needs a second step there.

1. In the submodule's folder, create a branch first. `git submodule update` leaves the folder at a commit and not on a branch, so a commit made there without one is easy to lose.
2. Commit, push the branch, and merge it to the submodule's `main`.
3. In the site repository, on a branch, check out that commit in the submodule, `git add` the submodule's path, and open a pull request.

The second step cannot come first: the `content-pointer-guard` job in CI fails a pull request that records a commit which is not on the submodule's `main` ([`scripts/check-content-pointer.mjs`](https://github.com/UAMS-Web/uams-statamic/blob/main/scripts/check-content-pointer.mjs)).

A save in the Control Panel writes into these folders too. With the values in `.env.example`, nothing is committed until someone uses the Git utility in the Control Panel, and nothing is pushed.

## A clone without access to the submodules

All five submodules are private repositories ([UAMS-Web/uams-statamic-archive#2654](https://github.com/UAMS-Web/uams-statamic-archive/issues/2654)). A clone made without access to them gets the submodule pointers but not their contents, so it cannot boot the site with real content or forms.

The test suite still runs in such a clone. A test that needs content checks for the `content/` submodule, and a test that reads the real form configurations checks for the `resources/forms/` submodule; each is skipped, not failed, when its submodule is absent ([`tests/Support/ContentSubmodule.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/tests/Support/ContentSubmodule.php), [`tests/Support/FormsSubmodule.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/tests/Support/FormsSubmodule.php)). Expect those tests to report as skipped.
