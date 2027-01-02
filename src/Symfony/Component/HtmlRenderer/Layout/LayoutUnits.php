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
use Symfony\Component\HtmlRenderer\Css\TypographyResolver;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\EmBoxTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\RunContextTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/**
 * @internal
 */
final class LayoutUnits
{
    /** The largest single precision float, at which Chrome clamps numbers */
    public const MAX_FLOAT = 3.4028234663852886E+38;

    /** The least term of an aspect ratio Chrome does not take as 0 */
    private const MIN_TERM = 1.0E-6;

    /** Where Chrome's layout units saturate */
    public const MAX_LAYOUT_UNIT = 33554432.0;

    /** The lengths a layout keeps resolved: a long page resolves more than 14000 (the Wikipedia article on CSS) */
    private const LENGTH_CACHE_ENTRIES = 16384;
    /**
     * The lengths Chrome lays boxes out with, in layout units of 1/64 pixel: sizes, margins, paddings, insets, gaps,
     * table spacings, grid tracks, flex bases, column widths and text indents. Line heights, letter and word spacings,
     * transforms and paint lengths keep their own precision.
     */
    private const LAYOUT_UNIT_PROPERTIES = [
        'length' => true, 'width' => true, 'height' => true, 'min-width' => true, 'min-height' => true, 'max-width' => true, 'max-height' => true,
        'margin-top' => true, 'margin-right' => true, 'margin-bottom' => true, 'margin-left' => true,
        'padding-top' => true, 'padding-right' => true, 'padding-bottom' => true, 'padding-left' => true,
        'top' => true, 'right' => true, 'bottom' => true, 'left' => true, 'flex-basis' => true, 'column-gap' => true, 'row-gap' => true,
        'border-spacing' => true, 'grid-template-columns' => true, 'grid-template-rows' => true, 'text-indent' => true, 'column-width' => true,
        'contain-intrinsic-width' => true, 'contain-intrinsic-height' => true,
    ];
    /** The line widths Chrome snaps to whole pixels: borders, outlines, their offsets and column rules */
    private const LINE_WIDTH_PROPERTIES = ['outline-offset' => true, 'border-top-width' => true, 'border-right-width' => true, 'border-bottom-width' => true, 'border-left-width' => true, 'inline-border-top-width' => true, 'inline-border-right-width' => true, 'inline-border-bottom-width' => true, 'inline-border-left-width' => true, 'outline-width' => true, 'column-rule-width' => true];
    private const FONT_KEYS = ['font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'font-variant-caps' => true, 'font-variant-numeric' => true, 'font-variant-position' => true, 'line-height' => true, 'letter-spacing' => true, 'word-spacing' => true, 'direction' => true];

    public const GEOMETRY_INPUTS = [
        'margin' => ['margin' => true, 'margin-top' => true, 'margin-right' => true, 'margin-bottom' => true, 'margin-left' => true],
        'padding' => ['padding' => true, 'padding-top' => true, 'padding-right' => true, 'padding-bottom' => true, 'padding-left' => true],
        'scroll-margin' => ['scroll-margin' => true, 'scroll-margin-top' => true, 'scroll-margin-right' => true, 'scroll-margin-bottom' => true, 'scroll-margin-left' => true],
        'scroll-padding' => ['scroll-padding' => true, 'scroll-padding-top' => true, 'scroll-padding-right' => true, 'scroll-padding-bottom' => true, 'scroll-padding-left' => true],
        'borders' => self::BORDER_INPUTS + ['-renderer-inline-decoration' => true, '-renderer-broken-image' => true],
    ];
    private const BORDER_INPUTS = ['border-width' => true, 'border-style' => true, 'border-top-width' => true, 'border-top-style' => true, 'border-right-width' => true, 'border-right-style' => true, 'border-bottom-width' => true, 'border-bottom-style' => true, 'border-left-width' => true, 'border-left-style' => true];

    public private(set) FontStyle $rootFont;
    public private(set) float $viewportWidth = 0.0;
    public private(set) float $viewportHeight = 0.0;
    private array $lengthCache = [];
    /** @var array<string, array{float, float, float, float}>|null */
    private ?array $geometryCache = [];
    private int $geometryCacheBytes = 0;
    private int $geometryCacheMisses = 0;
    /** @var array<string, array{float, float, float, float}> The edges of boxes that set none of their inputs: those of 0, whatever the base and the font */
    private array $zeroGeometry = [];
    /** @var array<string, FontStyle> */
    private array $fonts = [];
    /** @var array<string, array<string, string>> Used styles by a hash of their content, so that equal styles share one array */
    private array $styles = [];
    /** The serialized length of the shared styles, which bounds what they keep alive between layouts */
    private int $stylesBytes = 0;
    /** @var list<array{array, array, FontStyle}> The last inputs, most recent first */
    private array $lastFonts = [];
    /** @var \WeakMap<FontStyle, int|string> */
    private \WeakMap $fontKeys;
    /** @var array<string, int> */
    private array $fontKeyIds = [];
    private array $textMeasurements = [];
    /** @var array<string, TextMetrics> The metrics of the texts measured, before their widths are rounded up to layout units */
    private array $textAdvances = [];
    /** @var array<string, float> */
    private array $runKernings = [];
    /** @var \WeakMap<\Dom\Text, string> */
    private \WeakMap $runTexts;
    /** Whether the layout is in quirks or limited-quirks mode */
    private bool $quirks = false;

    public function __construct(private readonly TextMeasurerInterface $textMeasurer, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly array $colors, private readonly ?\Closure $colorLookup, private readonly bool $allowUnitlessLengths)
    {
        $this->fontKeys = new \WeakMap();
        $this->runTexts = new \WeakMap();
    }

    public function __clone()
    {
        $this->fontKeys = clone $this->fontKeys;
        $this->runTexts = new \WeakMap();
    }

    /**
     * @param array<string, string> $rootStyle
     */
    public function startLayout(float $viewportWidth, float $viewportHeight, array $rootStyle): void
    {
        $this->resetCaches();
        $this->textMeasurements = $this->textAdvances = $this->runKernings = [];
        $this->runTexts = new \WeakMap();
        $this->viewportWidth = $viewportWidth;
        $this->viewportHeight = $viewportHeight;
        $this->quirks = isset($rootStyle['-renderer-quirks']);
        $this->rootFont = new FontStyle();
        $this->rootFont = $this->font($rootStyle, []);
    }

    public function resetCaches(): void
    {
        $this->lengthCache = [];
        $this->geometryCache = [];
        $this->geometryCacheBytes = 0;
        $this->geometryCacheMisses = 0;
        $this->zeroGeometry = [];
        $this->fonts = [];
        $this->styles = [];
        $this->stylesBytes = 0;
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
        // A hash keeps the keys small whatever the length of the styles, as those of pages that set many custom properties
        $serialized = serialize($style);
        $key = hash('xxh128', $serialized);
        if (null !== $known = $this->styles[$key] ?? null) {
            return $known === $style ? $known : $style;
        }
        if (\count($this->styles) >= 1024 || $this->stylesBytes + \strlen($serialized) > 8 * 1024 * 1024) {
            $this->styles = [];
            $this->stylesBytes = 0;
        }
        $this->stylesBytes += \strlen($serialized);

        return $this->styles[$key] = $style;
    }

    public function font(array $style, array $inherited): FontStyle
    {
        // Siblings share their computed style arrays, so recent inputs usually come again, alternating between text and the elements around it
        foreach ($this->lastFonts as $index => $last) {
            if ($style === $last[0] && $inherited === $last[1]) {
                // Every entry before a hit costs a comparison of style arrays: the hit takes the place of the first one
                if (0 !== $index) {
                    $this->lastFonts[$index] = $this->lastFonts[0];
                    $this->lastFonts[0] = $last;
                }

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
        $parentFont = new FontStyle(
            $inherited['font-family'] ?? $family,
            $parentSize,
            is_numeric($inherited['line-height'] ?? null) ? (float) $inherited['line-height'] * $parentSize : (float) ($inherited['line-height'] ?? $parentSize * 1.2),
            (float) ($inherited['font-weight'] ?? $weight),
            $inherited['direction'] ?? $direction,
            $inherited['font-style'] ?? $fontStyle,
            0.0,
            0.0,
            $inherited['font-variant-caps'] ?? 'normal',
            $inherited['font-variant-numeric'] ?? 'normal',
            $inherited['font-variant-position'] ?? 'normal',
        );
        $size = $this->length($style['font-size'] ?? $parentSize.'px', $parentSize, $parentFont, 'font-size') ?? $parentSize;
        $metricsFont = new FontStyle($family, max(0.0, $size), max(0.0, $size * 1.2), $weight, $direction, $fontStyle, 0.0, 0.0, $variantCaps, $variantNumeric, $variantPosition);
        $line = $style['line-height'] ?? 'normal';
        if ('-renderer-font-extent' === $line) {
            $lineHeight = $this->fontExtent($metricsFont);
        } elseif (is_numeric($line)) {
            $lineHeight = null === $this->layoutMetrics ? self::numberLineHeight((float) $line, $size) : (float) $line * $size;
        } else {
            $lineHeight = 'normal' === $line ? ($this->measureText('', $metricsFont)->normalLineHeight ?? $size * 1.2) : ($this->length($line, $size, $metricsFont, 'line-height', true) ?? $size * 1.2);
            $lineHeight = null === $this->layoutMetrics ? self::lengthLineHeight($lineHeight) : $lineHeight;
        }

        $letterSpacing = $this->length($style['letter-spacing'] ?? $inherited['letter-spacing'] ?? 'normal', 0.0, $metricsFont, 'letter-spacing') ?? 0.0;
        $wordSpacing = $this->length($style['word-spacing'] ?? $inherited['word-spacing'] ?? 'normal', 0.0, $metricsFont, 'word-spacing') ?? 0.0;
        $font = new FontStyle($family, max(0.0, $size), max(0.0, $lineHeight), $weight, $direction, $fontStyle, $letterSpacing, $wordSpacing, $variantCaps, $variantNumeric, $variantPosition);
        $lineHeight = $this->layoutMetrics?->constrainLength($font->lineHeight, 'line-height', true, $font) ?? $font->lineHeight;

        $font = $lineHeight === $font->lineHeight ? $font : new FontStyle($font->family, $font->size, max(0.0, $lineHeight), $font->weight, $font->direction, $font->style, $font->letterSpacing, $font->wordSpacing, $font->variantCaps, $font->variantNumeric, $font->variantPosition);
        if (null !== $key && \strlen($key) <= 4096) {
            // A page has a few hundred inputs at most: past the bound, the oldest one goes, instead of every later font missing
            if (\count($this->fonts) >= 512) {
                unset($this->fonts[array_key_first($this->fonts)]);
            }
            $this->fonts[$key] = $font;
            $this->rememberFont($style, $inherited, $font);
        }

        return $font;
    }

    private function fontExtent(FontStyle $font): float
    {
        $metrics = $this->measureText('', $font);

        return $metrics->ascent + $metrics->descent;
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
        if (\strlen((string) $value) <= 128) {
            // Fixed-width fields, then a font key that delimits itself (an integer or a serialized array) and a property
            // name ended by NUL, so the value comes last: unambiguous, and cheaper than serializing them
            $key = pack('d', $base).($vertical ? '1' : '0').($constrain ? '1' : '0').$this->fontKey($font)."\0".$property."\0".$value;
            if (\array_key_exists($key, $this->lengthCache)) {
                return $this->lengthCache[$key];
            }
            if (\count($this->lengthCache) >= self::LENGTH_CACHE_ENTRIES) {
                $key = null;
            }
        }
        $math = Length::isMath((string) $value);
        $logicalMath = $math && $this->allowUnitlessLengths && null !== $this->layoutMetrics && !\in_array($property, ['font-size', 'line-height'], true);
        $primitives = [];
        $resolved = Length::evaluate((string) $value, function (string $primitive) use ($base, $font, $vertical, $math, $property, $logicalMath, &$primitives): ?float {
            if (!preg_match('/^(-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(px|pt|pc|in|cm|mm|q|%|em|rem|r?ch|r?ex|r?cap|r?ic|r?lh|[sld]?v(?:w|h|min|max))?$/i', trim($primitive), $matches)) {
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
            $primitiveValue = Length::absolute($number, $unit) ?? (isset(TypographyResolver::FONT_HEIGHT_UNITS[$unit]) ? $number * TypographyResolver::fontHeight($unit, $this->measureText('', $metricsFont), $metricsFont->size) : null) ?? Length::relative($number, $unit, $font->size, $metricsFont->size, $this->viewportWidth, $this->viewportHeight) ?? $number * match ($unit) {
                '%' => $base / 100,
                'ch', 'rch' => TypographyResolver::glyphAdvance($this->textMeasurer, '0', new FontStyle($metricsFont->family, $metricsFont->size, $metricsFont->lineHeight, $metricsFont->weight, $metricsFont->direction, $metricsFont->style, 0.0, 0.0, $metricsFont->variantCaps, $metricsFont->variantNumeric, $metricsFont->variantPosition)),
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
        if (null !== $resolved && null === $this->layoutMetrics) {
            if (isset(self::LAYOUT_UNIT_PROPERTIES[$property])) {
                $resolved = self::layoutUnit($resolved);
            } elseif (isset(self::LINE_WIDTH_PROPERTIES[$property])) {
                $resolved = self::lineWidth($resolved);
            }
        }
        if (null !== $key) {
            $this->lengthCache[$key] = $resolved;
        }

        return $resolved;
    }

    /**
     * A length in Chrome's layout units: the single precision float its style holds, truncated toward zero to 1/64
     * pixel (LayoutUnit(float)). Lengths past its range of 2^25 pixels are kept as they are.
     */
    public static function layoutUnit(float $length): float
    {
        // Whole multiples of a layout unit, as most lengths are, are single precision floats already
        $units = $length * 64;
        if (abs($length) >= 33554432.0 || abs($length) < 131072.0 && floor($units) === $units) {
            return $length;
        }
        $units = unpack('g', pack('g', $length))[1] * 64;

        return ($units < 0 ? ceil($units) : floor($units)) / 64;
    }

    /**
     * A line width snapped like Chrome's: down to whole pixels, and up to one pixel when less, at any resolution. A
     * negative outline offset snaps the same toward zero.
     */
    public static function lineWidth(float $width): float
    {
        if (0.0 === $width || abs($width) >= 33554432.0) {
            return $width;
        }
        $magnitude = unpack('g', pack('g', abs($width)))[1];
        $magnitude = $magnitude < 1.0 ? 1.0 : floor($magnitude);

        return $width < 0 ? -$magnitude : $magnitude;
    }

    /**
     * The width of a text item in Chrome's layout units: its advances are added up as floats, and the sum is rounded
     * up to 1/64 pixel (LayoutUnit::FromFloatCeil), which line breaking, alignment and the boxes around it all use.
     */
    public static function textItemWidth(float $width): float
    {
        if ($width >= 33554432.0) {
            return $width;
        }

        return max(0.0, ceil($width * 64 - 1e-7)) / 64;
    }

    /**
     * The metrics of a text as its measurer gives them, with its advance before it is rounded up to layout units: the
     * positions of its glyphs in an item.
     */
    public function measureAdvance(string $text, FontStyle $font): TextMetrics
    {
        if (null !== $this->layoutMetrics) {
            return $this->measureText($text, $font);
        }
        if (\strlen($text) <= 256) {
            $key = serialize([$text, $this->fontKey($font)]);
            if (!isset($this->textAdvances[$key])) {
                $this->measureText($text, $font);
            }
            if (isset($this->textAdvances[$key])) {
                return $this->textAdvances[$key];
            }
        }

        return $this->textMeasurer->measure($text, $font);
    }

    /**
     * The metrics of a text, whose width is that of a text item in layout units of 1/64 pixel for documents laid out
     * without device metrics.
     */
    /**
     * Whether lengths are shared out in Chrome's layout units of 1/64 pixel, which device metrics do not use.
     */
    public function sharesLayoutUnits(): bool
    {
        return null === $this->layoutMetrics;
    }

    /**
     * Half of a free space, as Chrome offsets a box centered in it: truncated toward zero to a layout unit (a
     * LayoutUnit divided by two). Device metrics keep the exact half.
     */
    public function half(float $free): float
    {
        return null === $this->layoutMetrics ? self::truncatedUnit($free / 2) : $free / 2;
    }

    /**
     * An offset truncated toward zero to 1/64 pixel, as a LayoutUnit is from a division. Offsets within a millionth
     * of a unit of one are that unit, against the error of the sums that gave them.
     */
    public static function truncatedUnit(float $offset): float
    {
        $units = $offset * 64;
        if (!is_finite($units) || abs($units) >= 2147483648.0) {
            return $offset;
        }
        $nearest = round($units);

        return (abs($units - $nearest) < 1e-6 ? $nearest : ($units < 0 ? ceil($units) : floor($units))) / 64;
    }

    /**
     * An offset rounded to the nearest 1/64 pixel, halves up, as Chrome places a flex item from the exact free space
     * before it. Offsets within a millionth of a unit of one are that unit.
     */
    public static function roundedUnit(float $offset): float
    {
        $units = $offset * 64;
        if (!is_finite($units) || abs($units) >= 2147483648.0) {
            return $offset;
        }
        $nearest = round($units);

        return (abs($units - $nearest) < 1e-6 ? $nearest : floor($units + .5)) / 64;
    }

    /**
     * A line-height of a number as Chrome lays lines out with it: the font size rounded to 1/64 pixel, times the
     * number in single precision, truncated to 1/64 pixel (13.51px x 1.2 is 16.21875, 17.6px x 1.5 is 26.390625).
     */
    public static function numberLineHeight(float $number, float $fontSize): float
    {
        $number = max(0.0, $number);
        $size = self::lengthLineHeight(max(0.0, $fontSize));
        $product = unpack('g', pack('g', $size * unpack('g', pack('g', $number))[1]))[1];
        if (!is_finite($product) || $product >= 33554432.0) {
            return $number * $fontSize;
        }

        return floor($product * 64) / 64;
    }

    /**
     * A line-height of a length, a percentage or normal as Chrome lays lines out with it: rounded to the nearest 1/64
     * pixel, halves away from zero (16.212px is 16.21875, 19.5078125px is 19.515625). Chrome rounds the line spacing
     * of a font the same for normal.
     */
    public static function lengthLineHeight(float $lineHeight): float
    {
        if (!is_finite($lineHeight) || abs($lineHeight) >= 33554432.0) {
            return $lineHeight;
        }

        return round(unpack('g', pack('g', $lineHeight))[1] * 64) / 64;
    }

    /**
     * The em box of a text as Chrome stacks ruby runs by it, its ascent and descent over and under its baseline, or
     * null when the measurer does not tell the em box of the fonts it is drawn with.
     *
     * @return array{float, float}|null
     */
    public function emBox(string $text, FontStyle $font): ?array
    {
        if (!$this->textMeasurer instanceof EmBoxTextMeasurerInterface || null === $em = $this->textMeasurer->measureEmBox($text, $font)) {
            return null;
        }
        if (!is_finite($em[0]) || !is_finite($em[1]) || $em[0] < 0 || $em[1] < 0) {
            return null;
        }

        return RubyGeometry::emBox($this->measureText($text, $font), $em[0], $em[1]);
    }

    public function measureText(string $text, FontStyle $font): TextMetrics
    {
        $key = null;
        if (\strlen($text) <= 256) {
            // Binary floats keep distinct metrics distinct regardless of serialize_precision.
            $key = serialize([$text, $this->fontKey($font)]);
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
        if (null !== $key && null === $this->layoutMetrics && \count($this->textAdvances) < 1024) {
            $this->textAdvances[$key] = $metrics;
        }
        if (null === $this->layoutMetrics && ($width = self::textItemWidth($metrics->width)) !== $metrics->width) {
            $metrics = new TextMetrics($width, $metrics->ascent, $metrics->descent, $metrics->caretPositions, $metrics->atomicClusterBoundaries, $metrics->normalLineHeight, $metrics->glyphClusters, $metrics->capHeight, $metrics->inkBounds, $metrics->lineBaseline, $metrics->xHeight);
        }
        if (null !== $key && \count($this->textMeasurements) < 1024) {
            $this->textMeasurements[$key] = $metrics;
        }

        return $metrics;
    }

    /**
     * How much longer a text is between two graphemes of one shaped run than measured alone, or null when the measurer
     * does not tell its advance in a run: as items rounded up to layout units, or as the advances of its glyphs in an
     * item when $inItem is false.
     */
    public function runKerning(string $previous, string $text, string $next, FontStyle $font, bool $inItem = true): ?float
    {
        if (!$this->textMeasurer instanceof RunContextTextMeasurerInterface) {
            return null;
        }
        $key = null;
        if (\strlen($text) <= 256 && \strlen($previous) <= 64 && \strlen($next) <= 64) {
            $key = serialize([$text, $this->fontKey($font), $previous, $next, $inItem]);
            if (isset($this->runKernings[$key])) {
                return $this->runKernings[$key];
            }
        }
        $advance = $this->textMeasurer->measureInRun($previous, $text, $next, $font);
        if (!is_finite($advance)) {
            throw new InvalidArgumentException('A text advance must be finite.');
        }
        if (!$inItem) {
            $advance -= $this->measureAdvance($text, $font)->width;
        } else {
            if (null === $this->layoutMetrics) {
                $advance = self::textItemWidth($advance);
            }
            $advance -= $this->measureText($text, $font)->width;
        }
        if (null !== $key && \count($this->runKernings) < 1024) {
            $this->runKernings[$key] = $advance;
        }

        return $advance;
    }

    /**
     * The data of a text as shaping compares it: collapsed white space, in lower case.
     *
     * Kept for the layout, since each line of a long text compares its own part with the whole data.
     */
    public function runText(\Dom\Text $node): string
    {
        return $this->runTexts[$node] ??= self::normalizeRunText($node->data);
    }

    public static function normalizeRunText(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/[\t\n\r\f ]+/', ' ', $text)));
    }

    /**
     * Whether inline content of a width overflows the room left on a line.
     *
     * A shrink-to-fit box is as wide as the sum of its content widths, while its lines subtract positions from that sum:
     * at fractional sizes (13.333px) the two orders round apart by a few units in the last place, which must not wrap
     * content that fits exactly. Chrome adds up layout units of 1/64 px exactly; a relative margin far below that stands
     * in, which keeps apart lengths of any scale.
     */
    public static function overflows(float $width, float $room): bool
    {
        return $width > $room && $width > $room + 1e-9 * max(abs($width), abs($room));
    }

    /**
     * Whether inline content overflows the room left on a line, which Chrome's line breaker widens by a layout unit
     * of 1/64 pixel (AvailableWidthToFit), as its items are rounded up to layout units.
     */
    public static function overflowsLine(float $width, float $room): bool
    {
        $room += 0.015625;

        return $width > $room && $width > $room + 1e-9 * max(abs($width), abs($room));
    }

    /**
     * A key for every font, which the memos of layout need to keep their cost bounded: a long name is replaced by its
     * hash, which keeps the key short.
     */
    public function fontKey(FontStyle $font): int|string
    {
        if (null !== $known = $this->fontKeys[$font] ?? null) {
            return $known;
        }
        $short = static fn (string $name): string => \strlen($name) > 256 ? "\0".hash('xxh128', $name) : $name;
        if ('normal' === $font->variantCaps && 'normal' === $font->variantNumeric && 'normal' === $font->variantPosition) {
            // The shorter tuple encodes all three normal defaults without repeating them in every length key.
            $key = serialize([$short($font->family), pack('ddddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing, (float) $font->weight), $short($font->direction), $short($font->style)]);
        } else {
            $key = serialize([$short($font->family), pack('ddddd', $font->size, $font->lineHeight, $font->letterSpacing, $font->wordSpacing, (float) $font->weight), $short($font->direction), $short($font->style), $short($font->variantCaps), $short($font->variantNumeric), $short($font->variantPosition)]);
        }
        if (isset($this->fontKeyIds[$key])) {
            $key = $this->fontKeyIds[$key];
        } elseif (\count($this->fontKeyIds) < 512) {
            $key = $this->fontKeyIds[$key] = \count($this->fontKeyIds);
        }
        if (\count($this->fontKeys) < 512) {
            $this->fontKeys[$font] = $key;
        }

        return $key;
    }

    /** @return array{float, float, float, float} */
    public function borders(array $style, float $base, FontStyle $font): array
    {
        $purpose = match (true) {
            '1' === ($style['-renderer-inline-decoration'] ?? null) => 'inline-border-',
            '1' === ($style['-renderer-broken-image'] ?? null) => 'broken-image-border-',
            default => 'border-',
        };
        // Most boxes have no border
        $zero = !array_intersect_key(self::BORDER_INPUTS, $style);
        if ($zero && isset($this->zeroGeometry[$purpose])) {
            return $this->zeroGeometry[$purpose];
        }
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
            $values[$index] = \in_array($borderStyle, ['none', 'hidden'], true) ? 0.0 : max(0.0, $this->length($value, $base, $font, $purpose.$edge.'-width', \in_array($edge, ['top', 'bottom'], true)) ?? 0.0);
        }

        if (null !== $key) {
            $this->rememberGeometry($key, $values);
        }
        if ($zero) {
            $this->zeroGeometry[$purpose] = $values;
        }

        return $values;
    }

    /** @return array{float, float, float, float} */
    /**
     * Whether an inline box makes no line content: empty, or holding only such boxes and collapsible spaces, without
     * a horizontal margin, padding or border, like the line fragments LineAlignment leaves out of the flow. A line of
     * such boxes alone has no height, and the margins around it collapse through it, like CSS 2 says of line boxes
     * and Chrome does.
     *
     * @param array<string, string> $inherited
     */
    public function phantomInline(Box $box, array $inherited, float $base): bool
    {
        // Like Chrome, a ruby box without pairs is as empty as an inline box
        if (!\in_array($box->display, ['inline', 'ruby'], true) || null !== $box->image || null !== $box->replacedContent || null !== $box->topLayer || 'marker' === $box->pseudoElement || null !== $box->selection
            || '1' === ($box->style['-renderer-replaced'] ?? null) || '1' === ($box->style['-renderer-atomic-inline'] ?? null)
            || $box->node instanceof \Dom\HTMLElement && \in_array($box->node->localName, ['button', 'input', 'select', 'textarea', 'progress', 'meter', 'img', 'video', 'audio', 'canvas', 'iframe', 'object', 'embed'], true)
            // Like Chrome, a <wbr> is text, as wide as nothing
            || InlineFormatting::wordBreak($box->node, $box->pseudoElement)) {
            return false;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            return '' === trim($text, " \t\n\r\f") && !\in_array($box->style['white-space'] ?? $inherited['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true);
        }
        // The children first: most inline boxes hold text, which decides without resolving any length
        foreach ($box->children as $child) {
            if ('none' !== $child->display && null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none') && !$this->phantomInline($child, $box->style, $base)) {
                return false;
            }
        }
        $font = $this->font($box->style, $inherited);
        // Like browsers in quirks and limited-quirks modes, its margins do not give it a line
        $margin = $this->quirks ? [0.0, 0.0, 0.0, 0.0] : $this->edges($box->style, 'margin', $base, $font);
        $padding = $this->edges($box->style, 'padding', $base, $font);

        $border = $this->borders($box->style, $base, $font);

        return 0.0 === $margin[1] && 0.0 === $margin[3] && 0.0 === $padding[1] && 0.0 === $padding[3] && 0.0 === $border[1] && 0.0 === $border[3];
    }

    /**
     * Whether an inline box has a margin, border or padding at its start side and at its end side, which ends the shaped
     * runs through it.
     *
     * @param array<string, string> $style
     *
     * @return array{bool, bool}
     */
    public function runEdges(array $style, FontStyle $font): array
    {
        $margin = $this->edges($style, 'margin', 0.0, $font);
        $padding = $this->edges($style, 'padding', 0.0, $font);
        $borders = $this->borders($style, 0.0, $font);
        $left = 0.0 !== $margin[3] + $padding[3] + $borders[3];
        $right = 0.0 !== $margin[1] + $padding[1] + $borders[1];

        return 'rtl' === ($style['direction'] ?? 'ltr') ? [$right, $left] : [$left, $right];
    }

    public function edges(array $style, string $property, float $base, FontStyle $font): array
    {
        // Most boxes set few of their edges
        $zero = isset(self::GEOMETRY_INPUTS[$property]) && !array_intersect_key(self::GEOMETRY_INPUTS[$property], $style);
        if ($zero && isset($this->zeroGeometry[$property])) {
            return $this->zeroGeometry[$property];
        }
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
        if ($zero) {
            $this->zeroGeometry[$property] = $values;
        }

        return $values;
    }

    public function textHitTop(float $top, FontStyle $font): float
    {
        if (null === $this->layoutMetrics) {
            return $top;
        }
        $key = serialize(['text-hit-top', $this->fontKey($font), pack('d', $top)]);
        if (isset($this->lengthCache[$key])) {
            return $this->lengthCache[$key];
        }
        $top = $this->layoutMetrics->constrainLength($top, 'text-hit-top', true, $font);
        if (\count($this->lengthCache) < self::LENGTH_CACHE_ENTRIES) {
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
     * Whether an aspect ratio sizes a non-replaced box of this display, like Chrome: a block container, a flex or grid
     * container, or an inline box made a block by floating, absolute positioning or being a flex or grid item. An item
     * is any box its parent blockifies.
     *
     * @param array<string, string>|null $parent
     */
    public static function ratioDisplay(Box $box, ?array $parent = null, bool $item = false): bool
    {
        return \in_array($box->display, ['block', 'flow-root', 'list-item', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid'], true)
            || 'inline' === $box->display && ($item || !Containment::inlineBox($box->style, $parent));
    }

    /**
     * Whether a box shows replaced content that an aspect ratio lays out: its natural one, or, like Chrome, the one the style
     * of a <video> without a poster gives it, which then has no natural size (see BoxBuilder).
     */
    public static function ratioContent(Box $box): bool
    {
        return null !== $box->replacedContent && (null !== $box->replacedContent->getIntrinsicSize()->aspectRatio || isset($box->style['-renderer-ratio-only']));
    }

    /**
     * The aspect ratio a box takes from its style: with auto, only a box without a natural ratio takes the given one, as
     * a ratio of its content box. Null when it has none, or when its natural ratio applies.
     */
    public static function aspectRatio(Box $box): ?float
    {
        $value = strtolower(trim($box->style['aspect-ratio'] ?? 'auto'));
        if (preg_match('/(?:^|\s)auto(?:$|\s)/', $value)) {
            $natural = null !== $box->image ? $box->image->height > 0 && !isset($box->style['-renderer-no-ratio']) : null !== $box->replacedContent?->getIntrinsicSize()->aspectRatio;
            if ($natural || 'auto' === $value = trim((string) preg_replace('/(?:^|\s)auto(?:$|\s)/', ' ', $value))) {
                return null;
            }
        }

        return self::ratio($value);
    }

    /**
     * A ratio of the aspect-ratio property, null when degenerate: like Chrome, which holds its terms as single precision
     * floats, each is clamped to their largest before the division, whose quotient stays within it and its inverse. A
     * term below a millionth is 0 there (Chrome 2026-12: 0.0000009 is, 0.00000149 is not).
     */
    public static function ratio(string $value): ?float
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(?:\/\s*(\d+(?:\.\d+)?))?$/', $value, $match)) {
            return null;
        }
        $numerator = min(self::MAX_FLOAT, (float) $match[1]);
        $denominator = min(self::MAX_FLOAT, (float) ($match[2] ?? 1));
        if (!($numerator >= self::MIN_TERM) || !($denominator >= self::MIN_TERM)) {
            return null;
        }

        return max(1 / self::MAX_FLOAT, min(self::MAX_FLOAT, $numerator / $denominator));
    }

    /**
     * A length transferred through an aspect ratio, which only an overflow leaves at the range of Chrome's layout units.
     */
    public static function finite(float $length): float
    {
        if (is_finite($length)) {
            return $length;
        }

        return $length < 0 ? -self::MAX_LAYOUT_UNIT : self::MAX_LAYOUT_UNIT;
    }

    /**
     * Whether the aspect ratio of a box is that of its border box: auto makes it that of its content box.
     *
     * @param array<string, string> $style
     */
    public static function borderBoxRatio(array $style): bool
    {
        return 'border-box' === ($style['box-sizing'] ?? '') && !preg_match('/(?:^|\s)auto(?:$|\s)/i', trim($style['aspect-ratio'] ?? 'auto'));
    }

    /**
     * The border-box width the aspect ratio of a box gives the height it is stretched to in an area, or the border-box
     * height it has (margins of 0), within its minimums and maximums: their percentages are of the height of its
     * containing block, the area unless given.
     *
     * @param array{float, float, float, float} $margin
     * @param array{float, float, float, float} $padding
     * @param array{float, float, float, float} $border
     */
    public function ratioWidth(Box $box, float $ratio, float $areaHeight, float $width, FontStyle $font, array $margin, array $padding, array $border, ?float $heightBase = null): float
    {
        $vertical = $padding[0] + $padding[2] + $border[0] + $border[2];
        $horizontal = $padding[1] + $padding[3] + $border[1] + $border[3];
        $height = $this->constrain(max(0.0, $areaHeight - $margin[0] - $margin[2]), $box->style, 'height', $heightBase ?? $areaHeight, $font, $vertical);
        // A declared ratio follows box-sizing, a replaced box's too: auto, which its natural ratio takes, is of the content box
        $borderBox = self::borderBoxRatio($box->style);

        return $this->constrain(self::finite($borderBox ? $height * $ratio : max(0.0, $height - $vertical) * $ratio + $horizontal), $box->style, 'width', $width, $font, $horizontal);
    }

    /**
     * Whether a size covers the padding and the borders of its box: the default sizes of controls are those of their content,
     * and a stretch size is that of the border box.
     *
     * @param array<string, string> $style
     */
    public static function includesChrome(array $style, string $property): bool
    {
        return 'border-box' === ($style['box-sizing'] ?? '') && !\in_array($property, explode(' ', $style['-renderer-content-sizes'] ?? ''), true) || self::stretchSize($style, $property);
    }

    /**
     * Whether a size is a stretch size, see StretchSize.
     *
     * @param array<string, string> $style
     */
    public static function stretchSize(array $style, string $property): bool
    {
        return isset($style['-renderer-stretch-sizes']) && \in_array($property, explode(' ', $style['-renderer-stretch-sizes']), true);
    }

    /**
     * Whether an image, or a video (see ratioContent()), of an aspect ratio alone, of an automatic width and height, takes
     * the width of the room its containing block leaves, like a block: in flow, floated or positioned, like Chrome. Its
     * min-content and max-content widths are 0, see LayoutEngine::imageIntrinsicWidth().
     *
     * @param array<string, string> $style
     */
    public static function stretchedImage(Box $box, array $style): bool
    {
        return (null !== $box->image || null !== $box->replacedContent) && isset($style['-renderer-ratio-only']) && 'auto' === strtolower(trim($style['width'] ?? 'auto')) && 'auto' === strtolower(trim($style['height'] ?? 'auto'));
    }

    /**
     * Whether a size is automatic where a container stretches its items: an auto size, or the natural size of a control,
     * like Chrome's default size of a field, a checkbox, a slider or a file chooser, which its style gives here.
     *
     * @param array<string, string> $style
     */
    public static function stretchable(array $style, string $property): bool
    {
        return 'auto' === ($style[$property] ?? 'auto') || isset($style['-renderer-natural-sizes']) && \in_array($property, explode(' ', $style['-renderer-natural-sizes']), true);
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

    /**
     * Fits the margin box of a float whose width or horizontal margins are percentages to the size device metrics give
     * its unconstrained margin box (float-margin-box), so that floats that fit side by side before their lengths are
     * constrained one by one still do: the margin facing the content gives the excess back first, then the other one,
     * then the percentage width.
     *
     * @param array<string, string>             $style
     * @param array{float, float, float, float} $margin
     *
     * @return array{float, array{float, float, float, float}} The border-box width and the margins
     */
    public function floatMarginBox(array $style, float $base, FontStyle $font, float $width, array $margin, string $side): array
    {
        $values = ValueTokenizer::split($style['margin'] ?? '0');
        $left = $style['margin-left'] ?? $values[3] ?? $values[1] ?? $values[0] ?? '0';
        $right = $style['margin-right'] ?? $values[1] ?? $values[0] ?? '0';
        $specified = $style['width'] ?? 'auto';
        $percentageWidth = str_contains($specified, '%') && !isset($style['min-width']) && !isset($style['max-width']);
        if (null === $this->layoutMetrics || !$percentageWidth && !str_contains($left, '%') && !str_contains($right, '%') || $margin[1] < 0 || $margin[3] < 0 || 'horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb')) {
            return [$width, $margin];
        }
        $preferred = $width + $margin[1] + $margin[3];
        foreach ([[$specified, 'width', $percentageWidth], [$left, 'margin-left', true], [$right, 'margin-right', true]] as [$value, $property, $applies]) {
            if ($applies && str_contains($value, '%') && null !== $length = $this->length($value, $base, $font, $property, false, false)) {
                $preferred += $length - $this->layoutMetrics->constrainLength($length, $property, false);
            }
        }
        $excess = $width + $margin[1] + $margin[3] - $this->layoutMetrics->constrainLength(max(0.0, $preferred), 'float-margin-box', false);
        if (!is_finite($excess) || $excess <= 0) {
            return [$width, $margin];
        }
        foreach ('right' === $side ? [3, 1] : [1, 3] as $edge) {
            $given = min($excess, $margin[$edge]);
            $margin[$edge] -= $given;
            $excess -= $given;
        }

        return [$percentageWidth ? max(0.0, $width - $excess) : $width, $margin];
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
        $key = serialize([$purpose, pack('d', $base), $this->fontKey($font), $inputs]);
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
