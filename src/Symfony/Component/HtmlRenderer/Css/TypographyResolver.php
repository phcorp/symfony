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

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;

/**
 * @internal
 */
final class TypographyResolver
{
    public function __construct(
        private readonly FontStyle $defaultFont,
        private readonly TextMeasurerInterface $textMeasurer,
        private readonly ?LayoutMetricsInterface $layoutMetrics,
    ) {
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public function fontSizeValues(array $values, float $parentSize): array
    {
        if (isset($values['font-size']) && null !== $size = $this->fontSizeKeyword($values['font-size'], $parentSize)) {
            $values['font-size'] = \sprintf('%.17H', $size).'px';
        }

        return $values;
    }

    public function normalizeTypography(array $values, array $inherited, ?array $root, ?string $declaredLine, ?string $parentMultiplier, float $width, float $height, ?array &$lastNormalQuery): array
    {
        if (isset($values['reading-flow'])) {
            $values['reading-flow'] = strtolower($values['reading-flow']);
        }
        if (isset($values['order'])) {
            $values['order'] = DeclarationExpander::resolvedValue('order', 'order', $values['order']) ?? '0';
        }
        if (isset($values['reading-order'])) {
            $values['reading-order'] = DeclarationExpander::resolvedValue('reading-order', 'reading-order', $values['reading-order']) ?? '0';
        }
        $multiplier = null;
        $values['display'] = str_contains($values['display'] ?? '', 'list-item') ? $values['display'] : CssParser::display($values['display'] ?? 'inline');
        $parentSize = (float) ($inherited['font-size'] ?? $this->defaultFont->size);
        $rootSize = (float) ($root['font-size'] ?? $this->defaultFont->size);
        $fontSize = $this->fontSize($values['font-size'] ?? $this->defaultFont->size.'px', $parentSize, $rootSize, $width, $height) ?? $parentSize;
        $values['font-size'] = $fontSize.'px';
        $values['font-family'] ??= $this->defaultFont->family;
        $values['font-style'] = DeclarationExpander::fontStyle($values['font-style'] ?? $this->defaultFont->style) ?? $this->defaultFont->style;
        foreach (['font-variant-caps' => $this->defaultFont->variantCaps, 'font-variant-numeric' => $this->defaultFont->variantNumeric, 'font-variant-position' => $this->defaultFont->variantPosition] as $property => $default) {
            if ('normal' !== $default) {
                $values[$property] ??= $default;
            }
        }
        $values['font-weight'] = self::computedFontWeight($values['font-weight'] ?? (string) $this->defaultFont->weight, (float) ($inherited['font-weight'] ?? $this->defaultFont->weight));
        $normalLineHeight = $this->defaultFont->size > 0 ? $this->defaultFont->lineHeight / $this->defaultFont->size : 1.2;
        $line = $values['line-height'] ?? 'normal';
        $inheritsLine = \in_array($declaredLine, ['inherit', 'unset'], true) || null === $declaredLine && $line === ($inherited['line-height'] ?? 'normal');
        if ($inheritsLine && null !== $parentMultiplier) {
            $line = $parentMultiplier;
        }
        $preferredNormal = false;
        if ('normal' === $line || is_numeric($line)) {
            $multiplier = $line;
            $values['line-height'] = ('normal' === $line ? $this->normalLineHeight($values, $fontSize * $normalLineHeight, $preferredNormal, $lastNormalQuery) : $fontSize * max(0, (float) $line)).'px';
        } else {
            $values['line-height'] = (self::fontLength($line, $fontSize, $rootSize, $width, $height) ?? $fontSize * $normalLineHeight).'px';
        }
        $values = $this->textSpacing($values, $inherited, $root ?? $values, $width, $height);
        $values = $this->decorationThickness($values, $root ?? [], $width, $height);

        return [$values, $fontSize, $rootSize, $normalLineHeight, $line, $multiplier, $preferredNormal];
    }

    public function normalizePseudoTypography(array $pseudo, array $values, ?array $root, ?string $declaredPseudoLine, ?string $parentMultiplier, float $fontSize, float $rootSize, float $normalLineHeight, float $width, float $height, ?array &$lastNormalQuery): array
    {
        if (isset($pseudo['font-style'])) {
            $pseudo['font-style'] = DeclarationExpander::fontStyle($pseudo['font-style']) ?? $values['font-style'];
        }
        $pseudoFontSize = $this->fontSize($pseudo['font-size'] ?? $values['font-size'], $fontSize, $rootSize, $width, $height) ?? $fontSize;
        $pseudo['font-size'] = $pseudoFontSize.'px';
        $pseudo['font-weight'] = self::computedFontWeight($pseudo['font-weight'] ?? $values['font-weight'], (float) $values['font-weight']);

        $pseudoLine = $pseudo['line-height'] ?? 'normal';

        if ((null === $declaredPseudoLine || \in_array($declaredPseudoLine, ['inherit', 'unset'], true)) && null !== $parentMultiplier) {
            $pseudoLine = $parentMultiplier;
        }
        $preferredPseudoNormal = false;
        $pseudo['line-height'] = ('normal' === $pseudoLine ? $this->normalLineHeight($pseudo, $pseudoFontSize * $normalLineHeight, $preferredPseudoNormal, $lastNormalQuery) : (is_numeric($pseudoLine) ? $pseudoFontSize * max(0, (float) $pseudoLine) : (self::fontLength($pseudoLine, $pseudoFontSize, $rootSize, $width, $height) ?? $pseudoFontSize * $normalLineHeight))).'px';
        $pseudo = $this->textSpacing($pseudo, $values, $root ?? $values, $width, $height);
        $pseudo = $this->decorationThickness($pseudo, $root ?? [], $width, $height);
        $pseudo['display'] = CssParser::display($pseudo['display'] ?? 'inline');

        return [$pseudo, $pseudoFontSize, $pseudoLine, $preferredPseudoNormal];
    }

    public function queryFont(array $style): FontStyle
    {
        return new FontStyle($style['font-family'] ?? $this->defaultFont->family, (float) ($style['font-size'] ?? $this->defaultFont->size), (float) ($style['line-height'] ?? $this->defaultFont->lineHeight), (float) ($style['font-weight'] ?? $this->defaultFont->weight), $style['direction'] ?? $this->defaultFont->direction, $style['font-style'] ?? $this->defaultFont->style, 0.0, 0.0, $style['font-variant-caps'] ?? $this->defaultFont->variantCaps, $style['font-variant-numeric'] ?? $this->defaultFont->variantNumeric, $style['font-variant-position'] ?? $this->defaultFont->variantPosition);
    }

    public function mediaLength(string $value, float $width, float $height, ?FontStyle $font = null, ?FontStyle $rootFont = null, ?bool $vertical = null, ?float $reference = null, bool $computedSpacing = false, bool $quantize = true): ?float
    {
        $font ??= $this->queryFont([]);
        $rootFont ??= $this->queryFont([]);
        $math = Length::isMath($value);
        $domain = 1.0;
        if ($math && null !== $vertical && !$computedSpacing && null !== $this->layoutMetrics) {
            $unit = $this->layoutMetrics->resolveUnit(1.0, '', $vertical, 1.0);
            if (is_finite($unit) && $unit > 0.0) {
                $domain = $unit;
            }
        }
        $length = Length::evaluate($value, function (string $token) use ($width, $height, $font, $rootFont, $vertical, $reference, $computedSpacing, $math, $domain): ?float {
            if (!preg_match('/^([+\-]?(?:\d+\.?\d*|\.\d+)(?:e[+\-]?\d+)?)(%|px|em|rem|r?ch|r?ex|r?lh|pt|pc|in|cm|mm|q|[sld]?v(?:w|h|i|b|min|max))?$/i', $token, $m)) {
                return null;
            }
            $unit = strtolower($m[2] ?? '');
            if ($math && '' === $unit) {
                return (float) $m[1];
            }
            if ('%' === $unit && null === $reference) {
                return null;
            }
            $metricsFont = str_starts_with($unit, 'r') ? $rootFont : $font;
            $advance = \in_array($unit, ['ch', 'rch'], true) ? $this->textMeasurer->measure('0', $metricsFont)->width : 0;
            // Font measurements may use device coordinates; inherited computed spacing uses CSS pixels.
            if ($computedSpacing && \in_array($unit, ['ch', 'rch'], true)) {
                $advance = $this->layoutMetrics?->constrainLength($advance, 'computed-font-advance', false, $metricsFont) ?? $advance;
            }

            $number = (float) $m[1];
            $resolved = Length::absolute($number, $unit) ?? Length::relative($number, $unit, $font->size, $rootFont->size, $width, $height) ?? $number * match (true) {
                '%' === $unit => $reference / 100,
                \in_array($unit, ['ch', 'rch'], true) => $advance,
                \in_array($unit, ['lh', 'rlh'], true) => $metricsFont->lineHeight,
                default => 1,
            };

            $converted = null === $vertical ? $resolved : ($this->layoutMetrics?->resolveUnit($number, $unit, $vertical, $resolved) ?? $resolved);

            return 1.0 === $domain ? $converted : $converted / $domain;
        });
        if (null !== $length && 1.0 !== $domain) {
            $length *= $domain;
        }
        if ($quantize && null !== $length && null !== $vertical) {
            $length = $this->layoutMetrics?->constrainLength($length, 'view-timeline-inset', $vertical, $font) ?? $length;
        }

        return null !== $length && is_finite($length) ? $length : null;
    }

    public static function computedFontWeight(string $weight, float $parent): string
    {
        $weight = strtolower(trim($weight));
        if (\in_array($weight, ['inherit', 'unset'], true)) {
            return (string) $parent;
        }

        return (string) (\in_array($weight, ['bolder', 'lighter'], true) ? DeclarationExpander::relativeFontWeight($weight, $parent) : DeclarationExpander::fontWeight($weight));
    }

    private function fontSize(string $value, float $parentSize, float $rootSize, float $width, float $height): ?float
    {
        return $this->fontSizeKeyword($value, $parentSize) ?? self::fontLength($value, $parentSize, $rootSize, $width, $height);
    }

    private function fontSizeKeyword(string $value, float $parentSize): ?float
    {
        $keyword = strtolower(trim($value));
        if ('smaller' === $keyword || 'larger' === $keyword) {
            return 'smaller' === $keyword ? $parentSize / 1.2 : $parentSize * 1.2;
        }
        $index = array_search($keyword, ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large'], true);
        if (false === $index) {
            return null;
        }
        $medium = $this->defaultFont->size;
        $sizes = [
            9 => [9, 9, 9, 9, 11, 14, 18, 27],
            10 => [9, 9, 9, 10, 12, 15, 20, 30],
            11 => [9, 9, 10, 11, 13, 17, 22, 33],
            12 => [9, 9, 10, 12, 14, 18, 24, 36],
            13 => [9, 10, 12, 13, 16, 20, 26, 39],
            14 => [9, 10, 12, 14, 17, 21, 28, 42],
            15 => [9, 10, 13, 15, 18, 23, 30, 45],
            16 => [9, 10, 13, 16, 18, 24, 32, 48],
        ];
        if ($medium >= 9 && $medium <= 16 && floor($medium) === $medium) {
            return (float) $sizes[(int) $medium][$index];
        }

        return $medium * [.6, .75, .89, 1, 1.2, 1.5, 2, 3][$index];
    }

    private function textSpacing(array $style, array $inherited, array $root, float $width, float $height): array
    {
        if (!isset($style['letter-spacing']) && !isset($style['word-spacing']) && 0.0 === $this->defaultFont->letterSpacing && 0.0 === $this->defaultFont->wordSpacing) {
            return $style;
        }
        foreach (['letter-spacing' => $this->defaultFont->letterSpacing, 'word-spacing' => $this->defaultFont->wordSpacing] as $property => $default) {
            if (!isset($style[$property]) && 0.0 === $default) {
                continue;
            }
            $value = strtolower(trim($style[$property] ?? $default.'px'));
            if ('normal' === $value || is_numeric($value)) {
                $style[$property] = $value;
                continue;
            }
            $length = $this->mediaLength($value, $width, $height, $this->queryFont($style), $this->queryFont($root), null, null, true);
            $style[$property] = null !== $length ? $length.'px' : ($inherited[$property] ?? 'normal');
        }

        return $style;
    }

    private function normalLineHeight(array $style, float $fallback, bool &$preferred, ?array &$lastQuery): float
    {
        $font = $this->queryFont($style);
        $key = null;
        if (\strlen($font->family) <= 256 && \strlen($font->style) <= 256 && \strlen($font->direction) <= 256 && \strlen($font->variantCaps) <= 256 && \strlen($font->variantNumeric) <= 256 && \strlen($font->variantPosition) <= 256) {
            $key = [$font->family, pack('dddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing), $font->weight, $font->direction, $font->style, $font->variantCaps, $font->variantNumeric, $font->variantPosition];
        }
        if (null !== $key && null !== $lastQuery && $lastQuery[0] === $key) {
            $height = $lastQuery[1];
        } else {
            $height = $this->textMeasurer->measure('', $font)->normalLineHeight;
            // Only the last raw per-font metric survives within this computation.
            $lastQuery = null === $key ? null : [$key, $height];
        }
        $preferred = null !== $height;

        return null === $height ? $fallback : ($this->layoutMetrics?->constrainLength($height, 'computed-normal-line-height', true, $font) ?? $height);
    }

    private function decorationThickness(array $values, array $root, float $width, float $height): array
    {
        $value = $values['text-decoration-thickness'] ?? 'auto';
        if (!\in_array($value, ['auto', 'from-font'], true)) {
            $font = $this->queryFont($values);
            $length = preg_match('/^(\d*\.?\d+)%$/D', $value, $match) ? (float) $match[1] * $font->size / 100 : $this->mediaLength($value, $width, $height, $font, $this->queryFont($root));
            if (null !== $length && is_finite($length) && $length >= 0) {
                $values['text-decoration-thickness'] = $length.'px';
            }
        }

        return $values;
    }

    private static function fontLength(string $value, float $fontSize, float $rootSize, float $width, float $height): ?float
    {
        $resolved = Length::evaluate($value, static fn (string $token): ?float => self::fontPrimitive($token, $fontSize, $rootSize, $width, $height));

        if (null !== $resolved && (is_nan($resolved) || -\INF === $resolved)) {
            return 0.0;
        }

        return null !== $resolved && is_finite($resolved) && $resolved >= 0 ? $resolved : null;
    }

    private static function fontPrimitive(string $value, float $fontSize, float $rootSize, float $width, float $height): ?float
    {
        if (!preg_match('/^([+\-]?(?:\d+\.?\d*|\.\d+)(?:e[+\-]?\d+)?)(px|em|rem|r?ex|%|pt|pc|in|cm|mm|q|[sld]?v(?:w|h|min|max))?$/i', trim($value), $m)) {
            return null;
        }
        $unit = strtolower($m[2] ?? 'px');
        $number = (float) $m[1];
        $size = Length::absolute($number, $unit) ?? Length::relative($number, $unit, $fontSize, $rootSize, $width, $height) ?? $number * ('%' === $unit ? $fontSize / 100 : 1);

        return is_finite($size) && $size >= 0 ? $size : null;
    }
}
