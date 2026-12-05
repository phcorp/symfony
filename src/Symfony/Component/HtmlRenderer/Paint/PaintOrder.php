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

use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Containment;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class PaintOrder
{
    /**
     * The matrices, alignments and subtree summaries of the fragments while a painter builds its steps, so that subtrees it would leave out are never collected.
     *
     * @var array{array<int, array{float, float, float, float, float, float}>, array<int, array>, array<int, array{float, float, float, float, bool, bool}|null>, array<int, true>}|null
     */
    private static ?array $pruning = null;

    public static function isHidden(Fragment $fragment): bool
    {
        $visibility = $fragment->style['visibility'] ?? 'visible';

        // Collapsed ordinary row groups retain their own zero-height background effects.
        // Their collapsed tracks and cell contents are handled by table layout.
        return 'hidden' === $visibility || 'collapse' === $visibility && 'table-row-group' !== ($fragment->style['display'] ?? 'block');
    }

    /**
     * Painters can leave out the subtrees whose steps they would all drop as clipped away: in their place, one step of type "pruned" per list keeps the clips that the painter pushes and pops.
     *
     * @return list<array{type: string, fragment: Fragment, clips: array, matrix: array{float, float, float, float, float, float}, vertical-align: ?string, baseline-shift: float, stacking-level?: int, image-map-box?: Rect, image-map-matrix?: array{float, float, float, float, float, float}, image-map-clips?: array}>
     */
    public static function build(Fragment $root, bool $pruneClipped = false): array
    {
        $matrices = $alignments = $topLayers = $truncated = [];
        $identity = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        // Depth first and in document order, so that top layers of the same level keep their order
        $stack = [[$root, $identity, null, 0.0, null, false]];
        while ($stack) {
            [$fragment, $matrix, $script, $shift, $imageMap, $ellipsis] = array_pop($stack);
            if (null !== $fragment->topLayer) {
                $matrix = $identity;
                $topLayers[] = $fragment;
                $script = null;
                $shift = 0.0;
            }
            if (null !== $fragment->transform) {
                $matrix = Geometry::multiply($matrix, $fragment->transform);
            }
            $id = spl_object_id($fragment);
            $matrices[$id] = $matrix;
            $alignment = $fragment->style['vertical-align'] ?? 'baseline';
            if ('baseline' !== $alignment && \in_array($alignment, ['super', 'sub', 'top', 'bottom', 'middle', 'text-top', 'text-bottom'], true) && (\in_array($alignment, ['super', 'sub'], true) || !\in_array($script, ['super', 'sub'], true))) {
                $script = $alignment;
            }
            $shift += (float) ($fragment->style['-renderer-baseline-shift'] ?? 0);
            $alignment = [$script, $shift];
            if (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && 'img' === $fragment->node->localName && 'http://www.w3.org/1999/xhtml' === $fragment->node->namespaceURI && $fragment->node->hasAttribute('usemap')) {
                if (null === $imageMap || $imageMap[0] !== $fragment->node || null === $fragment->image) {
                    $imageMap = [$fragment->node, $fragment];
                }
                $alignment[] = $imageMap[1];
            }
            $alignments[$id] = $alignment;
            // Ellipses paint text whose box lies outside its clips
            if ($ellipsis = $ellipsis || 'ellipsis' === ($fragment->style['text-overflow'] ?? 'clip')) {
                $truncated[$id] = true;
            }
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = [$child, $matrix, $script, $shift, $imageMap, $ellipsis];
            }
        }
        self::$pruning = $pruneClipped ? [$matrices, $alignments, [], $truncated] : null;
        try {
            $steps = null === $root->topLayer ? self::context($root, [], [], []) : [];
            usort($topLayers, static fn (Fragment $first, Fragment $second): int => [$first->topLayer, 'backdrop' === $first->pseudoElement ? 0 : 1] <=> [$second->topLayer, 'backdrop' === $second->pseudoElement ? 0 : 1]);
            foreach ($topLayers as $layer) {
                array_push($steps, ...self::context($layer, [], [], []));
            }
        } finally {
            self::$pruning = null;
        }
        $imageMaps = null;
        foreach ($steps as &$step) {
            $step['matrix'] = $matrices[$id = spl_object_id($step['fragment'])];
            [$step['vertical-align'], $step['baseline-shift']] = $alignments[$id];
            foreach ($step['clips'] as &$clip) {
                $clip['matrix'] = $matrices[spl_object_id($clip['owner'])];
            }
            unset($clip);
            if (isset($alignments[$id][2])) {
                $owner = $alignments[$id][2];
                $step['image-map-box'] = $owner->bounds;
                $step['image-map-matrix'] = $matrices[spl_object_id($owner)];
                if ('background' === $step['type'] && $step['fragment'] === $owner) {
                    $imageMaps ??= new \SplObjectStorage();
                    $imageMaps[$owner] = $step['clips'];
                }
                if ('content' === $step['type'] && null !== $step['fragment']->image && null !== $imageMaps && isset($imageMaps[$owner])) {
                    $step['image-map-clips'] = $imageMaps[$owner];
                }
            }
        }
        unset($step);

        return $steps;
    }

    public static function point(array $step, float $x, float $y): ?array
    {
        $point = Transform::inversePoint($step['matrix'], $x, $y);
        if (null === $point) {
            return null;
        }
        foreach ($step['clips'] as $clip) {
            $bounds = $clip['rect'];
            $local = Transform::inversePoint($clip['matrix'], $x, $y);
            if (null === $local || $clip['clip-x'] && ($local[0] < $bounds->x || $local[0] >= $bounds->x + $bounds->width) || $clip['clip-y'] && ($local[1] < $bounds->y || $local[1] >= $bounds->y + $bounds->height) || isset($clip['radii']) && !RoundedRectangle::contains($bounds, $clip['radii'], $local[0], $local[1])) {
                return null;
            }
        }

        return $point;
    }

    private static function context(Fragment $root, array $clips, array $path, array $levels, array $absoluteClips = [], array $fixedClips = []): array
    {
        $inside = self::clips($root, $clips);
        $fixedContext = Containment::fixed($root->style);
        if ('static' !== ($root->style['position'] ?? 'static') || $fixedContext) {
            $absoluteClips = $inside;
        } else {
            $absoluteClips = self::clip($root, $absoluteClips);
        }
        if ($fixedContext) {
            $fixedClips = $inside;
        } else {
            $fixedClips = self::clip($root, $fixedClips);
        }
        $flow = ['block' => [], 'float' => [], 'inline' => []];
        $outlines = [];
        if (self::hasContent($root)) {
            $flow['inline'][] = self::step('content', $root, $inside);
        }
        $layers = [];
        $order = -1;
        foreach ($root->children as $child) {
            $order = $child->paintOrder ?? ($child->children ? self::firstOrder($child) : null) ?? $order + 1e-6;
            self::collect($child, 'table-border' === $child->pseudoElement ? $clips : $inside, [...$path, $order], $levels, $root->style['display'] ?? 'block', $flow, $layers, $outlines, $absoluteClips, $fixedClips);
        }
        usort($layers, static fn (array $first, array $second): int => StackingOrder::compare($first['key'], $second['key']));
        $out = [self::step('context-enter', $root, $clips), self::step('background', $root, $clips)];
        foreach ($layers as $layer) {
            if ($layer['z'] < 0) {
                array_push($out, ...self::layer($layer));
            }
        }
        foreach ($flow as $steps) {
            array_push($out, ...$steps);
        }
        // CSS 2.2 Appendix E permits outlines here, before positioned layers (steps 7–9).
        // https://www.w3.org/TR/CSS22/zindex.html
        array_push($out, ...$outlines);
        if (self::hasOutline($root)) {
            $out[] = self::step('outline', $root, $clips);
        }
        foreach ($layers as $layer) {
            if ($layer['z'] >= 0) {
                array_push($out, ...self::layer($layer));
            }
        }
        if ($root->scroll?->horizontalBar || $root->scroll?->verticalBar) {
            $out[] = self::step('scrollbar', $root, $clips);
        }
        $out[] = self::step('context-exit', $root, $clips);

        return $out;
    }

    private static function collect(Fragment $fragment, array $clips, array $path, array $levels, string $parentDisplay, array &$flow, array &$layers, array &$outlines, array $absoluteClips, array $fixedClips): void
    {
        if (null !== $fragment->topLayer) {
            return;
        }
        $style = $fragment->style;
        if ('absolute' === ($style['position'] ?? 'static')) {
            $clips = $absoluteClips;
        } elseif ('fixed' === ($style['position'] ?? 'static')) {
            $clips = $fixedClips;
        }
        $positioned = 'static' !== ($style['position'] ?? 'static');
        $flexItem = \in_array($parentDisplay, ['flex', 'inline-flex', 'grid', 'inline-grid'], true);
        $hasZ = isset($style['z-index']) && 'auto' !== $style['z-index'];
        $z = ($positioned || $flexItem) && $hasZ ? (int) $style['z-index'] : 0;
        $context = null !== $fragment->mask || null !== $fragment->transform || $positioned && $hasZ || $flexItem && $hasZ || \in_array($style['position'] ?? 'static', ['fixed', 'sticky'], true)
            || (float) ($style['opacity'] ?? 1) < 1 || 'isolate' === ($style['isolation'] ?? 'auto')
            || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['filter'] ?? 'none')
            || 'none' !== ($style['backdrop-filter'] ?? 'none') || 'none' !== ($style['perspective'] ?? 'none')
            || 'normal' !== ($style['mix-blend-mode'] ?? 'normal')
            || isset($style['contain']) && (bool) preg_match('/(?:^|\s)(?:paint|layout|strict|content)(?:\s|$)/i', $style['contain'])
            || isset($style['will-change']) && (bool) preg_match('/(?:^|[\s,])(?:transform|opacity|filter|perspective)(?:[\s,]|$)/', $style['will-change']);
        if ($context) {
            $ownLevels = [...$levels, [$z, \count($path)]];
            $layers[] = ['fragment' => $fragment, 'clips' => $clips, 'path' => $path, 'levels' => $ownLevels, 'key' => ['path' => $path, 'levels' => $ownLevels], 'z' => $z, 'absolute-clips' => $absoluteClips, 'fixed-clips' => $fixedClips];

            return;
        }
        if ($positioned) {
            $steps = self::chunk($fragment, $clips, $path, $levels, $layers, $absoluteClips, $fixedClips);
            $layers[] = ['steps' => $steps, 'key' => ['path' => $path, 'levels' => [...$levels, [0, \count($path)]]], 'z' => 0];

            return;
        }
        $display = $style['display'] ?? 'block';
        if (\in_array($style['float'] ?? 'none', ['left', 'right'], true)) {
            array_push($flow['float'], ...self::chunk($fragment, $clips, $path, $levels, $layers, $absoluteClips, $fixedClips));

            return;
        }
        // Like inline blocks, flex and grid items paint whole, each over the overflow of those before it
        if ($flexItem || \in_array($display, ['inline-block', 'inline-table', 'inline-flex', 'inline-grid'], true)) {
            array_push($flow['inline'], ...self::chunk($fragment, $clips, $path, $levels, $layers, $absoluteClips, $fixedClips));

            return;
        }
        if (null !== self::$pruning && [] !== $clips && self::prune($fragment, $clips, $flow)) {
            return;
        }
        $flow['inline' === $display ? 'inline' : 'block'][] = self::step('background', $fragment, $clips);
        $inside = self::clips($fragment, $clips);
        $fixedContext = Containment::fixed($fragment->style);
        if ('static' !== ($fragment->style['position'] ?? 'static') || $fixedContext) {
            $absoluteClips = $inside;
        } else {
            $absoluteClips = self::clip($fragment, $absoluteClips);
        }
        if ($fixedContext) {
            $fixedClips = $inside;
        } else {
            $fixedClips = self::clip($fragment, $fixedClips);
        }
        if (self::hasContent($fragment)) {
            $flow['inline'][] = self::step('content', $fragment, $inside);
        }
        $order = -1;
        foreach ($fragment->children as $child) {
            $order = $child->paintOrder ?? ($child->children ? self::firstOrder($child) : null) ?? $order + 1e-6;
            self::collect($child, 'table-border' === $child->pseudoElement ? $clips : $inside, [...$path, $order], $levels, $display, $flow, $layers, $outlines, $absoluteClips, $fixedClips);
        }
        if ($fragment->scroll?->horizontalBar || $fragment->scroll?->verticalBar) {
            $flow['inline'][] = self::step('scrollbar', $fragment, $clips);
        }
        if (self::hasOutline($fragment)) {
            $outlines[] = self::step('outline', $fragment, $clips);
        }
    }

    /**
     * Fragments without a box of their own, such as columns, rank among their siblings by the first box they contain, or else right after the sibling before them.
     */
    private static function firstOrder(Fragment $fragment): ?int
    {
        foreach ($fragment->children as $child) {
            if (null !== $order = $child->paintOrder ?? self::firstOrder($child)) {
                return $order;
            }
        }

        return null;
    }

    private static function hasOutline(Fragment $fragment): bool
    {
        return !\in_array($fragment->style['outline-style'] ?? 'none', ['none', 'hidden'], true)
            && null !== $fragment->outline && max($fragment->outline->widthX, $fragment->outline->widthY) > 0;
    }

    private static function hasContent(Fragment $fragment): bool
    {
        return null !== $fragment->content || null !== $fragment->text || null !== $fragment->image || (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName));
    }

    private static function chunk(Fragment $fragment, array $clips, array $path, array $levels, array &$layers, array $absoluteClips, array $fixedClips): array
    {
        $inside = self::clips($fragment, $clips);
        $fixedContext = Containment::fixed($fragment->style);
        if ('static' !== ($fragment->style['position'] ?? 'static') || $fixedContext) {
            $absoluteClips = $inside;
        } else {
            $absoluteClips = self::clip($fragment, $absoluteClips);
        }
        if ($fixedContext) {
            $fixedClips = $inside;
        } else {
            $fixedClips = self::clip($fragment, $fixedClips);
        }
        $flow = ['block' => [], 'float' => [], 'inline' => []];
        $outlines = [];
        if (self::hasContent($fragment)) {
            $flow['inline'][] = self::step('content', $fragment, $inside);
        }
        $order = -1;
        foreach ($fragment->children as $child) {
            $order = $child->paintOrder ?? ($child->children ? self::firstOrder($child) : null) ?? $order + 1e-6;
            self::collect($child, 'table-border' === $child->pseudoElement ? $clips : $inside, [...$path, $order], $levels, $fragment->style['display'] ?? 'block', $flow, $layers, $outlines, $absoluteClips, $fixedClips);
        }
        $out = [self::step('background', $fragment, $clips)];
        foreach ($flow as $steps) {
            array_push($out, ...$steps);
        }

        array_push($out, ...$outlines);
        if (self::hasOutline($fragment)) {
            $out[] = self::step('outline', $fragment, $clips);
        }
        if ($fragment->scroll?->horizontalBar || $fragment->scroll?->verticalBar) {
            $out[] = self::step('scrollbar', $fragment, $clips);
        }

        return $out;
    }

    private static function layer(array $layer): array
    {
        $steps = $layer['steps'] ?? self::context($layer['fragment'], $layer['clips'], $layer['path'], $layer['levels'], $layer['absolute-clips'], $layer['fixed-clips']);
        $steps[0]['stacking-level'] = $layer['z'] ?? 0;

        return $steps;
    }

    private static function clips(Fragment $fragment, array $ancestors): array
    {
        $ancestors = self::clip($fragment, $ancestors);
        $style = $fragment->style;
        $paint = isset($style['contain']) && null === $fragment->text && (null !== $fragment->image || null !== $fragment->content || !\in_array($style['display'] ?? 'block', ['none', 'contents', 'inline', 'table-row', 'table-row-group', 'table-header-group', 'table-footer-group', 'table-column', 'table-column-group', 'ruby', 'ruby-base', 'ruby-text', 'ruby-text-container'], true)) && (bool) preg_match('/(?:^|\s)(?:paint|strict|content)(?:\s|$)/i', $style['contain'] ?? '');
        $x = $paint || \in_array($style['overflow-x'] ?? $style['overflow'] ?? 'visible', ['hidden', 'clip', 'scroll', 'auto'], true);
        $y = $paint || \in_array($style['overflow-y'] ?? $style['overflow'] ?? 'visible', ['hidden', 'clip', 'scroll', 'auto'], true);
        if ($x || $y) {
            $rect = $fragment->scroll->port ?? $fragment->getPaddingBox();
            $radii = $x && $y ? RoundedRectangle::radii($fragment, $rect) : [];
            $ancestors[] = ['owner' => $fragment, 'rect' => $rect, 'clip-x' => $x, 'clip-y' => $y] + ($radii ? ['radii' => $radii] : []);
        }

        return $ancestors;
    }

    private static function clip(Fragment $fragment, array $clips): array
    {
        if (null !== $clip = $fragment->clip) {
            // Content already carries its own clip; background steps carry only ancestors.
            if (!$clips || $clips[array_key_last($clips)]['owner'] !== $fragment) {
                $clips[] = ['owner' => $fragment, 'rect' => new Rect($fragment->bounds->x + $clip->x, $fragment->bounds->y + $clip->y, $clip->width, $clip->height), 'clip-x' => true, 'clip-y' => true];
            }
        }

        return $clips;
    }

    /**
     * Leaves out a subtree in normal flow when one clip with the same matrix excludes every step it has, by the rules of Painter::clippedAway(), and nothing in it paints outside its own steps.
     */
    private static function prune(Fragment $fragment, array $clips, array &$flow): bool
    {
        $matrices = self::$pruning[0];
        $matrix = $matrices[spl_object_id($fragment)];
        $bounds = $fragment->bounds;
        $candidates = [];
        foreach ($clips as $clip) {
            $rect = $clip['rect'];
            // The box of the subtree root must lie outside the clip, which also skips visible subtrees early
            if ($matrices[spl_object_id($clip['owner'])] === $matrix && ($clip['clip-y'] && ($bounds->y + $bounds->height <= $rect->y || $bounds->y >= $rect->y + $rect->height) || $clip['clip-x'] && ($bounds->x + $bounds->width <= $rect->x || $bounds->x >= $rect->x + $rect->width))) {
                $candidates[] = $clip;
            }
        }
        if (!$candidates) {
            return false;
        }
        if (null === $summary = self::summarize($fragment)) {
            return false;
        }
        [$top, $bottom, $left, $right, $block, $inline] = $summary;
        foreach ($candidates as $clip) {
            $rect = $clip['rect'];
            if ($clip['clip-y'] && ($bottom <= $rect->y || $top >= $rect->y + $rect->height) || $clip['clip-x'] && ($right <= $rect->x || $left >= $rect->x + $rect->width)) {
                // Every step of the subtree has these clips, as nothing in it clips
                if ($block) {
                    $flow['block'][] = self::step('pruned', $fragment, $clips);
                }
                if ($inline) {
                    $flow['inline'][] = self::step('pruned', $fragment, $clips);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Returns the extent of the steps of a subtree with the margins of its text, and whether it has steps in the block and inline lists, or null when it cannot be left out.
     *
     * Each fragment is summarized once per build, so that nested subtrees outside a clip are not walked again.
     *
     * @return array{float, float, float, float, bool, bool}|null
     */
    private static function summarize(Fragment $fragment): ?array
    {
        $id = spl_object_id($fragment);
        if (\array_key_exists($id, self::$pruning[2])) {
            return self::$pruning[2][$id];
        }
        $style = $fragment->style;
        $display = $style['display'] ?? 'block';
        if (isset(self::$pruning[3][$id]) || null !== $fragment->clip || null !== $fragment->shadows || null !== $fragment->borderImage || null !== $fragment->fieldset || null !== $fragment->content || null !== $fragment->image || null !== $fragment->pseudoElement
            || null !== $fragment->mask || null !== $fragment->transform || $fragment->scroll?->horizontalBar || $fragment->scroll?->verticalBar || self::hasOutline($fragment)
            || $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName) || isset(self::$pruning[1][$id][2])
            || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none') || str_contains($display, 'flex') || str_contains($display, 'grid') || \in_array($display, ['inline-block', 'inline-table'], true)
            || 'visible' !== ($style['overflow'] ?? 'visible') || 'visible' !== ($style['overflow-x'] ?? 'visible') || 'visible' !== ($style['overflow-y'] ?? 'visible')
            || isset($style['contain']) || isset($style['will-change']) || (float) ($style['opacity'] ?? 1) < 1 || 'isolate' === ($style['isolation'] ?? 'auto') || 'normal' !== ($style['mix-blend-mode'] ?? 'normal')
            || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['filter'] ?? 'none') || 'none' !== ($style['backdrop-filter'] ?? 'none') || 'none' !== ($style['perspective'] ?? 'none')) {
            return self::$pruning[2][$id] = null;
        }
        $box = $fragment->bounds;
        $reach = null !== $fragment->text ? max((float) ($style['font-size'] ?? 16), (float) ($style['line-height'] ?? 0), 16.0) + abs(self::$pruning[1][$id][1]) : 0.0;
        $top = $box->y - $reach;
        $bottom = $box->y + $box->height + $reach;
        $left = $box->x - $reach;
        $right = $box->x + $box->width + $reach;
        $block = 'inline' !== $display;
        $inline = !$block || null !== $fragment->text;
        foreach ($fragment->children as $child) {
            // Top layers paint with the root, and so do their descendants
            if (null !== $child->topLayer) {
                continue;
            }
            if (null === $summary = self::summarize($child)) {
                return self::$pruning[2][$id] = null;
            }
            $top = min($top, $summary[0]);
            $bottom = max($bottom, $summary[1]);
            $left = min($left, $summary[2]);
            $right = max($right, $summary[3]);
            $block = $block || $summary[4];
            $inline = $inline || $summary[5];
        }

        return self::$pruning[2][$id] = [$top, $bottom, $left, $right, $block, $inline];
    }

    private static function step(string $type, Fragment $fragment, array $clips): array
    {
        return ['type' => $type, 'fragment' => $fragment, 'clips' => self::clip($fragment, $clips)];
    }
}
