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

use Symfony\Component\HtmlRenderer\Layout\LazyTranslation;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * @experimental
 *
 * @internal
 */
final class DocumentPointer
{
    public static function pointerCoordinates(int $row, int $column, RenderingResult $result, TerminalTextMeasurer $metrics): array
    {
        $x = $column * $metrics->cellWidth;
        $y = $row * $metrics->cellHeight;
        $hit = $result->getHitWitness($x, $y);
        $element = $hit['element'] ?? null;
        if (null !== $element && ('area' === $element->localName || 'img' === $element->localName && $element->hasAttribute('usemap'))) {
            $x += $metrics->cellWidth / 2;
            $y += $metrics->cellHeight / 2;
            $hit = $result->getHitWitness($x, $y);
            $element = $hit['element'] ?? null;
        }

        return [$x, $y, $element, $hit];
    }

    public static function linkCursor(RenderingResult $result, array $lines, array $viewport, ?\Dom\Element $focused, TerminalTextMeasurer $metrics, ?MediaContext $media): array
    {
        if ($focused instanceof \Dom\Element && 'area' === $focused->localName && $focused->hasAttribute('href') && !str_contains(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX)) {
            return self::imageMapCursor($result, $lines, $focused, $metrics);
        }
        if (!$focused instanceof \Dom\Element || 'a' !== strtolower($focused->localName) || !$focused->hasAttribute('href') || str_contains(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX)) {
            return $lines;
        }
        // A subtree left out lies outside its clips, where no cell of it could take the cursor
        $steps = $result->getPaintedSteps();
        $pruned = new \SplObjectStorage();
        foreach ($steps as $step) {
            if ('pruned' === $step['type']) {
                $pruned[$step['fragment']] = true;
            }
        }
        $eligible = new \SplObjectStorage();
        $stack = [[$result->getLayout(), false, true]];
        while ($stack) {
            [$fragment, $inside, $visible] = array_pop($stack);
            $inside = $inside || $fragment->node === $focused;
            $visible = $visible && (float) ($fragment->style['opacity'] ?? 1) > 0;
            if ($visible && isset($fragment->style['filter'])) {
                [$filter] = Filter::split($fragment->style['filter']);
                $filter = null !== $filter ? Filter::parse($filter) : null;
                if (null !== $filter && array_any($filter->functions, static fn (array $function): bool => 'opacity' === $function[0] && $function[1] <= 0)) {
                    $visible = false;
                }
            }
            $color = $fragment->style['color'] ?? 'black';
            $fill = $fragment->style['-webkit-text-fill-color'] ?? $color;
            if ('currentcolor' === strtolower($fill)) {
                $fill = $color;
            }
            if ($inside && $visible && !PaintOrder::isHidden($fragment) && null !== $fragment->text && '' !== trim($fragment->text) && TerminalColor::color($fill, $media ?? new MediaContext()) instanceof Color) {
                $eligible[$fragment] = true;
            }
            // Nothing in a subtree left out has a step
            if (isset($pruned[$fragment])) {
                continue;
            }
            foreach ($fragment->children as $child) {
                // A copy that painting left unbuilt holds no step, and reading it would build it
                if (!LazyTranslation::isBuilt($child)) {
                    continue;
                }
                $stack[] = [$child, $inside, $visible];
            }
        }
        foreach ($steps as $step) {
            $fragment = $step['fragment'];
            if ('content' !== $step['type'] || !isset($eligible[$fragment])) {
                continue;
            }
            $matrix = $step['matrix'];
            // The terminal backend paints translations; other transforms have no matching cell geometry.
            if (abs($matrix[0] - 1) > 1e-9 || abs($matrix[1]) > 1e-9 || abs($matrix[2]) > 1e-9 || abs($matrix[3] - 1) > 1e-9) {
                continue;
            }
            $bounds = $fragment->bounds;
            $left = max(0, (int) floor(($bounds->x + $matrix[4]) / $metrics->cellWidth));
            $top = max(0, (int) floor(($bounds->y + $matrix[5]) / $metrics->cellHeight));
            $right = min($viewport[0], (int) ceil(($bounds->x + $bounds->width + $matrix[4]) / $metrics->cellWidth));
            $bottom = min($viewport[1], (int) ceil(($bounds->y + $bounds->height + $matrix[5]) / $metrics->cellHeight));
            for ($row = $top; $row < $bottom; ++$row) {
                for ($column = $left; $column < $right; ++$column) {
                    $x = min($bounds->x + $bounds->width + $matrix[4] - 1e-9, max($bounds->x + $matrix[4], ($column + .5) * $metrics->cellWidth));
                    $y = min($bounds->y + $bounds->height + $matrix[5] - 1e-9, max($bounds->y + $matrix[5], ($row + .5) * $metrics->cellHeight));
                    if (null === PaintOrder::point($step, $x, $y)) {
                        continue;
                    }
                    [, $after] = AnsiUtils::splitAround($lines[$row] ?? '', $column, 0);
                    $cell = AnsiUtils::sliceByColumn($after, 0, 1);
                    if ('' === trim(AnsiUtils::stripAnsiCodes($cell))) {
                        continue;
                    }
                    $lines[$row] = TextMarkers::insert($lines[$row] ?? '', $column, AnsiUtils::cursorMarker());

                    return $lines;
                }
            }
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
                if ($cell['width'] > 0 && $href === $currentHref && $focused === $result->hitTest(($cell['col'] + 0.5) * $metrics->cellWidth, ($row + 0.5) * $metrics->cellHeight)) {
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
