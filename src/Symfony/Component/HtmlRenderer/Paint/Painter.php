<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Paint;

use Symfony\Component\HtmlRenderer\Css\ColorScheme;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CurrentColor;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\EmbeddedDocuments;
use Symfony\Component\HtmlRenderer\Html\ImageMap;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\LineMetrics;
use Symfony\Component\HtmlRenderer\Layout\ScrollbarGeometry;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class Painter
{
    private readonly TextMeasurerInterface $textMeasurer;
    /** @var array<string, string> */
    private array $bases = [];

    private ?array $steps = null;
    /** @var \WeakMap<object, mixed>|null The last texts that ellipses follow, with the part of each shown and the box of the ellipsis */
    private ?\WeakMap $truncations = null;
    /** Made for the first box whose text overflow is an ellipsis: a page without any does not load it */
    private ?EllipsisPainter $ellipses = null;
    private BackgroundPainter $backgrounds;

    public function __construct(?TextMeasurerInterface $textMeasurer = null, private readonly ?\Closure $embedded = null, private readonly ?LayoutMetricsInterface $layoutMetrics = null, private readonly string $preferredColorScheme = 'light')
    {
        $this->textMeasurer = $textMeasurer ?? new MonospaceTextMeasurer();
        $this->backgrounds = new BackgroundPainter();
    }

    /**
     * Returns the paint order of the last fragment painted, with its clipped subtrees left out.
     *
     * @internal
     */
    public function getPaintedSteps(): ?array
    {
        return $this->steps;
    }

    /**
     * Returns the last texts that the ellipses of the last fragment painted follow, with the part of each shown, from its
     * left edge, and the box of its ellipsis, from its top left corner.
     *
     * @return \WeakMap<object, mixed>|null
     *
     * @internal
     */
    public function getTruncatedTexts(): ?\WeakMap
    {
        return $this->truncations;
    }

    /** @param array{fragment: Fragment, bounds: Rect}|null $canvas Document-only background propagation */
    public function paint(Fragment $fragment, ?array $canvas = null): DisplayList
    {
        $this->bases = [];
        $operations = $activeClips = $filters = [];
        $ellipsis = null;
        $this->truncations = null;
        $prefixBytes = 1048576;
        $prefixQueries = 1024;
        $clustersRemaining = 100000;
        $this->steps = $steps = PaintOrder::build($fragment, true);
        $markers = [];
        $lastSteps = $layerStarts = $group = null;
        $groupFilters = [];
        $textMask = $this->textMask(...);
        foreach ($steps as $stepIndex => $step) {
            $this->clips($activeClips, $step['clips'], $operations);
            if ('pruned' === $step['type']) {
                // Ellipsis markers can follow the place of a left-out subtree
                $this->markers($markers[$stepIndex] ?? [], $activeClips, $operations);

                continue;
            }
            $current = $step['fragment'];
            $forcedStart = 'none' === ($current->style['forced-color-adjust'] ?? null) ? \count($operations) : null;
            $opacity = max(0.0, min(1.0, (float) ($current->style['opacity'] ?? 1)));
            $effects = [];
            if (\in_array($step['type'], ['context-enter', 'context-exit'], true) && 'none' !== ($value = $current->style['filter'] ?? 'none')) {
                if (str_contains(strtolower($value), 'drop-shadow(')) {
                    $key = $value."\0".($current->style['color'] ?? 'black');
                    if (!\array_key_exists($key, $filters)) {
                        $filters[$key] = Filter::effects($value, static fn (string $v, bool $vertical): ?float => preg_match('/^(-?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(?:px)?$/i', $v, $m) ? (float) $m[1] : null, $current->style['color'] ?? 'black');
                    }
                    $effects = $filters[$key] ?? [];
                } else {
                    if (!\array_key_exists($value, $filters)) {
                        [$colors] = Filter::split($value);
                        $filter = null !== $colors ? Filter::parse($colors) : null;
                        $filters[$value] = null === $filter ? [] : [['type' => 'filter', 'functions' => $filter->functions]];
                    }
                    $effects = $filters[$value];
                }
            }
            $canvasRoot = null !== $canvas && $current === $fragment;
            $canvasPaintRange = $embeddedPaintRange = null;
            // Like Chrome, the line parts of an inline box composite as one group
            $merged = 'context-enter' === $step['type'] && null !== $group && $group[1] === \count($operations) && self::continuesGroup($group[0], $current);
            if ($merged) {
                array_splice($operations, $group[2]);
                foreach ($group[3] as $index) {
                    $bounds = $current->bounds;
                    $x = min($operations[$index]['x'], $bounds->x);
                    $y = min($operations[$index]['y'], $bounds->y);
                    $operations[$index]['width'] = max($operations[$index]['x'] + $operations[$index]['width'], $bounds->x + $bounds->width) - $x;
                    $operations[$index]['height'] = max($operations[$index]['y'] + $operations[$index]['height'], $bounds->y + $bounds->height) - $y;
                    $operations[$index]['x'] = $x;
                    $operations[$index]['y'] = $y;
                }
                $groupFilters[spl_object_id($current)] = $group[3];
            } elseif ('context-enter' === $step['type']) {
                if (null !== $current->transform && !$canvasRoot) {
                    $operations[] = ['type' => 'push-transform', 'matrix' => $current->transform];
                }
                if ($opacity < 1) {
                    $operations[] = ['type' => 'push-opacity', 'opacity' => $opacity];
                }
                if (null !== $mask = $current->mask) {
                    $bounds = $current->bounds;
                    $clip = $mask->clip;
                    $operations[] = [
                        'type' => 'push-mask',
                        'x' => $bounds->x,
                        'y' => $bounds->y,
                        'width' => $bounds->width,
                        'height' => $bounds->height,
                        'source' => null === $mask->image
                            ? null
                            : ['data' => $mask->image->data, 'mime-type' => $mask->image->mimeType],
                        'pattern' => $mask->pattern,
                        'clip' => [
                            'x' => $bounds->x + $clip->x,
                            'y' => $bounds->y + $clip->y,
                            'width' => $clip->width,
                            'height' => $clip->height,
                        ],
                        'mode' => 'alpha',
                    ];
                }
                $filters = [];
                foreach (array_reverse($effects) as $effect) {
                    $type = $effect['type'];
                    $effect['type'] = 'push-'.$type;
                    if ('filter' === $type) {
                        $filters[] = \count($operations);
                    }
                    $operations[] = 'filter' === $type ? $effect + ['x' => $current->bounds->x, 'y' => $current->bounds->y, 'width' => $current->bounds->width, 'height' => $current->bounds->height] : $effect;
                }
                $groupFilters[spl_object_id($current)] = $filters;
                if ($canvasRoot) {
                    $start = \count($operations);
                    $this->backgrounds->paint($textMask, $canvas['fragment'], $operations, $canvas['bounds']);
                    if (null !== $forcedStart || 'none' === ($canvas['fragment']->style['forced-color-adjust'] ?? null)) {
                        $canvasPaintRange = [$start, \count($operations)];
                    }
                    if (null !== $current->transform) {
                        $operations[] = ['type' => 'push-transform', 'matrix' => $current->transform];
                    }
                }
            } elseif ('context-exit' === $step['type']) {
                $popStart = \count($operations);
                if ($canvasRoot && null !== $current->transform) {
                    $operations[] = ['type' => 'pop-transform'];
                }
                foreach ($effects as $effect) {
                    $operations[] = ['type' => 'pop-'.$effect['type']];
                }
                if (null !== $current->mask) {
                    $operations[] = ['type' => 'pop-mask'];
                }
                if ($opacity < 1) {
                    $operations[] = ['type' => 'pop-opacity'];
                }
                if (null !== $current->transform && !$canvasRoot) {
                    $operations[] = ['type' => 'pop-transform'];
                }
                $group = [$current, \count($operations), $popStart, $groupFilters[spl_object_id($current)] ?? []];
            } elseif (!PaintOrder::isHidden($current)) {
                if ('background' === $step['type']) {
                    if ('ellipsis' === ($current->style['text-overflow'] ?? 'clip')) {
                        $ellipsis ??= new \WeakMap();
                        ($this->ellipses ??= new EllipsisPainter($this->textMeasurer))->plan($current, $ellipsis, $this->truncations ??= new \WeakMap(), $prefixBytes, $prefixQueries, $clustersRemaining, $steps, $stepIndex, $markers, $lastSteps, $layerStarts);
                    }
                    if (!self::clippedAway($step)) {
                        $this->backgrounds->paint($textMask, self::paintedBox($current), $operations, null, null !== $canvas && $current->node === $canvas['fragment']->node && null === $current->pseudoElement);
                    }
                } elseif ('outline' === $step['type']) {
                    $this->outline($current, $operations, $step['parts'] ?? [$current], $step['floats'] ?? []);
                } elseif ('scrollbar' === $step['type']) {
                    $this->scrollbars($current, $operations);
                } elseif (isset($step['image-map-box']) || isset($ellipsis[$current]) || !self::clippedAway($step)) {
                    $annotation = null;
                    $this->content($current, $operations, $step['vertical-align'], $step['baseline-shift'], true, $ellipsis[$current] ?? null, $embeddedPaintRange, $step['image-map-box'] ?? null, $annotation);
                    if (null !== $annotation && isset($step['image-map-clips'])) {
                        $this->imageMap($step, $annotation, $activeClips, $operations);
                    }
                }
            }
            if (null !== $forcedStart) {
                for ($index = $forcedStart, $end = \count($operations); $index < $end; ++$index) {
                    if (null === $embeddedPaintRange || $index < $embeddedPaintRange[0] || $index >= $embeddedPaintRange[1]) {
                        $operations[$index]['forced-color-adjust'] = 'none';
                    }
                }
            }
            if (null !== $canvasPaintRange) {
                for ($index = $canvasPaintRange[0]; $index < $canvasPaintRange[1]; ++$index) {
                    if ('none' === ($canvas['fragment']->style['forced-color-adjust'] ?? null)) {
                        $operations[$index]['forced-color-adjust'] = 'none';
                    } else {
                        unset($operations[$index]['forced-color-adjust']);
                    }
                }
            }
            $this->markers($markers[$stepIndex] ?? [], $activeClips, $operations);
        }
        $this->clips($activeClips, [], $operations);

        return new DisplayList(PaintColors::resolve($operations, $this->preferredColorScheme));
    }

    /** Whether a context continues the group of the line part of an inline box that ended just before it */
    private static function continuesGroup(Fragment $previous, Fragment $next): bool
    {
        return $previous !== $next && null !== $next->node && $previous->node === $next->node && $previous->pseudoElement === $next->pseudoElement
            && 'inline' === ($previous->style['display'] ?? null) && 'inline' === ($next->style['display'] ?? null)
            && null === $previous->transform && null === $next->transform && null === $previous->mask && null === $next->mask
            && ($previous->style['opacity'] ?? '1') === ($next->style['opacity'] ?? '1') && ($previous->style['filter'] ?? 'none') === ($next->style['filter'] ?? 'none')
            && ($previous->style['color'] ?? null) === ($next->style['color'] ?? null);
    }

    /**
     * Like Chrome, an inline box paints its background, its borders and its shadow over its content area, the box of its
     * client rects, not over its line height.
     */
    private static function paintedBox(Fragment $fragment): Fragment
    {
        if (null !== $fragment->text || !isset($fragment->style['-renderer-content-area']) || !self::paintsBox($fragment->style)) {
            return $fragment;
        }
        $area = LineMetrics::contentArea($fragment, $fragment->bounds, true);

        return $area === $fragment->bounds ? $fragment : $fragment->with($area);
    }

    /**
     * Whether a box paints a background, a border or a shadow.
     *
     * @param array<string, string> $style
     */
    private static function paintsBox(array $style): bool
    {
        if (InlineFormatting::paintsBackground($style) || InlineFormatting::castsShadow($style)) {
            return true;
        }
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            if (!\in_array($style['border-'.$edge.'-style'] ?? $style['border-style'] ?? 'solid', ['none', 'hidden'], true) && 0.0 < (float) ($style['border-'.$edge.'-width'] ?? $style['border-width'] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The box an outline goes around. Like Chrome's, that of an inline box spans its content area and the atomic inlines
     * in it, which its line can align above or below that area; an inline box with neither, empty on an empty line,
     * has no outline.
     */
    private static function outlineBox(Fragment $fragment): ?Rect
    {
        if (!self::holdsInlineContent($fragment)) {
            return $fragment->bounds;
        }
        $area = LineMetrics::contentArea($fragment, $fragment->bounds, true);
        [$left, $top, $right, $bottom] = 0.0 === $area->width && 0.0 === $area->height ? [\INF, \INF, -\INF, -\INF] : [$area->x, $area->y, $area->x + $area->width, $area->y + $area->height];
        $pending = $fragment->children;
        while (null !== $child = array_pop($pending)) {
            if (null !== $child->text || null !== $child->topLayer || 'line-break' === ($child->style['display'] ?? null) || 'none' !== ($child->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($child->style)) {
                continue;
            }
            if (self::holdsInlineContent($child)) {
                array_push($pending, ...$child->children);
                continue;
            }
            $left = min($left, $child->bounds->x);
            $top = min($top, $child->bounds->y);
            $right = max($right, $child->bounds->x + $child->bounds->width);
            $bottom = max($bottom, $child->bounds->y + $child->bounds->height);
        }

        return \INF === $left ? null : new Rect($left, $top, $right - $left, $bottom - $top);
    }

    /**
     * Whether a fragment is an inline box whose content lies on its line, not an atomic inline.
     */
    private static function holdsInlineContent(Fragment $fragment): bool
    {
        $display = $fragment->style['display'] ?? null;

        return ('inline' === $display || str_starts_with($display ?? '', 'ruby')) && null === $fragment->image && null === $fragment->content
            && '1' !== ($fragment->style['-renderer-replaced'] ?? null) && '1' !== ($fragment->style['-renderer-atomic-inline'] ?? null);
    }

    /**
     * @param list<Fragment> $parts  The parts of the box, those of an inline box on its lines
     * @param list<Fragment> $floats The floats in an inline box, which its outline goes around too
     */
    private function outline(Fragment $fragment, array &$operations, array $parts, array $floats): void
    {
        $x = $fragment->outline->widthX;
        $y = $fragment->outline->widthY;
        $offsetX = $fragment->outline->offsetX;
        $offsetY = $fragment->outline->offsetY;
        $boxes = self::joinedOnLines(array_values(array_filter(\array_map(self::outlineBox(...), $parts))), $offsetX);
        foreach ($floats as $float) {
            $boxes[] = $float->bounds;
        }
        foreach ($boxes as $box) {
            if (null !== $bounds = OutlineGeometry::outer($box, $x, $y, $offsetX, $offsetY, $fragment->outline->ring)) {
                $this->outlineRing($fragment, $box, $bounds, $operations);
            }
        }
    }

    /**
     * Like Chrome, which draws the outline of the parts of an inline box as one contour, the parts on one line that touch
     * once the outline offset moved their edges out are one box, and so are those that touch with an offset that moves
     * the edges in, such as that of an auto outline.
     *
     * @param list<Rect> $boxes
     *
     * @return list<Rect>
     */
    private static function joinedOnLines(array $boxes, float $offset): array
    {
        $joined = [];
        foreach ($boxes as $box) {
            foreach ($joined as $index => $other) {
                if ($other->y === $box->y && $other->height === $box->height && max($other->x, $box->x) - min($other->x + $other->width, $box->x + $box->width) <= max(0.0, 2 * $offset)) {
                    $left = min($other->x, $box->x);
                    $joined[$index] = new Rect($left, $box->y, max($other->x + $other->width, $box->x + $box->width) - $left, $box->height);
                    continue 2;
                }
            }
            $joined[] = $box;
        }

        return $joined;
    }

    private function outlineRing(Fragment $fragment, Rect $box, Rect $bounds, array &$operations): void
    {
        $style = $fragment->style;
        $x = $fragment->outline->widthX;
        $y = $fragment->outline->widthY;
        $color = CurrentColor::resolve($style['outline-color'] ?? 'currentcolor', $style['color'] ?? 'black');
        // An auto outline is solid, as wide as LayoutEngine::outlineGeometry() made it whatever its width says
        $auto = 'auto' === ($style['outline-style'] ?? '');
        $lineStyle = $auto ? 'solid' : $style['outline-style'];
        $operation = ['type' => 'border', 'x' => $bounds->x, 'y' => $bounds->y, 'width' => $bounds->width, 'height' => $bounds->height, 'color' => $color, 'thickness' => max($x, $y), 'style' => $lineStyle];
        if (!$auto && isset(Length::LINE_WIDTHS[strtolower($style['outline-width'] ?? '')])) {
            $operation['width-keyword'] = strtolower($style['outline-width']);
        }
        // Like Chrome, the ring of an auto outline goes round corners of 3px where it runs across its edge, round those of
        // the box moved out by its offset when they are larger
        if ($fragment->outline->ring) {
            $operation['radii'] = self::ringRadii($fragment, $box, $box->x - $bounds->x - 1.0);
        }
        if ($x !== $y) {
            $operation['sides'] = [];
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $operation['sides'][$side] = ['thickness' => \in_array($side, ['left', 'right'], true) ? $x : $y, 'color' => $color, 'style' => $lineStyle];
            }
        }
        $operations[] = $operation;
    }

    /**
     * The radii of the outer edge of an auto ring around a box, one pixel out of the edge it runs across, $offset out of
     * the box: those of the box moved out by the offset, of 3px at least.
     *
     * @return list<array{float, float}>
     */
    private static function ringRadii(Fragment $fragment, Rect $box, float $offset): array
    {
        $radii = $box == $fragment->bounds ? RoundedRectangle::radii($fragment, $box) : [];

        return \array_map(static fn (array $radius): array => [1.0 + max(3.0, $radius[0] > 0 ? $radius[0] + $offset : 0.0), 1.0 + max(3.0, $radius[1] > 0 ? $radius[1] + $offset : 0.0)], $radii ?: array_fill(0, 4, [0.0, 0.0]));
    }

    private function scrollbars(Fragment $fragment, array &$operations): void
    {
        $scroll = $fragment->scroll;
        if (null === $scroll) {
            return;
        }
        $regions = ScrollbarGeometry::regions($fragment);
        $colors = [null, null];
        $tokens = ValueTokenizer::split($fragment->style['scrollbar-color'] ?? 'auto');
        if (2 === \count($tokens)) {
            foreach ($tokens as $index => $token) {
                $color = ColorValue::parse(CurrentColor::replace($token, $fragment->style['color'] ?? 'black'));
                $colors[$index] = \is_array($color) ? $color : null;
            }
        }
        $thin = 'thin' === ($fragment->style['scrollbar-width'] ?? 'auto');
        foreach ([false, true] as $vertical) {
            if ($vertical ? !$scroll->verticalBar : !$scroll->horizontalBar) {
                continue;
            }
            if (!isset($regions[$vertical ? 'y' : 'x'])) {
                continue;
            }
            $track = $regions[$vertical ? 'y' : 'x'];
            [$thumb] = ScrollbarGeometry::thumb($track, $scroll, $vertical, $this->layoutMetrics);
            $rect = static fn (Rect $rect): array => ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height];
            $operations[] = ['type' => 'scrollbar', 'axis' => $vertical ? 'y' : 'x', 'track' => $rect($track), 'thumb' => $rect($thumb), 'thin' => $thin, 'thumb-color' => $colors[0], 'track-color' => $colors[1]];
        }
    }

    /**
     * Whether a step would only draw outside one of its clips: its ink is then left out of the display list.
     */
    private static function clippedAway(array $step): bool
    {
        $fragment = $step['fragment'];
        $style = $fragment->style;
        if ([] === $step['clips'] || null !== $fragment->shadows || null !== $fragment->borderImage || null !== $fragment->fieldset || null !== $fragment->content || null !== $fragment->image || null !== $fragment->pseudoElement
            || 'content' === $step['type'] && null === $fragment->text
            || $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName)) {
            return false;
        }
        // Glyphs and text decorations reach past their box by less than its font size or line height, and backends move text by its baseline shift
        $reach = 'content' === $step['type'] ? max((float) ($style['font-size'] ?? 16), (float) ($style['line-height'] ?? 0), 16.0) + abs($step['baseline-shift']) : 0.0;
        $bounds = $fragment->bounds;
        foreach ($step['clips'] as $clip) {
            if ($clip['matrix'] !== $step['matrix']) {
                continue;
            }
            $rect = $clip['rect'];
            if ($clip['clip-y'] && ($bounds->y + $bounds->height + $reach <= $rect->y || $bounds->y - $reach >= $rect->y + $rect->height)
                || $clip['clip-x'] && ($bounds->x + $bounds->width + $reach <= $rect->x || $bounds->x - $reach >= $rect->x + $rect->width)) {
                return true;
            }
        }

        return false;
    }

    private function clips(array &$active, array $next, array &$operations): void
    {
        $common = 0;
        for ($count = min(\count($active), \count($next)); $common < $count && $active[$common]['owner'] === $next[$common]['owner']; ++$common) {
        }
        for ($index = \count($active) - 1; $index >= $common; --$index) {
            $operations[] = ['type' => 'pop-clip'];
        }
        for ($index = $common, $count = \count($next); $index < $count; ++$index) {
            $rect = $next[$index]['rect'];
            $operations[] = ['type' => 'push-clip', 'x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'clip-x' => $next[$index]['clip-x'], 'clip-y' => $next[$index]['clip-y']] + (isset($next[$index]['radii']) ? ['radii' => $next[$index]['radii']] : []);
        }
        $active = $next;
    }

    private function textMask(Fragment $fragment): array
    {
        $identity = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $root = $fragment->transform ?? $identity;
        $origin = Transform::inversePoint($root, 0.0, 0.0);
        $horizontal = Transform::inversePoint($root, 1.0, 0.0);
        $vertical = Transform::inversePoint($root, 0.0, 1.0);
        if (null === $origin || null === $horizontal || null === $vertical) {
            return [];
        }
        $inverse = [$horizontal[0] - $origin[0], $horizontal[1] - $origin[1], $vertical[0] - $origin[0], $vertical[1] - $origin[1], $origin[0], $origin[1]];
        $excluded = new \SplObjectStorage();
        $visit = static function (Fragment $current, bool $outside = false) use (&$visit, $excluded, $fragment): void {
            $outside = $outside || ($current !== $fragment && null !== $current->topLayer);
            if ($outside) {
                $excluded[$current] = true;
            }
            foreach ($current->children as $child) {
                $visit($child, $outside);
            }
        };
        $visit($fragment);
        // The closure holds itself: release it without the cycle collector
        $visit = null;
        $mask = [];
        foreach (PaintOrder::build($fragment) as $step) {
            $current = $step['fragment'];
            if ('content' !== $step['type'] || null === $current->text || isset($excluded[$current]) || PaintOrder::isHidden($current)) {
                continue;
            }
            $draw = [];
            $this->content($current, $draw, $step['vertical-align'], $step['baseline-shift'], false);
            foreach ($draw as $operation) {
                if ('text' !== $operation['type']) {
                    continue;
                }
                $operation['matrix'] = Geometry::multiply($inverse, $step['matrix']);
                $operation['clips'] = [];
                foreach ($step['clips'] as $clip) {
                    $rect = $clip['rect'];
                    $operation['clips'][] = ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height, 'clip-x' => $clip['clip-x'], 'clip-y' => $clip['clip-y'], 'matrix' => Geometry::multiply($inverse, $clip['matrix'])] + (isset($clip['radii']) ? ['radii' => $clip['radii']] : []);
                }
                $mask[] = $operation;
            }
        }

        return $mask;
    }

    private function content(Fragment $fragment, array &$operations, ?string $verticalAlign = null, float $baselineShift = 0.0, bool $selection = true, ?array $elision = null, ?array &$embeddedPaintRange = null, ?Rect $imageMapBox = null, ?array &$annotation = null): void
    {
        // The blank content of a frame draws nothing: its document goes in the box of the frame
        if (null !== $fragment->content && !(0 === $fragment->content->displayList->count() && $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName))) {
            if (null === $fragment->surfaceBackground && null !== $fragment->content->background) {
                $surface = $fragment->getPaddingBox();
                $operations[] = ['type' => 'rectangle', 'x' => $surface->x, 'y' => $surface->y, 'width' => $surface->width, 'height' => $surface->height, 'color' => $fragment->content->background];
            }
            array_push($operations, ...EmbeddedDocuments::place($fragment->content->displayList, $fragment->getContentBox(), $fragment->content->clipToBounds));
        }
        if (null === $fragment->pseudoElement && null === $fragment->content && $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName) && null !== $this->embedded && null !== $display = ($this->embedded)($fragment)) {
            $start = \count($operations);
            array_push($operations, ...EmbeddedDocuments::place($display, $fragment->getContentBox()));
            $embeddedPaintRange = [$start, \count($operations)];
        }
        $rect = $fragment->bounds;
        $geometry = ['x' => $rect->x, 'y' => $rect->y, 'width' => $rect->width, 'height' => $rect->height];
        $style = $fragment->style;
        $color = CurrentColor::resolve($style['color'] ?? 'black', 'black');
        if (null !== $fragment->image) {
            $operation = ['type' => 'image/svg+xml' === $fragment->image->mimeType ? 'svg' : 'image', ...$geometry, 'data' => $fragment->image->data, 'mime-type' => $fragment->image->mimeType, 'color' => $color, ...BackgroundPainter::imagePolicy($style)];
            if (null !== $href = $this->link($fragment)) {
                $operation['href'] = $href;
            }
            if ($fragment->node instanceof \Dom\Element) {
                $regions = [];
                foreach (ImageMap::areas($fragment->node) as $area) {
                    if (null !== $region = ImageMap::region($area, $this->layoutMetrics)) {
                        $href = $area->getAttribute('href');
                        $region['href'] = null === $href ? null : UrlResolver::resolve($href, $this->baseOf($area));
                        $regions[] = $region;
                    }
                }
                if ($regions) {
                    $operation['image-map'] = $regions;
                    $box = $imageMapBox ?? $rect;
                    $annotation = ['type' => 'image-map', 'x' => $box->x, 'y' => $box->y, 'width' => $box->width, 'height' => $box->height, 'regions' => $regions];
                    if (isset($operation['href'])) {
                        $annotation['href'] = $operation['href'];
                    }
                    if (null !== $imageMapBox && $imageMapBox != $rect) {
                        $operation['image-map-bounds'] = ['x' => $imageMapBox->x, 'y' => $imageMapBox->y, 'width' => $imageMapBox->width, 'height' => $imageMapBox->height];
                    }
                }
            }
            $operations[] = $operation;
        }
        if (null !== $fragment->text) {
            if (isset($style['-renderer-text-advance'])) {
                $geometry['width'] = (float) $style['-renderer-text-advance'];
                $geometry['y'] += (float) $style['-renderer-text-paint-offset'];
                $geometry['height'] = (float) $style['-renderer-text-paint-height'];
            }
            // A ruby run spread over its pair reaches past its glyphs
            if (isset($style['-renderer-text-insets'])) {
                [$inset, $outset] = \array_map(\floatval(...), explode(' ', $style['-renderer-text-insets']));
                $geometry['x'] += $inset;
                $geometry['width'] = max(0.0, $geometry['width'] - $inset - $outset);
            }
            $fill = CurrentColor::resolve($style['-webkit-text-fill-color'] ?? 'currentColor', $color);
            $thickness = $style['text-decoration-thickness'] ?? 'auto';
            $thickness = \in_array($thickness, ['auto', 'from-font'], true) ? $thickness : max(0.0, (float) $thickness);
            $weight = $style['font-weight'] ?? 400;
            $weight = is_numeric($weight) ? $weight + 0 : (int) $weight;
            if (\is_float($weight) && $weight >= \PHP_INT_MIN && $weight < -(float) \PHP_INT_MIN && floor($weight) === $weight) {
                $weight = (int) $weight;
            }
            $operation = [
                'type' => 'text',
                ...$geometry,
                'text' => $fragment->text,
                'color' => $fill,
                'font-family' => $style['font-family'] ?? 'sans-serif',
                'font-size' => (float) ($style['font-size'] ?? 16),
                'font-weight' => $weight,
                'font-style' => $style['font-style'] ?? 'normal',
                'text-decoration-line' => $style['text-decoration-line'] ?? $style['text-decoration'] ?? 'none',
                'text-decoration-style' => $style['text-decoration-style'] ?? 'solid',
                'text-decoration-color' => CurrentColor::resolve(
                    $style['text-decoration-color'] ?? 'currentColor',
                    $color,
                ),
                'text-decoration-thickness' => $thickness,
                'direction' => $style['direction'] ?? 'ltr',
                'vertical-align' => $verticalAlign ?? 'baseline',
                'baseline-shift' => $baselineShift,
                'baseline' => $rect->y + (float) ($style['-renderer-baseline'] ?? (float) ($style['font-size'] ?? 16) * 0.8),
            ];
            if ('marker' === $fragment->pseudoElement) {
                $operation['pseudo-element'] = 'marker';
            }
            if (null !== $href = $this->link($fragment)) {
                $operation['href'] = $href;
            }
            foreach (['font-variant-caps', 'font-variant-numeric', 'font-variant-position'] as $property) {
                if ('normal' !== ($style[$property] ?? 'normal')) {
                    $operation[$property] = $style[$property];
                }
            }
            foreach (['letter-spacing', 'word-spacing'] as $property) {
                if (0.0 !== ($spacing = (float) ($style[$property] ?? 0))) {
                    $operation[$property] = $spacing;
                }
            }
            if ($selection && $fragment->shadows?->text && '' !== $operation['text']) {
                $source = $operation;
                if (null !== $fragment->run?->caretPositions) {
                    $source['caret-positions'] = $fragment->run->caretPositions;
                }
                if (null !== $elision) {
                    $source['clips'] = [['x' => $elision[0], 'y' => $rect->y, 'width' => max(0.0, $elision[1] - $elision[0]), 'height' => $rect->height, 'clip-x' => true, 'clip-y' => false, 'matrix' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]]];
                }
                $operations[] = ['type' => 'text-shadow', ...$geometry, 'source' => $source, 'layers' => BackgroundPainter::shadowLayers($fragment->shadows->text, $style)];
            }
            if (null !== $elision) {
                $operations[] = ['type' => 'push-clip', 'x' => $elision[0], 'y' => $rect->y, 'width' => max(0.0, $elision[1] - $elision[0]), 'height' => $rect->height, 'clip-y' => false];
            }
            if ($selection) {
                $this->text($fragment, $operation, $operations);
            } elseif ('' !== $operation['text']) {
                $operations[] = $operation;
            }
            if (null !== $elision) {
                $operations[] = ['type' => 'pop-clip'];
            }
        }
    }

    private function link(Fragment $fragment): ?string
    {
        $element = $fragment->node instanceof \Dom\Element ? $fragment->node : $fragment->node?->parentElement;
        $link = $element?->closest('a[href], area[href]');

        return null === $link ? null : UrlResolver::resolve($link->getAttribute('href'), $this->baseOf($link));
    }

    private function baseOf(\Dom\Element $element): string
    {
        return $this->bases[spl_object_id($element->ownerDocument)."\0".$element->baseURI] ??= UrlResolver::baseOf($element);
    }

    private function text(Fragment $fragment, array $operation, array &$operations): void
    {
        $run = $fragment->run;
        $selection = $run?->selection;
        if (null === $selection) {
            if ('' !== $operation['text']) {
                $operations[] = $operation;
            }

            return;
        }
        preg_match_all('/\X/u', $operation['text'], $matches);
        $graphemes = $matches[0];
        $count = \count($graphemes);
        $font = new FontStyle($operation['font-family'], $operation['font-size'], $operation['height'], $operation['font-weight'], $operation['direction'], $operation['font-style'], $operation['letter-spacing'] ?? 0.0, $operation['word-spacing'] ?? 0.0, $operation['font-variant-caps'] ?? 'normal', $operation['font-variant-numeric'] ?? 'normal', $operation['font-variant-position'] ?? 'normal');
        $measured = null === $run->caretPositions ? $this->textMeasurer->measure($operation['text'], $font)->caretPositions : null;
        $explicit = $run->caretPositions ?? $measured;
        $prefixes = $explicit ?? [0 => 0.0, $count => $operation['width']];
        $at = function (int $offset) use (&$prefixes, $graphemes, $font): float {
            return $prefixes[$offset] ??= $this->textMeasurer->measure(implode('', \array_slice($graphemes, 0, $offset)), $font)->width;
        };
        $first = max(0, min($count, $run->toDisplay(min($selection->anchor, $selection->focus))));
        $last = max(0, min($count, $run->toDisplay(max($selection->anchor, $selection->focus))));
        $scheme = ColorScheme::used($fragment->style['color-scheme'] ?? 'normal', $this->preferredColorScheme);
        $computedColor = CurrentColor::resolve($fragment->style['color'] ?? $operation['color'], $operation['color']);
        $foreground = $this->selectionColor($selection->foreground, $scheme, $computedColor);
        $background = $this->selectionColor($selection->background, $scheme, $computedColor);
        if ($first < $last) {
            $operations[] = ['type' => 'rectangle', 'x' => $operation['x'] + min($at($first), $at($last)), 'y' => $operation['y'], 'width' => abs($at($last) - $at($first)), 'height' => $operation['height'], 'color' => $background];
            if (0 === $first && $last === $count) {
                $operations[] = array_replace($operation, ['color' => $foreground]);
            } elseif (null !== $explicit && array_is_list($explicit) && \count($explicit) === $count + 1) {
                $left = min($at($first), $at($last));
                $right = max($at($first), $at($last));
                if ($left === $right) {
                    $operations[] = $operation;
                } else {
                    $runLeft = min(0.0, min($explicit));
                    $runRight = max($operation['width'], max($explicit));
                    // Partition visual space, preserving outer ink and complete shaping context without alpha overdraw.
                    foreach ([[$runLeft, $left, false], [$left, $right, true], [$right, $runRight, false]] as [$from, $to, $selected]) {
                        if ($to > $from) {
                            $operations[] = ['type' => 'push-clip', 'x' => $operation['x'] + $from, 'y' => $operation['y'], 'width' => $to - $from, 'height' => $operation['height'], 'clip-left' => $from > $runLeft, 'clip-right' => $to < $runRight, 'clip-y' => false];
                            $operations[] = array_replace($operation, ['color' => $selected ? $foreground : $operation['color']]);
                            $operations[] = ['type' => 'pop-clip'];
                        }
                    }
                }
            } else {
                foreach ([[0, $first, false], [$first, $last, true], [$last, $count, false]] as [$from, $to, $selected]) {
                    if ($from < $to) {
                        $operations[] = array_replace($operation, ['x' => $operation['x'] + min($at($from), $at($to)), 'width' => abs($at($to) - $at($from)), 'text' => implode('', \array_slice($graphemes, $from, $to - $from)), 'color' => $selected ? $foreground : $operation['color']]);
                    }
                }
            }
        } elseif ('' !== $operation['text']) {
            $operations[] = $operation;
        }
        if (null !== $caret = CaretGeometry::bounds($fragment, $this->textMeasurer, $this->layoutMetrics)) {
            $color = $fragment->style['caret-color'] ?? $computedColor;
            $color = 'auto' === $color ? $computedColor : $this->selectionColor($color, $scheme, $computedColor);
            $operation = ['type' => 'caret', 'x' => $caret->x, 'y' => $caret->y, 'width' => $caret->width, 'height' => $caret->height, 'color' => $color];
            if ('auto' !== ($shape = $fragment->style['caret-shape'] ?? 'auto')) {
                $operation['shape'] = 'underscore' === $shape ? 'underline' : $shape;
            }
            if ('manual' === ($fragment->style['caret-animation'] ?? 'auto')) {
                $operation['blink'] = false;
            }
            $operations[] = $operation;
        }
    }

    private function selectionColor(string $value, string $scheme, string $current): string
    {
        $resolved = ColorValue::parse($value, $scheme, static fn (string $color) => 'currentcolor' === $color ? ColorValue::parse($current, $scheme) : null);

        return \is_array($resolved) ? ColorValue::stringify($resolved) : $current;
    }

    private function imageMap(array $step, array $annotation, array &$activeClips, array &$operations): void
    {
        $relative = null;
        if ($step['matrix'] !== $step['image-map-matrix']) {
            $origin = Transform::inversePoint($step['matrix'], 0.0, 0.0);
            $horizontal = Transform::inversePoint($step['matrix'], 1.0, 0.0);
            $vertical = Transform::inversePoint($step['matrix'], 0.0, 1.0);
            if (null === $origin || null === $horizontal || null === $vertical) {
                return;
            }
            $inverse = [$horizontal[0] - $origin[0], $horizontal[1] - $origin[1], $vertical[0] - $origin[0], $vertical[1] - $origin[1], $origin[0], $origin[1]];
            $relative = Geometry::multiply($inverse, $step['image-map-matrix']);
        }
        $this->clips($activeClips, $step['image-map-clips'], $operations);
        if (null !== $relative) {
            $operations[] = ['type' => 'push-transform', 'matrix' => $relative];
        }
        $operations[] = $annotation;
        if (null !== $relative) {
            $operations[] = ['type' => 'pop-transform'];
        }
    }

    /** @param list<array{Fragment, array}> $markers */
    private function markers(array $markers, array &$activeClips, array &$operations): void
    {
        foreach ($markers as [$marker, $clips]) {
            $this->clips($activeClips, $clips, $operations);
            $start = \count($operations);
            $embeddedPaintRange = null;
            $this->content($marker, $operations, null, 0.0, true, null, $embeddedPaintRange);
            if ('none' === ($marker->style['forced-color-adjust'] ?? null)) {
                for ($index = $start, $end = \count($operations); $index < $end; ++$index) {
                    if (null === $embeddedPaintRange || $index < $embeddedPaintRange[0] || $index >= $embeddedPaintRange[1]) {
                        $operations[$index]['forced-color-adjust'] = 'none';
                    }
                }
            }
        }
    }
}
