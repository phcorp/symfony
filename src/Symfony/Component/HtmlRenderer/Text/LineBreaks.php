<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Text;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

/**
 * @internal
 */
final class LineBreaks
{
    // The letters of the scripts of the complex context class (SA), written without spaces between words: Thai, Lao,
    // Myanmar, Khmer, Tai Le, New Tai Lue, Lanna and Tai Viet
    private const COMPLEX_LETTER = '[\x{0E00}-\x{0EFF}\x{1000}-\x{109F}\x{1780}-\x{17FF}\x{1950}-\x{19DF}\x{1A20}-\x{1AAF}\x{A9E0}-\x{A9FF}\x{AA60}-\x{AADF}]';
    private const COMPLEX = '/'.self::COMPLEX_LETTER.'/u';
    // Between two such letters, at the offset given to preg_match()
    private const COMPLEX_BETWEEN = '/\G(?<='.self::COMPLEX_LETTER.')(?='.self::COMPLEX_LETTER.')/u';
    // A run of such letters, matched once from its first letter
    private const COMPLEX_RUN_END = '/(?<!'.self::COMPLEX_LETTER.')'.self::COMPLEX_LETTER.'++$/u';
    private const COMPLEX_RUN_START = '/^'.self::COMPLEX_LETTER.'++/u';
    // The bytes of context on each side of a boundary given to the dictionary, about 40 such letters
    private const DICTIONARY_CONTEXT = 128;
    private const IDEOGRAPHS = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}]/u';
    // ASCII and the letters above it whose line breaking class is alphabetic, which break only as ASCII letters do;
    // combining marks take the class of the character they follow, so they go the general way
    private const SIMPLE = '/^[\x00-\x7F\x{AA}\x{B5}\x{BA}\x{C0}-\x{D6}\x{D8}-\x{F6}\x{F8}-\x{2C1}\x{2C6}\x{2C7}\x{2C9}-\x{2CB}\x{2CD}-\x{2D1}\x{2E0}-\x{2E4}\x{2EC}\x{2EE}\x{370}-\x{374}\x{376}\x{377}\x{37A}-\x{37D}\x{37F}\x{386}\x{388}-\x{38A}\x{38C}\x{38E}-\x{3A1}\x{3A3}-\x{3F5}\x{3F7}-\x{481}\x{48A}-\x{52F}]*+$/u';
    // The breaks of such text: after spaces, Chrome's ASCII pairs, and after "!", "?", "/", "|", "}" or a hyphen inside a word before such a letter
    private const SIMPLE_BREAKS = '/(?<=[ \t\r\n])(?=[^ \t\r\n])|(?<=[!"#%&)*+,.:;=>\\\\\]|}~])(?=[(<\[{])|(?<=-)(?=["#%&\'(*+\-<=>@A-Z\[\\\\^_`a-z{|~])|(?<=[A-Za-z0-9]-)(?=[0-9])|(?<=\?)(?=[#$%&(*+\-0-9<=>@A-Z\[\\\\^_`a-z{|~])|(?<=[!?\/|}]|[^ \t\r\n]-)(?=[^\x00-\x7F\p{M}])/u';
    // After white space, before a printable ASCII character: a line breaks there whatever comes around, and no grapheme
    // cluster goes across
    private const WORDS = '/(?<=[ \t\r\n])(?=[!-~])/';
    // Chrome's table of breaks between printable ASCII characters: the characters before which a line may break after each
    private const ASCII_BREAKS = [
        '!' => '(<[{', '"' => '(<[{', '#' => '(<[{', '%' => '(<[{', '&' => '(<[{', ')' => '(<[{', '*' => '(<[{', '+' => '(<[{', ',' => '(<[{', '.' => '(<[{', ':' => '(<[{', ';' => '(<[{', '=' => '(<[{', '>' => '(<[{', '\\' => '(<[{', ']' => '(<[{', '|' => '(<[{', '}' => '(<[{', '~' => '(<[{',
        '-' => '"#%&\'(*+-<=>@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\^_`abcdefghijklmnopqrstuvwxyz{|~',
        '?' => '#$%&(*+-0123456789<=>@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\^_`abcdefghijklmnopqrstuvwxyz{|~',
    ];
    /*
     * Reduced line breaking classes: L alphabetic, N numeric, I ideographic, K conditional Japanese starter, O and W opening
     * punctuation (W wide), C closing, P closing parenthesis, Q quotation, G glue, X word joiner, Z zero width space, A break
     * after, B break before, T break both, H hyphen, D inseparable, S non-starter, E exclamation, Y infix separator, V symbol
     * allowing a break after, R prefix, U postfix, F regional indicator, _ space.
     */
    private const ASCII_CLASSES = 'LLLLLLLLL__LL_LLLLLLLLLLLLLLLLLL_EQLRULQOPLRYHYVNNNNNNNNNNYYLLLELLLLLLLLLLLLLLLLLLLLLLLLLLLORPLLLLLLLLLLLLLLLLLLLLLLLLLLLLLOACLL';
    // The classes before which a line may break after each class, between characters of which one at least is above ASCII
    private const BREAKS = [
        'A' => 'BFGIKLNORTUW', 'C' => 'BFIKLNORTUW', 'D' => 'BFIKLNORTUW', 'E' => 'BFIKLNORTUW', 'F' => 'BFIKLNORTUW',
        'H' => 'BFGIKLORTUW', 'I' => 'BFIKLNORTW', 'K' => 'BFIKLNORTW', 'L' => 'BFIKTW', 'N' => 'BFIKTW', 'P' => 'BFIKORTUW',
        'R' => 'BFORTUW', 'S' => 'BFIKLNORTUW', 'T' => 'BFIKLNORUW', 'U' => 'BFIKORTUW', 'V' => 'BFIKLNORTUW', 'Y' => 'BFIKORTUW',
        'Z' => 'ABCDEFGHIKLNOPQRSTUVWXY',
    ];
    // The breaks that word-break: break-all adds
    private const BREAK_ALL = [
        'A' => 'AHLNR', 'C' => 'AHLNR', 'E' => 'AHLNRU', 'H' => 'N', 'L' => 'AHLNOR', 'N' => 'AHLNOR', 'P' => 'AHLNR', 'R' => 'U',
        'U' => 'AHLNRU', 'V' => 'AHLNOR', 'Y' => 'AHLN',
    ];
    // Runs of code points from U+0080 on: the length of each in hexadecimal, then its class
    private const RANGES = '20G1O1U1R3L5Q1L1X1L2U1R1L2B1L6Q1L3O1L208B1L3B1L12B1L7cG7L1bY1L8Y1L201Y1A1L4R1L2eA1L7E1L39N6L3U3Y2LdE1L1E3L40NaU1N2L67E1L'
        .'8N1L12NaLc6NaL2eY1E1L4R2L90N2L50N1L81A2NaL76NaL2U2L5U1L1R1L6aNaL76NaL1R1L74NaL76NaL9R1L6cNaL7B1LcB1L61NaL76NaL9U1L6cNaL4'
        .'fR1L10NaA2L74NaL27B4L1B2G1B2A1G1E5G1L1E1LbNaLaA1L5O1C1O1C1L41A1L5A1L38A2L10B2A1B1L5G2L65NaA2L44NaL66I100L161A1L9eA1L27fA'
        .'1L1aO1C1L4eA3L47A2L9dA2S1L1A1L1A1R1L4NaL18E2A2B1L1E2L4G1L1NaL12aE2NaL80NbLa5NaL6NaL51G1L19I2fL11I8L1A2IaA2I1A4IaL9I9A3L3'
        .'0NaL6I26L55A5NaL6NaL24A2L14dG1L2eG1L200B1L2A7G1A3Z1L1X1L2A1G1A2T1L3Q2O1Q3O1Q1L4D3A1L7G1U8L1Q2L1S2L6Y1O1C1S3LcA1U1A4L1A3X'
        .'1L1cO1C1LeO1C1B1L10R7U1ReU1R4U1R2U1R1U1RfL33U1L5U1LcR1LfbR2LdbD1L18O1C1O1C1LeI2LdW1C1Lc5I4L20cI4L10I2L2I1L1I6L19I3L2cI1L'
        .'16I1L3dIcL4I1L1I3L1I2L3I2L2I1L2I3L8I1L6I5L1I4L2I8L3I6L4dQ6L1E2I1L3O1C1O1C1O1C1O1C1O1C1O1C1O1C1L4fO1C1L1fO1C1O1C1O1C1O1C1'
        .'O1C1L10A1L182O1C1O1C1O1C1O1C1O1C1O1C1O1C1O1C1O1C1O1C1O1C1L3fO1C1O1C1L20O1C1L2fbE1A3L1E1A1L70A1L8fQeA8L1A1O1A1L2Q2L2Q2O1C'
        .'1O1C1O1C1O1C1A4E1L1A2L1A2L5T2A3L1A2O1A8L1A1L1A2L3E2O1P1O1P1O1P1O1P1A1L2E2O1C1L1cI1aL1I59LcId6L1aI10A1C2I2S1I2W1C1W1C1W1C'
        .'1W1C1W1C1I2W1C1W1C1W1C1W1C1S1W1C2IaL6I5L1I5S2I3L1K1I1K1I1K1I1K1I1K1I19K1I1fK1I1K1I1K1I6K1I6K2L4S4I1S1K1I1K1I1K1I1K1I1K1I'
        .'19K1I1fK1I1K1I1K1I6K1I6K2I4S1K1S2I1L5I2bL1I5eL1I56L9I1K10I1fL1I28L8I1b70L40I5215S1I477L3I37L37A2L10dA1E1A1L10NaLc9A5L140'
        .'U1L3bB2E2L56A2NaL22B1L3NaL24A2L30I1dL7I2fLeI6A3I4L1A1IaL4I2L10NaL6I29L17A3L1A8L4IaL2I1A3L90A2Lf9A1L4NaL6I2ba4LcI17L4I31L'
        .'2104I200L23eC1O1LbcU1L13C3S2E2W1C1D1L6G1L1G1L1G1L1G2L1G1L1G1L1G2L1I5W1C1W1C1W1C1W1C1W1C1W1C1W1C1W1C1I2W1C1I7C3L1S2E2I1W1'
        .'C1W1C1W1C1I8L1I1R1U1I1L93X1L1E1I2R1U1I2W1C1I2C1I1C1IbS2I3E1I1bW1I1C1I1dW1I1C1I1W1C2W1C2S1I1KaI2dS2I1fL3I6L2I6L2I6L2I3L3U'
        .'1R1I3R2L15I1L103A3L29cA1L30A1LcfNaL3adA1Lc7A1L130A8L98A6D1L42A7L1f0NaL6NaL24A1L13eA1L22A1L134I33LfA2I5L4I1eL1I2L2I1L9G1L'
        .'3dN1A4LbN1L22NaL3cNaA4L31B1L4fA2L1A1L7NaL1B1L1A3L58A2L1A2L6cA1L46NaLbI8L2I2L2I16L1I7L1I2L1I5L3A1L12I1LcA1I4L1eIaL1I1L2I1'
        .'L1I26L1I1L1bI3L1I2L72A4L1NaA2L74NaLe7B1A2E2L3AfL69A2LdNaL6BdL53NaL6N14L4cNaL2A3L1a1NaL16I7L2I1L2I8L1I2L1I18L14A3L9IaL88B'
        .'1L5cB1L1A4B1L54A3L1B3A2L5dBaLe6NaL47A5LaNaL16B1E1LdeNaL46NaL36NaLf6I12A1L4A2LbIdL1I22LfA2I15L83U4L1eA1L470A5Lde3O3C3L24C'
        .'1L3O1C1O1C1LefO1C2Lb3O1G7O1C1G3O1C1O1C1L118eO1C1L1b30I1eL12IaL926NaL4A2L50NaL2bA1L41A3LaA1LbNaL214A2NaL11dA2L147S4G1LdS2'
        .'I3L9I1b00L200I21L5fI73LdI392LeI33L1e2dI129L9K1L1dK3L2K1LeK5L7I18cL9a3A1L1050NaLad4N32L287A4L6b5NaL1a6NaL5R1L1f0NaLf7NaL3'
        .'55NaL4O2L34cU1L3U1L34fI100LaeI38F1aI19cL2I17L2I5L1Ie3L1I1L1I1L1IaL1I1L2I4dL7I10LeIdL18I8aL8I18L6I56L26Q3S3L4I80L74I3L4I5'
        .'L55I6L1I15L11bIf4L58Ia8Lf0NaL6I3feL2IfffeL2IfffeL';

    /** @var list<int> */
    private static array $starts = [];
    /** @var list<string> */
    private static array $runClasses = [];
    /** @var array<int, string> */
    private static array $classes = [];
    /** One iterator, of the default locale, for every dictionary lookup: creating one costs ten times as much as setting its text */
    private static ?\IntlBreakIterator $iterator = null;

    /**
     * @param list<string>          $tokens
     * @param array<int, true>|null $allowed Logical boundaries in the source with soft hyphens removed
     *
     * @return list<string>
     */
    public static function atomicTokens(array $tokens, ?array $allowed): array
    {
        if (null === $allowed || \count($tokens) < 2) {
            return $tokens;
        }
        $result = [];
        $pending = '';
        $boundary = 0;
        foreach ($tokens as $token) {
            $pending .= $token;
            $boundary += self::graphemeCount(str_replace("\u{00AD}", '', $token));
            if (isset($allowed[$boundary])) {
                $result[] = $pending;
                $pending = '';
            }
        }
        if ('' !== $pending) {
            if ($result && '' === str_replace("\u{00AD}", '', $pending)) {
                $result[\count($result) - 1] .= $pending;
            } else {
                $result[] = $pending;
            }
        }

        return $result;
    }

    /**
     * Cuts tokens between preserved spaces, after each of which white-space: break-spaces may break a line.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    public static function breakSpaces(array $tokens): array
    {
        $parts = [];
        foreach ($tokens as $token) {
            array_push($parts, ...(str_contains($token, '  ') ? preg_split('/(?<= )(?= )/', $token) ?: [$token] : [$token]));
        }

        return $parts;
    }

    /**
     * Cuts text after each of its soft wrap opportunities, as Chrome finds them: after spaces, at the pairs of ASCII
     * characters of its own table (after "?" and "-", before an opening bracket after most punctuation), and elsewhere by
     * the Unicode line breaking classes of the characters on both sides.
     *
     * @param string $wordBreak The word-break value: break-all adds opportunities between letters, keep-all removes those between CJK letters
     * @param string $lineBreak The line-break value: strict, loose and anywhere change the opportunities around CJK characters
     *
     * @return list<string>
     */
    public static function tokens(string $text, string $wordBreak = 'normal', string $lineBreak = 'auto'): array
    {
        return self::cut($text, $wordBreak, $lineBreak, true);
    }

    /**
     * Whether two texts end and start with letters of a script written without spaces between words.
     */
    public static function complexBoundary(string $before, string $after): bool
    {
        return 1 === preg_match(self::COMPLEX_BETWEEN, $before.$after, $match, 0, \strlen($before));
    }

    /**
     * Whether ICU's dictionary finds a word boundary between two texts of a script written without spaces between words,
     * or null when the texts do not end and start with such letters, or ICU is missing.
     *
     * @param string $before The text before the boundary, of which the letters of such a script at its end are the context
     * @param string $after  The text after it, of which those at its start are
     */
    public static function dictionaryBreak(string $before, string $after): ?bool
    {
        // A word is much shorter than the context: what is further away does not move the boundaries around this one
        $before = mb_strcut($before, max(0, \strlen($before) - self::DICTIONARY_CONTEXT), null, 'UTF-8');
        $after = mb_strcut($after, 0, self::DICTIONARY_CONTEXT, 'UTF-8');
        if (1 !== preg_match(self::COMPLEX_RUN_END, $before, $end) || 1 !== preg_match(self::COMPLEX_RUN_START, $after, $start) || !class_exists(\IntlBreakIterator::class, false)) {
            return null;
        }

        return \in_array(\strlen($end[0]), self::dictionaryBoundaries($end[0].$start[0]), true);
    }

    /**
     * @return list<int>
     */
    private static function dictionaryBoundaries(string $token): array
    {
        $boundaries = [];
        $length = 0;
        foreach (self::dictionaryTokens($token) as $part) {
            $boundaries[] = $length += \strlen($part);
        }

        return $boundaries;
    }

    /**
     * Cuts a token between the letters of a script written without spaces where ICU's dictionary finds a word boundary.
     *
     * @return list<string>
     */
    private static function dictionaryTokens(string $token): array
    {
        if (1 !== preg_match(self::COMPLEX, $token) || null === $iterator = self::$iterator ??= \IntlBreakIterator::createLineInstance('')) {
            return [$token];
        }
        $iterator->setText($token);
        $parts = [];
        $start = 0;
        foreach ($iterator as $boundary) {
            // Only between two such letters: the breaks around them are the classes'
            if ($boundary > $start && $boundary < \strlen($token) && 1 === preg_match(self::COMPLEX_BETWEEN, $token, $match, 0, $boundary)) {
                $parts[] = substr($token, $start, $boundary - $start);
                $start = $boundary;
            }
        }
        $parts[] = substr($token, $start);
        // The iterator outlives the call: it keeps no text of the document
        $iterator->setText('');

        return $parts;
    }

    /**
     * @param bool $dictionary Whether the scripts written without spaces break between the words of a dictionary
     *
     * @return list<string>
     */
    private static function cut(string $text, string $wordBreak, string $lineBreak, bool $dictionary): array
    {
        if ('break-all' === $wordBreak || 'anywhere' === $lineBreak) {
            $tokens = self::classTokens($text, $wordBreak, $lineBreak);
        } elseif (1 === preg_match(self::SIMPLE, $text)) {
            return preg_split(self::SIMPLE_BREAKS, $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        } else {
            // A character past the simple ones only takes the words around it the long way
            $tokens = [];
            foreach (preg_split(self::WORDS, $text) ?: [$text] as $words) {
                array_push($tokens, ...(1 === preg_match(self::SIMPLE, $words) ? preg_split(self::SIMPLE_BREAKS, $words, -1, \PREG_SPLIT_NO_EMPTY) ?: [] : self::classTokens($words, $wordBreak, $lineBreak)));
            }
        }
        // Like Chrome, those scripts break where ICU's dictionary finds the words
        if ($dictionary && 'normal' === $wordBreak && 'anywhere' !== $lineBreak && 1 === preg_match(self::COMPLEX, $text) && class_exists(\IntlBreakIterator::class, false)) {
            $tokens = array_merge(...\array_map(self::dictionaryTokens(...), $tokens));
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    private static function classTokens(string $text, string $wordBreak, string $lineBreak): array
    {
        if (false === preg_match_all('/\X/u', $text, $matches)) {
            return [];
        }
        $tokens = [];
        $current = $before = $previous = '';
        $previousClass = $beforeClass = '_';
        foreach ($matches[0] as $index => $grapheme) {
            $first = \ord($grapheme[0]);
            $class = $first < 0x80 ? self::ASCII_CLASSES[$first] : self::classOf(mb_ord($grapheme));
            if ('' !== $previous && '_' !== $class && ('_' === $previousClass || 'anywhere' === $lineBreak || self::breaks($before, $beforeClass, $previous, $previousClass, $grapheme, $class, $matches[0][$index + 1] ?? '', $wordBreak, $lineBreak))) {
                $tokens[] = $current;
                $current = '';
            }
            $current .= $grapheme;
            $before = $previous;
            $beforeClass = $previousClass;
            $previous = $grapheme;
            // What ends a cluster decides the break after it: a joiner, or an emoji or emoji modifier after its base
            $previousClass = \strlen($grapheme) > 1 && 1 !== mb_strlen($grapheme) && 1 === preg_match('/(?:\x{200D}|.(\p{Extended_Pictographic}|[\x{1F3FB}-\x{1F3FF}])[\p{M}\x{FE0F}]*)$/us', $grapheme, $end) ? (isset($end[1]) ? self::classOf(mb_ord($end[1])) : 'X') : $class;
        }
        if ('' !== $current) {
            $tokens[] = $current;
        }

        return $tokens;
    }

    /**
     * Whether a line may break between two pieces of text, the end of one and the start of the other.
     */
    public static function joins(string $before, string $after, string $wordBreak = 'normal', string $lineBreak = 'auto'): bool
    {
        $length = 0;
        // The few graphemes around the boundary are no context for a dictionary
        foreach (self::cut($before.$after, $wordBreak, $lineBreak, false) as $token) {
            $length += \strlen($token);
            if ($length >= \strlen($before)) {
                return $length > \strlen($before);
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public static function graphemes(string $text): array
    {
        if (false === preg_match_all('/\X/u', $text, $matches)) {
            throw new InvalidArgumentException('Text must be valid UTF-8.');
        }

        return $matches[0];
    }

    public static function graphemeCount(string $text): int
    {
        if (false === $count = preg_match_all('/\X/u', $text)) {
            throw new InvalidArgumentException('Text must be valid UTF-8.');
        }

        return $count;
    }

    private static function breaks(string $before, string $beforeClass, string $previous, string $previousClass, string $next, string $class, string $after, string $wordBreak, string $lineBreak): bool
    {
        if (1 === \strlen($previous) && \ord($next[0]) < 0x80) {
            // Chrome decides between two ASCII characters with its own table; a minus sign stays with its number
            $break = '-' === $previous && ctype_digit($next[0]) ? 1 === \strlen($before) && ctype_alnum($before) : str_contains(self::ASCII_BREAKS[$previous] ?? '', $next[0]);
        } else {
            $break = str_contains(self::BREAKS[$previousClass] ?? '', $class);
            // Not after a hyphen that starts a word, nor after a slash before a Hebrew letter
            if ($break && 'L' === $class && \in_array(mb_substr($previous, 0, 1), ['-', "\u{2010}", "\u{2013}"], true) && str_contains('_GZ', $beforeClass)) {
                $break = false;
            } elseif ($break && '/' === $previous && 1 === preg_match('/^\p{Hebrew}/u', $next)) {
                $break = false;
            } elseif ('Q' === $class && 'Z' !== $previousClass && 1 === preg_match('/^\p{Pi}/u', $next) || 'Q' === $previousClass && 1 === preg_match('/^\p{Pf}/u', $previous) && self::eastAsian($before, $beforeClass)) {
                // A quotation mark opens or closes in East Asian text: between such characters
                // where an ideograph could break there
                $break = 'Q' === $class ? str_contains(self::BREAKS[$previousClass] ?? '', 'I') && self::eastAsian($previous, $previousClass) && self::eastAsian($after) : str_contains(self::BREAKS['I'], $class) && self::eastAsian($next, $class);
            }
        }
        if (!$break && 'break-all' === $wordBreak) {
            // As the pairs of ASCII characters, "+" counting as a letter and "|" as the only character to break after
            $break = str_contains(self::BREAK_ALL['+' === $previous ? 'L' : ('A' !== $previousClass || '|' === $previous ? $previousClass : '')] ?? '', '+' === $next ? 'L' : ('A' !== $class || '|' === $next ? $class : '_'));
        } elseif ($break && 'keep-all' === $wordBreak) {
            // Between letters and numbers of the Basic Multilingual Plane only
            $break = 1 !== preg_match('/^[\p{L}\p{N}][\p{M}\x{FE0F}]*$/u', $previous) || 1 !== preg_match('/^[\p{L}\p{N}]/u', $next) || mb_ord($previous) > 0xFFFF || mb_ord($next) > 0xFFFF;
        }
        if ($break && 'strict' === $lineBreak && 'K' === $class) {
            return false;
        }
        if (!$break && 'loose' === $lineBreak) {
            return 'D' === $previousClass && 'D' === $class || 1 === preg_match('/^[\x{3005}\x{303B}\x{309D}\x{309E}\x{30FD}\x{30FE}]/u', $next);
        }

        return $break;
    }

    private static function eastAsian(string $grapheme, ?string $class = null): bool
    {
        if ('' === $grapheme || \ord($grapheme[0]) < 0x80) {
            return false;
        }
        $codePoint = mb_ord($grapheme);
        if (str_contains('IKW', $class ?? self::classOf($codePoint))) {
            return true;
        }

        return $codePoint >= 0x2E80 && $codePoint <= 0x9FFF || $codePoint >= 0xF900 && $codePoint <= 0xFAFF || $codePoint >= 0xFE30 && $codePoint <= 0xFE4F || $codePoint >= 0xFF00 && $codePoint <= 0xFF60 || $codePoint >= 0xFFE0 && $codePoint <= 0xFFE6 || $codePoint >= 0x20000;
    }

    /**
     * The line breaking class of a character above ASCII, reduced from the Unicode Line_Break property (UAX #14).
     */
    private static function classOf(int $codePoint): string
    {
        if (isset(self::$classes[$codePoint])) {
            return self::$classes[$codePoint];
        }
        if (!self::$starts) {
            preg_match_all('/([0-9a-f]+)([A-Z])/', self::RANGES, $runs, \PREG_SET_ORDER);
            $start = 0x80;
            self::$starts = [$start];
            self::$runClasses = ['L'];
            foreach ($runs as [, $length, $runClass]) {
                $start += hexdec($length);
                self::$starts[] = $start;
                self::$runClasses[] = $runClass;
            }
        }
        $low = 0;
        $high = \count(self::$starts) - 1;
        while ($low < $high) {
            $middle = ($low + $high + 1) >> 1;
            if (self::$starts[$middle] <= $codePoint) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        if (\count(self::$classes) >= 4096) {
            self::$classes = [];
        }

        return self::$classes[$codePoint] = self::$runClasses[$low];
    }

    public static function isIdeographic(string $text): bool
    {
        return (bool) preg_match(self::IDEOGRAPHS, $text);
    }
}
