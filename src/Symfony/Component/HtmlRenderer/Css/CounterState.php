<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/** @internal */
final class CounterState
{
    /**
     * @param array<string, array<string, int>> $implicit Directives the element has of its own, which an author's on the same counter replace
     */
    public static function apply(array &$counters, int $depth, array $declarations, array $implicit = []): void
    {
        if (!$implicit && !isset($declarations['counter-reset']) && !isset($declarations['counter-increment']) && !isset($declarations['counter-set'])) {
            return;
        }
        // Like Chrome, a counter is reset, then incremented, then set
        foreach (['counter-reset' => 0, 'counter-increment' => 1, 'counter-set' => 0] as $property => $default) {
            $values = isset($declarations[$property]) ? self::parse($declarations[$property], $default, 'counter-increment' === $property) : [];
            foreach ($values + ($implicit[$property] ?? []) as $name => $value) {
                $top = isset($counters[$name]) ? array_key_last($counters[$name]) : null;
                if ('counter-reset' === $property) {
                    // A counter reset by a previous sibling is replaced, not nested
                    if (null !== $top && $counters[$name][$top][1] === $depth) {
                        $counters[$name][$top][0] = $value;
                    } else {
                        $counters[$name][] = [$value, $depth];
                    }
                    continue;
                }
                if (null === $top) {
                    // Counting a counter that is not in scope creates it on the element
                    $counters[$name] = [[0, $depth]];
                    $top = 0;
                }
                $counters[$name][$top][0] = self::clamp('counter-set' === $property ? $value : $counters[$name][$top][0] + $value);
            }
        }
    }

    /**
     * @param bool $sum Whether a counter named more than once counts each value, as Chrome increments, rather than the last
     *
     * @return array<string, int>
     */
    public static function parse(string $value, int $default, bool $sum = false): array
    {
        $parts = ValueTokenizer::split($value);
        if (['none'] === $parts) {
            return [];
        }
        $counters = [];
        foreach ($parts as $i => $part) {
            if (preg_match('/^[+-]?\d+$/', $part)) {
                continue;
            }
            if (!preg_match('/^-?[a-z_][\w-]*$/i', $part) || \in_array(strtolower($part), ['none', 'inherit', 'initial', 'unset'], true)) {
                // An invalid declaration is ignored as a whole
                return [];
            }
            $next = $parts[$i + 1] ?? null;
            $count = null !== $next && preg_match('/^[+-]?\d+$/', $next) ? self::clamp((int) $next) : $default;
            $counters[$part] = $sum && isset($counters[$part]) ? self::clamp($counters[$part] + $count) : $count;
        }

        return $counters;
    }

    public static function clamp(int|float $value): int
    {
        return (int) max(-2147483648, min(2147483647, $value));
    }

    public static function leave(array &$counters, int $depth): void
    {
        foreach ($counters as $name => $instances) {
            while ($instances && $instances[array_key_last($instances)][1] === $depth) {
                array_pop($instances);
            }
            if ($instances) {
                $counters[$name] = $instances;
            } else {
                unset($counters[$name]);
            }
        }
    }

    /**
     * The parts of a counter() or counters(): its text, or with $symbols, like Chrome, for a style that is or extends a
     * disclosure, the symbol of each value, between texts of the separator.
     *
     * @return list<array{text: string}|array{disclosure: string}>
     */
    public static function parts(array $counters, string $function, string $name, ?string $separator, ?string $style, CounterStyles $styles, bool $rtl, bool $symbols): array
    {
        if (!$symbols || null === $disclosure = $styles->disclosure($style ?? 'decimal')) {
            return [['text' => self::text($counters, $function, $name, $separator, $style, $styles, $rtl)]];
        }
        $glue = null !== $separator ? GeneratedContent::unescape(substr($separator, 1, -1)) : '';
        $parts = [];
        foreach ('counter' === $function ? [0] : array_keys($counters[$name] ?? [0]) as $i) {
            if ($i > 0 && '' !== $glue) {
                $parts[] = ['text' => $glue];
            }
            $parts[] = ['disclosure' => $disclosure];
        }

        return $parts;
    }

    public static function text(array $counters, string $function, string $name, ?string $separator, ?string $style, CounterStyles $styles, bool $rtl = false): string
    {
        $instances = $counters[$name] ?? [];
        // A counter not in scope is 0
        $values = $instances ? \array_map(static fn (array $instance) => $instance[0], $instances) : [0];
        $style ??= 'decimal';
        if ('counter' === $function) {
            return 'none' === strtolower($style) ? '' : $styles->format($values[array_key_last($values)], $style, $rtl);
        }
        $glue = null !== $separator ? GeneratedContent::unescape(substr($separator, 1, -1)) : '';

        return implode($glue, \array_map(static fn (int $value) => 'none' === strtolower($style) ? '' : $styles->format($value, $style, $rtl), $values));
    }
}
