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

use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\LogicalProperties;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\ScrollGeometry;

/** @internal The scroll buttons and the scroll marker group of a box. */
final class ScrollControls
{
    /**
     * Whether a box has a ::scroll-marker-group: like Chrome, any box whose overflow is not visible or clip, inline text
     * too, which does not scroll.
     *
     * @param array<string, string> $style
     */
    public static function hostsMarkerGroup(array $style): bool
    {
        return \in_array($style['scroll-marker-group'] ?? 'none', ['before', 'after'], true) && !\in_array($style['display'] ?? 'block', ['none', 'contents', 'ruby-pair'], true)
            && (!\in_array(ComputedValues::overflowAxis($style, false), ['visible', 'clip'], true) || !\in_array(ComputedValues::overflowAxis($style, true), ['visible', 'clip'], true));
    }

    /**
     * The display of a scroll button: like Chrome, which lays it out as a button, an inline-level display that is not
     * a formatting context of its own, or a part of a table, is inline-block.
     */
    public static function display(string $display): string
    {
        $layout = CssParser::display($display);

        return !str_contains($display, 'list-item') && (\in_array($layout, ['inline', 'inline-table', 'run-in', 'math', 'ruby-base'], true) || str_starts_with($layout, 'table-')) ? 'inline-block' : $display;
    }

    /**
     * Places the scroll buttons and the marker group of a box: like Chrome, they are its siblings, the buttons after it, then
     * the group after it or before it, and the first or last children of the root.
     *
     * @param list<Box> $before
     * @param list<Box> $after
     */
    public static function compose(Box $box, array $before, array $after): Box
    {
        if (!$before && !$after) {
            return $box;
        }
        // The line breaks that inline boxes preserve, which their parent looks for, stay seen through what holds them
        $style = [];
        foreach ([...$before, $box, ...$after] as $child) {
            if (\in_array($child->display, ['inline', 'ruby', 'contents'], true) && isset($child->style['-renderer-preserved-breaks'])) {
                $style['-renderer-preserved-breaks'] = '1';
            }
        }
        // The root holds them, and a box of display contents, which leaves its children in its place, keeps them after them
        if ('contents' === $box->display || $box->node?->ownerDocument?->documentElement === $box->node) {
            return $box->with('contents' === $box->display ? $style + $box->style : null, [...$before, ...$box->children, ...$after]);
        }

        return new Box(null, 'contents', $style, [...$before, $box, ...$after]);
    }

    /**
     * The physical directions of the scroll buttons of a box, in the order Chrome generates them: that of their logical
     * directions, block-start, inline-start, inline-end and block-end.
     *
     * @param array<string, string> $style
     *
     * @return list<'up'|'down'|'left'|'right'>
     */
    public static function directions(array $style): array
    {
        return \array_map(static fn (string $side): string => self::direction($side, $style), ['block-start', 'inline-start', 'inline-end', 'block-end']);
    }

    /**
     * The physical direction of the scroll button of a logical side of a box.
     *
     * @param array<string, string> $style
     *
     * @return 'up'|'down'|'left'|'right'
     */
    public static function direction(string $side, array $style): string
    {
        $mode = $style['writing-mode'] ?? 'horizontal-tb';
        $direction = match (LogicalProperties::physical('inset-'.$side, $mode, $style['direction'] ?? 'ltr')) {
            'top' => 'up',
            'bottom' => 'down',
            'left' => 'left',
            default => 'right',
        };

        // Like Chrome, the lines of sideways-lr run from bottom to top, which the layout of vertical text leaves out
        return 'sideways-lr' === $mode && str_starts_with($side, 'inline-') ? ['up' => 'down', 'down' => 'up'][$direction] : $direction;
    }

    /**
     * How far a button scrolls a port of this extent: like Chrome, 87.5% of it, but no less than all of it but 40px.
     */
    public static function pageSize(float $extent): float
    {
        $extent = floor(max(0.0, $extent));

        return max(floor($extent * .875), $extent - 40.0, 1.0);
    }

    public static function action(?string $role): ?string
    {
        return match ($role) {
            'scroll-button(up)' => 'up', 'scroll-button(down)' => 'down',
            'scroll-button(left)' => 'left', 'scroll-button(right)' => 'right',
            default => null,
        };
    }

    public static function available(?ScrollGeometry $geometry, string $direction): bool
    {
        return null !== $geometry && match ($direction) {
            'up' => $geometry->offsetY > 0,
            'down' => $geometry->offsetY < $geometry->maxY,
            'left' => $geometry->offsetX > $geometry->minX,
            'right' => $geometry->offsetX < $geometry->maxX,
            default => false,
        };
    }
}
