# Site schema helpers

[Aether Schema](https://github.com/UAMS-Web/aether-schema/wiki/Host-setup) owns template rendering, JSON-LD caches, and the Schema Templates screens. The site keeps its template entries and settings, and supplies the asset index and occupation lookup through the schema service provider.

- [SchemaObjectFragmentBuilder](SchemaObjectFragmentBuilder.php) builds fragments for [SchemaLocationHours](../../Tags/SchemaLocationHours.php), the site's remaining specialized tag.
- [SubsiteHubResolver](SubsiteHubResolver.php) finds the nearest hub for the site's content page fields.
