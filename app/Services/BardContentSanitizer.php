<?php

declare(strict_types=1);

namespace App\Services;

use Statamic\Yaml\ParseException;
use Statamic\Yaml\Yaml;

/**
 * Finds and repairs text in a saved entry file that the YAML parser would misread.
 *
 * It works on the text of a file, never on a Bard array, so it adds quote marks for
 * the YAML parser only and a reader never sees them (UAMS-Web/uams-statamic#2846).
 * It addresses:
 * - '...' and '---' as the whole of an unquoted text value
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
 * The save hook and the `SanitizeBardContent` command read an entry file, and where
 * an unquoted text value holds one of these, put the value in quotes. The parser then
 * reads it as text and returns it without the quotes.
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
     * This method works with raw YAML file strings, before parsing, because a
     * file with a YAML parsing error cannot be parsed into arrays first.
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
