<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

/** @internal */
final class ReadingFlow
{
    /**
     * @param list<\Dom\Element>                                       $elements Eligible candidates in composed source order
     * @param \SplObjectStorage<\Dom\Element, list<\Dom\Element>>|null $scopes   Logical layout-item order, before visual offsets
     * @param \Closure(\Dom\Element): ?\Dom\Element                    $parent
     * @param \Closure(\Dom\Element): array<string, string>            $style
     *
     * @return list<\Dom\Element>
     */
    public static function order(array $elements, ?\SplObjectStorage $scopes, \Closure $parent, \Closure $style): array
    {
        if (null === $scopes) {
            return $elements;
        }
        // Every integer key has a strong native owner in its record for this call's lifetime.
        $tree = $roots = [];
        foreach ($elements as $element) {
            $path = [];
            for ($node = $element; null !== $node && !isset($tree[spl_object_id($node)]); $node = $parent($node)) {
                $path[] = $node;
            }
            $ancestor = $node;
            foreach (array_reverse($path) as $node) {
                $id = spl_object_id($node);
                $tree[$id] = ['node' => $node, 'parent' => $ancestor, 'candidate' => false, 'first' => null, 'last' => null, 'next' => null];
                if (null === $ancestor) {
                    $roots[] = $id;
                } else {
                    $owner = spl_object_id($ancestor);
                    if (null === $tree[$owner]['last']) {
                        $tree[$owner]['first'] = $id;
                    } else {
                        $tree[$tree[$owner]['last']]['next'] = $id;
                    }
                    $tree[$owner]['last'] = $id;
                }
                $ancestor = $node;
            }
            $tree[spl_object_id($element)]['candidate'] = true;
        }
        $ranks = [];
        foreach ($scopes as $scope) {
            $owner = spl_object_id($scope);
            if (!isset($tree[$owner])) {
                continue;
            }
            $ranks[$owner] = [];
            foreach ($scopes[$scope] as $rank => $item) {
                for ($node = $item; null !== $node && $node !== $scope; $node = isset($tree[spl_object_id($node)]) ? $tree[spl_object_id($node)]['parent'] : $parent($node)) {
                    $id = spl_object_id($node);
                    if (isset($tree[$id])) {
                        if (isset($ranks[$owner][$id])) {
                            break;
                        }
                        $ranks[$owner][$id] = $rank;
                    }
                }
            }
        }
        $units = [];
        $stack = array_reverse($roots);
        while ($stack) {
            $id = array_pop($stack);
            $node = $tree[$id]['node'];
            if (isset($scopes[$node])) {
                $members = self::members($id, $tree, $ranks, $scopes, $style);
                if ($members) {
                    $index = $tree[$id]['candidate'] ? max(0, (int) $node->getAttribute('tabindex')) : 0;
                    $units[] = [$index, $members];
                }
                continue;
            }
            if ($tree[$id]['candidate']) {
                $units[] = [max(0, (int) $node->getAttribute('tabindex')), [$node]];
            }
            $children = [];
            for ($child = $tree[$id]['first']; null !== $child; $child = $tree[$child]['next']) {
                $children[] = $child;
            }
            array_push($stack, ...array_reverse($children));
        }
        usort($units, static fn (array $left, array $right): int => (0 === $left[0] ? \PHP_INT_MAX : $left[0]) <=> (0 === $right[0] ? \PHP_INT_MAX : $right[0]));
        $ordered = [];
        foreach ($units as [, $members]) {
            foreach ($members as $element) {
                $ordered[] = $element;
            }
        }

        return $ordered;
    }

    /**
     * @param array<int, array{node: \Dom\Element, parent: ?\Dom\Element, candidate: bool, first: ?int, last: ?int, next: ?int}> $tree
     * @param array<int, array<int, int>>                                                                                        $ranks
     * @param \SplObjectStorage<\Dom\Element, list<\Dom\Element>>                                                                $scopes
     * @param \Closure(\Dom\Element): array<string, string>                                                                      $style
     *
     * @return list<\Dom\Element>
     */
    private static function members(int $owner, array $tree, array $ranks, \SplObjectStorage $scopes, \Closure $style): array
    {
        $members = [];
        $stack = [[$owner, $owner]];
        while ($stack) {
            [$id, $scope] = array_pop($stack);
            $node = $tree[$id]['node'];
            if (isset($scopes[$node])) {
                $tabindex = $node->getAttribute('tabindex');
                if (null !== $tabindex && is_numeric($tabindex) && (int) $tabindex < 0) {
                    continue;
                }
                $scope = $id;
            }
            if ($tree[$id]['candidate']) {
                $members[] = $node;
            }
            $children = [];
            $sort = isset($scopes[$node]) || 'contents' === ($style($node)['display'] ?? '');
            for ($child = $tree[$id]['first']; null !== $child; $child = $tree[$child]['next']) {
                $children[] = [$child, $sort ? (int) ($style($tree[$child]['node'])['reading-order'] ?? 0) : 0, $sort ? ($ranks[$scope][$child] ?? \PHP_INT_MAX) : 0];
            }
            if ($sort) {
                usort($children, static fn (array $left, array $right): int => ($left[1] <=> $right[1]) ?: $left[2] <=> $right[2]);
            }
            foreach (array_reverse($children) as [$child]) {
                $stack[] = [$child, $scope];
            }
        }

        return $members;
    }
}
