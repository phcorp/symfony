<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Html\LanguageDirection;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\Hyphenation\LanguageHyphenator;
use Symfony\Component\HtmlRenderer\Text\Hyphenation;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/**
 * @internal
 */
final class LineBreaker
{
    /** @var array<string, LanguageHyphenator> */
    private array $hyphenators = [];

    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly ?HyphenatorInterface $hyphenator, private readonly LayoutBudget $budget)
    {
    }

    public function reset(): void
    {
        $this->hyphenators = [];
    }

    public function lines(
        string $text,
        float $width,
        FontStyle $font,
        string $whiteSpace,
        int $inlineBudget,
        ?\Closure $available = null,
        string $wordBreak = 'normal',
        string $hyphen = '-',
        ?array &$sourceLines = null,
        bool $anywhere = false,
        ?array &$paragraphMeasurement = null,
        ?array $tabs = null,
        float $inlineAdvance = 0.0,
        ?array &$paragraphDirections = null,
        ?array $indent = null,
        ?array &$lineIndents = null,
        string $lineBreak = 'auto',
        ?\Closure $skip = null,
    ): array {
        $paragraphs = self::paragraphs($text, $whiteSpace);
        $indentFirst = true;
        if (null !== $indent) {
            $lineIndents = [];
        }
        if (\in_array($whiteSpace, ['pre', 'nowrap'], true)) {
            if (null !== $paragraphDirections) {
                $paragraphDirections = \array_map(static fn (string $paragraph): array => [LanguageDirection::firstStrong([$paragraph]) ?? 'ltr', true], $paragraphs);
            }
            if (null !== $sourceLines) {
                $sourceLines = $paragraphs;
            }

            if (null !== $indent) {
                foreach ($paragraphs as $index => $paragraph) {
                    $lineIndents[] = $indent[0 === $index || $indent[2] ? 0 : 1];
                }
            }

            return \array_map(static fn (string $line): string => str_replace("\u{00AD}", '', $line), $paragraphs);
        }
        $lines = [];
        // With break-spaces, spaces at the end of a line take room like other characters instead of hanging past it
        $spaces = 'break-spaces' === $whiteSpace;
        $trim = $spaces ? static fn (string $text): string => $text : rtrim(...);
        foreach ($paragraphs as $paragraph) {
            $indentForced = true;
            $firstLine = \count($lines);
            if (null !== $paragraphDirections) {
                $direction = LanguageDirection::firstStrong([$paragraph]) ?? 'ltr';
                $font = self::paragraphFont($font, $direction);
            }
            // The source text of the line, with its soft hyphens, kept from its first word with one when it has no other use: a
            // break after a soft hyphen shows it
            $line = $sourceLine = '';
            $tokens = $this->breakTokens($paragraph, $font, $wordBreak, $paragraphMeasurement, $lineBreak);
            $pending = array_reverse(($spaces ? LineBreaks::breakSpaces($tokens) : $tokens) ?: ['']);
            while ($pending) {
                $word = array_pop($pending);
                while (true) {
                    // A word that starts a line, and fits on a line beside no float but not beside those there, goes below
                    // them: on the line after it wraps too
                    $wordWidth = '' === $line && null !== $available ? (null === $tabs ? $this->units->measureText($trim(str_replace("\u{00AD}", '', $word)), $font)->width : $this->tabWidth($trim(str_replace("\u{00AD}", '', $word)), $font, $tabs, !$lines ? $inlineAdvance : 0.0, $inlineBudget)) : null;
                    while (null !== $wordWidth && !LayoutUnits::overflowsLine($wordWidth, $width) && LayoutUnits::overflowsLine($wordWidth, $available(\count($lines))) && \count($lines) < 10000) {
                        ++$this->budget->floatSteps;
                        if (null !== $skip) {
                            $skip(\count($lines), $wordWidth);
                        }
                        $lines[] = '';
                        if (null !== $indent) {
                            $lineIndents[] = 0.0;
                        }
                        if (null !== $sourceLines) {
                            $sourceLines[] = '';
                        }
                    }
                    $clean = str_replace("\u{00AD}", '', $word);
                    $room = null === $available ? $width : $available(\count($lines));
                    if (null !== $indent) {
                        $room = max(0.0, $room - $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1]);
                    }
                    if (!LayoutUnits::overflowsLine(null === $tabs ? $this->units->measureText($trim($line.$clean), $font)->width : $this->tabWidth($trim($line.$clean), $font, $tabs, !$lines ? $inlineAdvance : 0.0, $inlineBudget), $room)) {
                        $line .= $clean;
                        if (null !== $sourceLines || '' !== $sourceLine || $clean !== $word) {
                            $sourceLine .= $word;
                        }
                        break;
                    }
                    $parts = explode("\u{00AD}", $word);
                    $allowed = \count($parts) > 1 ? $this->atomicBreaks($word, $font) : null;
                    $prefix = '';
                    $split = $first = null;
                    foreach ($parts as $index => $part) {
                        $prefix .= $part;
                        if ($index >= \count($parts) - 1 || '' === $prefix) {
                            continue;
                        }
                        if (null !== $allowed && !isset($allowed[LineBreaks::graphemeCount($prefix)])) {
                            continue;
                        }
                        $first ??= $index;
                        // Greedy line breaking stops at the first opportunity that exceeds the current line.
                        if (LayoutUnits::overflowsLine($this->units->measureText($line.$prefix.$hyphen, $font)->width, $room)) {
                            break;
                        }
                        $split = $index;
                    }
                    // Like Chrome, a line that no opportunity fits breaks at the first one, the hyphen overflowing it, unless it
                    // can break anywhere or the hyphen ends the text, which the line around it breaks; the spaces after it
                    // hang there
                    if (null === $split && '' === $line && !$anywhere && null !== $first && '' !== implode('', \array_slice($parts, $first + 1))) {
                        $split = $first;
                    }
                    if (null !== $split) {
                        $lines[] = $line.implode('', \array_slice($parts, 0, $split + 1)).$hyphen;
                        if (null !== $indent) {
                            $lineIndents[] = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
                        }
                        $indentFirst = $indentForced = false;
                        if (null !== $sourceLines) {
                            $sourceLines[] = $sourceLine.implode("\u{00AD}", \array_slice($parts, 0, $split + 1))."\u{00AD}";
                        }
                        $line = $sourceLine = '';
                        $word = implode("\u{00AD}", \array_slice($parts, $split + 1));
                        if ('' === trim($word) && !$spaces) {
                            $word = '';
                        }
                    } elseif ('' !== $line) {
                        // Like Chrome, a line that breaks at the spaces after a soft hyphen shows the hyphen, which may overflow it
                        $lines[] = !$spaces && str_ends_with(rtrim($sourceLine), "\u{00AD}") ? rtrim($line).$hyphen : $trim($line);
                        if (null !== $indent) {
                            $lineIndents[] = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
                        }
                        $indentFirst = $indentForced = false;
                        if (null !== $sourceLines) {
                            $sourceLines[] = $trim($sourceLine);
                        }
                        $line = $sourceLine = '';
                        $word = $spaces ? $word : ltrim($word);
                    } elseif ($anywhere && \count($pieces = $this->emergencyPieces($word, $font)) > 1) {
                        $word = array_shift($pieces);
                        array_push($pending, ...array_reverse($pieces));
                    } else {
                        $line = $clean;
                        if (null !== $sourceLines || '' !== $sourceLine || $clean !== $word) {
                            $sourceLine = $word;
                        }
                        break;
                    }
                }
            }
            $lines[] = $line;
            if (null !== $indent) {
                $lineIndents[] = $indent[$indentFirst || $indent[2] && $indentForced ? 0 : 1];
            }
            $indentFirst = $indentForced = false;
            if (null !== $paragraphDirections) {
                for ($index = $firstLine; $index < \count($lines); ++$index) {
                    $paragraphDirections[$index] = [$direction, $index === \count($lines) - 1];
                }
            }
            if (null !== $sourceLines) {
                $sourceLines[] = $sourceLine;
            }
        }

        return $lines;
    }

    /**
     * Reuse one exact whole-paragraph result only inside its text-leaf placement.
     * No provider maps are retained, and the witness is discarded before child placement.
     *
     * @param array{}|array{string, FontStyle, TextMetrics}|null $paragraphMeasurement
     */
    public function paragraphMetrics(string $text, FontStyle $font, ?array &$paragraphMeasurement): TextMetrics
    {
        if (isset($paragraphMeasurement[0]) && $text === $paragraphMeasurement[0] && $font === $paragraphMeasurement[1]) {
            return $paragraphMeasurement[2];
        }
        $metrics = $this->units->measureText($text, $font);
        if (null !== $paragraphMeasurement) {
            $paragraphMeasurement = [];
            if (\strlen($text) <= 65536 && null === $metrics->caretPositions && null === $metrics->atomicClusterBoundaries) {
                $paragraphMeasurement = [$text, $font, $metrics];
            }
        }

        return $metrics;
    }

    /** @return array<int, true>|null */
    public function atomicBreaks(string $text, FontStyle $font, ?array &$paragraphMeasurement = null): ?array
    {
        $boundaries = $this->paragraphMetrics(str_replace("\u{00AD}", '', $text), $font, $paragraphMeasurement)->atomicClusterBoundaries;

        return null === $boundaries ? null : array_fill_keys($boundaries, true);
    }

    /** Existing CSS opportunities may be restricted by atomic measurement clusters, never extended. */
    public function breakTokens(string $text, FontStyle $font, string $wordBreak, ?array &$paragraphMeasurement = null, string $lineBreak = 'auto'): array
    {
        $tokens = LineBreaks::tokens($text, $wordBreak, $lineBreak);
        if (\count($tokens) < 2 || null === $allowed = $this->atomicBreaks($text, $font, $paragraphMeasurement)) {
            return $tokens;
        }

        return LineBreaks::atomicTokens($tokens, $allowed);
    }

    public function emergencyPieces(string $text, FontStyle $font): array
    {
        return LineBreaks::atomicTokens(LineBreaks::graphemes($text), $this->atomicBreaks($text, $font));
    }

    public function hyphenate(string $text, Box $box, array $style): string
    {
        if ('none' === ($style['hyphens'] ?? 'manual')) {
            return str_replace("\u{00AD}", '', $text);
        }
        $hyphenator = null;
        if (null !== $this->hyphenator && 'auto' === ($style['hyphens'] ?? 'manual')) {
            for ($node = $box->node; null !== $node; $node = $node->parentNode) {
                if ($node instanceof \Dom\Element && $node->hasAttribute('lang')) {
                    $language = strtolower(trim($node->getAttribute('lang')));
                    if ('' !== $language && \strlen($language) <= 256) {
                        if (!isset($this->hyphenators[$language]) && \count($this->hyphenators) >= 64) {
                            $this->hyphenators = [];
                        }
                        $hyphenator = $this->hyphenators[$language] ??= new LanguageHyphenator($this->hyphenator, $language);
                    }
                    break;
                }
            }
        }

        return Hyphenation::prepare($text, null === $hyphenator ? null : $hyphenator->hyphenate(...), true, Hyphenation::limits($style['hyphenate-limit-chars'] ?? 'auto'));
    }

    /** @return array{float, float} */
    public function tabSize(array $style, FontStyle $font): array
    {
        $space = $this->units->measureText(' ', $font)->width;
        $value = $style['tab-size'] ?? '8';
        $number = Length::number($value);
        $size = null !== $number ? max(0.0, $number) * $space : max(0.0, $this->units->length($value, $font->size, $font, 'tab-size', false, false) ?? 8 * $space);
        $size = $this->layoutMetrics?->constrainLength($size, 'tab-size', false, $font) ?? $size;

        return [$size, $space / 2];
    }

    /** @param array{float, float} $tabs */
    public function tabWidth(string $text, FontStyle $font, array $tabs, float $initial, int $budget): float
    {
        $advance = $initial;
        foreach ($this->tabParts($text, $budget) as $part) {
            $advance += "\t" === $part ? self::tabAdvance($advance, $tabs) : $this->units->measureText($part, $font)->width;
        }

        return $advance - $initial;
    }

    /** @return list<string> */
    public function tabParts(string $text, int &$budget, bool $consume = false): array
    {
        $count = substr_count($text, "\t") + preg_match_all('/[^\t]+/', $text);
        if ($count > min($budget, LayoutBudget::RUN)) {
            throw new LengthException('Tab layout exceeds the inline fragment limit.');
        }
        if ($consume) {
            $budget -= $count;
        }

        return preg_split('/(\t)/', $text, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function paragraphs(string $text, string $whiteSpace): array
    {
        if (\in_array($whiteSpace, ['pre', 'pre-wrap', 'pre-line', 'break-spaces'], true)) {
            $paragraphs = preg_split('/\r\n|\r|\n/', $text) ?: [''];
            if ('pre-line' === $whiteSpace) {
                $last = \count($paragraphs) - 1;
                foreach ($paragraphs as $index => &$paragraph) {
                    $paragraph = (string) preg_replace('/[\t\f ]+/', ' ', $paragraph);
                    if ($index > 0) {
                        $paragraph = ltrim($paragraph, ' ');
                    }
                    if ($index < $last) {
                        $paragraph = rtrim($paragraph, ' ');
                    }
                }
                unset($paragraph);
            }

            return $paragraphs;
        }

        return [(string) preg_replace('/[\t\r\n\f ]+/', ' ', $text)];
    }

    public static function hyphenCharacter(array $style): string
    {
        $value = $style['hyphenate-character'] ?? 'auto';

        return Hyphenation::character($value) ?? '-';
    }

    /** @param array{float, float} $tabs */
    public static function tabAdvance(float $advance, array $tabs): float
    {
        if ($tabs[0] <= 0) {
            return 0.0;
        }
        $quotient = $advance / $tabs[0];
        if (is_finite($quotient)) {
            $next = (floor($quotient) + 1) * $tabs[0];
            if (is_finite($next)) {
                if ($next - $advance < $tabs[1]) {
                    $next += $tabs[0];
                }
                if (is_finite($next)) {
                    return max(0.0, $next - $advance);
                }
            }
        }
        $remainder = fmod($advance, $tabs[0]);
        if ($remainder < 0) {
            $remainder += $tabs[0];
        }
        $distance = $tabs[0] - $remainder;
        if ($distance < $tabs[1]) {
            $distance += $tabs[0];
        }

        return $distance;
    }

    public static function paragraphFont(FontStyle $font, string $direction): FontStyle
    {
        return $direction === $font->direction ? $font : new FontStyle($font->family, $font->size, $font->lineHeight, $font->weight, $direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
    }

    public static function preparedWhitespace(string $text, array $style): string
    {
        return match ($style['white-space-collapse'] ?? null) {
            'preserve-breaks' => (string) preg_replace('/[ \t\f]+/', ' ', $text),
            'preserve-spaces' => (string) preg_replace('/\r\n|[\t\r\n]/', ' ', $text),
            default => $text,
        };
    }
}
