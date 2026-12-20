# Running a WordPress import

This runbook covers what the site does around an import. How to run the import itself, with its options, is on the importer's wiki: [Your first import](https://github.com/UAMS-Web/aether-wordpress-importer/wiki/Your-first-import) and [Importing from the migration API](https://github.com/UAMS-Web/aether-wordpress-importer/wiki/Importing-from-the-migration-API).

## Links are not checked during the import

Saving a published entry normally starts a link scan of that entry, so an editor sees a broken link while the entry is still open. `php artisan statamic:import:wordpress` and `php please import:wordpress` skip that scan for every entry they save (#2213). No setting has to change: leave `LINK_HEALTH_SCAN_ON_PUBLISH` as it is.

The site recognizes the import by the command the process was started with. A script that starts the import inside another process, with `Artisan::call()`, is not recognized, so run the command itself.

## Checking the imported links afterward

The recurring full scan reads every imported link. It runs daily at 03:00 in the application's time zone unless `LINK_HEALTH_SCAN_CRON` says otherwise, and only where the Laravel scheduler runs and `LINK_HEALTH_SCAN_ENABLED` is not `false`.

To check sooner, or on a machine with no scheduler, run the scan after the import finishes:

```
php artisan link-health:scan
```

Add `--site=<handle>` to check only the site that was imported. Add `--skip-external` to check links within the site without sending requests to other hosts.

Once the import has finished, an editor's save of an imported entry starts a scan as usual.
