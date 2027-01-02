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

use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Font\FontStyle;

/**
 * Resolves the stretch sizes of an element before layout, like Chrome (CSS Sizing 4, stretch-fit). A stretch size
 * fills the containing block with the margin box, as the percentage that leaves room for the margins, sized as a
 * border box: it behaves as auto wherever such a percentage does. A flex item on its cross axis and a grid item fill
 * their line or area as when stretched by their alignment, and a block in flow takes the width an automatic one
 * gives it, beside floats too.
 *
 * @internal
 */
final class StretchSize
{
    private const PROPERTIES = ['width', 'height', 'min-width', 'min-height', 'max-width', 'max-height'];
    private const ITEM_PARENTS = ['flex', 'inline-flex', 'grid', 'inline-grid'];
    private const BLOCK_LEVEL = ['block', 'list-item', 'flow-root', 'flex', 'grid', 'table'];

    /**
     * @param array<string, string> $style
     * @param array<string, string> $parent     The style of the parent
     * @param bool                  $root       Whether the element is the root, whose containing block is the viewport
     * @param bool                  $parentRoot Whether its parent is the root, which is a formatting root
     * @param bool                  $replaced   Whether it is a replaced element or a control, which a block width does not fill
     *
     * @return array<string, string>
     */
    public static function resolve(array $style, array $parent, bool $root, bool $parentRoot, bool $replaced): array
    {
        $stretched = [];
        foreach (self::PROPERTIES as $property) {
            if ('stretch' === ($style[$property] ?? null)) {
                $stretched[] = $property;
            }
        }
        if (!$stretched) {
            return $style;
        }
        $positioned = Box::isAbsolutelyPositioned($style);
        $item = !$positioned && \in_array($parent['display'] ?? 'block', self::ITEM_PARENTS, true);
        $display = $style['display'] ?? 'inline';
        $inFlowBlock = !$root && !$positioned && !$item && 'none' === ($style['float'] ?? 'none') && \in_array($display, self::BLOCK_LEVEL, true);
        $sizes = $margins = [];
        foreach ($stretched as $property) {
            $vertical = str_ends_with($property, 'height');
            $grid = $item && str_contains($parent['display'], 'grid');
            if ($item && \in_array($property, ['width', 'height'], true) && ($grid || $vertical !== str_starts_with($parent['flex-direction'] ?? 'row', 'column'))) {
                $style[$property] = 'auto';
                $style[$vertical || !$grid ? 'align-self' : 'justify-self'] = 'stretch';
                // which its auto margins do not keep from stretching
                foreach ($vertical ? ['top', 'bottom'] : ['left', 'right'] as $edge) {
                    if ('auto' === strtolower(self::edge($style, 'margin', $edge))) {
                        $style['margin-'.$edge] = '0';
                    }
                }
                continue;
            }
            if ('width' === $property && $inFlowBlock && !$replaced && 'table' !== $display) {
                $style[$property] = 'auto';
                continue;
            }
            $style[$property] = self::fill($style, $parent, $vertical, $positioned, $inFlowBlock, $parentRoot, $margins);
            $sizes[] = $property;
        }
        if ($sizes) {
            $style['-renderer-stretch-sizes'] = implode(' ', $sizes);
        }
        if ($margins) {
            $style['-renderer-stretch-margins'] = implode(' ', array_keys($margins));
        }

        return $style;
    }

    /**
     * Takes the percentage vertical margins that a stretch height left out, as -renderer-stretch-margins lists them, off
     * it: they are percentages of the width of the containing block, which layout alone knows.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    public static function marginRoom(array $style, float $width, LayoutUnits $units, FontStyle $font): array
    {
        $margin = $units->edges($style, 'margin', $width, $font);
        $room = 0.0;
        foreach (explode(' ', $style['-renderer-stretch-margins']) as $edge) {
            $room += 'top' === $edge ? $margin[0] : $margin[2];
        }
        foreach (explode(' ', $style['-renderer-stretch-sizes']) as $property) {
            if (str_ends_with($property, 'height')) {
                $style[$property] = 'calc('.$style[$property].' - '.$room.'px)';
            }
        }
        unset($style['-renderer-stretch-margins']);

        return $style;
    }

    /**
     * The percentage of the containing block less the margins, and the insets of a positioned box. The margins that can
     * collapse with those of the parent of a block in flow count for nothing, as CSS Sizing 4 says. The percentage
     * vertical margins, of the width, go to $margins, for marginRoom().
     *
     * @param array<string, string> $style
     * @param array<string, string> $parent
     * @param array<string, true>   $margins
     */
    private static function fill(array $style, array $parent, bool $vertical, bool $positioned, bool $inFlowBlock, bool $parentRoot, array &$margins): string
    {
        $terms = [];
        foreach ($vertical ? ['top', 'bottom'] : ['left', 'right'] as $edge) {
            if ($positioned && 'auto' !== $inset = strtolower(trim($style[$edge] ?? 'auto'))) {
                $terms[] = $inset;
            }
            $margin = strtolower(self::edge($style, 'margin', $edge));
            if ('auto' === $margin || self::zero($margin) || $vertical && $inFlowBlock && !self::separates($parent, $edge, $parentRoot)) {
                continue;
            }
            if ($vertical && str_contains($margin, '%')) {
                $margins[$edge] = true;
            } else {
                $terms[] = $margin;
            }
        }

        return $terms ? 'calc(100% - ('.implode(') - (', $terms).'))' : '100%';
    }

    /**
     * Whether a block keeps the margin of its child on one edge apart from its own: by a padding or a border there, or
     * as a formatting root.
     *
     * @param array<string, string> $parent
     */
    private static function separates(array $parent, string $edge, bool $parentRoot): bool
    {
        if ($parentRoot || !\in_array($parent['display'] ?? 'block', ['block', 'list-item', 'inline', 'contents'], true) || 'none' !== ($parent['float'] ?? 'none') || Box::isAbsolutelyPositioned($parent) || Containment::layout($parent)
            || isset($parent['columns']) || isset($parent['column-count']) || isset($parent['column-width'])
            || !\in_array(ComputedValues::overflowAxis($parent, false), ['visible', 'clip'], true) || !\in_array(ComputedValues::overflowAxis($parent, true), ['visible', 'clip'], true)) {
            return true;
        }
        if (!self::zero(self::edge($parent, 'padding', $edge))) {
            return true;
        }
        if (\in_array(strtolower($parent['border-'.$edge.'-style'] ?? $parent['border-style'] ?? 'none'), ['none', 'hidden'], true)) {
            return false;
        }

        return !self::zero($parent['border-'.$edge.'-width'] ?? (isset($parent['border-width']) ? self::edge($parent, 'border-width', $edge) : 'medium'));
    }

    /**
     * The value of one edge of a property, from its longhand or its shorthand.
     *
     * @param array<string, string> $style
     */
    private static function edge(array $style, string $property, string $edge): string
    {
        $longhand = 'border-width' === $property ? 'border-'.$edge.'-width' : $property.'-'.$edge;
        if (isset($style[$longhand])) {
            return trim($style[$longhand]);
        }
        $values = ValueTokenizer::split($style[$property] ?? '0');

        return match ($edge) {
            'top' => $values[0] ?? '0',
            'right' => $values[1] ?? $values[0] ?? '0',
            'bottom' => $values[2] ?? $values[0] ?? '0',
            default => $values[3] ?? $values[1] ?? $values[0] ?? '0',
        };
    }

    private static function zero(string $length): bool
    {
        return (bool) preg_match('/^[+-]?(?:0+\.?0*|\.0+)[a-z%]*$/iD', $length);
    }
}
