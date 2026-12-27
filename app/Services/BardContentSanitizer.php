<?php

declare(strict_types=1);

namespace App\Services;

use Statamic\Yaml\ParseException;
use Statamic\Yaml\Yaml;

/**
 * Service for sanitizing Bard content to prevent YAML parsing issues.
 *
 * This service handles the sanitization of Bard field content to prevent
 * YAML document separators from causing parsing errors and to ensure
 * non-breaking space text (`\_`) is double-quoted. It addresses:
 * - '...' and '---' appearing as text nodes in Bard content
 * - Unquoted text values containing `\_` (e.g. `text: \_and\_`)
 *
 * ## This is NOT an XSS control
 *
 * Despite "Sanitizer" in the name, nothing here removes or neutralizes unsafe
 * markup. This class is a YAML-safety helper and only ever quotes text values;
 * it never inspects content for scripts, event handlers, or unsafe URL schemes,
 * and it is not on the path that would stop them.
 *
 * The component that actually discards unsafe markup is
 * `UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser`,
 * whose Tiptap schema is an allowlist: `<script>`, `<iframe>`, event-handler
 * attributes and `javascript:`/`data:` hrefs are dropped at parse time because
 * the schema never declares them. That invariant is asserted by
 * `tests/Unit/WordPressImport/BardParserScriptStrippingTest.php` and, end to
 * end, by `tests/Feature/WordPressImportScriptStrippingTest.php` (UAMS-Web/uams-statamic-archive#1742).
 *
 * ## Where that allowlist stops
 *
 * It covers node *types* and *marks* — `Tiptap\Core\Schema::apply()` filters
 * those and nothing else. It does **not** filter node *attributes*. The vanilla
 * nodes carry no HTML-bearing attributes, so for them the distinction is moot,
 * but the importer's custom `set` node copies `data-set-attr-*` values from the
 * source HTML into `attrs.values` verbatim. Those values are therefore a
 * separate trust boundary that this allowlist does not cover — tracked as a
 * known gap in UAMS-Web/wordpress-importer-archive#494 and pinned by
 * `tests/Unit/WordPressImport/BardParserSetAttributePassthroughTest.php`.
 *
 * Do not add XSS handling here, and do not read this class's presence as
 * evidence that a Bard field has been made safe to render.
 *
 * ## Problem Context
 *
 * When a Bard field contains text nodes with YAML document separators
 * (`...` or `---`) as the last content, Statamic throws the error
 * "Invalid content, text values must be strings". This occurs because YAML
 * parsers interpret `...` and `---` as document terminators rather than literal
 * string values when they appear at the end of content.
 *
 * ## Technical Details
 *
 * The service recursively processes Bard content arrays and escapes any text
 * nodes that contain YAML document separators by wrapping them in single quotes.
 * This prevents the YAML parser from interpreting them as document terminators.
 *
 * ## Upstream Monitoring
 *
 * This is a workaround for a bug in the interaction between Statamic's YAML
 * parsing and Tiptap's Bard editor. Developers should monitor:
 *   - Statamic CMS updates for YAML parsing improvements
 *   - Tiptap editor updates for Bard field handling
 *   - Symfony YAML component updates for parser behavior changes
 *
 * This service may become unnecessary or require modification if upstream
 * libraries implement proper handling of YAML separators in content fields.
 */
class BardContentSanitizer
{
    /**
     * The start of a line up to a Bard text node's own `text` key: indentation and an
     * optional list dash. Anchoring here keeps a key that only ends in `text`, such as
     * `alt_text` or `context`, from matching (#2164). Captured so a replacement keeps it.
     */
    private const string TEXT_KEY = '^([ \t]*(?:-[ \t]+)?)text:';

    /**
     * Pattern for an unquoted YAML separator that is the whole value of a line's
     * own `text` key.
     *
     * The value has to end after the separator: quoting only the start of a longer
     * value, such as `....` or `...more`, leaves characters behind the closing
     * quote, and the YAML parser refuses the file (UAMS-Web/uams-statamic#2547).
     */
    private const string UNQUOTED_SEPARATOR = '/'.self::TEXT_KEY.'[ \t]*(\.\.\.|---)(?=[ \t]*\r?$)/m';

    /**
     * YAML document separators that need to be escaped.
     *
     * These are special YAML tokens that can cause parsing errors when they appear
     * as literal text content in Bard fields. They must be quoted to prevent the
     * YAML parser from interpreting them as document structure markers.
     */
    private const array YAML_SEPARATORS = ['...', '---'];

    /**
     * Sanitize Bard content to prevent YAML parsing issues.
     *
     * This method recursively processes Bard content arrays and escapes
     * any text nodes that contain YAML document separators by wrapping
     * them in single quotes.
     *
     * @param  ?list<mixed>  $content  The Bard content array to sanitize
     * @return ?list<mixed> The sanitized content array, or null if input is null/empty
     */
    public function sanitize(
        ?array $content
    ): ?array {
        // ---
        // Early return for null or empty content to avoid unnecessary processing
        // ---

        // Check if content is empty
        if ($content === null || $content === []) {
            // Return content unchanged
            return $content;
        }

        // Process the content recursively to handle nested structures
        return $this->processContent($content);
    }

    /**
     * Process content recursively to sanitize text nodes.
     *
     * Iterates through each item in the content array and processes them
     * individually. Non-array items are passed through unchanged, while array items
     * are processed by the processItem method.
     *
     * @param  array<mixed>  $content  The content array to process
     * @return list<mixed> The processed content array with sanitized text nodes
     */
    private function processContent(
        array $content
    ): array {
        // Initialize array to store processed items
        $processed = [];

        // Iterate through each content item
        foreach ($content as $item) {
            // ---
            // Skip processing for non-array items (shouldn't occur in valid Bard content)
            // ---

            // Check if item is not an array
            if (! \is_array($item)) {
                // Add item to processed array
                $processed[] = $item;

                // Skip to next iteration
                continue;
            }

            // Process the item
            /** @var array<string, mixed> $item */
            $processedItem = $this->processItem($item);

            // Add processed item to result array
            $processed[] = $processedItem;
        }

        // Return processed content array
        return $processed;
    }

    /**
     * Process a single content item.
     *
     * Handles text nodes by escaping YAML separators and recursively processes
     * nested content arrays. This method is called for each item in the Bard
     * content structure.
     *
     * @param  array<string, mixed>  $item  The item to process
     * @return array<string, mixed> The processed item with sanitized text and nested content
     */
    private function processItem(
        array $item
    ): array {
        // ---
        // Handle text nodes
        // ---

        // Check if this is a text type with a text value
        if (
            isset($item['type'])
            && $item['type'] === 'text'
            && \array_key_exists(
                'text',
                $item
            )
        ) {
            // Get text value from item
            $text = $item['text'];

            // ---
            // Convert null text to empty string to prevent type issues
            // ---
            // Set text to empty string
            $text ??= '';

            // Coerce a non-string text value to string for consistent processing
            if (! \is_string($text)) {
                $text = \is_scalar($text) ? (string) $text : '';
            }

            // Escape YAML separators in the text and update the item
            $item['text'] = $this->escapeYamlSeparators($text);
        }

        // ---
        // Recursively process nested content arrays (e.g., paragraphs with multiple text
        // nodes)
        // ---

        // Check if item has nested content
        if (
            isset($item['content'])
            && \is_array($item['content'])
        ) {
            // Recursively process nested content
            $item['content'] = $this->processContent($item['content']);
        }

        // Return processed item
        return $item;
    }

    /**
     * Escape YAML document separators in text content.
     *
     * Checks if the text contains YAML separators and escapes them by wrapping
     * the entire text in single quotes. This prevents the YAML parser from
     * interpreting the separators as document structure markers.
     *
     * Text that already starts and ends with a quote is left alone without a
     * check of its own: a quote is neither separator's first or last character.
     * An exact separator starts with itself, so the loop below quotes it too.
     *
     * @param  string  $text  The text to escape
     * @return string The escaped text, or original text if no escaping needed
     */
    private function escapeYamlSeparators(
        string $text
    ): string {
        // ---
        // Check if the text starts or ends with a YAML separator
        // ---

        // Loop through YAML separators
        foreach (self::YAML_SEPARATORS as $separator) {
            // ---
            // Use \trim() to handle whitespace around the separator
            // ---

            // Check if text starts or ends with separator
            if (
                \str_starts_with(
                    \trim($text),
                    $separator
                )
                || \str_ends_with(
                    \trim($text),
                    $separator
                )
            ) {
                // Return quoted text
                return sprintf("'%s'", $text);
            }
        }

        // Return original text if no escaping is needed
        return $text;
    }

    /**
     * Check if raw YAML file content contains YAML separators in Bard content.
     *
     * Uses regex patterns to detect unquoted YAML document separators in text
     * fields within the YAML file. This method identifies files that need
     * sanitization without modifying them.
     *
     * This method works with raw YAML file strings, before parsing, because a
     * file with a YAML parsing error cannot be parsed into arrays first.
     *
     * @param  string  $content  The raw file content to analyze
     * @return bool True if the file contains YAML separators that need sanitization
     */
    public function containsYamlSeparatorsInRawFile(
        string $content
    ): bool {
        // Look for "text: ..." or "text: ---" without quotes, on a line's own `text`
        // key and with nothing after the separator
        return \preg_match(
            self::UNQUOTED_SEPARATOR,
            $content
        ) === 1;
    }

    /**
     * Check if raw YAML file content contains unquoted or single-quoted text
     * values with \_.
     *
     * Non-breaking spaces are stored in Bard text nodes as `\_` (escaped
     * underscore). In YAML, such values must be double-quoted so the backslash
     * is preserved. This method detects unquoted or single-quoted
     * "text: ...\_..." patterns that need sanitization.
     *
     * @param  string  $content  The raw file content to analyze
     * @return bool True if the file contains nbsp text that needs sanitization
     */
    public function containsUnquotedNbspTextInRawFile(
        string $content
    ): bool {
        // Unquoted: "text: " followed by value that contains \_
        if (
            \preg_match(
                '/'.self::TEXT_KEY.'[ \t]+([^\'"][^\n]*\\\\_[^\n]*)/m',
                $content
            ) === 1
        ) {
            return true;
        }

        // Single-quoted: text: '...\_...' (value may contain '' for one quote)
        return \preg_match(
            '/'.self::TEXT_KEY.'[ \t]+\'((?:[^\']|\'\')*\\\\_(?:[^\']|\'\')*)\'/m',
            $content
        ) === 1;
    }

    /**
     * Sanitize raw YAML file content by escaping YAML separators and nbsp text.
     *
     * Applies regex replacements to quote YAML document separators in text
     * fields and to double-quote text values containing `\_` (non-breaking
     * space). This prevents the YAML parser from misinterpreting separators
     * and ensures backslash-underscore is preserved.
     *
     * This method works with raw YAML file strings (before parsing), unlike
     * `sanitize()` which works with parsed PHP arrays. This is necessary
     * because files with YAML parsing errors cannot be parsed to use the
     * array-based method.
     *
     * @param  string  $content  The raw file content to sanitize
     * @return string The sanitized file content with quoted values
     */
    public function sanitizeRawFileContent(
        string $content
    ): string {
        // Quote a separator that is the whole value ("text: ..." → "text: '...'")
        /** @var string $content */
        $content = \preg_replace(
            self::UNQUOTED_SEPARATOR,
            "\$1text: '\$2'",
            $content
        );

        // Convert single-quoted text values containing \_ to double-quoted
        // (e.g. text: '\_and ' → text: "\_and ") so output is consistent
        /** @var string $content */
        $content = \preg_replace_callback(
            '/'.self::TEXT_KEY.'[ \t]+\'((?:[^\']|\'\')*\\\\_(?:[^\']|\'\')*)\'/m',
            function (array $matches): string {
                $value = \str_replace("''", "'", $matches[2]);

                return $matches[1].'text: '.$this->doubleQuote($value);
            },
            $content
        );

        // Wrap unquoted text values containing \_ in double quotes
        /** @var string $content */
        $content = \preg_replace_callback(
            '/'.self::TEXT_KEY.'[ \t]+([^\'"][^\n]*\\\\_[^\n]*)/m',
            fn (array $matches): string => $matches[1].'text: '.$this->doubleQuote(\trim($matches[2])),
            $content
        );

        // Return sanitized content
        /** @var string $content */
        return $content;
    }

    /**
     * Repair a raw YAML file that the parser refuses.
     *
     * A file that parses is never touched, whatever it holds. Statamic quotes the
     * values it writes, so in a file it wrote a `\_` outside double quotes is text an
     * editor typed, and a `text:` line inside a literal block is part of that text
     * (UAMS-Web/uams-statamic#2547).
     *
     * @param  string  $content  The raw file content
     * @return ?string The repaired content, or null when the file parses as it is or
     *                 still does not parse after the repair
     */
    public function repairRawFileContent(
        string $content
    ): ?string {
        // Leave a file that parses alone
        if ($this->parses($content)) {
            return null;
        }

        // Quote what the file needs quoted
        $repaired = $this->sanitizeRawFileContent($content);

        // Keep the repair only when it made the file readable
        return $this->parses($repaired) ? $repaired : null;
    }

    /**
     * Whether Statamic can parse the content of an entry file.
     *
     * @param  string  $content  The raw file content
     */
    private function parses(
        string $content
    ): bool {
        try {
            // The class, not the `YAML` facade: static analysis reads the
            // facade's magic call as one that cannot throw
            app(Yaml::class)->parse($content);
        } catch (ParseException) {
            return false;
        }

        return true;
    }

    /**
     * Wrap a text value in double quotes, keeping its non-breaking spaces.
     *
     * A backslash starts an escape inside double quotes, so every backslash is
     * doubled except the one in `\_`, which is the non-breaking space itself.
     *
     * @param  string  $value  The unquoted text value
     * @return string The value as a double-quoted YAML string
     */
    private function doubleQuote(
        string $value
    ): string {
        // Double the backslashes that do not start a non-breaking space
        /** @var string $value */
        $value = \preg_replace('/\\\\(?!_)/', '\\\\\\\\', $value);

        // Escape the double quotes and add the surrounding ones
        return '"'.\str_replace('"', '\\"', $value).'"';
    }
}
