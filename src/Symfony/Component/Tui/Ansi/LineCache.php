<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Ansi;

/**
 * Stores what is computed from lines in a cache bounded in entries and in bytes: the same lines come back frame after
 * frame, as many as a long page has.
 *
 * The cache is the caller's array, read by the caller with isset(), so that a hit costs no call.
 *
 * @experimental
 *
 * @internal
 */
final class LineCache
{
    /** The most entries kept */
    public const MAX_ENTRIES = 16384;
    /** The most bytes of keys and of string values kept */
    public const MAX_BYTES = 8000000;

    /**
     * Stores a value, the oldest half of the entries forgotten first when there are too many or they are too long.
     *
     * @template T of int|string
     *
     * @param array<array-key, T> $cache The entries, by the line they are computed from
     * @param int                 $bytes The bytes of the keys and string values of the entries
     * @param T                   $value
     *
     * @return T
     */
    public static function store(array &$cache, int &$bytes, string $key, int|string $value): int|string
    {
        if (\count($cache) >= self::MAX_ENTRIES || $bytes > self::MAX_BYTES) {
            $cache = \array_slice($cache, intdiv(\count($cache), 2), null, true);
            $bytes = 0;
            foreach ($cache as $kept => $keptValue) {
                $bytes += \strlen($kept) + (\is_string($keptValue) ? \strlen($keptValue) : 0);
            }
        }
        $bytes += \strlen($key) + (\is_string($value) ? \strlen($value) : 0);

        return $cache[$key] = $value;
    }
}
