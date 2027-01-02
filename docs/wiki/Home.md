This wiki documents how the UAMS Statamic site is set up, deployed and run: its git submodules, the deploy scripts and web-server settings, the review step for changes to `people` entries, and the problems people meet most often. The [README](https://github.com/UAMS-Web/uams-statamic#readme) keeps the overview, the installation steps and the license.

The pages are written in [`docs/wiki/`](https://github.com/UAMS-Web/uams-statamic/tree/main/docs/wiki) and published from there, so a change goes through a pull request like any other.

## Getting started

- [Installation (README)](https://github.com/UAMS-Web/uams-statamic#installation-instructions): set up a local copy of the site with Laravel Herd.
- [Git submodules](Git-submodules.md): the five submodules that hold content, users, forms and assets, and what a clone without access to them can still do.

## Guides

- [Deploying](Deploying.md): the deploy scripts for Ploi and Forge, step by step, and the workflow that deploys a release to the test server.
- [Image uploads](Image-uploads.md): which details the site copies from an image file into its fields, and which of them the public never sees.
- [Working copies of people entries](Working-copies-of-people-entries.md): turning on the review step for `people` entries, and keeping pending changes across deploys.
- [QR code start points](QR-code-start-points.md): adding a start point for the UAMS wayfinding app, downloading its QR code, and retiring it.

## Troubleshooting

- [Troubleshooting](Troubleshooting.md): one entry per symptom, with its cause and fix.

## Reference

- [Site add-ons](Site-add-ons.md) explains where to find course settings, public email archives, sign-in options and the features that moved into add-ons.
- [Add-on styles](Add-on-styles.md) shows how an add-on includes shared styles in the site build.
- [Scheduled tasks](Scheduled-tasks.md) lists what the site does on a timer, when each task runs and how to switch it off.
- [Web server configuration](Web-server-configuration.md): the NGINX settings that let browsers cache static files.
- [Page request cost](Page-request-cost.md) covers homepage warmup, guest requests during a rebuild and timings for a page cache miss.
- [Continuous integration](Continuous-integration.md): running a package's tests inside the site, and reading the result.
- [Repository documentation](Repository-documentation.md): where the decision log, runbooks, specifications and schema notes live in the repository.
- [Roles](Roles.md) lists Control Panel permissions and explains how to limit a clinical location editor to a clinic.

## Project

- [Project](Project.md): where the site is developed and how these pages are published.
- [Report a problem](https://github.com/UAMS-Web/uams-statamic/issues): open an issue.
- [Releases](https://github.com/UAMS-Web/uams-statamic/releases): the release notes.
