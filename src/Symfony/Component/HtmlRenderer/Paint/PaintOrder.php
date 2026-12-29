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

use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Layout\Containment;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class PaintOrder
{
    private const UNALIGNED = [null, 0.0];

    /**
     * The summaries of the subtrees while a painter builds its steps, so that subtrees it would leave out are never collected, or null when nothing is left out.
     *
     * @var array<int, array{float, float, float, float, bool, bool}|null>|null
     */
    private static ?array $pruning = null;

    /**
     * The matrices, alignments, truncated fragments and top layers walked while steps are built, and the subtrees whose walk waits until they are collected.
     *
     * @var array{matrices: array<int, array{float, float, float, float, float, float}>, alignments: array<int, array>, truncated: array<int, true>, top-layers: list<Fragment>, waiting: array<int, array>}
     */
    private static array $walk = ['matrices' => [], 'alignments' => [], 'truncated' => [], 'top-layers' => [], 'waiting' => []];

    /**
     * The summaries of the subtrees that copies moved by a scroll offset reproduce, by baseline shift, or null when they cannot be left out unbuilt.
     *
     * @var \WeakMap<Fragment, array<array-key, array<int, bool|float>|null>>|null
     */
    private static ?\WeakMap $sources = null;

    /**
     * The summaries of the subtrees that builds walked with no baseline shift at their root, or false when they cannot be left out, kept for the builds that meet the same fragments again.
     *
     * @var \WeakMap<Fragment, array{float, float, float, float, bool, bool}|false>|null
     */
    private static ?\WeakMap $summaries = null;

    /**
     * The summaries of the subtrees that builds walked with a baseline shift at their root, by baseline shift.
     *
     * @var \WeakMap<Fragment, array<array-key, array{float, float, float, float, bool, bool}|null>>|null
     */
    private static ?\WeakMap $shiftedSummaries = null;

    /**
     * The nodes whose fragments a build keeps, and whether the subtrees walked so far hold one, by fragment that is no copy.
     *
     * @var array{\SplObjectStorage<\Dom\Node, null>, array<int, bool>}|null
     */
    private static ?array $keep = null;

    /**
     * What walking a subtree gave, by its root and what the root inherited, kept for the builds that meet it again: fragments
     * do not change, so neither do the matrices and alignments of their subtrees. A root met once only has what it inherited,
     * and false marks a subtree that holds copies left unwalked, which is walked every time so that they stay unwalked.
     *
     * @var \WeakMap<Fragment, array{array, array{matrices: array<int, array>, alignments: array<int, array>, truncated: array<int, true>, top-layers: list<Fragment>, waiting: array<int, array>}|false|null}>|null
     */
    private static ?\WeakMap $walked = null;

    private static bool $recording = false;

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
     * Those that look for the steps of a few nodes, wherever they are, can have the subtrees that hold them kept.
     *
     * @param \SplObjectStorage<\Dom\Node, null>|null $keep The nodes whose fragments keep their subtrees when clips are left out
     *
     * @return list<array{type: string, fragment: Fragment, clips: array, matrix: array{float, float, float, float, float, float}, vertical-align: ?string, baseline-shift: float, stacking-level?: int, image-map-box?: Rect, image-map-matrix?: array{float, float, float, float, float, float}, image-map-clips?: array, parts?: list<Fragment>, floats?: list<Fragment>}>
     */
    public static function build(Fragment $root, bool $pruneClipped = false, ?\SplObjectStorage $keep = null): array
    {
        $outer = [self::$walk, self::$pruning, self::$keep];
        self::$walk = ['matrices' => [], 'alignments' => [], 'truncated' => [], 'top-layers' => [], 'waiting' => []];
        self::$pruning = $pruneClipped ? [] : null;
        self::$keep = null === $keep ? null : [$keep, []];
        try {
            // Depth first and in document order, so that top layers of the same level keep their order
            self::walk([[$root, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], null, 0.0, null, false]]);
            $topLayers = self::$walk['top-layers'];
            $steps = null === $root->topLayer ? self::context($root, [], [], []) : [];
            usort($topLayers, static fn (Fragment $first, Fragment $second): int => [$first->topLayer, 'backdrop' === $first->pseudoElement ? 0 : 1] <=> [$second->topLayer, 'backdrop' === $second->pseudoElement ? 0 : 1]);
            foreach ($topLayers as $layer) {
                array_push($steps, ...self::context($layer, [], [], []));
            }
            $matrices = self::$walk['matrices'];
            $alignments = self::$walk['alignments'];
        } finally {
            [self::$walk, self::$pruning, self::$keep] = $outer;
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

    /**
     * @param list<array{Fragment, array{float, float, float, float, float, float}, ?string, float, ?array, bool}> $stack
     */
    private static function walk(array $stack): void
    {
        $identity = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $pruning = null !== self::$pruning;
        $walkedSubtrees = self::$walked ??= new \WeakMap();
        while ($stack) {
            [$fragment, $matrix, $script, $shift, $imageMap, $ellipsis] = array_pop($stack);
            if ($fragment->children && null === $imageMap) {
                // Below an image map, alignments name the image, which what a subtree inherits leaves out
                $inherited = [$matrix, $script, $shift, $ellipsis, $pruning];
                $known = $walkedSubtrees[$fragment] ?? null;
                $walked = null;
                if (null !== $known && $known[0] === $inherited && \is_array($known[1])) {
                    // Also while an ancestor is kept, which then holds it too: a new root of the layout keeps the subtrees below it
                    $walked = $known[1];
                } elseif (self::$recording) {
                    // Inside a kept subtree, the fragments met once are only walked with it
                    $walkedSubtrees->offsetUnset($fragment);
                } elseif (null === $known || $known[0] !== $inherited) {
                    $walkedSubtrees[$fragment] = [$inherited, null];
                } elseif (null === $known[1]) {
                    // Met again: walked on its own, its subtree is kept for the next builds
                    $outer = self::$walk;
                    self::$walk = ['matrices' => [], 'alignments' => [], 'truncated' => [], 'top-layers' => [], 'waiting' => []];
                    self::$recording = true;
                    try {
                        self::walk([[$fragment, $matrix, $script, $shift, $imageMap, $ellipsis]]);
                    } finally {
                        self::$recording = false;
                        $walked = self::$walk;
                        self::$walk = $outer;
                        // Held twice, the arrays would be copied by each merge
                        unset($outer);
                    }
                    $walkedSubtrees[$fragment] = [$inherited, $walked['waiting'] ? false : $walked];
                }
                if (null !== $walked) {
                    self::$walk['matrices'] += $walked['matrices'];
                    self::$walk['alignments'] += $walked['alignments'];
                    self::$walk['truncated'] += $walked['truncated'];
                    self::$walk['waiting'] += $walked['waiting'];
                    array_push(self::$walk['top-layers'], ...$walked['top-layers']);

                    continue;
                }
            }
            if (null !== $fragment->topLayer) {
                $matrix = $identity;
                self::$walk['top-layers'][] = $fragment;
                $script = null;
                $shift = 0.0;
            }
            if (null !== $fragment->transform) {
                $matrix = Geometry::multiply($matrix, $fragment->transform);
            }
            $id = spl_object_id($fragment);
            self::$walk['matrices'][$id] = $matrix;
            $alignment = $fragment->style['vertical-align'] ?? 'baseline';
            if ('baseline' !== $alignment && \in_array($alignment, ['super', 'sub', 'top', 'bottom', 'middle', 'text-top', 'text-bottom'], true) && (\in_array($alignment, ['super', 'sub'], true) || !\in_array($script, ['super', 'sub'], true))) {
                $script = $alignment;
            }
            $shift += (float) ($fragment->style['-renderer-baseline-shift'] ?? 0);
            // Most fragments have neither, and share the array
            $alignment = null === $script && 0.0 === $shift ? self::UNALIGNED : [$script, $shift];
            if (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && 'img' === $fragment->node->localName && Namespaces::HTML === $fragment->node->namespaceURI && $fragment->node->hasAttribute('usemap')) {
                if (null === $imageMap || $imageMap[0] !== $fragment->node || null === $fragment->image) {
                    $imageMap = [$fragment->node, $fragment];
                }
                $alignment[] = $imageMap[1];
            }
            self::$walk['alignments'][$id] = $alignment;
            // Ellipses paint text whose box lies outside its clips
            if ($ellipsis = $ellipsis || 'ellipsis' === ($fragment->style['text-overflow'] ?? 'clip')) {
                self::$walk['truncated'][$id] = true;
            }
            // A copy moved by a scroll offset waits until it is collected: left out, its subtree is never built
            if ($pruning && !$ellipsis && $fragment->children && null !== self::moved($fragment, $shift)) {
                self::$walk['waiting'][$id] = [$matrix, $script, $shift, $imageMap, $ellipsis];

                continue;
            }
            foreach (array_reverse($fragment->children) as $child) {
                $stack[] = [$child, $matrix, $script, $shift, $imageMap, $ellipsis];
            }
        }
    }

    /**
     * Walks the subtree of a copy that waited, before its steps are collected.
     */
    private static function resume(Fragment $fragment): void
    {
        $id = spl_object_id($fragment);
        $inherited = self::$walk['waiting'][$id];
        unset(self::$walk['waiting'][$id]);
        $stack = [];
        foreach (array_reverse($fragment->children) as $child) {
            $stack[] = [$child, ...$inherited];
        }
        self::walk($stack);
    }

    private static function context(Fragment $root, array $clips, array $path, array $levels, array $absoluteClips = [], array $fixedClips = []): array
    {
        if (isset(self::$walk['waiting'][spl_object_id($root)])) {
            self::resume($root);
        }
        $inside = self::clips($root, $clips);
        $fixedContext = Containment::fixed($root->style);
        // The root of the layout scrolls the viewport, which clips the boxes of the initial containing block too
        if ('static' !== ($root->style['position'] ?? 'static') || $fixedContext || null !== $root->scroll && null === $root->topLayer && $root->node instanceof \Dom\Element && $root->node === $root->node->ownerDocument->documentElement) {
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
        if ($outlines) {
            array_push($out, ...self::outlines($outlines));
        }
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
        // A forced break paints nothing
        if (null !== $fragment->topLayer || 'line-break' === ($fragment->style['display'] ?? null)) {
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
            // The outline of an inline box in which the float is goes around it too, see outlines()
            $outlines[] = ['type' => 'float', 'fragment' => $fragment];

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
        if (isset(self::$walk['waiting'][spl_object_id($fragment)])) {
            self::resume($fragment);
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

    /**
     * Like Chrome, an inline box draws one outline for all its parts, as one step that holds them, and around the floats
     * in it too: these are left out of the steps of the outlines that are only there to be found.
     *
     * @param list<array<string, mixed>> $outlines
     *
     * @return list<array<string, mixed>>
     */
    private static function outlines(array $outlines): array
    {
        $out = [];
        $inline = [];
        $floats = [];
        foreach ($outlines as $step) {
            $fragment = $step['fragment'];
            if ('float' === $step['type']) {
                $floats[] = $fragment;
                continue;
            }
            if ('inline' !== ($fragment->style['display'] ?? null) || !$fragment->node instanceof \Dom\Element) {
                $out[] = $step;
                continue;
            }
            $key = spl_object_id($fragment->node).':'.$fragment->pseudoElement;
            if (isset($inline[$key]) && $out[$inline[$key]]['clips'] === $step['clips']) {
                $out[$inline[$key]]['parts'][] = $fragment;
                continue;
            }
            $inline[$key] = \count($out);
            $out[] = $step + ['parts' => [$fragment], 'floats' => []];
        }
        // A float is in the inline boxes it descends from, as its element does
        foreach ($inline ? $floats : [] as $float) {
            for ($node = $float->node?->parentNode; $node instanceof \Dom\Element; $node = $node->parentNode) {
                if (isset($inline[$key = spl_object_id($node).':'])) {
                    $out[$inline[$key]]['floats'][] = $float;
                }
            }
        }

        return $out;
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
        if (isset(self::$walk['waiting'][spl_object_id($fragment)])) {
            self::resume($fragment);
        }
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

        if ($outlines) {
            array_push($out, ...self::outlines($outlines));
        }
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
        $paint =
            isset($style['contain'])
            && null === $fragment->text
            && (
                null !== $fragment->image
                || null !== $fragment->content
                || !\in_array(
                    $style['display'] ?? 'block',
                    [
                        'none',
                        'contents',
                        'inline',
                        'table-row',
                        'table-row-group',
                        'table-header-group',
                        'table-footer-group',
                        'table-column',
                        'table-column-group',
                        'ruby',
                        'ruby-base',
                        'ruby-text',
                        'ruby-text-container',
                    ],
                    true,
                )
            )
            && (bool) preg_match('/(?:^|\s)(?:paint|strict|content)(?:\s|$)/i', $style['contain'] ?? '');
        $x = $paint || \in_array(ComputedValues::overflowAxis($style, false), ['hidden', 'clip', 'scroll', 'auto'], true);
        $y = $paint || \in_array(ComputedValues::overflowAxis($style, true), ['hidden', 'clip', 'scroll', 'auto'], true);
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
        if (null !== self::$keep && self::keeps(LazyTranslation::origin($fragment))) {
            return false;
        }
        $id = spl_object_id($fragment);
        // Read in place: a copy held here would make each subtree walked below copy every matrix
        $matrix = self::$walk['matrices'][$id];
        $bounds = $fragment->bounds;
        $candidates = [];
        foreach ($clips as $clip) {
            $rect = $clip['rect'];
            // The box of the subtree root must lie outside the clip, which also skips visible subtrees early
            if (self::$walk['matrices'][spl_object_id($clip['owner'])] === $matrix && ($clip['clip-y'] && ($bounds->y + $bounds->height <= $rect->y || $bounds->y >= $rect->y + $rect->height) || $clip['clip-x'] && ($bounds->x + $bounds->width <= $rect->x || $bounds->x >= $rect->x + $rect->width))) {
                $candidates[] = $clip;
            }
        }
        if (!$candidates) {
            return false;
        }
        $summary = null;
        if (isset(self::$walk['waiting'][$id]) && null !== $moved = self::moved($fragment, self::$walk['alignments'][$id][1], $magnitude)) {
            // A moved summary differs from the walked one by rounding alone: a subtree that close to a clip is walked
            $margin = 1e-9 * (1.0 + $magnitude);
            if (self::excludes($moved, $candidates, $margin)) {
                $summary = $moved;
            } elseif (!self::excludes($moved, $candidates, -$margin)) {
                return false;
            }
        }
        if (null === $summary ??= self::summarize($fragment)) {
            return false;
        }
        if (!self::excludes($summary, $candidates, 0.0)) {
            return false;
        }
        // Every step of the subtree has these clips, as nothing in it clips
        if ($summary[4]) {
            $flow['block'][] = self::step('pruned', $fragment, $clips);
        }
        if ($summary[5]) {
            $flow['inline'][] = self::step('pruned', $fragment, $clips);
        }

        return true;
    }

    /**
     * Tells whether a subtree holds a fragment of a node to keep, from the fragment that is no copy, so that copies stay unbuilt.
     */
    private static function keeps(Fragment $fragment): bool
    {
        $id = spl_object_id($fragment);
        if (isset(self::$keep[1][$id])) {
            return self::$keep[1][$id];
        }
        $keeps = null !== $fragment->node && isset(self::$keep[0][$fragment->node]);
        foreach ($fragment->children as $child) {
            if ($keeps) {
                break;
            }
            $keeps = self::keeps(LazyTranslation::origin($child));
        }

        return self::$keep[1][$id] = $keeps;
    }

    /**
     * Returns the extent of the steps of a subtree with the margins of its text, and whether it has steps in the block and inline lists, or null when it cannot be left out.
     *
     * Each fragment is summarized once per build, so that nested subtrees outside a clip are not walked again.
     *
     * Later builds reuse the summary of a fragment they meet again. Fragments are readonly, and the walk of a build adds
     * to a subtree only what its root brings: the baseline shift, which keys the summaries, and the truncation by an
     * ancestor, under which summaries are neither kept nor reused. Top layers are left out of summaries, and a reused
     * summary leaves unresumed only the copies that wait, which moved() keeps free of top layers.
     *
     * @return array{float, float, float, float, bool, bool}|null
     */
    private static function summarize(Fragment $fragment): ?array
    {
        $id = spl_object_id($fragment);
        if (\array_key_exists($id, self::$pruning)) {
            return self::$pruning[$id];
        }
        if (isset(self::$walk['truncated'][$id]) || isset(self::$walk['alignments'][$id][2])) {
            return self::$pruning[$id] = null;
        }
        // Leaves are summarized again, which costs less than keeping their summaries
        if (!$fragment->children) {
            return self::$pruning[$id] = self::summarizeWalked($fragment, $id);
        }
        $summaries = self::$summaries ??= new \WeakMap();
        $shiftedSummaries = self::$shiftedSummaries ??= new \WeakMap();
        if (0.0 === $shift = self::$walk['alignments'][$id][1]) {
            if (null !== $known = $summaries[$fragment] ?? null) {
                return self::$pruning[$id] = $known ?: null;
            }
        } else {
            $key = \sprintf('%.17H', $shift);
            $shifted = $shiftedSummaries[$fragment] ?? [];
            if (\array_key_exists($key, $shifted)) {
                return self::$pruning[$id] = $shifted[$key];
            }
        }
        if (isset(self::$walk['waiting'][$id])) {
            self::resume($fragment);
        }
        $summary = self::$pruning[$id] = self::summarizeWalked($fragment, $id);
        if (isset($key)) {
            $shifted[$key] = $summary;
            $shiftedSummaries[$fragment] = $shifted;
        } else {
            $summaries[$fragment] = $summary ?? false;
        }

        return $summary;
    }

    /**
     * @return array{float, float, float, float, bool, bool}|null
     */
    private static function summarizeWalked(Fragment $fragment, int $id): ?array
    {
        if (!self::summarizable($fragment)) {
            return null;
        }
        // The extent of the fragment itself, as in extent(), which a call per fragment made measurably slower
        $style = $fragment->style;
        $box = $fragment->bounds;
        $reach = null !== $fragment->text ? max((float) ($style['font-size'] ?? 16), (float) ($style['line-height'] ?? 0), 16.0) + abs(self::$walk['alignments'][$id][1]) : 0.0;
        $top = $box->y - $reach;
        $bottom = $box->y + $box->height + $reach;
        if (null !== $fragment->text && isset($style['-renderer-text-hit-top'], $style['-renderer-text-hit-height'])) {
            [$top, $bottom] = self::hitReach($fragment, $top, $bottom);
        }
        $left = $box->x - $reach;
        $right = $box->x + $box->width + $reach;
        $block = 'inline' !== ($style['display'] ?? 'block');
        $inline = !$block || null !== $fragment->text;
        foreach ($fragment->children as $child) {
            // Top layers paint with the root, and so do their descendants
            if (null !== $child->topLayer) {
                continue;
            }
            if (null === $summary = self::summarize($child)) {
                return null;
            }
            $top = min($top, $summary[0]);
            $bottom = max($bottom, $summary[1]);
            $left = min($left, $summary[2]);
            $right = max($right, $summary[3]);
            $block = $block || $summary[4];
            $inline = $inline || $summary[5];
        }

        return [$top, $bottom, $left, $right, $block, $inline];
    }

    /**
     * Returns the summary of the subtree of a copy moved by a scroll offset, from the subtree it copies, or null when the copy has to be walked.
     *
     * A fragment that copies moved before has its summary too, so that a frame scrolled back to where it was leaves its subtree unwalked.
     *
     * The summary of a subtree depends on its fragments and on the baseline shift of its root alone, so it holds for every copy of it.
     *
     * @param-out float $magnitude The largest of the numbers the moved summary adds up
     *
     * @return array{float, float, float, float, bool, bool}|null
     */
    private static function moved(Fragment $fragment, float $shift, ?float &$magnitude = null): ?array
    {
        $magnitude = 0.0;
        self::$sources ??= new \WeakMap();
        if (null === $translation = LazyTranslation::of($fragment)) {
            // A fragment that copies moved keeps its summaries, as when scrolling back shows the fragments themselves
            if (!isset(self::$sources[$fragment])) {
                return null;
            }
            $translation = [$fragment, 0.0, 0.0];
        }
        [$source, $x, $y] = $translation;
        $summaries = self::$sources[$source] ?? [];
        $key = \sprintf('%.17H', $shift);
        if (!\array_key_exists($key, $summaries)) {
            $topLayers = false;
            $summary = self::reproduced($source, $shift, $topLayers);
            // Top layers of a subtree left unwalked would be missing from the root
            $summaries[$key] = $topLayers ? null : $summary;
            self::$sources[$source] = $summaries;
        }
        if (null === $summary = $summaries[$key]) {
            return null;
        }

        // The rounding of a sum is bounded by its operands, which may be far larger than the sum when they cancel out
        $magnitude = (float) max(abs($summary[0]), abs($summary[1]), abs($summary[2]), abs($summary[3]), abs($x), abs($y), LazyTranslation::offsetReach($fragment));

        return [$summary[0] + $y, $summary[1] + $y, $summary[2] + $x, $summary[3] + $x, $summary[4], $summary[5]];
    }

    /**
     * Summarizes a subtree as summarize() does once walked, for a root with this baseline shift and no truncating ancestor.
     *
     * @return array{float, float, float, float, bool, bool}|null
     */
    private static function reproduced(Fragment $fragment, float $shift, bool &$topLayers): ?array
    {
        if ('ellipsis' === ($fragment->style['text-overflow'] ?? 'clip') || self::imageMapped($fragment) || !self::summarizable($fragment)) {
            return null;
        }
        $summary = self::extent($fragment, abs($shift));
        foreach ($fragment->children as $child) {
            if (null !== $child->topLayer) {
                $topLayers = true;

                continue;
            }
            if (null === $inner = self::reproduced($child, $shift + (float) ($child->style['-renderer-baseline-shift'] ?? 0), $topLayers)) {
                return null;
            }
            $summary = self::union($summary, $inner);
        }

        return $summary;
    }

    private static function summarizable(Fragment $fragment): bool
    {
        $style = $fragment->style;
        $display = $style['display'] ?? 'block';

        return !(null !== $fragment->clip || null !== $fragment->shadows || null !== $fragment->borderImage || null !== $fragment->fieldset || null !== $fragment->content || null !== $fragment->image || null !== $fragment->pseudoElement
            || null !== $fragment->mask || null !== $fragment->transform || $fragment->scroll?->horizontalBar || $fragment->scroll?->verticalBar || self::hasOutline($fragment)
            || $fragment->node instanceof \Dom\Element && 'iframe' === strtolower($fragment->node->localName)
            || 'static' !== ($style['position'] ?? 'static') || 'none' !== ($style['float'] ?? 'none') || str_contains($display, 'flex') || str_contains($display, 'grid') || \in_array($display, ['inline-block', 'inline-table'], true)
            || 'visible' !== ($style['overflow'] ?? 'visible') || 'visible' !== ($style['overflow-x'] ?? 'visible') || 'visible' !== ($style['overflow-y'] ?? 'visible')
            || isset($style['contain']) || isset($style['will-change']) || (float) ($style['opacity'] ?? 1) < 1 || 'isolate' === ($style['isolation'] ?? 'auto') || 'normal' !== ($style['mix-blend-mode'] ?? 'normal')
            || 'none' !== ($style['transform'] ?? 'none') || 'none' !== ($style['filter'] ?? 'none') || 'none' !== ($style['backdrop-filter'] ?? 'none') || 'none' !== ($style['perspective'] ?? 'none'));
    }

    /**
     * @return array{float, float, float, float, bool, bool}
     */
    private static function extent(Fragment $fragment, float $shift): array
    {
        $style = $fragment->style;
        $box = $fragment->bounds;
        $reach = null !== $fragment->text ? max((float) ($style['font-size'] ?? 16), (float) ($style['line-height'] ?? 0), 16.0) + $shift : 0.0;
        $block = 'inline' !== ($style['display'] ?? 'block');
        [$top, $bottom] = self::hitReach($fragment, $box->y - $reach, $box->y + $box->height + $reach);

        return [$top, $bottom, $box->x - $reach, $box->x + $box->width + $reach, $block, !$block || null !== $fragment->text];
    }

    /**
     * Widens the vertical extent of text to the box that hit testing finds it in, which the font sets apart from the line.
     *
     * @return array{float, float}
     */
    private static function hitReach(Fragment $fragment, float $top, float $bottom): array
    {
        if (null === $fragment->text || !isset($fragment->style['-renderer-text-hit-top'], $fragment->style['-renderer-text-hit-height'])) {
            return [$top, $bottom];
        }
        $hitTop = $fragment->bounds->y + (float) $fragment->style['-renderer-text-hit-top'];

        return [min($top, $hitTop), max($bottom, $hitTop + (float) $fragment->style['-renderer-text-hit-height'])];
    }

    /**
     * @param array{float, float, float, float, bool, bool} $summary
     * @param array{float, float, float, float, bool, bool} $inner
     *
     * @return array{float, float, float, float, bool, bool}
     */
    private static function union(array $summary, array $inner): array
    {
        return [min($summary[0], $inner[0]), max($summary[1], $inner[1]), min($summary[2], $inner[2]), max($summary[3], $inner[3]), $summary[4] || $inner[4], $summary[5] || $inner[5]];
    }

    /**
     * Tells whether one of the clips excludes a summary grown by a margin on every side.
     *
     * @param array{float, float, float, float, bool, bool} $summary
     */
    private static function excludes(array $summary, array $clips, float $margin): bool
    {
        [$top, $bottom, $left, $right] = $summary;
        foreach ($clips as $clip) {
            $rect = $clip['rect'];
            if ($clip['clip-y'] && ($bottom + $margin <= $rect->y || $top - $margin >= $rect->y + $rect->height) || $clip['clip-x'] && ($right + $margin <= $rect->x || $left - $margin >= $rect->x + $rect->width)) {
                return true;
            }
        }

        return false;
    }

    private static function imageMapped(Fragment $fragment): bool
    {
        return null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && 'img' === $fragment->node->localName && Namespaces::HTML === $fragment->node->namespaceURI && $fragment->node->hasAttribute('usemap');
    }

    private static function step(string $type, Fragment $fragment, array $clips): array
    {
        return ['type' => $type, 'fragment' => $fragment, 'clips' => self::clip($fragment, $clips)];
    }
}
