<?php

declare(strict_types=1);

namespace App\Services\LinkHealth;

/**
 * Walk the field tree of one content item by fieldtype (UAMS-Web/uams-statamic#2376).
 *
 * The second of the three parts `LinkExtractor` was split into: it descends replicator, Bard,
 * grid, group and table values, records the path to each value, and hands every value a
 * link-carrying fieldtype holds to `LinkValueCollector`. A fieldtype no arm names is not read.
 * The surviving mutants its `@pest-mutate-ignore` comments name are argued in `LinkExtractor`'s docblock.
 */
final class FieldTreeWalker
{
    /**
     * Fieldtypes whose stored value is, in whole, a link or reference.
     *
     * @var list<string>
     */
    private const array LINK_VALUE_TYPES = ['link', 'redirect'];

    /**
     * Fieldtypes holding references to other content, stored as ids or `kind::ref` strings.
     *
     * @var array<string, bool> Fieldtype => whether a bare id in it means an entry relation.
     */
    private const array RELATION_TYPES = [
        'entries' => true,
        'assets' => false,
        'terms' => false,
        'terms_search_index' => false,
        'users' => false,
    ];

    /**
     * Fieldtypes rendering rich text, where links are embedded in markup and must be scraped.
     *
     * @var list<string>
     */
    private const array MARKUP_TYPES = ['html', 'markdown', 'textarea'];

    /**
     * @param  LinkValueCollector  $collector  Records the links each value holds.
     */
    public function __construct(private readonly LinkValueCollector $collector) {}

    /**
     * Walk one level of stored data against the field configs that describe it.
     *
     * @param  array<array-key, mixed>  $data  Stored values, keyed by field handle.
     * @param  array<string, array<string, mixed>>  $fields  Field handle => field config.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended, outermost first.
     */
    public function walkFieldMap(array $data, array $fields, OccurrenceContext $context, array $path): void
    {
        foreach ($fields as $handle => $config) {
            if (! \array_key_exists($handle, $data)) {
                continue;
            }

            $this->walkField($handle, $config, $data[$handle], $context, $path);
        }
    }

    /**
     * Dispatch one field's stored value on its fieldtype.
     *
     * @param  string  $handle  The field handle.
     * @param  array<string, mixed>  $config  That field's config.
     * @param  mixed  $value  Its stored value.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function walkField(string $handle, array $config, mixed $value, OccurrenceContext $context, array $path): void
    {
        $type = \is_string($config['type'] ?? null) ? $config['type'] : 'text';
        $here = [...$path, $handle];

        // A fieldtype no arm names, `code` among them, is not read: its contents would produce
        // false positives, and schema templates hold JSON whose string values are not links
        match (
            // The coverage driver never counts the `match` subject as an executed line, so the plugin cannot run this mutant; every field test takes one arm by it
            // @pest-mutate-ignore: TrueToFalse
            true
        ) {
            $type === 'replicator' => $this->walkSets($value, BlueprintFieldMap::sets($config['sets'] ?? []), $context, $here),
            $type === 'bard' => $this->walkBard($value, BlueprintFieldMap::sets($config['sets'] ?? []), $context, $here),
            $type === 'grid' => $this->walkGrid($value, BlueprintFieldMap::normalize($config['fields'] ?? []), $context, $here),
            $type === 'group' => $this->walkGroup($value, BlueprintFieldMap::normalize($config['fields'] ?? []), $context, $here),
            $type === 'table' => $this->walkTable($value, $context, $here),
            isset(self::RELATION_TYPES[$type]) => $this->collector->collectRelation(
                $value,
                self::RELATION_TYPES[$type],
                // Statamic's `Entries` fieldtype skips localizing a relation to the current site when
                // the field sets this, so the resolver has to know it too (#2256).
                ($config['select_across_sites'] ?? false) === true,
                $context,
                $here,
            ),
            // Class 3 in `LinkExtractor`'s docblock: the strict flag on a string against `list<string>`.
            // @pest-mutate-ignore: TrueToFalse
            \in_array($type, self::LINK_VALUE_TYPES, true) => $this->collector->collectValue($value, $context, $here),
            // Class 3 in `LinkExtractor`'s docblock: the strict flag on a string against `list<string>`.
            // @pest-mutate-ignore: TrueToFalse
            \in_array($type, self::MARKUP_TYPES, true) => $this->collector->collectMarkup($value, $context, $here),
            $type === 'text' => $this->collector->collectValue($value, $context, $here),
            default => null,
        };
    }

    /**
     * Walk a replicator's stored sets, descending into each set's own fields.
     *
     * @param  mixed  $value  The stored replicator value: a list of set arrays.
     * @param  array<string, array<string, array<string, mixed>>>  $sets  Set handle => field map.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function walkSets(mixed $value, array $sets, OccurrenceContext $context, array $path): void
    {
        if (! \is_array($value)) {
            return;
        }

        foreach ($value as $index => $set) {
            if (! \is_array($set)) {
                continue;
            }

            $setHandle = \is_string($set['type'] ?? null) ? $set['type'] : null;
            if ($setHandle === null) {
                continue;
            }

            if (! isset($sets[$setHandle])) {
                continue;
            }

            $this->walkFieldMap($set, $sets[$setHandle], $context, [...$path, $index, $setHandle]);
        }
    }

    /**
     * Walk a Bard value: prosemirror nodes carrying link marks, plus any embedded sets.
     *
     * @param  mixed  $value  The stored Bard value: a list of prosemirror nodes, or HTML when the
     *                        field is configured to save as HTML.
     * @param  array<string, array<string, array<string, mixed>>>  $sets  Set handle => field map.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function walkBard(mixed $value, array $sets, OccurrenceContext $context, array $path): void
    {
        // A Bard field saved as HTML holds markup; a string then fails the array check below
        if (\is_string($value)) {
            $this->collector->collectMarkup($value, $context, $path);
        }

        if (! \is_array($value)) {
            return;
        }

        foreach ($value as $index => $node) {
            if (! \is_array($node)) {
                continue;
            }

            // An embedded set is a node whose values are ordinary field data.
            if (($node['type'] ?? null) === 'set') {
                $attrs = $node['attrs'] ?? null;
                $values = \is_array($attrs) ? ($attrs['values'] ?? null) : null;
                // Equivalent, and the reason is UPSTREAM rather than here. With `||` a non-string
                // `type` is assigned instead of null, and the `isset($sets[...])` on the next line
                // then decides. That lookup can never hit: `BlueprintFieldMap::sets()` drops any set
                // whose handle is not a string, so the map provably holds string keys only. Two
                // earlier readings of this line were wrong -- one claiming Statamic cannot produce a
                // numeric handle, one claiming a fixture could kill it. A blueprint CAN name a set
                // `5` and PHP does canonicalize the key to an int; the guard one layer up is what
                // makes it unreachable, and the accompanying test passes with `&&` and with `||`.
                // @pest-mutate-ignore: BooleanAndToBooleanOr
                $setHandle = \is_array($values) && \is_string($values['type'] ?? null) ? $values['type'] : null;

                if ($setHandle !== null && isset($sets[$setHandle])) {
                    $this->walkFieldMap($values, $sets[$setHandle], $context, [...$path, $index, $setHandle]);
                }

                continue;
            }

            $this->collectBardMarks($node, $context, [...$path, $index]);
        }
    }

    /**
     * Collect `href` attributes from a prosemirror node's link marks, recursing into its content.
     *
     * @param  array<array-key, mixed>  $node  One prosemirror node.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function collectBardMarks(array $node, OccurrenceContext $context, array $path): void
    {
        $marks = $node['marks'] ?? null;

        if (\is_array($marks)) {
            foreach ($marks as $mark) {
                if (! \is_array($mark)) {
                    continue;
                }

                if (($mark['type'] ?? null) !== 'link') {
                    continue;
                }

                $attrs = $mark['attrs'] ?? null;
                $href = \is_array($attrs) ? ($attrs['href'] ?? null) : null;

                if (\is_string($href)) {
                    $this->collector->collectValue($href, $context, $path);
                }
            }
        }

        $content = $node['content'] ?? null;

        if (! \is_array($content)) {
            return;
        }

        foreach ($content as $index => $child) {
            if (\is_array($child)) {
                $this->collectBardMarks($child, $context, [...$path, $index]);
            }
        }
    }

    /**
     * Walk a grid's rows, descending into each row's fields.
     *
     * @param  mixed  $value  The stored grid value: a list of row arrays.
     * @param  array<string, array<string, mixed>>  $fields  The grid's field map.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function walkGrid(mixed $value, array $fields, OccurrenceContext $context, array $path): void
    {
        if (! \is_array($value)) {
            return;
        }

        foreach ($value as $index => $row) {
            if (\is_array($row)) {
                $this->walkFieldMap($row, $fields, $context, [...$path, $index]);
            }
        }
    }

    /**
     * Walk a group's nested fields, which share the parent's stored array.
     *
     * @param  mixed  $value  The stored group value: a keyed array of its fields.
     * @param  array<string, array<string, mixed>>  $fields  The group's field map.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function walkGroup(mixed $value, array $fields, OccurrenceContext $context, array $path): void
    {
        if (\is_array($value)) {
            $this->walkFieldMap($value, $fields, $context, $path);
        }
    }

    /**
     * Walk a table's rows and scrape each cell as markup (#612).
     *
     * A cell holds HTML, including `statamic://entry::<id>` anchors that the
     * `sanitize_table_cell` modifier resolves at render time and drops when the target is
     * missing or unpublished. Extracting them here is what makes that drop visible in a report.
     * The path names the row and the cell: `<field>.<row>.cells.<cell>`.
     *
     * @param  mixed  $value  The stored table value: a list of `['cells' => [<html>, ...]]` rows.
     * @param  OccurrenceContext  $context  Which item is being walked.
     * @param  list<string|int>  $path  Path segments already descended.
     */
    private function walkTable(mixed $value, OccurrenceContext $context, array $path): void
    {
        if (! \is_array($value)) {
            return;
        }

        foreach ($value as $rowIndex => $row) {
            $cells = \is_array($row) ? ($row['cells'] ?? null) : null;

            if (! \is_array($cells)) {
                continue;
            }

            foreach ($cells as $cellIndex => $cell) {
                $this->collector->collectMarkup($cell, $context, [...$path, $rowIndex, 'cells', $cellIndex]);
            }
        }
    }
}
