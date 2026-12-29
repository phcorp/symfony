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

use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;

/**
 * @internal
 */
final class GridGeometry
{
    /** The tracks of a grid along the axis of its explicit tracks, and the lines a placement may name */
    public const TRACKS = 1000;
    /** The tracks that placing items may add along the other axis */
    public const IMPLICIT_TRACKS = 100000;
    private const DENSE_STEPS = 1000000;
    /** The bytes the cells of items placed in definite rows or as dense take at most */
    public const CELL_BYTES = 16777216;

    public static function tracks(string $source, float $room, float $gap, \Closure $length, ?int $itemCount = null, int $depth = 0, ?array &$lineNames = null): array
    {
        if ($depth > 16) {
            return [];
        }
        $tracks = [];
        $lineNames = [];
        $source = (string) preg_replace_callback('/\[([^\]]*)\]/', static fn (array $match): string => ' ['.implode(',', preg_split('/\s+/', trim($match[1]), -1, \PREG_SPLIT_NO_EMPTY) ?: []).'] ', $source);
        $tokens = ValueTokenizer::split($source);
        foreach ($tokens as $tokenIndex => $token) {
            if (str_starts_with($token, '[') && str_ends_with($token, ']')) {
                foreach (explode(',', substr($token, 1, -1)) as $name) {
                    if (preg_match('/^-?[a-z_][\w-]*$/i', $name) && !\in_array($name, ['auto', 'span'], true) && \count($lineNames) < 100) {
                        $lineNames[$name][] = \count($tracks) + 1;
                    }
                }
                continue;
            }
            if (preg_match('/^repeat\(\s*(\d+|auto-fill|auto-fit)\s*,\s*(.+)\)$/is', $token, $match)) {
                $repeated = self::tracks($match[2], $room, $gap, $length, $itemCount, $depth + 1, $repeatedLines);
                if (!$repeated) {
                    return [];
                }
                if (ctype_digit($match[1])) {
                    $count = min(1000, (int) $match[1]);
                } else {
                    $minimum = array_sum(\array_map(static fn (array $track): float => 'fixed' === $track['kind'] ? $track['size'] : max(0.0, $track['minimum']), $repeated)) + $gap * max(0, \count($repeated) - 1);
                    $used = array_sum(\array_map(static fn (array $track): float => 'fixed' === $track['kind'] ? $track['size'] : max(0.0, $track['minimum']), $tracks)) + $gap * \count($tracks);
                    $suffix = self::tracks(implode(' ', \array_slice($tokens, $tokenIndex + 1)), $room, $gap, $length, $itemCount, $depth + 1);
                    $used += array_sum(\array_map(static fn (array $track): float => 'fixed' === $track['kind'] ? $track['size'] : max(0.0, $track['minimum']), $suffix)) + $gap * \count($suffix);
                    $count = $minimum + $gap > 0 ? max(1, min(1000, (int) floor((max(0.0, $room - $used) + $gap) / ($minimum + $gap)))) : 1;
                    if ('auto-fit' === $match[1] && null !== $itemCount) {
                        $count = max(1, min($count, (int) ceil($itemCount / \count($repeated))));
                    }
                }
                for ($i = 0; $i < $count && \count($tracks) < 1000; ++$i) {
                    foreach ($repeatedLines as $name => $numbers) {
                        foreach ($numbers as $number) {
                            $lineNames[$name][] = \count($tracks) + $number;
                        }
                    }
                    array_push($tracks, ...\array_slice($repeated, 0, 1000 - \count($tracks)));
                }
            } else {
                $track = self::track($token, $length);
                if (null === $track) {
                    return [];
                }
                // Layout stops at 1000 tracks, which leaves the declaration valid
                if (\count($tracks) < 1000) {
                    $tracks[] = $track;
                }
            }
        }

        $lineNames = \array_map(static fn (array $numbers): array => array_values(array_unique($numbers)), $lineNames);

        return $tracks;
    }

    /**
     * @param array{array<int, float>, array<int, float>}|null $spanned    The base sizes and growth limits of the intrinsic
     *                                                                     tracks, when items span several (see spanned())
     * @param list<array{int, int, ?float, float, float}>      $flexible   The items that span a flexible track (see flexibleSpanned())
     * @param array<int, float>|null                           $minContent The min-content contributions, for min-content
     *                                                                     maximums, when $minimum holds minimum ones
     */
    public static function resolve(array $tracks, float $room, float $gap, array $content, array $minimum, bool $stretch = true, array $unclamped = [], ?array $spanned = null, array $flexible = [], ?array $minContent = null): array
    {
        $room = max(0.0, $room - $gap * max(0, \count($tracks) - 1));
        $sizes = $fractions = [];
        foreach ($tracks as $index => $track) {
            $floor = $track['minimum'] < 0 ? (('max-content' === ($track['minimumContent'] ?? null) ? $content : $minimum)[$index] ?? 0.0) : $track['minimum'];
            $sizes[$index] = match ($track['kind']) {
                // The automatic minimum of an auto minimum is clamped by the fixed maximum (CSS Grid 1, 6.6), but not the
                // minimum of an item of a specified width or minimum width
                // and the items that span it grow the base size of an intrinsic minimum past it (CSS Grid 1, 11.5.3)
                'fixed' => max('auto' === ($track['minimumContent'] ?? null) ? min($floor, $track['size']) : $floor, $unclamped[$index] ?? 0.0, isset($track['minimumContent']) ? $spanned[0][$index] ?? 0.0 : 0.0),
                'fr' => max(0.0, $floor),
                default => self::intrinsicSizes($track, $index, $content, $minimum, $spanned, $minContent)[1],
            };
            if ('fr' === $track['kind'] && $track['size'] > 0) {
                $fractions[$index] = $track['size'];
            }
        }
        if ($flexible) {
            // from the base sizes of the other tracks, which free space may grow later
            $bases = $sizes;
            foreach ($tracks as $index => $track) {
                if ('auto' === $track['kind']) {
                    $bases[$index] = self::intrinsicSizes($track, $index, $content, $minimum, $spanned, $minContent)[0];
                }
            }
            foreach (self::flexibleSpanned($tracks, $bases, $flexible, $gap) as $index => $size) {
                if ('fr' === $tracks[$index]['kind']) {
                    $sizes[$index] = $size;
                }
            }
        }
        // Like Chrome, the free space grows every track equally up to its growth limit (CSS Grid 1, 12.6), when it does
        // not reach them all
        if (array_sum(\array_map(static fn (array $track, float $size): float => 'fixed' === $track['kind'] ? max($size, $track['size']) : $size, $tracks, $sizes)) > $room) {
            $automatic = [];
            foreach ($tracks as $index => $track) {
                if ('auto' === $track['kind']) {
                    $floor = self::intrinsicSizes($track, $index, $content, $minimum, $spanned, $minContent)[0];
                    $automatic[$index] = ['basis' => $floor, 'minimum' => $floor, 'maximum' => $sizes[$index], 'grow' => 1.0, 'shrink' => 0.0];
                } elseif ('fixed' === $track['kind'] && $sizes[$index] < $track['size']) {
                    $automatic[$index] = ['basis' => $sizes[$index], 'minimum' => $sizes[$index], 'maximum' => $track['size'], 'grow' => 1.0, 'shrink' => 0.0];
                }
            }
            if ($automatic) {
                $free = $room - array_sum(array_diff_key($sizes, $automatic));
                $fitted = FlexGeometry::resolve(array_values($automatic), $free, 0.0);
                foreach (array_keys($automatic) as $offset => $index) {
                    $sizes[$index] = $fitted[$offset];
                }
            }
        }
        $sizes = self::maximize($tracks, $sizes, $room);
        $left = $room - array_sum($sizes);
        if ($fractions && $left > 0) {
            foreach (self::flexibleTracks($sizes, $fractions, $room) as $index => $size) {
                $sizes[$index] = $size;
            }
        } elseif (!$fractions && $stretch && $left > 0) {
            $automatic = array_keys(array_filter($tracks, static fn (array $track): bool => 'auto' === $track['kind'] && $track['stretch']));
            foreach ($automatic as $index) {
                $sizes[$index] += $left / \count($automatic);
            }
        }

        return $sizes;
    }

    /**
     * The base sizes and growth limits of the tracks of an intrinsic maximum once the items that span several tracks
     * are accommodated (CSS Grid 1, 11.5.3), by groups of the same span: their minimum contributions grow the base sizes
     * of intrinsic minimums, their min-content contributions those of min-content and max-content minimums, their
     * max-content contributions those of max-content minimums, then their min-content and max-content contributions
     * grow the growth limits. Each item shares the extra space equally up to the limits of the tracks, then past them;
     * a track that no item of its own sizes has an infinite growth limit, which takes the space first.
     *
     * @param array<int, true>                           $filled     The tracks that an item of a single track is in
     * @param list<array{int, int, float, float, float}> $items      The first track, span, and minimum, min-content and
     *                                                               max-content contributions of the items, by ascending span
     * @param array<int, float>                          $unclamped  The minimums of the items of a specified size in a single
     *                                                               track, which a fixed maximum does not clamp
     * @param array<int, float>|null                     $minContent The min-content contributions, see resolve()
     *
     * @param-out int $work The tracks looked at, which grow in proportion to the spans of the items
     *
     * @return array{array<int, float>, array<int, float>}
     */
    public static function spanned(array $tracks, array $content, array $minimum, array $filled, array $items, float $gap, ?int &$work = null, array $unclamped = [], ?array $minContent = null): array
    {
        $work = 0;
        $base = $limit = [];
        foreach ($tracks as $index => $track) {
            if ('auto' === $track['kind']) {
                [$base[$index], $limit[$index]] = self::intrinsicSizes($track, $index, $content, $minimum, null, $minContent);
                if (!isset($filled[$index])) {
                    $limit[$index] = \INF;
                }
            } elseif ('fixed' === $track['kind'] && null !== $function = self::minimumFunction($track)) {
                // A fixed maximum of an intrinsic minimum is the growth limit of the base size its items give, which it
                // clamps for an automatic minimum
                $floor = self::baseSize($track, $content[$index] ?? 0.0, $minimum[$index] ?? 0.0);
                $base[$index] = 'auto' === $function ? max(min($floor, $track['size']), $unclamped[$index] ?? 0.0) : $floor;
                $limit[$index] = max($base[$index], $track['size']);
            } else {
                [$base[$index], $limit[$index]] = [max(0.0, $track['minimum']), max(0.0, $track['minimum'], $track['size'])];
            }
        }
        // The base sizes of the tracks of an intrinsic minimum grow, whatever their maximum but a flexible one, and their
        // growth limits those of an intrinsic maximum; past their limits, base sizes grow the tracks of an intrinsic
        // maximum, a max-content one for max-content contributions, when there are
        $phases = [
            [false, 2, static fn (array $track): bool => 'fr' !== $track['kind'] && null !== self::minimumFunction($track), static fn (array $track): bool => 'auto' === $track['kind']],
            [false, 3, static fn (array $track): bool => 'fr' !== $track['kind'] && \in_array(self::minimumFunction($track), ['min-content', 'max-content'], true), static fn (array $track): bool => 'auto' === $track['kind']],
            [false, 4, static fn (array $track): bool => 'fr' !== $track['kind'] && 'max-content' === self::minimumFunction($track), static fn (array $track): bool => 'auto' === $track['kind'] && 'min-content' !== ($track['content'] ?? null)],
            [true, 3, static fn (array $track): bool => 'auto' === $track['kind'], null],
            [true, 4, static fn (array $track): bool => 'auto' === $track['kind'] && 'min-content' !== ($track['content'] ?? null), null],
        ];
        $groups = [];
        foreach ($items as $item) {
            $groups[$item[1]][] = $item;
        }
        foreach ($groups as $group) {
            $growable = [];
            foreach ($phases as [$limits, $contribution, $affects, $past]) {
                $planned = [];
                foreach ($group as $item) {
                    $spannedTracks = \array_slice($tracks, $item[0], $item[1], true);
                    $extra = $item[$contribution] - $gap * ($item[1] - 1);
                    $rooms = $caps = $fixed = [];
                    foreach ($spannedTracks as $index => $track) {
                        ++$work;
                        // An infinite growth limit, which turns finite in the first phase of growth limits, takes the space
                        // first in both, up to the limit of a fit-content() track
                        $growable[$index] ??= \INF === $limit[$index];
                        $size = $limits && \INF !== $limit[$index] ? $limit[$index] : $base[$index];
                        $extra -= $size;
                        if ($affects($track)) {
                            $rooms[$index] = $limits ? ($growable[$index] ? max(0.0, ($track['maximum'] ?? \INF) - $size) : 0.0) : $limit[$index] - $base[$index];
                            // a fit-content() track that reaches its limit is fixed: the space past it goes to the others
                            if ($limits && isset($track['maximum'])) {
                                $caps[$index] = max(0.0, $track['maximum'] - $size);
                            } elseif (!$limits && !$past($track)) {
                                $fixed[$index] = $rooms[$index];
                            }
                        }
                    }
                    if ($fixed && \count($fixed) < \count($rooms)) {
                        $caps = $fixed;
                    }
                    // Every affected track has a planned increase, if none: an infinite growth limit turns finite (11.5.1)
                    foreach ($rooms as $index => $room) {
                        $planned[$index] ??= 0.0;
                    }
                    foreach ($extra > 0 && $rooms ? self::share($extra, $rooms, $caps) : [] as $index => $increase) {
                        $planned[$index] = max($planned[$index], $increase);
                    }
                }
                foreach ($planned as $index => $increase) {
                    if ($limits) {
                        $limit[$index] = min(max($base[$index], $tracks[$index]['maximum'] ?? \INF), (\INF === $limit[$index] ? $base[$index] : $limit[$index]) + $increase);
                    } else {
                        $base[$index] += $increase;
                        $limit[$index] = max($limit[$index], $base[$index]);
                    }
                }
            }
        }

        return [$base, \array_map(static fn (float $size, float $floor): float => \INF === $size ? $floor : $size, $limit, $base)];
    }

    /**
     * The content-based minimum of an item that spans several tracks, its automatic minimum when one of them has an
     * automatic minimum and none is flexible, null otherwise (CSS Grid 1, 6.6); clamped by their fixed maximums and the
     * gaps between them when they all have one.
     *
     * @param array<array<string, mixed>> $tracks The tracks the item spans
     */
    public static function contentMinimum(array $tracks, float $gap, float $size): ?float
    {
        $automatic = $unbounded = false;
        foreach ($tracks as $track) {
            if ('fr' === $track['kind']) {
                return null;
            }
            $automatic = $automatic || 'auto' === self::minimumFunction($track);
            $unbounded = $unbounded || 'fixed' !== $track['kind'];
        }
        if (!$automatic) {
            return null;
        }

        return $unbounded ? $size : min($size, array_sum(array_column($tracks, 'size')) + $gap * (\count($tracks) - 1));
    }

    /**
     * The base sizes of the tracks once the items that span a flexible track of an intrinsic minimum are accommodated
     * (CSS Grid 1, 12.5, step 4), all of them together. Like Chrome, each item gives each such track it spans a share
     * of what the other tracks it spans leave of its contribution, by flex factor or equally when the factors sum to
     * zero, and a track takes the largest of its base size and of its shares. The contributions are the minimum ones
     * for every intrinsic minimum, then the min-content ones for min-content and max-content minimums, then the
     * max-content ones for max-content minimums.
     *
     * @param array<int, float>                           $sizes The base sizes of the tracks
     * @param list<array{int, int, ?float, float, float}> $items The first track, span, and minimum (null for none),
     *                                                           min-content and max-content contributions of the items
     *
     * @return array<int, float>
     */
    public static function flexibleSpanned(array $tracks, array $sizes, array $items, float $gap): array
    {
        $phases = [
            [2, static fn (array $track): bool => true],
            [3, static fn (array $track): bool => isset($track['minimumContent'])],
            [4, static fn (array $track): bool => 'max-content' === ($track['minimumContent'] ?? null)],
        ];
        foreach ($phases as [$contribution, $affects]) {
            $shares = [];
            foreach ($items as $item) {
                $space = ($item[$contribution] ?? 0.0) - $gap * ($item[1] - 1);
                $factors = [];
                for ($index = $item[0], $end = $item[0] + $item[1]; $index < $end; ++$index) {
                    if ('fr' === $tracks[$index]['kind'] && $tracks[$index]['minimum'] < 0 && $affects($tracks[$index])) {
                        $factors[$index] = $tracks[$index]['size'];
                    } else {
                        $space -= $sizes[$index];
                    }
                }
                $sum = array_sum($factors);
                foreach ($space > 0 ? $factors : [] as $index => $factor) {
                    $shares[$index] = max($shares[$index] ?? 0.0, $space * ($sum > 0 ? $factor / $sum : 1 / \count($factors)));
                }
            }
            foreach ($shares as $index => $share) {
                $sizes[$index] = max($sizes[$index], $share);
            }
        }

        return $sizes;
    }

    /**
     * The size of an fr of the flexible tracks of an indefinite size (CSS Grid 1, 12.7.1): the largest that leaves each
     * flexible track its base size, and that gives each item spanning one the room of its contribution, which its flexible
     * tracks share by flex factor beyond the other tracks it spans. A flexible track whose base size is past its share
     * counts as one of the others. Against its base size, a flex factor below 1 counts as 1.
     *
     * @param array<int, float>                                                                                              $sizes     The base sizes of the tracks
     * @param array<int, float>                                                                                              $fractions The flex factors of the flexible tracks, keyed by track
     * @param array<array{row: int, span: int, height: float, explicit?: ?float, edges?: float, edge?: true, inset?: float}> $items     The items that span a flexible track
     */
    public static function indefiniteFr(array $sizes, array $fractions, array $items, float $gap): float
    {
        $unit = 0.0;
        foreach ($fractions as $index => $fraction) {
            $unit = max($unit, $sizes[$index] / max(1.0, $fraction));
        }
        foreach ($items as $item) {
            $flexible = array_intersect_key($fractions, array_flip(range($item['row'], $item['row'] + $item['span'] - 1)));
            $space = $item['height'] - $gap * ($item['span'] - 1) - array_sum(\array_slice($sizes, $item['row'], $item['span'], true)) + array_sum(array_intersect_key($sizes, $flexible));
            while ($flexible) {
                // Like Chrome, by the sum of the flex factors even below 1, which the item fills
                $share = $space / array_sum($flexible);
                $inflexible = array_filter($flexible, static fn (float $fraction, int $index): bool => $sizes[$index] > $share * $fraction, \ARRAY_FILTER_USE_BOTH);
                if (!$inflexible) {
                    $unit = max($unit, $share);
                    break;
                }
                $flexible = array_diff_key($flexible, $inflexible);
                $space -= array_sum(array_intersect_key($sizes, $inflexible));
            }
        }

        return $unit;
    }

    /**
     * Shares extra space equally between tracks up to their room to grow, then the rest equally past it, up to the caps
     * of the tracks that have one, then equally between all of them.
     *
     * @param array<int, float> $rooms
     * @param array<int, float> $caps  The most that some of the tracks grow, past their room included
     *
     * @return array<int, float>
     */
    private static function share(float $extra, array $rooms, array $caps = []): array
    {
        $increases = self::fill($extra, $rooms);
        if ($extra > 0 && $caps) {
            $past = [];
            foreach ($increases as $index => $increase) {
                $past[$index] = isset($caps[$index]) ? max(0.0, $caps[$index] - $increase) : \INF;
            }
            foreach (self::fill($extra, $past) as $index => $increase) {
                $increases[$index] += $increase;
            }
        }
        foreach ($extra > 0 ? $increases : [] as $index => $increase) {
            $increases[$index] = $increase + $extra / \count($increases);
        }

        return $increases;
    }

    /**
     * Fills tracks equally up to their rooms, the least room first, and takes what they hold from the extra space.
     *
     * @param array<int, float> $rooms
     *
     * @return array<int, float>
     */
    private static function fill(float &$extra, array $rooms): array
    {
        $increases = [];
        asort($rooms);
        $remaining = \count($rooms);
        foreach ($rooms as $index => $room) {
            $increases[$index] = min($extra / $remaining--, $room);
            $extra -= $increases[$index];
        }

        return $increases;
    }

    /**
     * The base size and the growth limit of a track of an intrinsic maximum.
     *
     * @param array{array<int, float>, array<int, float>}|null $spanned
     *
     * @return array{float, float}
     */
    private static function intrinsicSizes(array $track, int $index, array $content, array $minimum, ?array $spanned, ?array $minContent = null): array
    {
        if (null !== $spanned) {
            return [$spanned[0][$index], $spanned[1][$index]];
        }
        $base = self::baseSize($track, $content[$index] ?? 0.0, $minimum[$index] ?? 0.0);

        return [$base, max($base, min($track['maximum'] ?? \INF, ('min-content' === ($track['content'] ?? '') ? $minContent ?? $minimum : $content)[$index] ?? 0.0))];
    }

    /**
     * The base size of a track of an intrinsic maximum: its fixed minimum, or the min-content contributions of its items
     * for an automatic or min-content minimum, their max-content contributions for a max-content one. Free space grows
     * it towards its maximum, and a lack of it leaves it there (CSS Grid 1, 11.4 and 11.6).
     */
    private static function baseSize(array $track, float $content, float $minimum): float
    {
        return match (self::minimumFunction($track)) {
            null => $track['minimum'],
            'max-content' => $content,
            default => $minimum,
        };
    }

    /**
     * The intrinsic minimum sizing function of a track, auto, min-content or max-content, or null for a fixed one.
     */
    public static function minimumFunction(array $track): ?string
    {
        return $track['minimumContent'] ?? ($track['minimum'] < 0 ? $track['content'] ?? 'auto' : null);
    }

    /**
     * Grows the tracks with a fixed maximum, as in minmax(0, 40rem), from their base sizes towards that limit,
     * sharing the free space equally (the "maximize tracks" step, before fr and auto tracks take what is left).
     *
     * @param array<int, float> $sizes
     *
     * @return array<int, float>
     */
    private static function maximize(array $tracks, array $sizes, float $room): array
    {
        $growth = [];
        foreach ($tracks as $index => $track) {
            if ('fixed' === $track['kind'] && $sizes[$index] < $track['size']) {
                $growth[$index] = $track['size'] - $sizes[$index];
            }
        }
        // In one pass from the track with the least room to grow, each takes its equal share of what is left or its room
        asort($growth);
        $left = $room - array_sum($sizes);
        $remaining = \count($growth);
        foreach ($left > 0 ? $growth : [] as $index => $limit) {
            $grown = min($left / $remaining--, $limit);
            $sizes[$index] += $grown;
            $left -= $grown;
        }

        return $sizes;
    }

    /**
     * The unfrozen fractional tracks, keeping the other tracks at their current sizes.
     *
     * @param array<int, float|int> $sizes
     * @param array<int, float>     $fractions Nonnegative fraction weights, keyed by track
     *
     * @return array<int, float>
     */
    public static function flexibleTracks(array $sizes, array $fractions, float $room): array
    {
        if (!$fractions) {
            return [];
        }
        $flexible = $fractions;
        $free = $room - array_sum(array_diff_key($sizes, $fractions));
        do {
            $space = $free - array_sum(array_intersect_key($sizes, array_diff_key($fractions, $flexible)));
            $sum = array_sum($flexible);
            $frozen = $sum > 0 ? array_filter($flexible, static fn (float $fraction, int $index): bool => $sizes[$index] > $space * $fraction / $sum, \ARRAY_FILTER_USE_BOTH) : $flexible;
            $flexible = array_diff_key($flexible, $frozen);
        } while ($frozen && $flexible);
        foreach ($flexible as $index => $fraction) {
            $flexible[$index] = $space * $fraction / $sum;
        }

        return $flexible;
    }

    /**
     * @param-out int $columnLead
     * @param-out int $rowLead
     *
     * @return list<array{int, int, int, int}>
     */
    public static function place(array $styles, int $columns, bool $dense = false, bool $columnFlow = false, int $explicitRows = 1, ?int &$columnLead = null, ?int &$rowLead = null, bool $subgridColumns = false, bool $subgridRows = false): array
    {
        $items = [];
        foreach ($styles as $style) {
            [$column, $columnSpan] = self::axis($style, 'grid-column', $columns);
            [$row, $rowSpan] = self::axis($style, 'grid-row', $explicitRows);
            $items[] = [$row, $column, $rowSpan, $columnSpan];
        }

        return self::placeResolved($items, $columns, $dense, $columnFlow, $explicitRows, $columnLead, $rowLead, $subgridColumns, $subgridRows);
    }

    /**
     * @param list<array{?int, ?int, int, int}> $items Resolved row, column and spans, before leading implicit tracks
     *
     * @param-out int $columnLead
     * @param-out int $rowLead
     * @param-out int $work    The positions looked at and the cells written, which grow in proportion to the items
     *
     * @return list<array{int, int, int, int}>
     *
     * @internal
     */
    public static function placeResolved(array $items, int $columns, bool $dense = false, bool $columnFlow = false, int $explicitRows = 1, ?int &$columnLead = null, ?int &$rowLead = null, bool $subgridColumns = false, bool $subgridRows = false, ?int &$work = null): array
    {
        $columnLead = $rowLead = $work = 0;
        if ($columnFlow) {
            $transposed = \array_map(static fn (array $item): array => [$item[1], $item[0], $item[3], $item[2]], $items);

            return \array_map(static fn (array $item): array => [$item[1], $item[0], $item[3], $item[2]], self::placeResolved($transposed, max(1, $explicitRows), $dense, false, $columns, $rowLead, $columnLead, $subgridRows, $subgridColumns, $work));
        }
        $explicitColumns = $columns;
        $subgridLead = 0;
        foreach ($items as &$item) {
            // Lines past the limits of the grid are moved to them, as a browser does past its own
            $item[0] = null === $item[0] ? null : max(-self::IMPLICIT_TRACKS, min(self::IMPLICIT_TRACKS, $item[0]));
            $item[1] = null === $item[1] ? null : max(-self::TRACKS, min(self::TRACKS, $item[1]));
            if ($subgridColumns) {
                // Like Chrome, the columns of a subgrid clamp the lines of its items first, and the leading columns the
                // lines before them would add are added after them for the items placed automatically, which overlap
                // in its last column
                $subgridLead = max($subgridLead, -($item[1] ?? 0));
                [$item[1], $item[3]] = self::clampPlacement($item[1], $item[3], $columns);
            }
        }
        unset($item);
        if ($items) {
            $columnLead = max(0, -min(0, ...\array_map(static fn (array $item): int => $item[1] ?? 0, $items)));
            $rowLead = max(0, -min(0, ...\array_map(static fn (array $item): int => $item[0] ?? 0, $items)));
            $columns += $columnLead + $subgridLead;
            foreach ($items as &$item) {
                if (null !== $item[0]) {
                    $item[0] += $rowLead;
                }
                if (null !== $item[1]) {
                    [$item[1], $item[3]] = self::clampPlacement($item[1] + $columnLead, $item[3], self::TRACKS);
                }
                $columns = min(self::TRACKS, max($columns, ($item[1] ?? 0) + $item[3]));
            }
            unset($item);
        }
        $columns = max(1, $columns);
        // The cells of the items placed in definite rows, a string of bytes per row, and for each column the row its items
        // placed automatically reach: a placement that only moves forward finds them all at or below its cursor
        $cells = $reach = $placed = [];
        $lastCellRow = -1;
        // Past their budget, cells are no longer written: the items placed after overlap the ones left out, and dense
        // placement goes on as sparse
        $bytes = self::CELL_BYTES;
        $cellWidth = 0;
        $reserve = static function (int $index, int $row, int $column, int $rowSpan, int $columnSpan, bool $cellsToo) use (&$cells, &$reach, &$placed, &$lastCellRow, &$bytes, &$cellWidth, &$work): void {
            [$column, $columnSpan] = self::clampPlacement($column, $columnSpan, self::TRACKS);
            [$row, $rowSpan] = self::clampPlacement($row, $rowSpan, self::IMPLICIT_TRACKS);
            // Each row written is copied whole
            $cost = $rowSpan * max($cellWidth, $column + $columnSpan);
            if ($cellsToo && $cost <= $bytes) {
                $bytes -= $cost;
                $work += $cost;
                $cellWidth = max($cellWidth, $column + $columnSpan);
                $filled = str_repeat("\1", $columnSpan);
                for ($r = $row; $r < $row + $rowSpan; ++$r) {
                    $cells[$r] = substr_replace(str_pad($cells[$r] ?? '', $column + $columnSpan, "\0"), $filled, $column, $columnSpan);
                }
                $lastCellRow = max($lastCellRow, $row + $rowSpan - 1);
            } elseif ($cellsToo) {
                $bytes = 0;
            }
            for ($c = $column; $c < $column + $columnSpan; ++$c) {
                $reach[$c] = max($reach[$c] ?? 0, $row + $rowSpan);
            }
            $placed[$index] = [$row, $column, $rowSpan, $columnSpan];
        };
        // The first column of the area that a cell of a definite row takes, or null when it is free
        $taken = static function (int $row, int $column, int $rowSpan, int $columnSpan) use (&$cells, &$lastCellRow): ?int {
            for ($r = $row, $last = min($row + $rowSpan - 1, $lastCellRow); $r <= $last; ++$r) {
                if (isset($cells[$r]) && false !== $offset = strpos(substr($cells[$r], $column, $columnSpan), "\1")) {
                    return $column + $offset;
                }
            }

            return null;
        };
        foreach ($items as $index => [$row, $column, $rowSpan, $columnSpan]) {
            if (null !== $row && null !== $column) {
                $reserve($index, $row, $column, $rowSpan, $columnSpan, true);
            }
        }
        // Dense placement starts again from the start for each item: a count of the rows and runs it looks at bounds it,
        // past which it goes on as sparse
        $steps = self::DENSE_STEPS + 64 * \count($items);
        $rowEnds = [];
        foreach ($items as $index => [$row, $column, $rowSpan, $columnSpan]) {
            if (isset($placed[$index]) || null === $row) {
                continue;
            }
            $column = $dense && $steps > 0 && $bytes > 0 ? 0 : ($rowEnds[$row] ?? 0);
            for (++$work; null !== $blocked = $taken($row, $column, $rowSpan, $columnSpan); ++$work) {
                --$steps;
                $column = $blocked + 1;
                if ($column + $columnSpan > self::TRACKS) {
                    break;
                }
            }
            // Past the last column, the item overlaps the ones there
            $column = max(0, min($column, self::TRACKS - $columnSpan));
            $rowEnds[$row] = $column + $columnSpan;
            $reserve($index, $row, $column, $rowSpan, $columnSpan, true);
        }
        /** @var array<int, int> $reach */
        $reach = [];
        $cursorRow = $cursorColumn = 0;
        // The first row with a free run of each width, which only moves down as cells fill
        $firstRows = [];
        foreach ($items as $index => [$row, $column, $rowSpan, $columnSpan]) {
            if (isset($placed[$index])) {
                continue;
            }
            $columnSpan = min($columnSpan, $columns);
            if ($dense && $steps > 0 && $bytes > 0) {
                $key = null === $column ? $columnSpan : $column.':'.$columnSpan;
                $r = $firstRows[$key] ?? 0;
                $c = 0;
                $first = true;
                for (; $r + $rowSpan <= self::IMPLICIT_TRACKS && --$steps > 0; ++$r) {
                    ++$work;
                    $line = substr(str_pad($cells[$r] ?? '', $width = max($columns, (int) $column + $columnSpan), "\0"), 0, $width);
                    $free = str_repeat("\0", $columnSpan);
                    $c = null === $column ? strpos($line, $free) : (substr($line, $column, $columnSpan) === $free ? $column : false);
                    if (false === $c) {
                        if ($first) {
                            $firstRows[$key] = $r + 1;
                        }
                        continue;
                    }
                    $first = false;
                    while (false !== $c && null !== $taken($r, $c, $rowSpan, $columnSpan) && --$steps > 0) {
                        ++$work;
                        $c = null === $column ? strpos($line, $free, $c + 1) : false;
                    }
                    if (false !== $c) {
                        break;
                    }
                }
                if ($steps > 0) {
                    $steps -= $rowSpan;
                    $reserve($index, $r, (int) $c, $rowSpan, $columnSpan, true);
                    $cursorRow = max($cursorRow, $placed[$index][0]);
                    $cursorColumn = $columns;
                    continue;
                }
                // Out of steps: the items left are placed as sparse after the last one placed
            }
            $r = $cursorRow;
            $c = $cursorColumn;
            if (null !== $column) {
                if ($column < $c) {
                    ++$r;
                }
                $c = $column;
            }
            $whole = 0 === $c;
            $next = \PHP_INT_MAX;
            while (true) {
                ++$work;
                if (null === $column && $c + $columnSpan > $columns) {
                    // No start in the row fits before the row where the first item that stopped one ends
                    $r = $whole && \PHP_INT_MAX !== $next ? max($r + 1, $next) : $r + 1;
                    $c = 0;
                    $whole = true;
                    $next = \PHP_INT_MAX;
                }
                if ($r + $rowSpan > self::IMPLICIT_TRACKS) {
                    break;
                }
                $blocked = null;
                for ($k = $c; $k < $c + $columnSpan; ++$k) {
                    if (($reach[$k] ?? 0) > $r) {
                        $blocked = $k;
                        $next = min($next, $reach[$k]);
                        break;
                    }
                }
                if (null === $blocked && null !== $blocked = $taken($r, $c, $rowSpan, $columnSpan)) {
                    $next = $r + 1;
                }
                if (null === $blocked) {
                    break;
                }
                if (null === $column) {
                    $c = $blocked + 1;
                } else {
                    $r = max($r + 1, ($reach[$blocked] ?? 0) > $r ? $reach[$blocked] : $r + 1);
                }
            }
            $reserve($index, $r, $c, $rowSpan, $columnSpan, false);
            $cursorRow = $placed[$index][0];
            $cursorColumn = $placed[$index][1] + $placed[$index][3];
        }
        ksort($placed);
        if ($subgridRows || $subgridColumns) {
            // Items placed past the tracks of a subgrid, in the tracks they would add, overlap in its last one. Like
            // Chrome, its rows are taken where its leading lines add rows, an item of a definite row then goes to the
            // rows it names, and one placed automatically to the row it takes counted from the first one they add
            foreach ($placed as $index => &$item) {
                if ($subgridRows) {
                    [$item[0], $item[2]] = self::clampPlacement($item[0] - (null === $items[$index][0] ? 0 : $rowLead), $item[2], $explicitRows);
                }
                if ($subgridColumns) {
                    [$item[1], $item[3]] = self::clampPlacement($item[1], $item[3], $explicitColumns);
                }
            }
            unset($item);
            $rowLead = $subgridRows ? 0 : $rowLead;
        }

        return array_values($placed);
    }

    public static function areas(string $value): ?array
    {
        if ('none' === strtolower(trim($value))) {
            return [];
        }
        if (!preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $value, $m, \PREG_SET_ORDER) || '' !== trim((string) preg_replace('/"[^"]*"|\'[^\']*\'/', '', $value))) {
            return null;
        }
        $cells = [];
        $width = null;
        foreach ($m as $index => $match) {
            $text = '' !== ($match[1] ?? '') ? $match[1] : $match[2] ?? '';
            $names = preg_split('/\s+/', trim($text)) ?: [];
            if (null !== $width && \count($names) !== $width) {
                return null;
            }
            $width = \count($names);
            foreach ($names as $column => $name) {
                if (!preg_match('/^\.+$/', $name)) {
                    $cells[$name][] = [$index, $column];
                }
            }
        }
        $areas = [];
        foreach ($cells as $name => $positions) {
            $rows = array_column($positions, 0);
            $columns = array_column($positions, 1);
            $area = [min($rows), min($columns), max($rows), max($columns)];
            // A name must fill a rectangle
            if (\count($positions) !== ($area[2] - $area[0] + 1) * ($area[3] - $area[1] + 1)) {
                return null;
            }
            $areas[$name] = $area;
        }

        return $areas;
    }

    public static function namedStyles(array $styles, array $areas, array $columnLines = [], array $rowLines = [], int $columns = 1, int $rows = 1): array
    {
        $names = ['grid-row' => $rowLines, 'grid-column' => $columnLines];
        foreach ($areas as $name => [$firstRow, $firstColumn, $lastRow, $lastColumn]) {
            $names['grid-row'][$name.'-start'][] = $firstRow + 1;
            $names['grid-row'][$name.'-end'][] = $lastRow + 2;
            $names['grid-column'][$name.'-start'][] = $firstColumn + 1;
            $names['grid-column'][$name.'-end'][] = $lastColumn + 2;
        }
        foreach ($names as $axis => $lines) {
            foreach ($lines as $name => $positions) {
                $positions = array_values(array_unique($positions));
                sort($positions);
                $names[$axis][$name] = $positions;
            }
        }
        foreach ($styles as &$style) {
            $area = $style['grid-area'] ?? null;
            if (null !== $area && isset($areas[$area])) {
                [$firstRow, $firstColumn, $lastRow, $lastColumn] = $areas[$area];
                $style += ['grid-row' => ($firstRow + 1).' / '.($lastRow + 2), 'grid-column' => ($firstColumn + 1).' / '.($lastColumn + 2)];
            } elseif (null !== $area && str_contains($area, '/')) {
                $parts = \array_map('trim', explode('/', $area));
                foreach (['grid-row-start', 'grid-column-start', 'grid-row-end', 'grid-column-end'] as $index => $property) {
                    if (isset($parts[$index]) && !isset($style[$property])) {
                        $style[$property] = $parts[$index];
                    }
                }
            }
            foreach ($names as $property => $lines) {
                $tracks = 'grid-column' === $property ? $columns : $rows;
                $parts = \array_map('trim', explode('/', $style[$property] ?? 'auto'));
                $first = $style[$property.'-start'] ?? $parts[0];
                $last = $style[$property.'-end'] ?? $parts[1] ?? (preg_match('/^-?[a-z_][\w-]*$/i', $first) && 'auto' !== $first ? $first : 'auto');
                if (null === $parsed = self::parseLines($first.' / '.$last)) {
                    continue;
                }
                [$from, $to, $span, $firstName, $lastName] = $parsed;
                $from = null !== $firstName && !str_starts_with($firstName, 'span ') ? self::namedLine($firstName, true, $lines, $tracks) : $from;
                $to = null !== $lastName && !str_starts_with($lastName, 'span ') ? self::namedLine($lastName, false, $lines, $tracks) : $to;
                foreach ([[$firstName, true], [$lastName, false]] as [$name, $start]) {
                    if (null === $name || !preg_match('/^span (\S+) (\d+)$/', $name, $match) || null === ($anchor = $start ? $to : $from)) {
                        continue;
                    }
                    if ($anchor < 0) {
                        $anchor = $tracks + 2 + $anchor;
                    }
                    $found = array_values(array_filter($lines[$match[1]] ?? [], static fn (int $line): bool => $start ? $line < $anchor : $line > $anchor));
                    if ($start) {
                        $found = array_reverse($found);
                    }
                    $target = $found[(int) $match[2] - 1] ?? null;
                    if (null === $target) {
                        $remaining = (int) $match[2] - \count($found);
                        $line = $start ? min(1, $anchor) - $remaining : max($tracks + 1, $anchor) + $remaining;
                        $target = $line > 0 ? $line : $line - $tracks - 2;
                    }
                    $start ? $from = $target : $to = $target;
                }
                $style[$property.'-start'] = null !== $from ? (string) $from : (str_starts_with(strtolower($first), 'span ') && null === $firstName ? 'span '.$span : 'auto');
                $style[$property.'-end'] = null !== $to ? (string) $to : (str_starts_with(strtolower($last), 'span ') && null === $lastName ? 'span '.$span : 'auto');
            }
        }
        unset($style);

        return $styles;
    }

    public static function namedLine(string $name, bool $start, array $lines, ?int $tracks = null): ?int
    {
        $nth = 1;
        $numbered = false;
        if (preg_match('/^(\S+)\s+(-?\d+)$/', trim($name), $match)) {
            [$name, $nth] = [$match[1], (int) $match[2]];
            if (0 === $nth) {
                return null;
            }
            $numbered = true;
        }
        $edge = $name.($start ? '-start' : '-end');
        if (!$numbered && isset($lines[$edge][0])) {
            return $lines[$edge][0];
        }
        $numbers = $lines[$name] ?? [];
        $index = $nth > 0 ? $nth - 1 : \count($numbers) + $nth;
        if (isset($numbers[$index])) {
            return $numbers[$index];
        }
        if (null === $tracks) {
            return null;
        }
        $remaining = abs($nth) - \count($numbers);

        return $nth > 0 ? $tracks + 1 + $remaining : -$tracks - 1 - $remaining;
    }

    public static function parseLines(string $value): ?array
    {
        $sides = \array_map('trim', explode('/', trim($value)));
        if (\count($sides) > 2 || \in_array('', $sides, true)) {
            return null;
        }
        $parsed = [];
        foreach ($sides as $side) {
            $keyword = strtolower($side);
            $line = match (true) {
                'auto' === $keyword => [null, null, null],
                1 === preg_match('/^-?[1-9]\d*$/', $side) => [max(-1000, min(1000, (int) $side)), null, null],
                1 === preg_match('/^span\s+([1-9]\d*)$/i', $side, $m) => [null, min(1000, (int) $m[1]), null],
                1 === preg_match('/^-?[a-z_][\w-]*$/i', $side) && 'span' !== $keyword => [null, null, $side],
                // Keep named spans for resolution against their opposite edge.
                1 === preg_match('/^span\s+(?:([1-9]\d*)\s+)?(-?[a-z_][\w-]*)$/i', $side, $m) && !\in_array(strtolower($m[2]), ['span', 'auto'], true) => [null, null, 'span '.$m[2].' '.min(1000, (int) ($m[1] ?: 1))],
                1 === preg_match('/^(?:(-?[1-9]\d*)\s+(-?[a-z_][\w-]*)|(-?[a-z_][\w-]*)\s+(-?[1-9]\d*))$/i', $side, $m) && !\in_array(strtolower($m[2] ?: $m[3]), ['span', 'auto'], true) => [null, null, ($m[2] ?: $m[3]).' '.max(-1000, min(1000, (int) ($m[1] ?: $m[4])))],
                default => null,
            };
            if (null === $line) {
                return null;
            }
            $parsed[] = $line;
        }
        [$start, $startSpan, $startName] = $parsed[0];
        // A name alone is both lines; the Nth line of a name alone, the start only
        [$end, $endSpan, $endName] = $parsed[1] ?? [null, null, null];
        if (1 === \count($parsed) && null !== $startName && !str_contains($startName, ' ')) {
            $endName = $startName;
        }

        return [$start, $end, max(1, min(1000, $startSpan ?? $endSpan ?? 1)), $startName, $endName];
    }

    private static function axis(array $style, string $property, int $count): array
    {
        $parts = explode('/', $style[$property] ?? 'auto');
        $start = trim($style[$property.'-start'] ?? $parts[0]);
        $end = trim($style[$property.'-end'] ?? $parts[1] ?? 'auto');
        $span = 1;
        foreach ([$start, $end] as $line) {
            if (preg_match('/^span\s+(\d+)$/', $line, $match)) {
                $span = min(100, max(1, (int) $match[1]));
            }
        }
        $number = static fn (string $line): ?int => preg_match('/^-?\d+$/', $line) && 0 !== (int) $line ? max(-1000, min(1001, (int) $line)) : null;
        [$from, $span] = self::resolveLines($number($start), $number($end), $span, $count);

        return [$from, min(100, $span)];
    }

    /**
     * Clamps a placement to the tracks of a subgridded axis, which has no implicit tracks: like Chrome, its lines are
     * clamped, and an area left empty is the nearest track.
     *
     * @return array{?int, int}
     */
    public static function clampPlacement(?int $start, int $span, int $tracks): array
    {
        $tracks = max(1, $tracks);
        if (null === $start) {
            return [null, min($tracks, $span)];
        }
        $clamped = min(max(0, $start), $tracks - 1);

        return [$clamped, max(1, min($tracks, $start + $span) - $clamped)];
    }

    /**
     * Resolves numbered lines before implicit leading tracks are inserted.
     *
     * @return array{?int, int}
     */
    public static function resolveLines(?int $start, ?int $end, int $span, int $tracks): array
    {
        $index = static fn (?int $line): ?int => null === $line ? null : ($line > 0 ? $line - 1 : $tracks + 1 + $line);
        $from = $index($start);
        $to = $index($end);
        if (null !== $from && null !== $to) {
            return [min($from, $to), max(1, abs($to - $from))];
        }
        if (null === $from && null !== $to) {
            $from = $to - $span;
        }

        return [$from, $span];
    }

    private static function track(string $token, \Closure $length): ?array
    {
        $token = strtolower(trim($token));
        $track = ['kind' => 'auto', 'size' => 0.0, 'minimum' => -1.0, 'maximum' => null, 'stretch' => true];
        if (preg_match('/^minmax\((.*)\)$/s', $token, $match)) {
            $arguments = Selector::splitTopLevel($match[1]);
            if (2 !== \count($arguments)) {
                return null;
            }
            $minimum = self::track($arguments[0], $length);
            $maximum = self::track($arguments[1], $length);
            if (null === $minimum || null === $maximum || 'fr' === $minimum['kind']) {
                return null;
            }
            // An intrinsic minimum is the content one: min-content for auto, which the fixed maximum clamps, and for
            // min-content, max-content for max-content
            $maximum['minimum'] = 'fixed' === $minimum['kind'] ? $minimum['size'] : ('fr' === $maximum['kind'] || 'fixed' === $maximum['kind'] ? -1.0 : 0.0);
            if ('fixed' === $maximum['kind']) {
                $maximum['size'] = max($maximum['size'], $maximum['minimum']);
            }
            if ('fr' !== $maximum['kind']) {
                // Tells an intrinsic minimum from a fixed one of the same size, as minmax(auto, auto) from minmax(0, auto)
                $maximum['minimumContent'] = 'fixed' === $minimum['kind'] ? null : $minimum['content'] ?? 'auto';
            } elseif (isset($minimum['content'])) {
                // and a flexible track of a min-content or max-content minimum from one of an automatic minimum
                $maximum['minimumContent'] = $minimum['content'];
            }

            return $maximum;
        }
        if ('auto' === $token) {
            return $track;
        }
        if (\in_array($token, ['min-content', 'max-content'], true)) {
            return array_replace($track, ['stretch' => false, 'content' => $token]);
        }
        if (preg_match('/^fit-content\((.*)\)$/s', $token, $match)) {
            $maximum = $length($match[1]);

            return match (true) {
                null === $maximum => null,
                // a percentage of no size to resolve against being automatic
                is_nan($maximum) => $track,
                default => array_replace($track, ['stretch' => false, 'maximum' => max(0.0, $maximum)]),
            };
        }
        if (preg_match('/^(\d*\.?\d+)fr$/', $token, $match)) {
            return array_replace($track, ['kind' => 'fr', 'size' => (float) $match[1], 'minimum' => -1.0]);
        }
        $size = $length($token);

        return match (true) {
            null === $size || $size < 0 => null,
            is_nan($size) => $track,
            default => array_replace($track, ['kind' => 'fixed', 'size' => $size, 'minimum' => $size]),
        };
    }
}
