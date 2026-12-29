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
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;

/**
 * @internal
 */
final class EllipsisPainter
{
    public function __construct(
        private readonly TextMeasurerInterface $textMeasurer,
    ) {
    }

    /**
     * @param \WeakMap<object, mixed>|null $truncations Set, for the last text a line shows, to the part of it shown,
     *                                                  from its left edge, and the box of the ellipsis, from its top left corner
     */
    public function plan(Fragment $owner, \WeakMap $plan, ?\WeakMap $truncations, int &$prefixBytes, int &$prefixQueries, int &$clustersRemaining, array $steps, int $ownerIndex, array &$markers, ?\WeakMap &$lastSteps, ?\WeakMap &$layerStarts): void
    {
        if ('ellipsis' !== ($owner->style['text-overflow'] ?? 'clip') || 'visible' === ComputedValues::overflowAxis($owner->style, false)) {
            return;
        }
        if (\in_array('text', Selector::splitTopLevel($owner->style['background-clip'] ?? 'border-box'), true)) {
            return;
        }
        if (!\in_array($owner->style['display'] ?? 'block', ['block', 'flow-root', 'inline-block', 'table-cell', 'table-caption', 'list-item'], true)) {
            return;
        }
        $members = new \WeakMap();
        if (null === $lines = self::lines($owner, $members)) {
            return;
        }
        $lastStep = null;
        $boundary = $ownerIndex;
        $ownerClips = $steps[$ownerIndex]['clips'];
        $box = $owner->getContentBox();
        $style = $owner->style;
        $font = FontStyle::fromStyle($style, (float) ($style['line-height'] ?? 16));
        $rtl = 'rtl' === $font->direction;
        $markerWidth = $markerMetrics = null;
        foreach ($lines as $baseline => $line) {
            $left = min(\array_map(static fn (Fragment $fragment): float => $fragment->bounds->x, $line));
            $right = max(\array_map(static fn (Fragment $fragment): float => $fragment->bounds->x + $fragment->bounds->width, $line));
            if (!$rtl && $right <= $box->x + $box->width || $rtl && $left >= $box->x) {
                continue;
            }
            $markerMetrics ??= $this->textMeasurer->measure('…', $font);
            $markerWidth ??= $markerMetrics->width;
            $edge = $rtl ? $box->x + $markerWidth : $box->x + $box->width - $markerWidth;
            $clusters = $this->clusters($line, $prefixBytes, $prefixQueries, $clustersRemaining);
            if (!$clusters) {
                continue;
            }
            usort($clusters, static fn (array $a, array $b): int => $rtl ? $a[0] <=> $b[0] : $b[1] <=> $a[1]);
            foreach ($clusters as [$from, $to]) {
                if ($rtl ? $from < $edge : $to > $edge) {
                    $edge = $rtl ? max($edge, $to) : min($edge, $from);
                }
            }
            $retained = array_values(array_filter($clusters, static fn (array $cluster): bool => $rtl ? $cluster[0] >= $edge : $cluster[1] <= $edge));
            if (!$retained) {
                continue;
            }
            $edge = $rtl ? min(array_column($retained, 0)) : max(array_column($retained, 1));
            $first = $clusters[\count($clusters) - 1];
            if ($rtl ? $edge >= $first[1] : $edge <= $first[0]) {
                continue;
            }
            $top = min(\array_map(static fn (Fragment $fragment): float => $fragment->bounds->y, $line));
            $height = max(\array_map(static fn (Fragment $fragment): float => $fragment->bounds->height, $line));
            $markerStyle = array_replace($style, ['-renderer-baseline' => (string) ((float) $baseline - $top)]);
            $marker = new Fragment($owner->node, new Rect($rtl ? $edge - $markerWidth : $edge, $top, $markerWidth, $height), $markerStyle, '…', [], null, null, [], null, null, null, null, null, null, null, null, null, $owner->shadows, null, null, null, $owner->paintOrder);
            if (null === $lastStep) {
                if (null === $lastSteps) {
                    if (\count($steps) > 1000000) {
                        throw new LengthException('Text overflow paint-order indexing exceeds its paint budget.');
                    }
                    $lastSteps = new \WeakMap();
                    $layerStarts = new \WeakMap();
                    foreach ($steps as $index => $step) {
                        $lastSteps[$step['fragment']] = $index;
                        if (isset($step['stacking-level'])) {
                            $layerStarts[$step['fragment']] = [$index, $step['stacking-level']];
                        }
                    }
                }
                $lastStep = $ownerIndex;
                foreach ($members as $member => $present) {
                    if (!isset($lastSteps[$member])) {
                        continue;
                    }
                    $index = $lastSteps[$member];
                    $lastStep = max($lastStep, $index);
                    foreach ($steps[$index]['clips'] as $clip) {
                        if ($clip['owner'] === $owner) {
                            $ownerClips = [...$steps[$ownerIndex]['clips'], $clip];
                            break;
                        }
                    }
                }
                $pending = [[$owner, false]];
                $boundary = $lastStep;
                while ($pending) {
                    [$member, $insideLayer] = array_pop($pending);
                    if ($member !== $owner && isset($layerStarts[$member]) && !$insideLayer) {
                        [$start, $level] = $layerStarts[$member];
                        if ($level >= 0) {
                            $boundary = min($boundary, $start - 1);
                        }
                        $insideLayer = true;
                    }
                    foreach ($member->children as $child) {
                        if (isset($members[$child])) {
                            $pending[] = [$child, $insideLayer];
                        }
                    }
                }
            }
            $markers[$boundary][] = [$marker, $ownerClips];
            $last = null;
            foreach ($line as $index => $fragment) {
                $plan[$fragment] = [$rtl ? $edge : $box->x, $rtl ? $box->x + $box->width : $edge];
                $bounds = $fragment->bounds;
                if (($rtl ? $bounds->x + $bounds->width > $edge && (null === $last || $bounds->x < $last->bounds->x) : $bounds->x < $edge && (null === $last || $bounds->x > $last->bounds->x)) && $bounds->width > 0.0) {
                    $last = $fragment;
                }
            }
            // Like Chrome, the last text shown keeps the part of it shown as a box of its own, which its inline ancestors
            // without a box of their own show with the ellipsis
            if (null !== $last && null !== $truncations) {
                $bounds = $last->bounds;
                $shown = $rtl ? ($bounds->x < $edge ? [$edge - $bounds->x, $bounds->x + $bounds->width - $edge] : null) : ($bounds->x + $bounds->width > $edge ? [0.0, $edge - $bounds->x] : null);
                $truncations[$last] = [$shown, new Rect($marker->bounds->x - $bounds->x, (float) $baseline - $markerMetrics->ascent - $bounds->y, $markerWidth, $markerMetrics->ascent + $markerMetrics->descent)];
            }
        }
    }

    /**
     * Groups the text of the inline content of a block by baseline, or returns null when other content takes part.
     *
     * @param \WeakMap $members Set to the inline fragments
     *
     * @return array<array-key, list<Fragment>>|null
     */
    private static function lines(Fragment $owner, \WeakMap $members): ?array
    {
        $lines = [];
        if (\count($owner->children) > 100000) {
            throw new LengthException('Text overflow inline traversal exceeds its paint budget.');
        }
        $pending = [];
        for ($index = \count($owner->children) - 1; $index >= 0; --$index) {
            $pending[] = $owner->children[$index];
        }
        $participants = 100000;
        while ($pending) {
            if (--$participants < 0) {
                throw new LengthException('Text overflow inline traversal exceeds its paint budget.');
            }
            $fragment = array_pop($pending);
            if (\in_array($fragment->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'line-break' === ($fragment->style['display'] ?? null)) {
                continue;
            }
            if ('inline' !== ($fragment->style['display'] ?? 'inline') || \in_array($fragment->style['float'] ?? 'none', ['left', 'right'], true) || \in_array('text', Selector::splitTopLevel($fragment->style['background-clip'] ?? 'border-box'), true) || null !== $fragment->transform || null !== $fragment->content || null !== $fragment->image || null !== $fragment->run?->selection) {
                return null;
            }
            $members[$fragment] = true;
            if (null !== $fragment->text && !PaintOrder::isHidden($fragment)) {
                $baseline = $fragment->bounds->y + (float) ($fragment->style['-renderer-baseline'] ?? 0);
                $lines[(string) $baseline][] = $fragment;
            }
            if (\count($pending) + \count($fragment->children) > $participants) {
                throw new LengthException('Text overflow inline traversal exceeds its paint budget.');
            }
            for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
                $pending[] = $fragment->children[$index];
            }
        }

        return $lines;
    }

    /**
     * The horizontal extents of the atomic clusters of a line, measured within the shared budgets.
     *
     * @param list<Fragment> $line
     *
     * @return list<array{float, float}>
     */
    private function clusters(array $line, int &$prefixBytes, int &$prefixQueries, int &$clustersRemaining): array
    {
        $clusters = [];
        foreach ($line as $fragment) {
            $text = $fragment->text;
            $count = preg_match_all('/\X/u', $text);
            $textStyle = $fragment->style;
            $textFont = FontStyle::fromStyle($textStyle, $fragment->bounds->height);
            $metrics = $this->textMeasurer->measure($text, $textFont);
            $positions = $metrics->caretPositions;
            if (null !== $positions && \count($positions) !== $count + 1) {
                $positions = null;
            }
            if (null === $positions) {
                $cost = \strlen($text) * $count;
                if ($cost > $prefixBytes || $count > $prefixQueries) {
                    throw new LengthException('Text overflow prefix measurement exceeds its paint budget; provide full-run caret positions for long text.');
                }
                $prefixBytes -= $cost;
                $prefixQueries -= $count;
                preg_match_all('/\X/u', $text, $matches);
                $positions = [0.0];
                $prefix = '';
                foreach ($matches[0] as $grapheme) {
                    $prefix .= $grapheme;
                    $positions[] = $this->textMeasurer->measure($prefix, $textFont)->width;
                }
            }
            $boundaries = $metrics->atomicClusterBoundaries;
            if (null !== $boundaries && $boundaries[\count($boundaries) - 1] !== $count) {
                throw new InvalidArgumentException('Atomic cluster boundaries must end at the measured logical grapheme count.');
            }
            $clusterCount = null === $boundaries ? $count : \count($boundaries) - 1;
            if ($clusterCount > $clustersRemaining) {
                throw new LengthException('Text overflow cluster planning exceeds its paint budget.');
            }
            $clustersRemaining -= $clusterCount;
            for ($index = 1; $index <= $clusterCount; ++$index) {
                $a = $positions[$boundaries[$index - 1] ?? $index - 1];
                $b = $positions[$boundaries[$index] ?? $index];
                $clusters[] = [$fragment->bounds->x + min($a, $b), $fragment->bounds->x + max($a, $b)];
            }
        }

        return $clusters;
    }
}
