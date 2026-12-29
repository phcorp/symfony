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
final class PresentationalHints
{
    /**
     * @param array<string, string> $attributes      The attributes of the element
     * @param array<string, string> $tableAttributes The attributes of the table of a cell
     */
    public static function declarations(string $tagName, array $attributes, array $tableAttributes = []): string
    {
        $hints = [];
        $length = static fn (string $value): ?string => match (true) {
            1 === preg_match('/^\s*(\d{1,4})\s*$/', $value, $m) => $m[1].'px',
            1 === preg_match('/^\s*(\d{1,3}(?:\.\d+)?)%\s*$/', $value, $m) => $m[1].'%',
            default => null,
        };
        $cells = ['td', 'th'];
        if (\in_array($tagName, ['table', ...$cells], true) && isset($attributes['width']) && null !== $width = $length($attributes['width'])) {
            $hints[] = 'width: '.$width;
        }
        // The height of a table, a row or a cell, a cell's unless zero, like the HTML Standard
        if (\in_array($tagName, ['table', 'tr', ...$cells], true) && null !== ($height = $length($attributes['height'] ?? '')) && (!\in_array($tagName, $cells, true) || 0.0 !== (float) $height)) {
            $hints[] = 'height: '.$height;
        }
        if (\in_array($tagName, ['iframe', 'marquee'], true)) {
            foreach (['width', 'height'] as $side) {
                if (isset($attributes[$side]) && null !== $size = $length($attributes[$side])) {
                    $hints[] = $side.': '.$size;
                }
            }
        }
        // The align of a division, a paragraph or a table part aligns the blocks it holds too, like Chrome's -webkit- values
        $legacyAlign = \in_array($tagName, ['p', 'div', 'tr', 'thead', 'tbody', 'tfoot', ...$cells], true);
        if ($legacyAlign && \in_array($align = strtolower(trim($attributes['align'] ?? '')), ['left', 'right', 'center', 'middle'], true)) {
            $hints[] = 'text-align: -webkit-'.('middle' === $align ? 'center' : $align);
        } elseif (\in_array($tagName, ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'caption', 'tr', 'thead', 'tbody', 'tfoot', ...$cells], true) && \in_array($align = strtolower(trim($attributes['align'] ?? '')), ['left', 'right', 'center', 'justify'], true)) {
            $hints[] = 'text-align: '.$align;
        }
        // A table centered, like the button of an email, or floated, like an image beside the text, by its align
        $align = strtolower(trim($attributes['align'] ?? ''));
        if ('table' === $tagName && 'center' === $align) {
            $hints[] = 'margin-left: auto';
            $hints[] = 'margin-right: auto';
        } elseif (\in_array($tagName, ['table', 'img'], true) && \in_array($align, ['left', 'right'], true)) {
            $hints[] = 'float: '.$align;
        }
        // The valign of a table part or a cell, like the HTML Standard
        if (\in_array($tagName, ['tr', 'thead', 'tbody', 'tfoot', ...$cells], true) && \in_array($valign = strtolower(trim($attributes['valign'] ?? '')), ['top', 'middle', 'bottom', 'baseline'], true)) {
            $hints[] = 'vertical-align: '.$valign;
        }
        if (\in_array($tagName, $cells, true) && isset($attributes['nowrap'])) {
            $hints[] = 'white-space: nowrap';
        }
        // <font color>, like browsers: a color only
        if ('font' === $tagName && preg_match('/^\s*(#[0-9a-f]{3,8}|[a-z]{3,20})\s*$/i', $attributes['color'] ?? '', $m)) {
            $hints[] = 'color: '.$m[1];
        }
        // <font size>: 1 to 7, or more or less than 3, a keyword of font-size; <font face>: the families
        if ('font' === $tagName && preg_match('/^\s*([+-]?)(\d+)/', $attributes['size'] ?? '', $m)) {
            $size = max(1, min(7, '' === $m[1] ? (int) $m[2] : 3 + ('+' === $m[1] ? 1 : -1) * (int) $m[2]));
            $hints[] = 'font-size: '.['x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large'][$size - 1];
        }
        if ('font' === $tagName && preg_match('/^[\w\s,"\'-]+$/u', $face = trim($attributes['face'] ?? ''))) {
            $hints[] = 'font-family: '.$face;
        }
        // A color only: nothing else can go through
        if (\in_array($tagName, ['body', 'table', 'tr', ...$cells], true) && preg_match('/^\s*(#[0-9a-f]{3,8}|[a-z]{3,20})\s*$/i', $attributes['bgcolor'] ?? '', $m)) {
            $hints[] = 'background-color: '.$m[1];
        }
        if ('table' === $tagName && preg_match('/^\s*(\d{1,3})?\s*$/', $attributes['border'] ?? 'x', $m)) {
            $hints[] = '' === ($m[1] ?? '') || (int) $m[1] > 0 ? 'border: 1px solid' : 'border: none';
        }
        // The spacing of the cells of a table, their padding and, in a table with a border, theirs, like the HTML Standard
        if ('table' === $tagName && preg_match('/^\s*(\d{1,4})/', $attributes['cellspacing'] ?? '', $m)) {
            $hints[] = 'border-spacing: '.$m[1].'px';
        }
        if (\in_array($tagName, $cells, true) && preg_match('/^\s*(\d{1,4})/', $tableAttributes['cellpadding'] ?? '', $m)) {
            $hints[] = 'padding: '.$m[1].'px';
        }
        if (\in_array($tagName, $cells, true) && preg_match('/^\s*(\d{1,3})?\s*$/', $tableAttributes['border'] ?? 'x', $m) && ('' === ($m[1] ?? '') || (int) $m[1] > 0)) {
            $hints[] = 'border: 1px solid';
        }
        // A legend placed in the border of its fieldset by its align, like the HTML Standard
        if ('legend' === $tagName && \in_array($align, ['left', 'center', 'right'], true)) {
            $hints[] = 'justify-self: '.$align;
            $hints[] = 'text-align: '.$align;
        }
        // A rule of a width, placed by its align, like <hr width="50%" align="left">
        if ('hr' === $tagName && null !== $width = $length($attributes['width'] ?? '')) {
            $hints[] = 'width: '.$width;
            $hints[] = match (strtolower(trim($attributes['align'] ?? ''))) {
                'left' => 'margin-right: auto',
                'right' => 'margin-left: auto',
                default => 'margin-left: auto; margin-right: auto',
            };
        }

        return implode('; ', $hints);
    }
}
