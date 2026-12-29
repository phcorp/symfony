<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Text;

/**
 * The embedding levels of the Unicode Bidirectional Algorithm (UAX #9, up to L2) for the units of a line, each a
 * grapheme or a directional control, classed by its first character: with IntlChar when it is there, else with the
 * bidirectional classes of PCRE, the brackets of ASCII alone then pairing up.
 *
 * @internal
 */
final class BidiLevels
{
    /** The deepest explicit level */
    private const MAX_DEPTH = 125;

    /** The classes of IntlChar::charDirection(), by value */
    private const INTL_CLASSES = ['L', 'R', 'EN', 'ES', 'ET', 'AN', 'CS', 'B', 'S', 'WS', 'ON', 'LRE', 'LRO', 'AL', 'RLE', 'RLO', 'PDF', 'NSM', 'BN', 'FSI', 'LRI', 'RLI', 'PDI'];

    /** The classes, as PCRE names them, in the order of its pattern */
    private const PCRE_CLASSES = ['L', 'R', 'AL', 'EN', 'ES', 'ET', 'AN', 'CS', 'NSM', 'BN', 'B', 'S', 'WS', 'ON', 'LRE', 'LRO', 'RLE', 'RLO', 'PDF', 'LRI', 'RLI', 'FSI', 'PDI'];

    /** The ASCII brackets, for want of IntlChar: each opening one with its closing one */
    private const ASCII_BRACKETS = ['(' => ')', '[' => ']', '{' => '}'];

    /** @var array<int, string> */
    private static array $classes = [];
    private static ?string $pattern = null;

    /**
     * The class of a unit: that of its first character.
     */
    public static function classOf(string $unit): string
    {
        $codePoint = mb_ord($unit, 'UTF-8') ?: 0;
        if (isset(self::$classes[$codePoint])) {
            return self::$classes[$codePoint];
        }
        if (\count(self::$classes) >= 4096) {
            self::$classes = [];
        }
        if (class_exists(\IntlChar::class)) {
            return self::$classes[$codePoint] = self::INTL_CLASSES[\IntlChar::charDirection($codePoint)] ?? 'L';
        }
        self::$pattern ??= '/^(?:'.implode('|', \array_map(static fn (string $class): string => '(\p{bc='.$class.'})', self::PCRE_CLASSES)).')/u';
        $class = 'L';
        if (preg_match(self::$pattern, mb_chr($codePoint, 'UTF-8'), $matches)) {
            $class = self::PCRE_CLASSES[\count($matches) - 2];
        }

        return self::$classes[$codePoint] = $class;
    }

    /**
     * Resolves the embedding level of each unit, null for those X9 takes out.
     *
     * The units of a line may come with some of those of the paragraph before and after it, which only the rules up to
     * I2 read: L1 resets the white space at the end of the line, the units from $lineStart to $lineEnd.
     *
     * @param list<string> $units
     * @param int          $paragraphLevel 0 left to right, 1 right to left
     *
     * @return list<int|null>
     */
    public static function resolve(array $units, int $paragraphLevel, int $lineStart = 0, ?int $lineEnd = null): array
    {
        $types = \array_map(self::classOf(...), $units);
        $count = \count($types);
        if (!$count) {
            return [];
        }
        $original = $types;
        $levels = array_fill(0, $count, $paragraphLevel);
        $matchingPdi = self::matchingPdis($types);

        // X1-X8: the explicit embeddings, overrides and isolates
        $removed = self::resolveExplicitLevels($types, $levels, $paragraphLevel, $matchingPdi);

        // X10: the isolating run sequences, the level runs of the units kept, an isolate initiator joined to its PDI
        $kept = [];
        for ($i = 0; $i < $count; ++$i) {
            if (!isset($removed[$i])) {
                $kept[] = $i;
            }
        }
        $position = array_flip($kept);
        foreach (self::isolatingRunSequences($kept, $levels, $original, $matchingPdi) as $sequence) {
            $level = $levels[$sequence[0]];
            $first = $position[$sequence[0]];
            $before = $first > 0 ? $levels[$kept[$first - 1]] : $paragraphLevel;
            $last = $sequence[\count($sequence) - 1];
            $after = !\in_array($original[$last], ['LRI', 'RLI', 'FSI'], true) && $position[$last] + 1 < \count($kept) ? $levels[$kept[$position[$last] + 1]] : $paragraphLevel;
            self::resolveSequence($types, $original, $sequence, 1 === max($level, $before) % 2 ? 'R' : 'L', 1 === max($level, $after) % 2 ? 'R' : 'L', $level, $units);
        }

        // I1-I2: the implicit levels
        foreach ($kept as $i) {
            $type = $types[$i];
            if (0 === $levels[$i] % 2) {
                $levels[$i] += 'R' === $type ? 1 : ('AN' === $type || 'EN' === $type ? 2 : 0);
            } elseif ('L' === $type || 'EN' === $type || 'AN' === $type) {
                ++$levels[$i];
            }
        }

        // L1: the separators, and the white space before them and at the end of the line, at the paragraph level
        $trailing = true;
        for ($i = min($lineEnd ?? $count, $count) - 1; $i >= $lineStart; --$i) {
            $type = $original[$i];
            if ('S' === $type || 'B' === $type) {
                $levels[$i] = $paragraphLevel;
                $trailing = true;
            } elseif ($trailing && \in_array($type, ['WS', 'FSI', 'LRI', 'RLI', 'PDI', 'BN', 'LRE', 'RLE', 'LRO', 'RLO', 'PDF'], true)) {
                $levels[$i] = $paragraphLevel;
            } else {
                $trailing = false;
            }
        }
        foreach ($removed as $i => $_) {
            $levels[$i] = null;
        }

        return $levels;
    }

    /**
     * L2: the positions of the items of a line in visual order, from their levels: from the highest level to the lowest
     * odd one, each run at that level or higher reversed. The first one is drawn leftmost.
     *
     * @param list<int> $levels
     *
     * @return list<int>
     */
    public static function visualOrder(array $levels): array
    {
        $order = array_keys($levels);
        if (!$order) {
            return [];
        }
        $highest = max($levels);
        $lowestOdd = min(\array_map(static fn (int $level): int => $level | 1, $levels));
        $count = \count($order);
        for ($at = $highest; $at >= $lowestOdd; --$at) {
            for ($i = 0; $i < $count;) {
                if ($levels[$order[$i]] < $at) {
                    ++$i;
                    continue;
                }
                $end = $i;
                while ($end < $count && $levels[$order[$end]] >= $at) {
                    ++$end;
                }
                for ($a = $i, $b = $end - 1; $a < $b; ++$a, --$b) {
                    [$order[$a], $order[$b]] = [$order[$b], $order[$a]];
                }
                $i = $end;
            }
        }

        return $order;
    }

    /**
     * X1-X8: sets the levels of the units from the explicit embeddings, overrides and isolates, and the types of those
     * overridden.
     *
     * @param array<int, string>   $types
     * @param array<int, int|null> $levels
     * @param array<int, int>      $matchingPdi
     *
     * @return array<int, true> The units X9 takes out
     */
    private static function resolveExplicitLevels(array &$types, array &$levels, int $paragraphLevel, array $matchingPdi): array
    {
        $count = \count($types);
        $original = $types;
        $stack = [[$paragraphLevel, null, false]];
        $overflowIsolates = $overflowEmbeddings = $validIsolates = 0;
        $removed = [];
        for ($i = 0; $i < $count; ++$i) {
            [$current, $override] = $stack[\count($stack) - 1];
            $type = $types[$i];
            switch ($type) {
                case 'RLE':
                case 'LRE':
                case 'RLO':
                case 'LRO':
                    $rtl = 'R' === $type[0];
                    $next = $rtl ? ($current + 1) | 1 : ($current + 2) & ~1;
                    if ($next <= self::MAX_DEPTH && 0 === $overflowIsolates && 0 === $overflowEmbeddings) {
                        $stack[] = [$next, 'O' === $type[2] ? ($rtl ? 'R' : 'L') : null, false];
                    } elseif (0 === $overflowIsolates) {
                        ++$overflowEmbeddings;
                    }
                    $removed[$i] = true;
                    break;
                case 'RLI':
                case 'LRI':
                case 'FSI':
                    $levels[$i] = $current;
                    if (null !== $override) {
                        $types[$i] = $override;
                    }
                    $fits = $current < self::MAX_DEPTH && 0 === $overflowIsolates && 0 === $overflowEmbeddings;
                    $rtl = 'RLI' === $type || ($fits && 'FSI' === $type && 1 === self::firstStrong($original, $i + 1, $matchingPdi[$i] ?? $count));
                    $next = $rtl ? ($current + 1) | 1 : ($current + 2) & ~1;
                    if ($next <= self::MAX_DEPTH && 0 === $overflowIsolates && 0 === $overflowEmbeddings) {
                        ++$validIsolates;
                        $stack[] = [$next, null, true];
                    } else {
                        ++$overflowIsolates;
                    }
                    break;
                case 'PDI':
                    if ($overflowIsolates > 0) {
                        --$overflowIsolates;
                    } elseif ($validIsolates > 0) {
                        $overflowEmbeddings = 0;
                        while (!$stack[\count($stack) - 1][2]) {
                            array_pop($stack);
                        }
                        array_pop($stack);
                        --$validIsolates;
                    }
                    [$current, $override] = $stack[\count($stack) - 1];
                    $levels[$i] = $current;
                    if (null !== $override) {
                        $types[$i] = $override;
                    }
                    break;
                case 'PDF':
                    if (0 === $overflowIsolates) {
                        if ($overflowEmbeddings > 0) {
                            --$overflowEmbeddings;
                        } elseif (!$stack[\count($stack) - 1][2] && \count($stack) >= 2) {
                            array_pop($stack);
                        }
                    }
                    $removed[$i] = true;
                    break;
                case 'B':
                    $levels[$i] = $paragraphLevel;
                    break;
                case 'BN':
                    $removed[$i] = true;
                    break;
                default:
                    $levels[$i] = $current;
                    if (null !== $override) {
                        $types[$i] = $override;
                    }
            }
        }

        return $removed;
    }

    /**
     * X10: the isolating run sequences.
     *
     * @param list<int>       $kept
     * @param list<int|null>  $levels
     * @param list<string>    $original
     * @param array<int, int> $matchingPdi
     *
     * @return list<list<int>>
     */
    private static function isolatingRunSequences(array $kept, array $levels, array $original, array $matchingPdi): array
    {
        $runs = [];
        $last = null;
        foreach ($kept as $i) {
            if (null !== $last && $levels[$last] === $levels[$i]) {
                $runs[\count($runs) - 1][] = $i;
            } else {
                $runs[] = [$i];
            }
            $last = $i;
        }
        $pdis = array_flip($matchingPdi);
        $runOf = [];
        foreach ($runs as $r => $run) {
            $runOf[$run[0]] = $r;
        }
        $sequences = [];
        foreach ($runs as $run) {
            // A run starting with the PDI of an isolate initiator continues the sequence of its initiator
            if ('PDI' === $original[$run[0]] && isset($pdis[$run[0]])) {
                continue;
            }
            $sequence = $run;
            while (\in_array($original[$end = $sequence[\count($sequence) - 1]], ['LRI', 'RLI', 'FSI'], true) && isset($matchingPdi[$end], $runOf[$matchingPdi[$end]])) {
                array_push($sequence, ...$runs[$runOf[$matchingPdi[$end]]]);
            }
            $sequences[] = $sequence;
        }

        return $sequences;
    }

    /**
     * W1-W7, N0-N2 on an isolating run sequence.
     *
     * @param array<int, string> $types
     * @param list<string>       $original
     * @param list<int>          $sequence
     * @param list<string>       $units
     */
    private static function resolveSequence(array &$types, array $original, array $sequence, string $sos, string $eos, int $level, array $units): void
    {
        $count = \count($sequence);

        // W1: a non-spacing mark takes the class of what it follows, ON after an isolate initiator or a PDI
        $previous = $sos;
        foreach ($sequence as $i) {
            if ('NSM' === $types[$i]) {
                $types[$i] = \in_array($previous, ['LRI', 'RLI', 'FSI', 'PDI'], true) ? 'ON' : $previous;
            }
            $previous = $types[$i];
        }

        // W2, W3: European numbers after Arabic letters are Arabic numbers; Arabic letters are right to left
        $strong = $sos;
        foreach ($sequence as $i) {
            $type = $types[$i];
            if ('EN' === $type && 'AL' === $strong) {
                $types[$i] = 'AN';
            }
            if ('L' === $type || 'R' === $type || 'AL' === $type) {
                $strong = $type;
            }
        }
        foreach ($sequence as $i) {
            if ('AL' === $types[$i]) {
                $types[$i] = 'R';
            }
        }

        // W4: a single separator between two numbers of the same kind is one of them
        for ($k = 1; $k < $count - 1; ++$k) {
            $type = $types[$sequence[$k]];
            $before = $types[$sequence[$k - 1]];
            $after = $types[$sequence[$k + 1]];
            if ('ES' === $type && 'EN' === $before && 'EN' === $after) {
                $types[$sequence[$k]] = 'EN';
            } elseif ('CS' === $type && $before === $after && ('EN' === $before || 'AN' === $before)) {
                $types[$sequence[$k]] = $before;
            }
        }

        // W5: terminators next to a European number are one too
        for ($k = 0; $k < $count; ++$k) {
            if ('ET' !== $types[$sequence[$k]]) {
                continue;
            }
            $end = $k;
            while ($end < $count && 'ET' === $types[$sequence[$end]]) {
                ++$end;
            }
            if ($k > 0 && 'EN' === $types[$sequence[$k - 1]] || $end < $count && 'EN' === $types[$sequence[$end]]) {
                for ($j = $k; $j < $end; ++$j) {
                    $types[$sequence[$j]] = 'EN';
                }
            }
            $k = $end;
        }

        // W6: the other separators and terminators are neutral
        foreach ($sequence as $i) {
            if (\in_array($types[$i], ['ES', 'ET', 'CS'], true)) {
                $types[$i] = 'ON';
            }
        }

        // W7: European numbers after left-to-right text are left to right
        $strong = $sos;
        foreach ($sequence as $i) {
            $type = $types[$i];
            if ('EN' === $type && 'L' === $strong) {
                $types[$i] = 'L';
            }
            if ('L' === $type || 'R' === $type) {
                $strong = $type;
            }
        }

        $embedding = 1 === $level % 2 ? 'R' : 'L';
        $direction = static fn (string $type): ?string => match ($type) {
            'L' => 'L',
            'R', 'AN', 'EN' => 'R',
            default => null,
        };

        // N0: the pairs of brackets take the direction of what they hold, else of what is before them
        foreach (self::bracketPairs($types, $sequence, $units) as [$open, $close]) {
            $inside = null;
            for ($k = $open + 1; $k < $close; ++$k) {
                $found = $direction($types[$sequence[$k]]);
                if ($found === $embedding) {
                    $inside = $embedding;
                    break;
                }
                $inside ??= $found;
            }
            if (null === $inside) {
                continue;
            }
            if ($inside !== $embedding) {
                $context = $sos;
                for ($k = $open - 1; $k >= 0; --$k) {
                    if (null !== $found = $direction($types[$sequence[$k]])) {
                        $context = $found;
                        break;
                    }
                }
                $inside = $context === $inside ? $inside : $embedding;
            }
            foreach ([$open, $close] as $k) {
                $types[$sequence[$k]] = $inside;
                // The non-spacing marks after a bracket take its direction
                for ($j = $k + 1; $j < $count && 'NSM' === $original[$sequence[$j]]; ++$j) {
                    $types[$sequence[$j]] = $inside;
                }
            }
        }

        // N1, N2: neutrals between units of the same direction take it, the others the embedding direction
        $neutral = static fn (string $type): bool => \in_array($type, ['B', 'S', 'WS', 'ON', 'LRI', 'RLI', 'FSI', 'PDI'], true);
        for ($k = 0; $k < $count; ++$k) {
            if (!$neutral($types[$sequence[$k]])) {
                continue;
            }
            $end = $k;
            while ($end < $count && $neutral($types[$sequence[$end]])) {
                ++$end;
            }
            $before = $k > 0 ? $direction($types[$sequence[$k - 1]]) : $sos;
            $after = $end < $count ? $direction($types[$sequence[$end]]) : $eos;
            $resolved = null !== $before && $before === $after ? $before : $embedding;
            for ($j = $k; $j < $end; ++$j) {
                $types[$sequence[$j]] = $resolved;
            }
            $k = $end;
        }
    }

    /**
     * BD16: the pairs of brackets of a sequence, by their positions in it, in the order of their opening brackets.
     *
     * @param list<string> $types
     * @param list<int>    $sequence
     * @param list<string> $units
     *
     * @return list<array{int, int}>
     */
    private static function bracketPairs(array $types, array $sequence, array $units): array
    {
        $intl = class_exists(\IntlChar::class);
        $pairs = [];
        $stack = [];
        foreach ($sequence as $k => $i) {
            if ('ON' !== $types[$i] || '' === $character = mb_substr($units[$i], 0, 1, 'UTF-8')) {
                continue;
            }
            if ($intl) {
                $kind = \IntlChar::getIntPropertyValue($character, \IntlChar::PROPERTY_BIDI_PAIRED_BRACKET_TYPE);
                $open = \IntlChar::BPT_OPEN === $kind ? self::canonicalBracket((string) \IntlChar::getBidiPairedBracket($character)) : null;
                $close = \IntlChar::BPT_CLOSE === $kind ? self::canonicalBracket($character) : null;
            } else {
                $open = self::ASCII_BRACKETS[$character] ?? null;
                $close = \in_array($character, self::ASCII_BRACKETS, true) ? $character : null;
            }
            if (null !== $open) {
                if (63 === \count($stack)) {
                    break;
                }
                $stack[] = [$open, $k];
            } elseif (null !== $close) {
                for ($s = \count($stack) - 1; $s >= 0; --$s) {
                    if ($stack[$s][0] === $close) {
                        $pairs[] = [$stack[$s][1], $k];
                        array_splice($stack, $s);
                        break;
                    }
                }
            }
        }
        usort($pairs, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $pairs;
    }

    /**
     * The angle brackets of U+2329 and U+232A are those of U+3008 and U+3009, canonically.
     */
    private static function canonicalBracket(string $bracket): string
    {
        return match ($bracket) {
            "\u{2329}" => "\u{3008}",
            "\u{232A}" => "\u{3009}",
            default => $bracket,
        };
    }

    /**
     * BD9: the PDI that closes each isolate initiator, by their positions.
     *
     * @param list<string> $types
     *
     * @return array<int, int>
     */
    private static function matchingPdis(array $types): array
    {
        $matching = [];
        $open = [];
        foreach ($types as $i => $type) {
            if ('LRI' === $type || 'RLI' === $type || 'FSI' === $type) {
                $open[] = $i;
            } elseif ('PDI' === $type && $open) {
                $matching[array_pop($open)] = $i;
            }
        }

        return $matching;
    }

    /**
     * P2: the direction of the first strong unit between two positions, skipping the isolates.
     *
     * @param list<string> $types
     */
    private static function firstStrong(array $types, int $from, int $to): ?int
    {
        $depth = 0;
        for ($i = $from; $i < $to; ++$i) {
            $type = $types[$i];
            if ('LRI' === $type || 'RLI' === $type || 'FSI' === $type) {
                ++$depth;
            } elseif ('PDI' === $type) {
                $depth = max(0, $depth - 1);
            } elseif (0 === $depth && 'L' === $type) {
                return 0;
            } elseif (0 === $depth && ('R' === $type || 'AL' === $type)) {
                return 1;
            }
        }

        return null;
    }
}
