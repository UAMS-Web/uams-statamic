<?php

declare(strict_types=1);

namespace App\Tags;

use Illuminate\Support\Arr;
use Statamic\Entries\Entry as EntryInstance;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Globals\Variables;
use Statamic\Tags\Context;
use Statamic\Tags\Parameters;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\Enums\SchemaType;
use UAMSWeb\Aether\Schema\Templates\SchemaOutput\EffectiveSchemaResolver;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplateEmitContextRuntimeStack;
use UAMSWeb\Aether\Schema\Templates\SchemaTemplatesCascadeService;

/**
 * Antlers tag: emit a default brand organization setting of the Find-a-Doc settings as
 * JSON-LD nodes (UAMS-Web/uams-statamic#2668).
 *
 * `setting` is the last part of the setting's handle, `fad_default_brand_organization_*`:
 * `clinical`, `affiliation`, `credit`, `locationcreated` or `copyright`. The template that
 * calls the tag decides whether the entry has a value of its own, which comes first.
 *
 * An organization that is missing or not published is passed over. `locationcreated` keeps
 * only an organization whose schema object is a schema.org `Place`, because that is what the
 * `locationCreated` property accepts.
 *
 * As a tag pair, the content between the tags is printed when the setting gives nothing.
 *
 * Example:
 *   {{ schema_default_organizations setting="clinical" }}
 *   {{ schema_default_organizations setting="credit" }}...{{ /schema_default_organizations }}
 *
 * @property Context $context
 * @property Parameters $params
 */
class SchemaDefaultOrganizations extends Tags
{
    /**
     * Registered Antlers handle `{{ schema_default_organizations }}`.
     *
     * @var string
     */
    protected static $handle = 'schema_default_organizations';

    /**
     * Global set that holds the settings.
     */
    private const string GLOBAL_SET = 'uams_fad_settings';

    /**
     * What the handles of the settings start with.
     */
    private const string FIELD_PREFIX = 'fad_default_brand_organization_';

    /**
     * Build the JSON array of organization nodes.
     *
     * @return string JSON array, the pair's own content, or empty string
     */
    public function index(): string
    {
        $setting = $this->params->get('setting');
        // Read no setting without a name. No setting is stored under the bare prefix or under
        // any other unknown name, so every fallback text finds nothing.
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $setting = \is_string($setting) ? $setting : '';

        // Collect one node per organization, in the order chosen
        $nodes = [];

        foreach ($this->organizations($setting) as $organization) {
            $node = $this->node($organization);

            if ($node !== null) {
                $nodes[] = $node;
            }
        }

        $json = json_encode($nodes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Print what stands between the tags when the setting gives no node
        if ($nodes === [] || $json === false) {
            return $this->isPair ? (string) $this->parse() : '';
        }

        return $json;
    }

    /**
     * Build an organization's node from its schema object, or from its own fields without one.
     *
     * An organization with a schema object has its name there, as its memberships do too.
     *
     * @param  EntryInstance  $organization  Organization entry
     * @return array<array-key, mixed>|null Null when nothing builds
     */
    private function node(EntryInstance $organization): ?array
    {
        $service = app(SchemaOutputService::class);
        $schemaObject = $this->schemaObject($organization);

        // Share the graph's record of nodes already printed, so a repeated one is a reference
        if ($schemaObject instanceof EntryInstance) {
            /** @var string $schemaObjectId */
            $schemaObjectId = $schemaObject->id();
            $node = json_decode($service->buildSchemaTemplateNodeJsonForTag(
                [$schemaObjectId],
                SchemaTemplateEmitContextRuntimeStack::peek()
            ), true);

            return \is_array($node) && $node !== [] ? $node : null;
        }

        $template = app(SchemaTemplatesCascadeService::class)->resolve($organization)['main_content_entry'];
        $node = \is_string($template) ? $service->buildStandaloneSchemaObjectNode($template, $organization) : null;

        // The template's own id would make every such organization the same one
        if (isset($node['@id']) && \is_string($node['@id'])) {
            /** @var string $organizationId */
            $organizationId = $organization->id();
            $node['@id'] = str_replace((string) $template, $organizationId, $node['@id']);
        }

        return $node;
    }

    /**
     * Read the published organizations a setting names, in its order.
     *
     * @param  string  $setting  Last part of the setting's handle
     * @return list<EntryInstance>
     */
    private function organizations(string $setting): array
    {
        /** @var Variables|null $settings */
        $settings = GlobalSet::findByHandle(self::GLOBAL_SET)?->inDefaultSite();
        $stored = $settings?->get(self::FIELD_PREFIX.$setting);

        $organizations = [];

        foreach (Arr::wrap($stored) as $id) {
            $organization = \is_string($id) ? Entry::find($id) : null;

            if (! $organization instanceof EntryInstance || $organization->status() !== 'published') {
                continue;
            }

            // `locationCreated` accepts places only
            if ($setting === 'locationcreated' && ! $this->isPlace($organization)) {
                continue;
            }

            $organizations[] = $organization;
        }

        return $organizations;
    }

    /**
     * Whether the organization's schema object has a type that is a place, its own or the one it
     * takes from its parent.
     *
     * @param  EntryInstance  $organization  Organization entry
     */
    private function isPlace(EntryInstance $organization): bool
    {
        $schemaObject = $this->schemaObject($organization);

        // An organization without a schema object is printed as a plain `Organization`
        if (! $schemaObject instanceof EntryInstance) {
            return false;
        }

        $schema = app(EffectiveSchemaResolver::class)->getEffectiveSchema($schemaObject);
        $types = Arr::wrap($schema['type'] ?? null);

        $places = ['Place', ...SchemaType::descendantsOf('Place')];

        return \array_any($types, static fn (mixed $type): bool => \in_array($type, $places, true));
    }

    /**
     * Read the schema object chosen on the organization.
     *
     * @param  EntryInstance  $organization  Organization entry
     */
    private function schemaObject(EntryInstance $organization): ?EntryInstance
    {
        $id = Arr::first(Arr::wrap($organization->value('schema_object')));
        $schemaObject = \is_string($id) ? Entry::find($id) : null;

        // Narrow the type. Entry::find() gives an entry of this class or null, so a check that
        // always passes returns the same.
        // owner: @joshdaugherty, review: 2027-01-28
        // @pest-mutate-ignore: InstanceOfToTrue
        return $schemaObject instanceof EntryInstance ? $schemaObject : null;
    }
}
