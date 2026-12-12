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

use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/** @internal */
final class InlineVisualOrder
{
    public static function apply(array $fragments, FontStyle $font, TextRunMeasurerInterface $measurer, \Closure $fontOf, \Closure $translate, int &$remaining, ?array &$context = null): ?array
    {
        if (null === $measured = self::units($fragments, $font, $fontOf, $remaining)) {
            return null;
        }
        [$units, $text, $count] = $measured;
        $clusters = null !== $context ? self::contextClusters($units, $font, $measurer, $remaining, $context) : $measurer->measureRun($text, $font)->glyphClusters;
        if (null === $clusters || !$clusters || \count($clusters) > $count || null === $clusters = self::coveringClusters($clusters, $count)) {
            return null;
        }
        if (null === $plans = self::plans($units, $clusters, $font)) {
            return null;
        }
        $left = min(array_map(static fn (Fragment $part): float => $part->bounds->x, $fragments));
        $right = max(array_map(static fn (Fragment $part): float => $part->bounds->x + $part->bounds->width, $fragments));
        if (!self::equal(array_sum(array_column($plans, 'width')), $right - $left)) {
            return null;
        }
        $order = array_keys($plans);
        usort($order, static fn (int $a, int $b): int => $plans[$a]['visual'] <=> $plans[$b]['visual']);
        $required = 0;
        foreach ($order as $index) {
            $plans[$index]['x'] = $left;
            $left += $plans[$index]['width'];
            if (isset($plans[$index]['leaf'])) {
                $required += 1 + \count($plans[$index]['path']);
            }
        }
        if ($required > $remaining) {
            throw new LengthException('Visual text runs exceed the inline fragment limit.');
        }
        $remaining -= $required;
        $result = [];
        foreach ($plans as $plan) {
            if (!isset($plan['leaf'])) {
                $result[] = self::textDirection($translate($plan['fragment'], $plan['x'] - $plan['fragment']->bounds->x, 0.0), 'ltr');
                continue;
            }
            $leaf = $plan['leaf'];
            $part = new Fragment($leaf->node, new Rect($plan['x'], $leaf->bounds->y, $plan['width'], $leaf->bounds->height), array_replace($leaf->style, ['direction' => $plan['direction']]), $plan['text'], [], null, null, [], $leaf->run?->slice($plan['from'], $plan['size']), $leaf->pseudoElement, null, null, null, null, null, null, null, null, null, null, null, $leaf->paintOrder);
            foreach (array_reverse($plan['path']) as $parent) {
                $part = new Fragment($parent->node, new Rect($plan['x'], $parent->bounds->y, $plan['width'], $parent->bounds->height), $parent->style, null, [$part], null, null, $parent->backgrounds, null, $parent->pseudoElement, null, null, null, null, null, $parent->surfaceBackground, null, null, null, null, null, $parent->paintOrder);
            }
            $result[] = $part;
        }

        return $result;
    }

    /**
     * Collects the text of each fragment of a line with the leaves it comes from, if their geometry lets their glyphs be reordered.
     *
     * @return array{list<array{Fragment, int, int, list<string>, bool, list<Fragment>, list<Fragment>}>, string, int}|null The units, their text and its grapheme count
     */
    private static function units(array $fragments, FontStyle $font, \Closure $fontOf, int $remaining): ?array
    {
        $fontValues = get_object_vars($font);
        unset($fontValues['direction']);
        $text = '';
        $units = [];
        $count = 0;
        foreach ($fragments as $fragment) {
            $leaves = [];
            if (!self::leaves($fragment, $leaves, $fontValues, $fontOf)) {
                return null;
            }
            $value = implode('', array_column($leaves, 'text'));
            $length = preg_match_all('/\X/u', $value);
            if (!$length || $length > $remaining - $count) {
                return null;
            }
            preg_match_all('/\X/u', $value, $matches);
            $path = [];
            $decorated = isset($fragment->style['-renderer-decoration-before']);
            if (!$decorated) {
                if (1 !== \count($leaves)) {
                    return null;
                }
                $part = $fragment;
                while (null === $part->text) {
                    if (1 !== \count($part->children) || !self::equal($part->bounds->x, $leaves[0]->bounds->x) || !self::equal($part->bounds->width, $leaves[0]->bounds->width)) {
                        return null;
                    }
                    $path[] = $part;
                    $part = $part->children[0];
                }
            }
            $units[] = [$fragment, $count, $length, $matches[0], $decorated, $path, $leaves];
            $count += $length;
            $text .= $value;
        }

        return [$units, $text, $count];
    }

    /**
     * The glyph clusters of the line, cut from those of its whole paragraph shaped once.
     */
    private static function contextClusters(array $units, FontStyle $font, TextRunMeasurerInterface $measurer, int $remaining, array &$context): ?array
    {
        if ($context['characters'] > $remaining) {
            throw new LengthException('Paragraph shaping exceeds the inline fragment limit.');
        }
        $positions = [];
        $updates = [];
        foreach ($units as [, , , , , , $leaves]) {
            foreach ($leaves as $leaf) {
                $id = spl_object_id($leaf->node);
                if (!isset($context['sources'][$id])) {
                    return null;
                }
                $source = $updates[$id] ?? $context['sources'][$id];
                $start = strpos($source[2], $leaf->text, $source[3]);
                if (false === $start || '' !== trim(substr($source[2], $source[3], $start - $source[3]), ' ')) {
                    return null;
                }
                $from = $source[1] + $source[4] + $start - $source[3];
                $length = preg_match_all('/\X/u', $leaf->text);
                for ($offset = 0; $offset < $length; ++$offset) {
                    $positions[$from + $offset] = \count($positions);
                }
                $source[3] = $start + \strlen($leaf->text);
                $source[4] = $from - $source[1] + $length;
                $updates[$id] = $source;
            }
        }
        foreach ($updates as $id => $source) {
            $context['sources'][$id] = $source;
        }
        $measurement = $context['measurement'] ??= $measurer->measureRun($context['text'], $font);
        if (!isset($context['clusters'])) {
            $context['clusters'] = $measurement->glyphClusters ?? [];
            usort($context['clusters'], static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            $covered = 0;
            foreach ($context['clusters'] as $cluster) {
                if ($cluster['start'] < $covered || $cluster['end'] > $context['characters']) {
                    $context['clusters'] = [];
                    break;
                }
                $covered = $cluster['end'];
            }
        }
        $full = $context['clusters'];
        if (!$positions || !$full) {
            return null;
        }
        $from = min(array_keys($positions));
        $to = max(array_keys($positions));
        $low = 0;
        $high = \count($full);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $full[$middle]['end'] <= $from ? $low = $middle + 1 : $high = $middle;
        }
        $clusters = [];
        for ($index = $low; isset($full[$index]) && $full[$index]['start'] <= $to; ++$index) {
            $cluster = $full[$index];
            $start = $positions[$cluster['start']] ?? null;
            $end = $positions[$cluster['end'] - 1] ?? null;
            if (null === $start && null === $end) {
                continue;
            }
            if (null === $start || null === $end || $cluster['end'] - $cluster['start'] !== $end - $start + 1) {
                return null;
            }
            $cluster['start'] = $start;
            $cluster['end'] = $end + 1;
            $clusters[] = $cluster;
        }

        return $clusters;
    }

    /**
     * The clusters sorted by their logical start, if each is visible and together they cover the text without gaps.
     */
    private static function coveringClusters(array $clusters, int $count): ?array
    {
        usort($clusters, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $covered = 0;
        foreach ($clusters as $cluster) {
            if ($cluster['start'] !== $covered || $cluster['end'] > $count || $cluster['bounds']->width <= 0) {
                return null;
            }
            $covered = $cluster['end'];
        }
        if ($covered !== $count) {
            return null;
        }

        return $clusters;
    }

    /**
     * The visual runs of each unit, laid out left to right.
     */
    private static function plans(array $units, array $clusters, FontStyle $font): ?array
    {
        $plans = [];
        $cursor = 0;
        foreach ($units as [$fragment, $start, $length, $glyphs, $decorated, $path, $leaves]) {
            if (null === $groups = self::directionGroups($clusters, $cursor, $start + $length, $font)) {
                return null;
            }
            if ($decorated) {
                if (1 !== \count($groups) || 'ltr' !== $groups[0][1]) {
                    return null;
                }
                $used = $fragment->style;
                $edges = (float) ($used['padding-left'] ?? 0) + (float) ($used['padding-right'] ?? 0) + (float) ($used['border-left-width'] ?? 0) + (float) ($used['border-right-width'] ?? 0);
                $advance = array_sum(array_map(static fn (array $cluster): float => $cluster['bounds']->width, $groups[0][0]));
                if (!self::equal($advance + $edges, $fragment->bounds->width)) {
                    return null;
                }
                $plans[] = ['fragment' => $fragment, 'visual' => $groups[0][0][0]['bounds']->x, 'width' => $fragment->bounds->width];
                continue;
            }
            foreach ($groups as [$group, $direction]) {
                $left = min(array_map(static fn (array $cluster): float => $cluster['bounds']->x, $group));
                $right = max(array_map(static fn (array $cluster): float => $cluster['bounds']->x + $cluster['bounds']->width, $group));
                $from = $group[0]['start'] - $start;
                $size = $group[array_key_last($group)]['end'] - $start - $from;
                $plans[] = ['fragment' => $fragment, 'visual' => $left, 'width' => $right - $left, 'leaf' => $leaves[0], 'path' => $path, 'from' => $from, 'size' => $size, 'text' => implode('', \array_slice($glyphs, $from, $size)), 'direction' => $direction];
            }
        }

        return $plans;
    }

    /**
     * Groups the clusters of a unit from $cursor into runs adjacent on screen in one direction.
     *
     * @return list<array{list<array>, string}>|null
     */
    private static function directionGroups(array $clusters, int &$cursor, int $end, FontStyle $font): ?array
    {
        $groups = [];
        $group = [];
        $direction = null;
        while (isset($clusters[$cursor]) && $clusters[$cursor]['start'] < $end) {
            $cluster = $clusters[$cursor++];
            if ($cluster['end'] > $end) {
                return null;
            }
            if ($group) {
                $previous = $group[array_key_last($group)]['bounds'];
                $next = $cluster['bounds'];
                $adjacent = self::equal($previous->x + $previous->width, $next->x) ? 'ltr' : (self::equal($next->x + $next->width, $previous->x) ? 'rtl' : null);
                $previousDirection = $group[array_key_last($group)]['direction'] ?? null;
                $resolved = $cluster['direction'] ?? null;
                if (null === $adjacent || null !== $direction && $adjacent !== $direction || null !== $previousDirection && null !== $resolved && $previousDirection !== $resolved) {
                    $groups[] = [$group, $direction ?? $group[0]['direction'] ?? $font->direction];
                    $group = [];
                    $direction = null;
                } else {
                    $direction = $adjacent;
                }
            }
            if (!$group) {
                $direction = $cluster['direction'] ?? null;
            }
            $group[] = $cluster;
        }
        if ($group) {
            $groups[] = [$group, $direction ?? $group[0]['direction'] ?? $font->direction];
        }

        return $groups;
    }

    private static function leaves(Fragment $fragment, array &$leaves, array $fontValues, \Closure $fontOf): bool
    {
        if (null !== $fragment->image || null !== $fragment->content || null !== $fragment->pseudoElement || null !== $fragment->topLayer || null !== $fragment->transform || null !== $fragment->scroll || null !== $fragment->borderImage || null !== $fragment->anchor || null !== $fragment->outline || null !== $fragment->shadows || null !== $fragment->fieldset || null !== $fragment->clip || null !== $fragment->mask || 'horizontal-tb' !== ($fragment->style['writing-mode'] ?? 'horizontal-tb') || 'normal' !== ($fragment->style['unicode-bidi'] ?? 'normal')) {
            return false;
        }
        if ($fragment->backgrounds || 'static' !== ($fragment->style['position'] ?? 'static') || 'none' !== ($fragment->style['float'] ?? 'none') || 'baseline' !== ($fragment->style['vertical-align'] ?? 'baseline') || '1' !== ($fragment->style['opacity'] ?? '1') || array_any(['transform', 'translate', 'rotate', 'scale', 'filter', 'backdrop-filter', 'clip-path', 'mask-image'], static fn (string $property): bool => 'none' !== ($fragment->style[$property] ?? 'none')) || 'normal' !== ($fragment->style['mix-blend-mode'] ?? 'normal') || 'auto' !== ($fragment->style['isolation'] ?? 'auto')) {
            return false;
        }
        $values = get_object_vars($fontOf($fragment->style));
        unset($values['direction']);
        if ($values !== $fontValues) {
            return false;
        }
        if (null !== $fragment->text) {
            if ($fragment->children || !$fragment->node instanceof \Dom\Text) {
                return false;
            }
            $leaves[] = $fragment;

            return true;
        }
        if (!$fragment->children) {
            return false;
        }
        foreach ($fragment->children as $child) {
            if (!self::leaves($child, $leaves, $fontValues, $fontOf)) {
                return false;
            }
        }

        return true;
    }

    private static function textDirection(Fragment $fragment, string $direction): Fragment
    {
        $children = array_map(static fn (Fragment $child): Fragment => self::textDirection($child, $direction), $fragment->children);
        $style = null === $fragment->text ? $fragment->style : array_replace($fragment->style, ['direction' => $direction]);
        if ($children === $fragment->children && $style === $fragment->style) {
            return $fragment;
        }

        return new Fragment($fragment->node, $fragment->bounds, $style, $fragment->text, $children, $fragment->image, $fragment->transform, $fragment->backgrounds, $fragment->run, $fragment->pseudoElement, $fragment->topLayer, $fragment->scroll, $fragment->borderImage, $fragment->anchor, $fragment->content, $fragment->surfaceBackground, $fragment->outline, $fragment->shadows, $fragment->fieldset, $fragment->clip, $fragment->mask, $fragment->paintOrder);
    }

    private static function equal(float $a, float $b): bool
    {
        return abs($a - $b) <= 16 * \PHP_FLOAT_EPSILON * max(abs($a), abs($b), \PHP_FLOAT_MIN);
    }
}
