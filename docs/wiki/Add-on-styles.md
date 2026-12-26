An installed add-on can add general SCSS (shared variables, mixins, base rules) to the site's main stylesheet without the site naming each of its files. The add-on declares the files in its `composer.json`, and the site's build picks them up from the installed packages ([#2353](https://github.com/UAMS-Web/uams-statamic/issues/2353); the options compared are on [#2351](https://github.com/UAMS-Web/uams-statamic/issues/2351)).

This is for general SCSS only. Styles for one block ship as that block's own stylesheet and are never declared here.

## How the site loads them

- [`resources/scss/bootstrap/uams_2020/style.scss`](https://github.com/UAMS-Web/uams-statamic/blob/main/resources/scss/bootstrap/uams_2020/style.scss) has one line, `@import "aether:general";`. It sits after the site's and Bootstrap's variables and mixins, so add-on files can use them, and before the site's own styles, so a site rule wins over an add-on rule of equal specificity.
- The importer from [`uams-web/aether-scss-importer`](https://github.com/UAMS-Web/aether-scss-importer), registered in [`vite.config.js`](https://github.com/UAMS-Web/uams-statamic/blob/main/vite.config.js) from `vendor/uams-web/aether-scss-importer/`, answers that line. It reads `vendor/composer/installed.json`, keeps the Statamic add-ons, and imports every file each one declares. The site does not require the package itself: `uams-web/aether-shared` does, from v0.16.0, so it is installed with the add-ons.
- With no add-on declaring SCSS, the line emits nothing and the compiled CSS is unchanged.

## What an add-on declares

```json
"extra": {
    "aether": {
        "scss": ["resources/scss/general/_index.scss"]
    }
}
```

- The paths are `.scss` or `.sass` files, relative to the package and inside it.
- The usual shape is one index file that imports the add-on's own partials. A partial added later is then one line in that index, with no change to the site.
- The list is read from `installed.json`, so a change to it reaches the site after `composer install` or `composer update` for that package.

## Load order

1. Add-ons in package-name order.
2. Within an add-on, its files in the order it lists them.
3. All of it at the point of the `@import "aether:general";` line.

## Name collisions

The files are loaded with `@import`, so every variable and mixin an add-on defines is global. When two add-ons define the same name, the later one replaces the earlier one for everything compiled after it, and nothing reports it. Prefix every variable, mixin and function with the add-on's name (`$logo-list-gap`, `@mixin logo-list-grid`).

## When the build stops

The build fails, naming the package, when:

- `vendor/composer/installed.json` is missing (run `composer install` first);
- `extra.aether.scss` is not a list of paths;
- a declared path is outside the package, or is not a `.scss` or `.sass` file;
- a declared file does not exist.

## The dev server

Under `npm run dev`:

- An edit to a file an add-on already declares is picked up on the next request, like any other SCSS edit.
- A change to which files are declared (an add-on installed, updated or removed) is not picked up on its own, because `installed.json` is not part of the stylesheet's import graph. It appears the next time the stylesheet is compiled again: save any SCSS file the stylesheet imports, or restart the dev server.

Measured on Windows through Vite's dev server in middleware mode ([#2353](https://github.com/UAMS-Web/uams-statamic/issues/2353)); macOS is not yet measured.
