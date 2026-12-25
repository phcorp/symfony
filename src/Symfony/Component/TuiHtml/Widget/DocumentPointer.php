<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Widget;

use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

/**
 * @internal
 */
final class DocumentPointer
{
    /**
     * The point of a cell where the pointer hits, and the element it hits: the center of the cell over an image map,
     * whose areas can be smaller than a cell, its top left corner elsewhere.
     *
     * @return array{float, float, ?\Dom\Element}
     */
    public static function pointerCoordinates(int $row, int $column, RenderingResult $result, TerminalTextMeasurer $metrics): array
    {
        $x = $column * $metrics->cellWidth;
        $y = $row * $metrics->cellHeight;
        $element = $result->getElementAt($x, $y);
        if (null !== $element && ('area' === $element->localName || 'img' === $element->localName && $element->hasAttribute('usemap'))) {
            $x += $metrics->cellWidth / 2;
            $y += $metrics->cellHeight / 2;
            $element = $result->getElementAt($x, $y);
        }

        return [$x, $y, $element];
    }

    public static function linkCursor(RenderingResult $result, array $lines, array $viewport, ?\Dom\Element $focused, TerminalTextMeasurer $metrics): array
    {
        if ($focused instanceof \Dom\Element && 'area' === $focused->localName && $focused->hasAttribute('href') && !str_contains(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX)) {
            return self::imageMapCursor($result, $lines, $focused, $metrics);
        }
        if (!$focused instanceof \Dom\Element || 'a' !== strtolower($focused->localName) || !$focused->hasAttribute('href') || str_contains(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX)) {
            return $lines;
        }
        $point = $result->getFirstVisiblePoint($focused, $metrics->cellWidth, $metrics->cellHeight, $viewport[0], $viewport[1], static function (float $x, float $y, int $column, int $row) use ($lines): bool {
            [, $after] = TextMarkers::splitAround($lines[$row] ?? '', $column, 0);

            return '' !== trim(AnsiUtils::stripAnsiCodes(AnsiUtils::sliceByColumn($after, 0, 1)));
        });
        if (null !== $point) {
            $lines[$point['row']] = TextMarkers::insert($lines[$point['row']] ?? '', $point['column'], AnsiUtils::cursorMarker());
        }

        return $lines;
    }

    private static function imageMapCursor(RenderingResult $result, array $lines, \Dom\Element $focused, TerminalTextMeasurer $metrics): array
    {
        $href = UrlResolver::resolve($focused->getAttribute('href'), UrlResolver::baseOf($focused));
        $cursor = false;
        foreach ($lines as $row => $line) {
            $currentHref = null;
            $marked = '';
            foreach (AnsiUtils::walkCells($line) as $cell) {
                $currentHref = TerminalHyperlink::hrefOf($cell['text']) ?? $currentHref;
                if ($cell['width'] > 0 && $href === $currentHref && $focused === $result->getElementAt(($cell['col'] + 0.5) * $metrics->cellWidth, ($row + 0.5) * $metrics->cellHeight)) {
                    if (!$cursor) {
                        $marked .= AnsiUtils::cursorMarker();
                        $cursor = true;
                    }
                    $marked .= "\x1b[7m".$cell['text']."\x1b[27m";
                } else {
                    $marked .= $cell['text'];
                }
            }
            $lines[$row] = $marked;
        }

        return $lines;
    }
}
