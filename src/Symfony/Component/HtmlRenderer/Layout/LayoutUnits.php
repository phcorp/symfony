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

use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/**
 * @internal
 */
final class LayoutUnits
{
    private const FONT_KEYS = ['font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'font-variant-caps' => true, 'font-variant-numeric' => true, 'font-variant-position' => true, 'line-height' => true, 'letter-spacing' => true, 'word-spacing' => true, 'direction' => true];

    public const GEOMETRY_INPUTS = [
        'margin' => ['margin' => true, 'margin-top' => true, 'margin-right' => true, 'margin-bottom' => true, 'margin-left' => true],
        'padding' => ['padding' => true, 'padding-top' => true, 'padding-right' => true, 'padding-bottom' => true, 'padding-left' => true],
        'scroll-margin' => ['scroll-margin' => true, 'scroll-margin-top' => true, 'scroll-margin-right' => true, 'scroll-margin-bottom' => true, 'scroll-margin-left' => true],
        'scroll-padding' => ['scroll-padding' => true, 'scroll-padding-top' => true, 'scroll-padding-right' => true, 'scroll-padding-bottom' => true, 'scroll-padding-left' => true],
        'borders' => ['border-width' => true, 'border-style' => true, 'border-top-width' => true, 'border-top-style' => true, 'border-right-width' => true, 'border-right-style' => true, 'border-bottom-width' => true, 'border-bottom-style' => true, 'border-left-width' => true, 'border-left-style' => true, '-renderer-inline-decoration' => true],
    ];

    public private(set) FontStyle $rootFont;
    public private(set) float $viewportWidth = 0.0;
    public private(set) float $viewportHeight = 0.0;
    private array $lengthCache = [];
    /** @var array<string, array{float, float, float, float}>|null */
    private ?array $geometryCache = [];
    private int $geometryCacheBytes = 0;
    private int $geometryCacheMisses = 0;
    /** @var array<string, FontStyle> */
    private array $fonts = [];
    /** @var array<string, array<string, string>> Used styles by their content, so that equal styles share one array */
    private array $styles = [];
    /** @var list<array{array, array, FontStyle}> The last inputs, most recent first */
    private array $lastFonts = [];
    /** @var \WeakMap<FontStyle, int|string> */
    private \WeakMap $fontKeys;
    /** @var array<string, int> */
    private array $fontKeyIds = [];
    private array $textMeasurements = [];

    public function __construct(private readonly TextMeasurerInterface $textMeasurer, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly array $colors, private readonly ?\Closure $colorLookup, private readonly bool $allowUnitlessLengths)
    {
        $this->fontKeys = new \WeakMap();
    }

    public function __clone()
    {
        $this->fontKeys = clone $this->fontKeys;
    }

    /**
     * @param array<string, string> $rootStyle
     */
    public function startLayout(float $viewportWidth, float $viewportHeight, array $rootStyle): void
    {
        $this->resetCaches();
        $this->textMeasurements = [];
        $this->viewportWidth = $viewportWidth;
        $this->viewportHeight = $viewportHeight;
        $this->rootFont = new FontStyle();
        $this->rootFont = $this->font($rootStyle, []);
    }

    public function resetCaches(): void
    {
        $this->lengthCache = [];
        $this->geometryCache = [];
        $this->geometryCacheBytes = 0;
        $this->geometryCacheMisses = 0;
        $this->fonts = [];
        $this->styles = [];
        $this->lastFonts = [];
        $this->fontKeys = new \WeakMap();
        $this->fontKeyIds = [];
    }

    /**
     * The same style array as an earlier equal one: fragments then share their styles instead of holding a copy each, and
     * comparing them stops at their identity.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    public function shared(array $style): array
    {
        $key = serialize($style);
        if (isset($this->styles[$key])) {
            return $this->styles[$key];
        }
        if (\strlen($key) <= 8192) {
            if (\count($this->styles) >= 1024) {
                $this->styles = [];
            }
            $this->styles[$key] = $style;
        }

        return $style;
    }

    public function font(array $style, array $inherited): FontStyle
    {
        // Siblings share their computed style arrays, so recent inputs usually come again, alternating between text and the elements around it
        foreach ($this->lastFonts as $last) {
            if ($style === $last[0] && $inherited === $last[1]) {
                return $last[2];
            }
        }
        // Inputs listed in another order only miss the cache
        $own = array_intersect_key($style, self::FONT_KEYS);
        $parent = array_intersect_key($inherited, self::FONT_KEYS);
        $key = [$own, $parent];
        foreach ($key as $values) {
            foreach ($values as $value) {
                if (!\is_scalar($value) && null !== $value || \is_string($value) && \strlen($value) > 256) {
                    $key = null;
                    break 2;
                }
            }
        }
        $key = null === $key ? null : serialize($key);
        if (null !== $key && isset($this->fonts[$key])) {
            $this->rememberFont($style, $inherited, $this->fonts[$key]);

            return $this->fonts[$key];
        }
        $family = $style['font-family'] ?? $inherited['font-family'] ?? 'sans-serif';
        $weight = (float) ($style['font-weight'] ?? $inherited['font-weight'] ?? 400);
        $direction = $style['direction'] ?? $inherited['direction'] ?? 'ltr';
        $fontStyle = strtolower(trim($style['font-style'] ?? $inherited['font-style'] ?? 'normal'));
        $fontStyle = \in_array($fontStyle, ['normal', 'italic', 'oblique'], true) ? $fontStyle : 'normal';
        $variantCaps = $style['font-variant-caps'] ?? $inherited['font-variant-caps'] ?? 'normal';
        $variantNumeric = $style['font-variant-numeric'] ?? $inherited['font-variant-numeric'] ?? 'normal';
        $variantPosition = $style['font-variant-position'] ?? $inherited['font-variant-position'] ?? 'normal';
        $parentSize = (float) ($inherited['font-size'] ?? 16);
        $parentFont = new FontStyle($inherited['font-family'] ?? $family, $parentSize, (float) ($inherited['line-height'] ?? $parentSize * 1.2), (float) ($inherited['font-weight'] ?? $weight), $inherited['direction'] ?? $direction, $inherited['font-style'] ?? $fontStyle, 0.0, 0.0, $inherited['font-variant-caps'] ?? 'normal', $inherited['font-variant-numeric'] ?? 'normal', $inherited['font-variant-position'] ?? 'normal');
        $size = $this->length($style['font-size'] ?? $parentSize.'px', $parentSize, $parentFont, 'font-size') ?? $parentSize;
        $metricsFont = new FontStyle($family, max(0.0, $size), max(0.0, $size * 1.2), $weight, $direction, $fontStyle, 0.0, 0.0, $variantCaps, $variantNumeric, $variantPosition);
        $line = $style['line-height'] ?? 'normal';
        $lineHeight = 'normal' === $line ? ($this->measureText('', $metricsFont)->normalLineHeight ?? $size * 1.2) : (is_numeric($line) && !isset($inherited['line-height']) ? (float) $line * $size : ($this->length($line, $size, $metricsFont, 'line-height', true) ?? $size * 1.2));

        $letterSpacing = $this->length($style['letter-spacing'] ?? $inherited['letter-spacing'] ?? 'normal', 0.0, $metricsFont, 'letter-spacing') ?? 0.0;
        $wordSpacing = $this->length($style['word-spacing'] ?? $inherited['word-spacing'] ?? 'normal', 0.0, $metricsFont, 'word-spacing') ?? 0.0;
        $font = new FontStyle($family, max(0.0, $size), max(0.0, $lineHeight), $weight, $direction, $fontStyle, $letterSpacing, $wordSpacing, $variantCaps, $variantNumeric, $variantPosition);
        $lineHeight = $this->layoutMetrics?->constrainLength($font->lineHeight, 'line-height', true, $font) ?? $font->lineHeight;

        $font = $lineHeight === $font->lineHeight ? $font : new FontStyle($font->family, $font->size, max(0.0, $lineHeight), $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
        if (null !== $key && \strlen($key) <= 4096 && \count($this->fonts) < 64) {
            $this->fonts[$key] = $font;
            $this->rememberFont($style, $inherited, $font);
        }

        return $font;
    }

    private function rememberFont(array $style, array $inherited, FontStyle $font): void
    {
        array_unshift($this->lastFonts, [$style, $inherited, $font]);
        if (\count($this->lastFonts) > 16) {
            array_pop($this->lastFonts);
        }
    }

    public function length(string|int|float $value, float $base, FontStyle $font, string $property = 'length', bool $vertical = false, bool $constrain = true): ?float
    {
        if (\in_array($value, ['auto', 'none', 'normal'], true)) {
            return null;
        }
        $key = null;
        if (\strlen((string) $value) <= 128 && null !== $fontKey = $this->fontKey($font)) {
            $key = serialize([(string) $value, pack('d', $base), $fontKey, $property, $vertical, $constrain]);
            if (\array_key_exists($key, $this->lengthCache)) {
                return $this->lengthCache[$key];
            }
            if (\count($this->lengthCache) >= 4096) {
                $key = null;
            }
        }
        $math = Length::isMath((string) $value);
        $logicalMath = $math && $this->allowUnitlessLengths && null !== $this->layoutMetrics && !\in_array($property, ['font-size', 'line-height'], true);
        $primitives = [];
        $resolved = Length::evaluate((string) $value, function (string $primitive) use ($base, $font, $vertical, $math, $property, $logicalMath, &$primitives): ?float {
            if (!preg_match('/^(-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(px|pt|pc|in|cm|mm|q|%|em|rem|r?ch|r?ex|r?lh|[sld]?v(?:w|h|min|max))?$/i', trim($primitive), $matches)) {
                return null;
            }
            $number = (float) $matches[1];

            $unit = strtolower($matches[2] ?? '');
            if ($math && '' === $unit) {
                if ($logicalMath) {
                    $primitives[] = [$number, true];
                }

                return $number;
            }
            $metricsFont = str_starts_with($unit, 'r') ? $this->rootFont : $font;
            $primitiveValue = Length::absolute($number, $unit) ?? Length::relative($number, $unit, $font->size, $metricsFont->size, $this->viewportWidth, $this->viewportHeight) ?? $number * match ($unit) {
                '%' => $base / 100,
                'ch', 'rch' => $this->measureText('0', new FontStyle($metricsFont->family, $metricsFont->size, $metricsFont->lineHeight, $metricsFont->weight, $metricsFont->direction, $metricsFont->style, 0.0, 0.0, $metricsFont->variantCaps, $metricsFont->variantNumeric, $metricsFont->variantPosition))->width,
                'lh', 'rlh' => $metricsFont->lineHeight,
                default => 1.0,
            };

            $primitiveValue = \in_array($property, ['font-size', 'line-height'], true) ? $primitiveValue : ($this->layoutMetrics?->resolveUnit($number, $unit, $vertical, $primitiveValue) ?? $primitiveValue);
            if ($logicalMath) {
                $primitives[] = [$primitiveValue, false];
            }

            return $primitiveValue;
        });

        if ($logicalMath && null !== $resolved) {
            $index = 0;
            $typed = Length::evaluate((string) $value, static function (string $primitive) use (&$index, $primitives): ?float {
                return $primitives[$index++][0] ?? null;
            }, null, 'length');
            if (null === $typed) {
                $domain = $this->layoutMetrics->resolveUnit(1.0, '', $vertical, 1.0);
                if (is_finite($domain) && $domain > 0.0 && 1.0 !== $domain) {
                    $index = 0;
                    $logical = Length::evaluate((string) $value, static function (string $primitive) use (&$index, $primitives, $domain): ?float {
                        if (!isset($primitives[$index])) {
                            return null;
                        }
                        [$number, $scalar] = $primitives[$index++];

                        return $scalar ? $number : $number / $domain;
                    });
                    if (null !== $logical) {
                        $resolved = $logical * $domain;
                    }
                }
            }
        }

        if (null === $resolved) {
            if (null !== $key) {
                $this->lengthCache[$key] = null;
            }

            return null;
        }
        $negativeInfinity = -\INF === $resolved;
        if (is_nan($resolved)) {
            $resolved = 0.0;
        }
        if ($constrain && 'font-size' !== $property) {
            $resolved = $this->layoutMetrics?->constrainLength($resolved, str_contains((string) $value, '%') && \in_array($property, ['top', 'right', 'bottom', 'left'], true) ? 'percentage-inset' : $property, $vertical) ?? $resolved;
        }

        if ($negativeInfinity && -\INF === $resolved && \in_array($property, ['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'], true)) {
            $resolved = 0.0;
        }
        $resolved = is_finite($resolved) ? $resolved : null;
        if (null !== $key) {
            $this->lengthCache[$key] = $resolved;
        }

        return $resolved;
    }

    public function measureText(string $text, FontStyle $font): TextMetrics
    {
        $key = null;
        if (\strlen($text) <= 256 && null !== $fontKey = $this->fontKey($font)) {
            // Binary floats keep distinct metrics distinct regardless of serialize_precision.
            $key = serialize([$text, $fontKey]);
            if (isset($this->textMeasurements[$key])) {
                return $this->textMeasurements[$key];
            }
        }
        $metrics = $this->textMeasurer->measure($text, $font);
        if (null !== $boundaries = $metrics->atomicClusterBoundaries) {
            $count = LineBreaks::graphemeCount($text);
            if ($boundaries[\count($boundaries) - 1] !== $count) {
                throw new InvalidArgumentException('Atomic cluster boundaries must end at the measured logical grapheme count.');
            }
        }
        if (null !== $key && \count($this->textMeasurements) < 1024) {
            $this->textMeasurements[$key] = $metrics;
        }

        return $metrics;
    }

    public function fontKey(FontStyle $font): int|string|null
    {
        if (isset($this->fontKeys[$font])) {
            return $this->fontKeys[$font];
        }
        if (\strlen($font->family) > 256 || \strlen($font->style) > 256 || !\in_array($font->style, ['normal', 'italic', 'oblique'], true) || !\in_array($font->direction, ['ltr', 'rtl', 'auto'], true)) {
            return null;
        }
        if ('normal' === $font->variantCaps && 'normal' === $font->variantNumeric && 'normal' === $font->variantPosition) {
            // The shorter tuple encodes all three normal defaults without repeating them in every length key.
            $key = serialize([$font->family, pack('ddddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing, (float) $font->weight), $font->direction, $font->style]);
        } else {
            if (\strlen($font->variantCaps) > 256 || \strlen($font->variantNumeric) > 256 || \strlen($font->variantPosition) > 256) {
                return null;
            }
            $key = serialize([$font->family, pack('ddddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing, (float) $font->weight), $font->direction, $font->style, $font->variantCaps, $font->variantNumeric, $font->variantPosition]);
        }
        if (isset($this->fontKeyIds[$key])) {
            $key = $this->fontKeyIds[$key];
        } elseif (\count($this->fontKeyIds) < 64) {
            $key = $this->fontKeyIds[$key] = \count($this->fontKeyIds);
        }
        if (\count($this->fontKeys) < 64) {
            $this->fontKeys[$font] = $key;
        }

        return $key;
    }

    /** @return array{float, float, float, float} */
    public function borders(array $style, float $base, FontStyle $font): array
    {
        $key = null;
        if (null !== $this->geometryCache) {
            $key = $this->geometryCacheKey($style, self::GEOMETRY_INPUTS['borders'], 'borders', $base, $font);
            if (null !== $key && isset($this->geometryCache[$key])) {
                return $this->geometryCache[$key];
            }
        }

        $values = ValueTokenizer::split($style['border-width'] ?? '0');
        $values = self::sides($values);
        foreach (['top', 'right', 'bottom', 'left'] as $index => $edge) {
            $value = $style['border-'.$edge.'-width'] ?? $values[$index];
            if (!isset($style['border-width']) && !isset($style['border-'.$edge.'-width']) && (isset($style['border-style']) || isset($style['border-'.$edge.'-style']))) {
                $value = 'medium';
            }
            $value = Length::LINE_WIDTHS[$value] ?? $value;
            $borderStyle = $style['border-'.$edge.'-style'] ?? $style['border-style'] ?? 'solid';
            $purpose = ('1' === ($style['-renderer-inline-decoration'] ?? null) ? 'inline-border-' : 'border-').$edge.'-width';
            $values[$index] = \in_array($borderStyle, ['none', 'hidden'], true) ? 0.0 : max(0.0, $this->length($value, $base, $font, $purpose, \in_array($edge, ['top', 'bottom'], true)) ?? 0.0);
        }

        if (null !== $key) {
            $this->rememberGeometry($key, $values);
        }

        return $values;
    }

    /** @return array{float, float, float, float} */
    public function edges(array $style, string $property, float $base, FontStyle $font): array
    {
        $key = null;
        if (null !== $this->geometryCache && isset(self::GEOMETRY_INPUTS[$property])) {
            $key = $this->geometryCacheKey($style, self::GEOMETRY_INPUTS[$property], 'edges:'.$property, $base, $font);
            if (null !== $key && isset($this->geometryCache[$key])) {
                return $this->geometryCache[$key];
            }
        }

        $values = preg_split('/\s+/', trim($style[$property] ?? '0')) ?: ['0'];
        $values = self::sides($values);
        foreach (['top', 'right', 'bottom', 'left'] as $i => $edge) {
            $values[$i] = $this->length($style[$property.'-'.$edge] ?? $values[$i], $base, $font, $property.'-'.$edge, \in_array($edge, ['top', 'bottom'], true)) ?? 0.0;
            if ('padding' === $property) {
                $values[$i] = max(0.0, $values[$i]);
            }
        }

        if (null !== $key) {
            $this->rememberGeometry($key, $values);
        }

        return $values;
    }

    public function textHitTop(float $top, FontStyle $font): float
    {
        if (null === $this->layoutMetrics) {
            return $top;
        }
        $fontKey = $this->fontKey($font);
        $key = null === $fontKey ? null : serialize(['text-hit-top', $fontKey, pack('d', $top)]);
        if (null !== $key && isset($this->lengthCache[$key])) {
            return $this->lengthCache[$key];
        }
        $top = $this->layoutMetrics->constrainLength($top, 'text-hit-top', true, $font);
        if (null !== $key && \count($this->lengthCache) < 4096) {
            $this->lengthCache[$key] = $top;
        }

        return $top;
    }

    public function colorAlias(string $value, string $scheme): array|false|null
    {
        if (null !== $this->colorLookup && \is_array($color = ($this->colorLookup)($value, $scheme))) {
            return $color;
        }
        if (!isset($this->colors[$value]) || \is_array(ColorValue::parse($value, $scheme))) {
            return null;
        }

        return ColorValue::parse($this->colors[$value], $scheme, null === $this->colorLookup ? null : fn (string $name) => ($this->colorLookup)($name, $scheme));
    }

    /**
     * Whether a size covers the padding and the borders of its box: the default sizes of controls are those of their content.
     *
     * @param array<string, string> $style
     */
    public static function includesChrome(array $style, string $property): bool
    {
        return 'border-box' === ($style['box-sizing'] ?? '') && !\in_array($property, explode(' ', $style['-renderer-content-sizes'] ?? ''), true);
    }

    /**
     * The self alignment of an item on one axis, `auto` taking the items alignment of its container.
     *
     * @param array<string, string> $style
     * @param array<string, string> $container
     */
    public static function selfAlignment(array $style, array $container, bool $inline): string
    {
        $alignment = $style[$inline ? 'justify-self' : 'align-self'] ?? 'auto';

        return 'auto' === $alignment ? $container[$inline ? 'justify-items' : 'align-items'] ?? 'stretch' : $alignment;
    }

    /**
     * The size that size containment gives a box on one axis, or null when it is not contained on that axis.
     *
     * @param array<string, string> $style
     */
    public function containedSize(array $style, bool $vertical, float $base, FontStyle $font): ?float
    {
        if (!Containment::axes($style)[$vertical ? 1 : 0]) {
            return null;
        }
        $size = Containment::intrinsicSize($style)[$vertical ? 1 : 0];

        return null === $size ? 0.0 : max(0.0, $this->length($size, $base, $font, $vertical ? 'contain-intrinsic-height' : 'contain-intrinsic-width', $vertical) ?? 0.0);
    }

    public function constrain(float $size, array $style, string $axis, float $base, FontStyle $font, float $decoration, bool $constrain = true): float
    {
        $maximum = $this->length($style['max-'.$axis] ?? 'none', $base, $font, 'max-'.$axis, 'height' === $axis, $constrain);
        $minimum = $this->length($style['min-'.$axis] ?? 'auto', $base, $font, 'min-'.$axis, 'height' === $axis, $constrain);
        if (null !== $maximum && $maximum >= 0) {
            $size = min($size, $maximum + (self::includesChrome($style, 'max-'.$axis) ? 0.0 : $decoration));
        }
        if (null !== $minimum && $minimum >= 0) {
            $size = max($size, $minimum + (self::includesChrome($style, 'min-'.$axis) ? 0.0 : $decoration));
        }

        return max($decoration, $size);
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $this->layoutMetrics?->distribute($lengths, $vertical) ?? $lengths;
    }

    public function autoMargin(array $style, string $edge): bool
    {
        if (isset($style['margin-'.$edge])) {
            return 'auto' === strtolower(trim($style['margin-'.$edge]));
        }
        if (!isset($style['margin']) || false === stripos($style['margin'], 'auto')) {
            return false;
        }
        $values = ValueTokenizer::split($style['margin']);
        $value = match ($edge) {
            'top' => $values[0] ?? '0',
            'right' => $values[1] ?? $values[0] ?? '0',
            'bottom' => $values[2] ?? $values[0] ?? '0',
            default => $values[3] ?? $values[1] ?? $values[0] ?? '0',
        };

        return 'auto' === strtolower($value);
    }

    /** @param array{float, float, float, float} $margin */
    public function marginBox(array $style, float $base, FontStyle $font, float $usedSize, float $chrome, array $margin): array
    {
        if (!$this->layoutMetrics instanceof MarginBoxMetricsInterface || 0.0 !== $chrome || $usedSize <= 0 || !isset($style['width']) || !isset($style['margin']) && !isset($style['margin-left']) && !isset($style['margin-right']) || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb') || $margin[1] < 0 || $margin[3] < 0 || 0.0 === $margin[1] + $margin[3]) {
            return $margin;
        }
        $values = ValueTokenizer::split($style['margin'] ?? '0');
        $left = $style['margin-left'] ?? $values[3] ?? $values[1] ?? $values[0] ?? '0';
        $right = $style['margin-right'] ?? $values[1] ?? $values[0] ?? '0';
        foreach ([$style['width'], $style['min-width'] ?? '0', $style['max-width'] ?? 'none', $left, $right] as $value) {
            if (str_contains($value, '%') || 'auto' === strtolower(trim($value))) {
                return $margin;
            }
        }
        $preferredSize = $this->length($style['width'], $base, $font, 'width', false, false);
        $preferredLeft = $this->length($left, $base, $font, 'margin-left', false, false);
        $preferredRight = $this->length($right, $base, $font, 'margin-right', false, false);
        if (null === $preferredSize || null === $preferredLeft || null === $preferredRight || $preferredLeft < 0 || $preferredRight < 0) {
            return $margin;
        }
        $preferredSize = $this->constrain($preferredSize, $style, 'width', $base, $font, 0.0, false);
        if ($preferredSize <= 0 || !is_finite($preferredSize) || !is_finite($preferredLeft) || !is_finite($preferredRight) || !is_finite($usedSize)) {
            return $margin;
        }
        $pair = $this->layoutMetrics->constrainMarginBox($preferredSize, $usedSize, [$preferredLeft, $preferredRight], [$margin[3], $margin[1]], false);
        if (!array_is_list($pair) || 2 !== \count($pair)) {
            throw new InvalidArgumentException('Margin allocation must return two finite, non-negative lengths.');
        }
        foreach ($pair as $value) {
            if (!\is_int($value) && !\is_float($value) || !is_finite($value) || $value < 0) {
                throw new InvalidArgumentException('Margin allocation must return two finite, non-negative lengths.');
            }
        }
        [$margin[3], $margin[1]] = $pair;

        return $margin;
    }

    private function geometryCacheKey(array $style, array $properties, string $purpose, float $base, FontStyle $font): ?string
    {
        $inputs = [];
        $bytes = 0;
        foreach (array_intersect_key($properties, $style) as $property => $unused) {
            $value = $style[$property];
            if (null !== \ReflectionReference::fromArrayElement($style, $property) || null !== $value && (!\is_string($value) || \strlen($value) > 128 || ($bytes += \strlen($value)) > 1024)) {
                $this->geometryCacheMiss();

                return null;
            }
            $inputs[$property] = $value;
        }
        if (null === $fontKey = $this->fontKey($font)) {
            $this->geometryCacheMiss();

            return null;
        }
        $key = serialize([$purpose, pack('d', $base), $fontKey, $inputs]);
        if (\strlen($key) > 4096) {
            $this->geometryCacheMiss();

            return null;
        }

        return $key;
    }

    /** @param array{float, float, float, float} $values */
    private function rememberGeometry(string $key, array $values): void
    {
        if (null === $this->geometryCache) {
            return;
        }
        if (!isset($this->geometryCache[$key]) && \count($this->geometryCache) < 64 && $this->geometryCacheBytes + \strlen($key) <= 65536) {
            $this->geometryCache[$key] = $values;
            $this->geometryCacheBytes += \strlen($key);
        }
        $this->geometryCacheMiss();
    }

    private function geometryCacheMiss(): void
    {
        if (++$this->geometryCacheMisses >= 64) {
            $this->geometryCache = null;
            $this->geometryCacheBytes = 0;
        }
    }

    /**
     * @param list<string> $values
     *
     * @return array{string, string, string, string}
     */
    private static function sides(array $values): array
    {
        return match (\count($values)) {
            1 => [$values[0], $values[0], $values[0], $values[0]],
            2 => [$values[0], $values[1], $values[0], $values[1]],
            3 => [$values[0], $values[1], $values[2], $values[1]],
            default => [...\array_slice($values, 0, 4), ...array_fill(0, max(0, 4 - \count($values)), '0')],
        };
    }
}
