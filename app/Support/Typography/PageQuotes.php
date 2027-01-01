<?php

declare(strict_types=1);

namespace App\Support\Typography;

/**
 * Curls the quotes of a finished page, in the places where WordPress does (#2859).
 *
 * WordPress curls a title and a body of content, and prints a text field as it was
 * typed, so the page is read element by element against the list of places in
 * `config/typography.php`. Only text between tags is changed: never an attribute,
 * a comment, a script, a style, a form field's text or code.
 */
class PageQuotes
{
    /**
     * A tag, a comment, or an element whose text is never page text, as one piece.
     */
    private const string PIECES = '~(<!--.*?-->|<(script|style|textarea|title|svg|pre|code|kbd|tt)\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*+>.*?</\2\s*>|</?[a-z!](?:"[^"]*"|\'[^\']*\'|[^\'">])*+>)~is';

    /**
     * The elements that have no end tag.
     */
    private const array VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /**
     * Each place, split into its steps, by the class or the tag of its last step, then by its position in the list.
     *
     * @var array<string, array<int, array{steps: list<array{tag: string, classes: list<string>}>, curl: bool}>>
     */
    private array $places = [];

    /**
     * @param  array<string, bool>  $places  Each place, as `tag.class` steps with spaces between, and whether its text curls; where an element is in two, the later one decides
     */
    public function __construct(array $places)
    {
        $position = 0;
        foreach ($places as $place => $curl) {
            $steps = [];
            foreach (explode(' ', $place) as $step) {
                $classes = explode('.', $step);
                $steps[] = ['tag' => array_shift($classes), 'classes' => $classes];
            }

            $last = $steps[count($steps) - 1];
            $this->places[$last['classes'] === [] ? $last['tag'] : '.'.$last['classes'][0]][$position++] = ['steps' => $steps, 'curl' => $curl];
        }
    }

    /**
     * Curl the quotes of a page.
     *
     * @param  string  $html  The page
     * @return string The page, or as given when it cannot be read
     */
    public function curl(string $html): string
    {
        $pieces = preg_split(self::PIECES, $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
        if ($pieces === false) {
            return $html;
        }

        $open = [];
        $curls = false;
        $page = '';
        $end = 0;

        foreach ($pieces as [$piece, $offset]) {
            // The name inside a whole element is captured too, and is not a piece
            if ($offset < $end) {
                continue;
            }

            $end = $offset + strlen($piece);

            if (($piece[0] ?? '') !== '<') {
                $page .= $curls ? QuoteCurler::curl($piece) : $piece;

                continue;
            }

            $page .= $piece;

            if (preg_match('~^<(/?)([a-z][a-z0-9-]*)~i', $piece, $matches) !== 1) {
                continue;
            }

            $tag = strtolower($matches[2]);

            if ($matches[1] === '/') {
                // Close the nearest open element of that name, and what was left open in it
                for ($index = count($open) - 1; $index >= 0; $index--) {
                    if ($open[$index]['tag'] === $tag) {
                        $open = array_slice($open, 0, $index);
                        break;
                    }
                }
            } elseif (! in_array($tag, self::VOID, true) && preg_match('~</[a-z]+\s*>$~i', $piece) !== 1) {
                $element = ['tag' => $tag, 'classes' => $this->classes($piece), 'curls' => $curls];
                $element['curls'] = $this->decide([...$open, $element]) ?? $curls;
                $open[] = $element;
            }

            $curls = $open === [] ? false : $open[count($open) - 1]['curls'];
        }

        return $page;
    }

    /**
     * Read the classes of a start tag.
     *
     * @param  string  $piece  The start tag
     * @return list<string> Its classes
     */
    private function classes(string $piece): array
    {
        if (preg_match('~\sclass\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $piece, $matches) !== 1) {
            return [];
        }

        return preg_split('~\s+~', $matches[1], -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Decide whether the text of the innermost open element curls.
     *
     * @param  non-empty-list<array{tag: string, classes: list<string>, curls: bool}>  $open  The open elements, outermost first
     * @return bool|null The decision, or null when the element is in no place of its own
     */
    private function decide(array $open): ?bool
    {
        $element = $open[count($open) - 1];
        $decided = -1;
        $curl = null;

        foreach ([$element['tag'], ...array_map(fn (string $class): string => '.'.$class, $element['classes'])] as $name) {
            foreach ($this->places[$name] ?? [] as $position => $place) {
                if ($position > $decided && $this->matches($place['steps'], $open)) {
                    $decided = $position;
                    $curl = $place['curl'];
                }
            }
        }

        return $curl;
    }

    /**
     * Tell whether the innermost open element is the place these steps name.
     *
     * @param  list<array{tag: string, classes: list<string>}>  $steps  The place's steps
     * @param  non-empty-list<array{tag: string, classes: list<string>, curls: bool}>  $open  The open elements, outermost first
     * @return bool True when it is
     */
    private function matches(array $steps, array $open): bool
    {
        $step = array_pop($steps);

        for ($index = count($open) - 1; $index >= 0 && $step !== null; $index--) {
            $fits = ($step['tag'] === '' || $step['tag'] === $open[$index]['tag'])
                && array_diff($step['classes'], $open[$index]['classes']) === [];

            // The last step names the element itself, and the others any element around it
            if ($fits) {
                $step = array_pop($steps);
            } elseif ($index === count($open) - 1) {
                return false;
            }
        }

        return $step === null;
    }
}
