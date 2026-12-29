<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/** @internal */
final class ContentResolver
{
    private const LANGUAGE_QUOTES = [
        'fr' => [['«', '»'], ['“', '”']],
        'de' => [['„', '“'], ['‚', '‘']],
        'es' => [['«', '»'], ['“', '”']],
        'it' => [['«', '»'], ['“', '”']],
        'ru' => [['«', '»'], ['„', '“']],
        'uk' => [['«', '»'], ['„', '“']],
        'pl' => [['„', '”'], ['«', '»']],
        'cs' => [['„', '“'], ['‚', '‘']],
        'nl' => [['‘', '’'], ['“', '”']],
        'sv' => [['”', '”'], ['’', '’']],
        'fi' => [['”', '”'], ['’', '’']],
        'no' => [['«', '»'], ['‘', '’']],
        'nb' => [['«', '»'], ['‘', '’']],
        'ja' => [['「', '」'], ['『', '』']],
        'he' => [['”', '”'], ['’', '’']],
        'el' => [['«', '»'], ['“', '”']],
        'hu' => [['„', '”'], ['»', '«']],
    ];

    public static function quote(int &$depth, array $pairs, string $keyword): string
    {
        if ('open-quote' === $keyword || 'no-open-quote' === $keyword) {
            $pair = $pairs[min($depth, \count($pairs) - 1)] ?? null;
            ++$depth;

            return 'open-quote' === $keyword ? $pair[0] ?? '' : '';
        }
        // A close-quote without an open one draws nothing
        if (0 === $depth) {
            return '';
        }
        --$depth;
        $pair = $pairs[min($depth, \count($pairs) - 1)] ?? null;

        return 'close-quote' === $keyword ? $pair[1] ?? '' : '';
    }

    public static function quotePairs(string $value, string $language = ''): ?array
    {
        $value = trim($value);
        if ('auto' === strtolower($value) || 'initial' === strtolower($value)) {
            return self::LANGUAGE_QUOTES[strtolower(explode('-', $language)[0])] ?? [['“', '”'], ['‘', '’']];
        }
        if ('none' === strtolower($value)) {
            return [];
        }
        if (!preg_match_all('/"((?:\\\\.|[^"\\\\])*)"|\'((?:\\\\.|[^\'\\\\])*)\'|(\S+)/', $value, $tokens, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $strings = [];
        foreach ($tokens as $token) {
            if (null !== ($token[3] ?? null)) {
                return null;
            }
            $strings[] = GeneratedContent::unescape($token[1] ?? $token[2] ?? '');
        }
        if (0 !== \count($strings) % 2) {
            return null;
        }
        $pairs = [];
        for ($i = 0; $i < \count($strings); $i += 2) {
            $pairs[] = [$strings[$i], $strings[$i + 1]];
        }

        return $pairs;
    }

    /**
     * Whether content generates a text or an image, read from its tokens without generating it, which would move the
     * counters and quotes: an empty string, an attribute that is missing or empty, no-open-quote, no-close-quote, quotes
     * of no strings and a counter of style none generate nothing. Whether a quote draws a string of its pair at the
     * depth of the quotes, or a counters() its separator between several values, only generating it tells: either
     * counts as a text.
     */
    public static function generatesContent(array $tokens, \Dom\Element $element, string $quotes): bool
    {
        foreach ($tokens as $token) {
            if (null !== ($token[9] ?? $token[10] ?? $token[11] ?? null)) {
                return true;
            }
            if (null !== ($token[5] ?? null)) {
                if ('none' !== strtolower($token[8] ?? '') || 'counters' === strtolower($token[5]) && \strlen($token[7] ?? '') > 2) {
                    return true;
                }
            } elseif (null !== ($token[4] ?? null)) {
                $keyword = strtolower($token[4]);
                if (!str_starts_with($keyword, 'no-') && array_any(self::quotePairs($quotes) ?? [], static fn (array $pair): bool => '' !== $pair['open-quote' === $keyword ? 0 : 1])) {
                    return true;
                }
            } elseif (null !== ($token[3] ?? null)) {
                if (!ElementFunctions::masksAttribute($element, $token[3]) && '' !== self::text($element->getAttribute($token[3]) ?? '')) {
                    return true;
                }
            } elseif ('' !== self::text(GeneratedContent::unescape($token[1] ?? $token[2] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /** A generated text draws no control character but tabs, line feeds and carriage returns. */
    private static function text(string $text): string
    {
        return preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $text) ?? '';
    }

    private array $counters = [];
    private int $depth = 0;
    private int $quoteDepth = 0;
    private array $ordinals = [];

    /**
     * @param \Closure(): CounterStyles                              $styles
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $computedStyles
     * @param \Closure(\Dom\Element, string): bool                   $listItem       Whether a ::before or ::after is a list item
     * @param bool                                                   $symbols        Whether a counter of a disclosure style is a symbol rather than a text
     */
    public function __construct(private readonly \Closure $styles, private readonly \SplObjectStorage $computedStyles, private readonly \Closure $listItem, private readonly bool $symbols = false)
    {
    }

    public function enter(\Dom\Element $element, array $style): void
    {
        CounterState::apply($this->counters, $this->depth, $style, ListOrdinals::counterDirectives($element, $style, $this->ordinals));
        ++$this->depth;
    }

    public function leave(): void
    {
        CounterState::leave($this->counters, $this->depth);
        --$this->depth;
    }

    public function parts(\Dom\Element $element, array $style): ?array
    {
        if (null === $tokens = GeneratedContent::tokens($style['content'] ?? 'none')) {
            return null;
        }
        CounterState::apply($this->counters, $this->depth, $style);
        // Only quotes read the language, which an element finds through the elements around it
        $pairs = null;
        $parts = [];
        $bytes = 0;
        foreach ($tokens as $token) {
            if (null !== $url = $token[9] ?? $token[10] ?? $token[11] ?? null) {
                if (\count($parts) >= 256) {
                    return null;
                }
                $parts[] = ['url' => $url];
                continue;
            }
            if (null !== ($token[5] ?? null)) {
                $pieces = CounterState::parts($this->counters, strtolower($token[5]), $token[6] ?? '', $token[7] ?? null, $token[8] ?? null, ($this->styles)(), 'rtl' === ($style['direction'] ?? 'ltr'), $this->symbols);
            } elseif (null !== ($token[4] ?? null)) {
                $pieces = [['text' => self::quote($this->quoteDepth, $pairs ??= self::quotePairs($style['quotes'] ?? 'auto', self::language($element)) ?? [], strtolower($token[4]))]];
            } elseif (null !== ($token[3] ?? null)) {
                $pieces = [['text' => ElementFunctions::masksAttribute($element, $token[3]) ? '' : ($element->getAttribute($token[3]) ?? '')]];
            } else {
                $pieces = [['text' => GeneratedContent::unescape($token[1] ?? $token[2] ?? '')]];
            }
            foreach ($pieces as $piece) {
                $text = self::text($piece['text'] ?? '');
                $bytes += \strlen($text);
                if ($bytes > 65536 || \count($parts) > 256) {
                    return null;
                }
                $last = \count($parts) - 1;
                if (!isset($piece['text'])) {
                    $parts[] = $piece;
                } elseif ($last >= 0 && isset($parts[$last]['text'])) {
                    $parts[$last]['text'] .= $text;
                } else {
                    $parts[] = ['text' => $text];
                }
            }
        }

        return $parts;
    }

    /**
     * @param 'before'|'after'|null $owner The ::before or ::after whose marker it is, null for the element's
     */
    public function marker(\Dom\Element $element, array $style, array $pseudo, ?string $owner = null): ?array
    {
        if (isset($pseudo['content']) && !\in_array($pseudo['content'], ['normal', ''], true)) {
            return $this->parts($element, $pseudo);
        }
        if ('none' !== ($style['list-style-image'] ?? 'none')) {
            if (null !== $parts = $this->parts($element, ['content' => $style['list-style-image']])) {
                return $parts;
            }
        }
        $type = $style['list-style-type'] ?? 'disc';
        if ('none' === $type) {
            return null;
        }
        if (preg_match('/^(["\']).*\1$/s', $type)) {
            return $this->parts($element, ['content' => $type]);
        }

        $styles = ($this->styles)();

        // Like Chrome, a style extending a disclosure style marks a list item with the disclosure's marker
        return [['text' => $styles->marker(ListOrdinals::of($element, $this->ordinals, $this->computedStyles, $this->listItem, $owner), $styles->disclosure($type) ?? $type, 'rtl' === ($style['direction'] ?? 'ltr'))]];
    }

    private static function language(\Dom\Element $element): string
    {
        for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            if (null !== $language = $ancestor->getAttribute('lang')) {
                return $language;
            }
        }

        return '';
    }
}
