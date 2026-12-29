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

use Symfony\Component\HtmlRenderer\Css\Anchor;
use Symfony\Component\HtmlRenderer\Css\PositionArea;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class AnchorLayout
{
    private Rect $viewport;
    /** @var \SplObjectStorage<\Dom\Element, null> */
    private \SplObjectStorage $holders;

    public function __construct(private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly bool $allowUnitlessLengths)
    {
    }

    /**
     * Each layer laid out again lays out the anchored boxes nested in it, which their own layers lay out again: with
     * $deferNested, it places them without their subtrees, which the pass reads only once their layers replaced them, or
     * gives up with null. Without, nested layers lay out their subtrees once per layer around them.
     *
     * @param Rect                                  $viewport The initial containing block: the viewport less the gutters of its scrollbars
     * @param \SplObjectStorage<\Dom\Element, null> $nodes    The elements anchored boxes and pickers are laid out from and against
     *
     * @return ($deferNested is true ? Fragment|null : Fragment)
     */
    public function anchorLayers(FormattingContextHostInterface $host, Fragment $root, Rect $viewport, \SplObjectStorage $nodes, bool $deferNested = false): ?Fragment
    {
        $this->viewport = $viewport;
        // Only the fragments of those elements and of their ancestors can hold a layer or an anchor
        $this->holders = new \SplObjectStorage();
        foreach ($nodes as $node) {
            for ($element = $node; $element instanceof \Dom\Element && !isset($this->holders[$element]); $element = $element->parentElement) {
                $this->holders[$element] = null;
            }
        }
        // The overflow of the initial containing block, in the coordinates of the document before the viewport scrolls
        $pass = new AnchorPass($host, $root, max($this->viewportBottom(), $root->bounds->y + $root->bounds->height + ($root->scroll->offsetY ?? 0.0), null === $root->scroll ? 0.0 : $root->scroll->content->y + $root->scroll->content->height), $deferNested);
        $this->collect($pass, $root, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], '', null, null, null, true, $pass->collected);
        try {
            foreach (array_keys($pass->layers) as $key) {
                $this->place($pass, (string) $key);
            }
        } catch (AnchorPassRestart) {
            return null;
        }

        // A layer that did not lay out its subtree again leaves it unplaced
        if ($pass->deferred || $pass->deferredAny && $this->holdsDeferred($pass->host, $pass->root, $pass->replaced)) {
            return null;
        }

        return $this->replaced($pass->host, $pass->root, $pass->replaced);
    }

    /**
     * @param string                                                                           $pathKey The path of the fragment, its indexes joined with dots
     * @param array{0: array<string, true>, 1: array<int, \Dom\Element>, 2: array<int, array>} $at      What the path holds, see AnchorPass::$collected
     */
    private function collect(AnchorPass $pass, Fragment $fragment, array $parent, string $pathKey, ?string $owner, ?Rect $containing, ?Rect $fixedContaining, bool $initial, array &$at): void
    {
        if ($fragment->node instanceof \Dom\Element && !isset($this->holders[$fragment->node])) {
            return;
        }
        $containing ??= $this->viewport;
        $source = $pass->host->anchorSource($fragment);
        $key = null;
        if (null !== $fragment->anchor || null !== $source || 'picker' === $fragment->pseudoElement) {
            $key = null !== $source ? 'box-'.spl_object_id($pass->host->boxOrigin($source[0])) : ('picker' === $fragment->pseudoElement && null !== $fragment->node ? 'picker-'.spl_object_id($fragment->node) : 'path-'.$pathKey);
            $at[0][$key] = true;
            $pass->layers[$key] = ['path' => '' === $pathKey ? [] : \array_map(\intval(...), explode('.', $pathKey)), 'anchor' => $fragment->anchor ?? ('picker' === $fragment->pseudoElement ? $fragment->node : null), 'parent' => $owner, 'matrix' => $parent, 'source' => $source, 'containing' => $containing, 'fixed-containing' => $fixedContaining, 'initial-containing' => $initial];
            $owner = $key;
        }
        $parent = null !== $fragment->topLayer ? [1.0, 0.0, 0.0, 1.0, 0.0, 0.0] : $parent;
        $matrix = null === $fragment->transform ? $parent : Geometry::multiply($parent, $fragment->transform);
        if (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && (!isset($pass->principalPaths[$fragment->node]) || $pass->principalPaths[$fragment->node] === $pathKey)) {
            $pass->principalPaths[$fragment->node] = $pathKey;
            $pass->anchors[$fragment->node] = PaintGeometry::transformedBounds($fragment->bounds, $matrix);
            $pass->owners[$fragment->node] = $owner;
            $at[1][spl_object_id($fragment->node)] = $fragment->node;
        }
        if (null !== $key && $pass->deferNested && $pass->host->isDeferredLayer($fragment)) {
            // Its layer lays it out again with its subtree, which is collected then
            $pass->deferred[$key] = $fragment->node;
            ++$pass->deferredMet;

            return;
        }
        if ('static' !== ($fragment->style['position'] ?? 'static') || Containment::fixed($fragment->style)) {
            $containing = $fragment->scroll->port ?? $fragment->getPaddingBox();
            $initial = false;
        }
        if (Containment::fixed($fragment->style)) {
            $fixedContaining = $containing;
        }
        $prefix = '' === $pathKey ? '' : $pathKey.'.';
        foreach ($fragment->children as $index => $child) {
            if ($child->node instanceof \Dom\Element && !isset($this->holders[$child->node])) {
                continue;
            }
            $at[2][$index] ??= [[], [], []];
            $this->collect($pass, $child, $matrix, $prefix.$index, $owner, $containing, $fixedContaining, $initial, $at[2][$index]);
        }
    }

    /**
     * What a path holds, see AnchorPass::$collected.
     *
     * @param list<int> $path
     *
     * @return array{0: array<string, true>, 1: array<int, \Dom\Element>, 2: array<int, array>}
     */
    private function &collectedAt(AnchorPass $pass, array $path): array
    {
        $node = &$pass->collected;
        foreach ($path as $index) {
            $node[2][$index] ??= [[], [], []];
            $node = &$node[2][$index];
        }

        return $node;
    }

    /**
     * Puts a laid out layer back in the tree and collects the layers of its subtree again, as resizing can change the
     * fragment paths inside it: stable box identities retain dependency state. The paths outside it stay.
     *
     * @param array<string, mixed> $layer The layer at that path
     */
    private function replaceAndCollect(AnchorPass $pass, array $path, Fragment $fragment, array $layer, int $deferred = 0): void
    {
        $pass->deferredAny = $pass->deferredAny || $deferred > 0;
        $this->replace($pass, $path, $fragment);
        $prefix = implode('.', $path);
        $inside = static fn (string $key): bool => $key === $prefix || str_starts_with($key, $prefix.'.');
        // What was collected at a path inside it was noted there: the rest of the tree is not read
        $at = &$this->collectedAt($pass, $path);
        $stack = [$at];
        $at = [[], [], []];
        while ($stack) {
            [$keys, $nodes, $children] = array_pop($stack);
            foreach ($keys as $key => $true) {
                if (isset($pass->layers[$key]) && $inside(implode('.', $pass->layers[$key]['path']))) {
                    unset($pass->layers[$key], $pass->deferred[$key]);
                }
            }
            foreach ($nodes as $node) {
                if (isset($pass->principalPaths[$node]) && $inside($pass->principalPaths[$node])) {
                    unset($pass->principalPaths[$node], $pass->anchors[$node], $pass->owners[$node]);
                }
            }
            array_push($stack, ...$children);
        }
        $pass->deferredMet = 0;
        $this->collect($pass, $fragment, $layer['matrix'], $prefix, $layer['parent'], $layer['containing'], $layer['fixed-containing'], $layer['initial-containing'], $at);
        if ($pass->deferredMet < $deferred) {
            // The collection did not reach a layer placed without its subtree, which nothing would lay out again
            throw new AnchorPassRestart();
        }
    }

    /**
     * Puts a fragment at a path of the tree, in place of the fragments put at or inside it before.
     *
     * @param list<int> $path
     */
    private function replace(AnchorPass $pass, array $path, Fragment $replacement): void
    {
        $node = &$pass->replaced;
        foreach ($path as $index) {
            $node[1][$index] ??= [null, []];
            $node = &$node[1][$index];
        }
        $node = [$replacement, []];
    }

    /**
     * The fragment at a path of the tree, as the fragments put in it make it.
     *
     * @param list<int> $path
     */
    private function fragmentAt(AnchorPass $pass, array $path): Fragment
    {
        $node = $pass->replaced;
        $fragment = $node[0] ?? $pass->root;
        foreach ($path as $index) {
            $node = $node[1][$index] ?? [null, []];
            $fragment = $node[0] ?? $fragment->children[$index];
        }

        return $fragment;
    }

    /**
     * Whether the fragments put in a subtree hold one placed without its subtree, which no collection may have reached.
     *
     * @param array{0: Fragment|null, 1: array<int, array>}|null $node What was put in the subtree, null for nothing
     */
    private function holdsDeferred(FormattingContextHostInterface $host, Fragment $fragment, ?array $node, bool $put = false): bool
    {
        if (null !== $node && null !== $node[0]) {
            $fragment = $node[0];
            $put = true;
        }
        if ($put && $host->isDeferredLayer($fragment)) {
            return true;
        }
        foreach ($put ? $fragment->children : array_intersect_key($fragment->children, $node[1] ?? []) as $index => $child) {
            if ($this->holdsDeferred($host, $child, $node[1][$index] ?? null, $put)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Copies a fragment with the fragments put in its subtree, and the fragments around them.
     *
     * @param array{0: Fragment|null, 1: array<int, array>} $node
     */
    private function replaced(FormattingContextHostInterface $host, Fragment $fragment, array $node): Fragment
    {
        $fragment = $node[0] ?? $fragment;
        if (!$node[1]) {
            return $fragment;
        }
        $children = $fragment->children;
        foreach ($node[1] as $index => $child) {
            $children[$index] = $this->replaced($host, $children[$index], $child);
        }
        $result = $fragment->with(children: $children);
        $host->keepAnchorSource($fragment, $result);

        return $result;
    }

    /**
     * Whether the layers $pending depend on can all be placed, without a cycle through a layer being placed.
     *
     * @param list<string> $pending
     */
    private function ready(AnchorPass $pass, array $pending): bool
    {
        $visited = [];
        $stack = \array_map(static fn (string $key): array => [$key, false], $pending);
        while ($stack) {
            [$key, $done] = array_pop($stack);
            if ($done) {
                $visited[$key] = 2;
                continue;
            }
            if (2 === ($pass->states[$key] ?? 0) || 2 === ($visited[$key] ?? 0) || !isset($pass->layers[$key])) {
                continue;
            }
            if (1 === ($pass->states[$key] ?? 0) || 1 === ($visited[$key] ?? 0)) {
                return false;
            }
            $visited[$key] = 1;
            $stack[] = [$key, true];
            foreach ($this->anchorOwners($pass, $pass->layers[$key]) as $dependency) {
                $stack[] = [$dependency, false];
            }
        }

        return true;
    }

    /**
     * Places a layer after the layers its anchors belong to, and returns whether it could be placed.
     */
    private function place(AnchorPass $pass, string $key): bool
    {
        if (isset($pass->states[$key])) {
            return 2 === $pass->states[$key];
        }
        $pass->states[$key] = 1;
        if (!isset($pass->layers[$key])) {
            return true;
        }
        foreach ($this->anchorOwners($pass, $pass->layers[$key]) as $before) {
            if (!$this->place($pass, $before)) {
                return false;
            }
        }
        if (!isset($pass->layers[$key])) {
            return true;
        }
        $layer = $pass->layers[$key];
        $this->assertCollected($pass, $layer);
        $fragment = $this->fragmentAt($pass, $layer['path']);
        $fixed = null !== $fragment->topLayer || 'fixed' === ($fragment->style['position'] ?? 'static');
        $overflowHeight = ($fixed ? null === $layer['fixed-containing'] : $layer['initial-containing']) ? $pass->initialOverflowHeight : $this->viewportBottom();
        // Boxes in the initial containing block scroll with the viewport, which the root scrolls: their bounds are scrolled
        [$scrollX, $scrollY] = !$fixed && $layer['initial-containing'] && null !== ($root = $this->fragmentAt($pass, []))->scroll ? [$root->scroll->offsetX, $root->scroll->offsetY] : [0.0, 0.0];
        $overflowHeight -= $scrollY;
        if (null !== $layer['source']) {
            $count = $pass->host->deferredLayerCount();
            $resolved = $this->resolveAnchorLayout($pass, $fragment, $layer, false);
            if ($resolved !== $fragment) {
                $fragment = $resolved;
                $this->replaceAndCollect($pass, $layer['path'], $fragment, $layer, $pass->host->deferredLayerCount() - $count);
                $layer = $pass->layers[$key];
            }
        }
        if (isset($pass->deferred[$key])) {
            // The layer was placed without its subtree, which it did not lay out again
            throw new AnchorPassRestart();
        }
        $position = $this->anchorPosition($fragment, $layer['source'][0] ?? null, $pass->anchors, $overflowHeight);
        if (null !== $position) {
            if (null !== $layer['source'] && !$this->fits($fragment, $position)) {
                [$fragment, $position, $layer] = $this->tryPositions($pass, $key, $layer, $fragment, $position, $overflowHeight);
            }
            $position = [max($this->viewport->x - $scrollX, min($position[0], $this->viewportRight() - $scrollX - $fragment->bounds->width)), max(-$scrollY, min($position[1], $overflowHeight - $fragment->bounds->height))];
        } elseif ('picker' === $fragment->pseudoElement && null !== $fragment->node && isset($pass->anchors[$fragment->node])) {
            $anchor = $pass->anchors[$fragment->node];
            $x = max($this->viewport->x, min($anchor->x, $this->viewportRight() - $fragment->bounds->width));
            $below = $anchor->y + $anchor->height;
            $position = [$x, $below + $fragment->bounds->height <= $this->viewportBottom() ? $below : max(0.0, $anchor->y - $fragment->bounds->height)];
        }
        if (null !== $position) {
            $fragment = $pass->host->translate($fragment, $position[0] - $fragment->bounds->x, $position[1] - $fragment->bounds->y);
            $this->replace($pass, $layer['path'], $fragment);
            // Translation preserves paths: only this subtree's principal geometry can have changed.
            $this->collect($pass, $fragment, $layer['matrix'], implode('.', $layer['path']), $layer['parent'], $layer['containing'], $layer['fixed-containing'], $layer['initial-containing'], $this->collectedAt($pass, $layer['path']));
        }
        $pass->states[$key] = 2;

        return true;
    }

    private function viewportRight(): float
    {
        return $this->viewport->x + $this->viewport->width;
    }

    private function viewportBottom(): float
    {
        return $this->viewport->y + $this->viewport->height;
    }

    private function fits(Fragment $part, array $at): bool
    {
        return $at[0] >= $this->viewport->x && $at[1] >= $this->viewport->y && $at[0] + $part->bounds->width <= $this->viewportRight() && $at[1] + $part->bounds->height <= $this->viewportBottom();
    }

    /**
     * Lays out the position-try fallbacks of an overflowing anchored box in order, and keeps the first that fits the viewport.
     *
     * @return array{Fragment, array{float, float}, array<string, mixed>} The fragment, its position and its layer
     */
    private function tryPositions(AnchorPass $pass, string $key, array $layer, Fragment $fragment, array $position, float $overflowHeight): array
    {
        $source = $layer['source'][0];
        foreach ($this->rankedTries($pass, $source) as [$override, $tactics]) {
            $candidate = $this->anchorTry($pass->host, $source, $override, $tactics);
            $candidateLayer = $layer;
            $candidateLayer['source'] = [$candidate, $layer['source'][1]];
            $candidateLayer['anchor'] = $candidate->anchor;
            $dependencies = $this->anchorOwners($pass, $candidateLayer);
            if (!$this->ready($pass, $dependencies)) {
                continue;
            }
            foreach ($dependencies as $dependency) {
                if (!$this->place($pass, $dependency)) {
                    continue 2;
                }
            }
            $layer = $pass->layers[$key];
            $this->assertCollected($pass, $candidateLayer);
            $count = $pass->host->deferredLayerCount();
            $resolved = $this->resolveAnchorLayout($pass, $fragment, $candidateLayer, true);
            $deferred = $pass->host->deferredLayerCount() - $count;
            $at = $this->anchorPosition($resolved, $candidate, $pass->anchors, $overflowHeight, true);
            if (null === $at || !$this->fits($resolved, $at)) {
                continue;
            }
            $this->replaceAndCollect($pass, $layer['path'], $resolved, $layer, $deferred);

            return [$resolved, $at, $pass->layers[$key]];
        }

        return [$fragment, $position, $layer];
    }

    /**
     * The position-try fallbacks of a box, sorted by the room they leave when position-try-order asks for it.
     *
     * @return list<array{array, array}>
     */
    private function rankedTries(AnchorPass $pass, Box $source): array
    {
        $tries = $source->positionTries;
        $order = Anchor::order($source->style['position-try-order'] ?? '')[0] ?? Anchor::order($source->style['position-try'] ?? '')[0] ?? 'normal';
        if ('normal' === $order) {
            return $tries;
        }
        $axis = 'most-width' === $order ? 0 : 1;
        $ranked = [];
        foreach ($tries as $try) {
            $candidate = $this->anchorTry($pass->host, $source, $try[0], $try[1]);
            $room = [0.0, 0.0];
            if (null !== $candidate->anchor && isset($pass->anchors[$candidate->anchor])) {
                $area = PositionArea::parse($candidate->style['position-area'] ?? 'none', $candidate->style['direction'] ?? 'ltr', $candidate->style['writing-mode'] ?? 'horizontal-tb');
                $room = AnchorGeometry::room(
                    $this->fromViewport($pass->anchors[$candidate->anchor]),
                    $this->viewport->width,
                    $this->viewport->height,
                    $area,
                    \array_map(fn (array $edge): array => [$this->fromViewport($edge[0]), $edge[1]], $this->anchorEdges($candidate, $candidate->anchor, $pass->anchors)),
                    fn (float $value, bool $vertical): float => $this->layoutMetrics?->constrainLength($value / 2, 'anchor-center-offset', $vertical) ?? $value / 2,
                );
            }
            $ranked[] = [$try, $room[$axis]];
        }
        usort($ranked, static fn (array $first, array $second): int => $second[1] <=> $first[1]);

        return array_column($ranked, 0);
    }

    private function anchorLength(float $value, bool $vertical): string
    {
        if ($this->allowUnitlessLengths && null !== $this->layoutMetrics) {
            $domain = $this->layoutMetrics->resolveUnit(1.0, '', $vertical, 1.0);
            if (is_finite($domain) && $domain > 0.0 && 1.0 !== $domain) {
                $value /= $domain;
            }
        }

        return 'calc('.\sprintf('%.17H', $value).')';
    }

    private function anchorOwners(AnchorPass $pass, array $layer): array
    {
        $this->assertCollected($pass, $layer);
        $owners = $pass->owners;
        $anchor = $layer['anchor'];
        $dependencies = [$layer['parent'], null !== $anchor && isset($owners[$anchor]) ? $owners[$anchor] : null];
        $source = $layer['source'][0] ?? null;
        foreach (Anchor::references($source->style ?? []) as $name) {
            $node = $source->anchorReferences[$name] ?? null;
            if (null !== $node && isset($owners[$node])) {
                $dependencies[] = $owners[$node];
            }
        }

        return array_values(array_unique(array_filter($dependencies, static fn (?string $key): bool => null !== $key)));
    }

    /**
     * Gives up a pass about to read the anchors of a layer when one of them lies in a subtree left to a layer that has
     * not laid it out again: it would have been collected.
     *
     * @param array<string, mixed> $layer
     */
    private function assertCollected(AnchorPass $pass, array $layer): void
    {
        if (!$pass->deferred) {
            return;
        }
        $source = $layer['source'][0] ?? null;
        foreach ([$layer['anchor'], $source?->anchor, ...($source->anchorReferences ?? [])] as $node) {
            if (!$node instanceof \Dom\Node || isset($pass->owners[$node])) {
                continue;
            }
            for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->parentNode) {
                if (\in_array($ancestor, $pass->deferred, true)) {
                    throw new AnchorPassRestart();
                }
            }
            // A subtree whose fragment has no node may hold any
            if (\in_array(null, $pass->deferred, true)) {
                throw new AnchorPassRestart();
            }
        }
    }

    private function anchorEdges(?Box $source, \Dom\Element $anchor, \SplObjectStorage $anchors): array
    {
        $edges = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (null !== $parsed = Anchor::edge($source?->style[$side] ?? '')) {
                $node = null === $parsed[0] ? $anchor : ($source->anchorReferences[$parsed[0]] ?? null);
                if (null !== $node && isset($anchors[$node])) {
                    $edges[$side] = [$anchors[$node], $parsed[1]];
                }
            }
        }

        return $edges;
    }

    private function anchorTry(FormattingContextHostInterface $host, Box $source, array $override, array $tactics): Box
    {
        $style = Anchor::applyFallback($source->style, $override);
        $style['position-try-fallbacks'] = $tactics ? implode(' ', $tactics) : 'none';
        $name = trim($style['position-anchor'] ?? '');
        $anchor = str_starts_with($name, '--') ? ($source->anchorReferences[$name] ?? null) : $source->anchor;

        return $host->copiedBox($source, new Box($source->node, $source->display, $style, $source->children, $source->text, $source->image, $source->selection, $source->pseudoElement, $source->topLayer, $source->borderImage, $anchor, $source->replacedContent, $source->anchorReferences));
    }

    private function anchorPosition(Fragment $fragment, ?Box $source, \SplObjectStorage $anchors, float $overflowHeight, bool $tryFallback = false): ?array
    {
        if (null === $fragment->anchor || !isset($anchors[$fragment->anchor])) {
            return null;
        }
        $area = PositionArea::parse($fragment->style['position-area'] ?? 'none', $fragment->style['direction'] ?? 'ltr', $fragment->style['writing-mode'] ?? 'horizontal-tb');
        $flips = [];
        foreach ($tryFallback ? Selector::splitTopLevel($fragment->style['position-try-fallbacks'] ?? Anchor::order($fragment->style['position-try'] ?? '')[1]) : [] as $fallback) {
            if (null !== $parsed = Anchor::fallback($fallback)) {
                if (null === $parsed[0] && null === $parsed[2]) {
                    array_push($flips, ...$parsed[1]);
                }
            }
        }
        $edges = $this->anchorEdges($source, $fragment->anchor, $anchors);
        $center = ['anchor-center' === ($fragment->style['justify-self'] ?? ''), 'anchor-center' === ($fragment->style['align-self'] ?? '')];

        // The geometry starts the viewport at 0: a scrollbar on its left (in a right-to-left root) moves it
        $edges = \array_map(fn (array $edge): array => [$this->fromViewport($edge[0]), $edge[1]], $edges);
        $position = AnchorGeometry::nextTo(
            $this->fromViewport($anchors[$fragment->anchor]),
            $fragment->bounds->width,
            $fragment->bounds->height,
            $this->viewport->width,
            ($tryFallback ? $this->viewportBottom() : $overflowHeight) - $this->viewport->y,
            $area,
            $edges,
            $flips,
            $center,
            [$fragment->bounds->x - $this->viewport->x, $fragment->bounds->y - $this->viewport->y],
            fn (float $value, bool $vertical): float => $this->layoutMetrics?->constrainLength($value / 2, 'anchor-center-offset', $vertical) ?? $value / 2,
        );

        return [$position[0] + $this->viewport->x, $position[1] + $this->viewport->y];
    }

    private function fromViewport(Rect $rect): Rect
    {
        return 0.0 === $this->viewport->x && 0.0 === $this->viewport->y ? $rect : new Rect($rect->x - $this->viewport->x, $rect->y - $this->viewport->y, $rect->width, $rect->height);
    }

    private function resolveAnchorLayout(AnchorPass $pass, Fragment $fragment, array $layer, bool $force): Fragment
    {
        $host = $pass->host;
        $anchors = $pass->anchors;
        [$box, $inherited] = $layer['source'];
        $style = $box->style;
        $resizeForArea = false;
        $reference = null !== $box->topLayer || 'fixed' === ($style['position'] ?? '') ? ($layer['fixed-containing'] ?? $this->viewport) : $layer['containing'];
        $lookup = static function (?string $name) use ($box, $anchors): ?Rect {
            $node = null === $name ? $box->anchor : ($box->anchorReferences[$name] ?? null);

            return null !== $node && isset($anchors[$node]) ? $anchors[$node] : null;
        };
        foreach (['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'] as $property) {
            $value = trim($style[$property] ?? '');
            if (null === $parsed = Anchor::sizeFunction($value, str_ends_with($property, 'height'))) {
                continue;
            }
            [$name, $dimension, $start, $end, $fallback] = $parsed;
            $anchor = $lookup($name);
            $replacement = null !== $anchor ? $this->anchorLength($anchor->$dimension, str_ends_with($property, 'height')) : $fallback;
            $style[$property] = null === $replacement ? 'auto' : substr($value, 0, $start).$replacement.substr($value, $end + 1);
        }
        foreach (['top', 'right', 'bottom', 'left'] as $property) {
            if (null === $parsed = Anchor::edge($style[$property] ?? '')) {
                continue;
            }
            [$name, $edge] = $parsed;
            if (null === $anchor = $lookup($name)) {
                $style[$property] = 'auto';
                continue;
            }
            $coordinate = match ($edge) {
                'left' => $anchor->x,
                'right' => $anchor->x + $anchor->width,
                'top' => $anchor->y,
                'bottom' => $anchor->y + $anchor->height,
                default => \in_array($property, ['left', 'right'], true) ? $anchor->x + $anchor->width / 2 : $anchor->y + $anchor->height / 2,
            };
            $offset = match ($property) {
                'left' => $coordinate - $reference->x,
                'right' => $reference->x + $reference->width - $coordinate,
                'top' => $coordinate - $reference->y,
                default => $reference->y + $reference->height - $coordinate,
            };
            $style[$property] = $this->anchorLength($offset, \in_array($property, ['top', 'bottom'], true));
        }
        if (null !== $anchor = $lookup(null)) {
            if (null !== $area = PositionArea::parse($style['position-area'] ?? 'none', $style['direction'] ?? 'ltr', $style['writing-mode'] ?? 'horizontal-tb')) {
                $reference = AnchorGeometry::area($anchor, $reference, $area);
                $resizeForArea = \in_array($style['width'] ?? 'auto', ['auto', 'min-content', 'max-content', 'fit-content'], true) || \in_array($style['height'] ?? 'auto', ['auto', 'min-content', 'max-content', 'fit-content'], true);
                foreach (['width', 'height', 'min-width', 'max-width', 'min-height', 'max-height'] as $property) {
                    $resizeForArea = $resizeForArea || str_contains($style[$property] ?? '', '%');
                }
                foreach (['left', 'right', 'top', 'bottom'] as $property) {
                    if (isset($style[$property])) {
                        $style[$property] = 'auto';
                    }
                }
            }
        }
        if (!$force && !$resizeForArea && $style === $box->style) {
            return $fragment;
        }
        $box = $host->copiedBox($box, $box->with($style));

        return $host->positionAnchored($box, $inherited, $fragment->bounds, $layer, $reference, $pass->deferNested);
    }
}
