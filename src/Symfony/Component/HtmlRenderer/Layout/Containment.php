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

use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;

/** @internal */
final class Containment
{
    /** The displays whose children are blockified as flex or grid items */
    public const ITEM_PARENTS = ['flex', 'inline-flex', 'grid', 'inline-grid', '-webkit-box', '-webkit-inline-box'];

    public static function skipsContents(array $style): bool
    {
        return isset($style['content-visibility']) && 'hidden' === strtolower(trim($style['content-visibility'])) && !\in_array($style['display'] ?? 'block', ['none', 'contents', 'inline', 'table', 'inline-table', 'ruby', 'ruby-base', 'ruby-text', 'ruby-text-container', 'table-row', 'table-row-group', 'table-header-group', 'table-footer-group', 'table-column', 'table-column-group'], true);
    }

    /** @return array{bool, bool} */
    public static function axes(array $style): array
    {
        if (self::skipsContents($style) && !\in_array($style['display'] ?? 'block', ['table', 'inline-table', 'table-cell'], true)) {
            return [true, true];
        }
        if (!isset($style['container-type']) && !isset($style['container']) && !isset($style['contain']) || self::inlineBox($style)) {
            return [false, false];
        }
        $type = $style['container-type'] ?? (str_contains($style['container'] ?? '', '/') ? explode('/', $style['container'], 2)[1] : 'normal');
        $types = preg_split('/\s+/', strtolower(trim($type)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $contain = preg_split('/\s+/', strtolower(trim($style['contain'] ?? 'none')), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $size = \in_array('size', $types, true) || (bool) array_intersect(['size', 'strict'], $contain);

        return [$size || \in_array('inline-size', $types, true) || \in_array('inline-size', $contain, true), $size];
    }

    /**
     * Whether the style makes a non-atomic inline box, which size, layout and paint containment have no effect on, and
     * which answers no container size query: floats, absolutely positioned boxes and flex and grid items are blocks.
     *
     * @param array<string, string>      $style
     * @param array<string, string>|null $parent The style of the parent, when the box does not carry its blockification
     */
    public static function inlineBox(array $style, ?array $parent = null): bool
    {
        return \in_array($style['display'] ?? 'block', ['inline', 'ruby', 'ruby-base', 'ruby-text'], true)
            && '1' !== ($style['-renderer-atomic-inline'] ?? null)
            && '1' !== ($style['-renderer-blockified'] ?? null)
            && 'none' === ($style['float'] ?? 'none')
            && !Box::isAbsolutelyPositioned($style)
            && !\in_array($parent['display'] ?? 'block', self::ITEM_PARENTS, true);
    }

    public static function layout(array $style): bool
    {
        if (self::skipsContents($style)) {
            return true;
        }
        if (!isset($style['container-type']) && !isset($style['container']) && !isset($style['contain']) || self::inlineBox($style)) {
            return false;
        }
        $type = $style['container-type'] ?? (str_contains($style['container'] ?? '', '/') ? explode('/', $style['container'], 2)[1] : 'normal');

        return (bool) preg_match('/(?:^|\s)(?:size|inline-size)(?:\s|$)/', strtolower($type)) || isset($style['contain']) && (bool) preg_match('/(?:^|\s)(?:layout|paint|content|strict)(?:\s|$)/', strtolower($style['contain']));
    }

    public static function fixed(array $style): bool
    {
        // Most styles set none of the properties read below
        if (!isset($style['transform']) && !isset($style['translate']) && !isset($style['rotate']) && !isset($style['scale']) && !isset($style['filter']) && !isset($style['backdrop-filter']) && !isset($style['-webkit-backdrop-filter']) && !isset($style['perspective'])
            && !isset($style['content-visibility']) && !isset($style['container-type']) && !isset($style['container']) && !isset($style['contain']) && !isset($style['will-change'])) {
            return false;
        }
        foreach (['transform', 'translate', 'rotate', 'scale', 'filter', 'backdrop-filter', '-webkit-backdrop-filter', 'perspective'] as $property) {
            if (isset($style[$property]) && !\in_array(strtolower(trim($style[$property])), ['none', ''], true)) {
                return true;
            }
        }
        if (self::layout($style)) {
            return true;
        }

        return isset($style['will-change']) && [] !== array_intersect(['transform', 'translate', 'rotate', 'scale', 'filter', 'backdrop-filter', 'perspective'], \array_map('trim', explode(',', strtolower($style['will-change']))));
    }

    public static function intrinsicSize(array $declarations): array
    {
        $sizes = [null, null];
        if (isset($declarations['contain-intrinsic-size'])) {
            $parts = array_values(array_filter(ValueTokenizer::split(trim($declarations['contain-intrinsic-size'])), static fn (string $part) => 'auto' !== strtolower($part)));
            $sizes = [$parts[0] ?? null, $parts[1] ?? $parts[0] ?? null];
        }
        foreach ([0 => ['contain-intrinsic-width', 'contain-intrinsic-inline-size'], 1 => ['contain-intrinsic-height', 'contain-intrinsic-block-size']] as $axis => $properties) {
            foreach ($properties as $property) {
                if (isset($declarations[$property])) {
                    $parts = array_values(array_filter(ValueTokenizer::split(trim($declarations[$property])), static fn (string $part) => 'auto' !== strtolower($part)));
                    $sizes[$axis] = $parts[0] ?? null;
                }
            }
        }

        return \array_map(static fn (?string $size) => null === $size || 'none' === strtolower($size) ? null : $size, $sizes);
    }
}
