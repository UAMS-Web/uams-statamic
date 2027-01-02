content\globals\redirects.yaml
vendor\uams-web\aether-redirects\resources\blueprints\globals\redirects.yaml

## Order of the redirect commands after an import

Run these once the content is imported, each with `--dry-run` first:

1. `php artisan content:generate-clinical-address-redirects`: the old provider addresses, for people with a clinical profile, and the provider, location and clinical resource lists (#2774).
2. `php artisan content:generate-retired-clinical-redirects`: the old condition and treatment addresses (#159). While conditions and treatments have pages, the page answers at its own address and these rules are not used (#2995).
3. `php artisan content:generate-migration-redirects`: every other imported entry whose address changed.

No command changes an address that already has a rule, so the first to plan one decides it. The first command must run before the third, which sends a provider address to the person's `/people/{slug}` page. So must the second: while conditions and treatments have pages, the third sends each old address to the page, and after the pages are turned off that rule would send the page's address to itself. A rule written by hand is kept by all three.
