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

/**
 * Tells where the parts cut from the data of a text are, for one layout: each text is normalized once, and a part is
 * looked for after the last one found, as the lines take them in order. The bytes it looks through for a text are
 * bounded by a few times its length; past them, a part that is neither at its start nor at its end is not placed.
 *
 * @internal
 */
final class TextPartIndex
{
    /** The bytes compared and looked through, which grow with the texts and their parts */
    public int $scannedBytes = 0;
    /** @var \WeakMap<\Dom\Text, array{string, int, int, int}> The normalized data of each text, its leading spaces, where the last part found ends and the bytes looked through */
    private \WeakMap $texts;

    public function __construct()
    {
        $this->texts = new \WeakMap();
    }

    /**
     * Whether a part of the data of a text starts where that data starts, whether it ends where it ends, and whether it
     * holds whole words, the leading spaces of the data left out when they collapse.
     *
     * @return array{bool, bool, bool}
     */
    public function edges(\Dom\Text $node, string $text, bool $collapseLeading): array
    {
        $entry = $this->texts[$node] ?? null;
        if (null === $entry) {
            $whole = self::normalize($node->data);
            $this->scannedBytes += \strlen($node->data);
            $entry = [$whole, strspn($whole, ' '), 0, 0];
        }
        [$whole, $lead, $cursor, $scanned] = $entry;
        $part = self::normalize($text);
        $start = $collapseLeading ? $lead : 0;
        $length = \strlen($part);
        $wholeLength = \strlen($whole);
        $this->scannedBytes += 2 * $length;
        $starts = $length <= $wholeLength - $start && 0 === substr_compare($whole, $part, $start, $length);
        $ends = $length <= $wholeLength - $start && 0 === substr_compare($whole, $part, $wholeLength - $length, $length);
        if ('' === $part) {
            $at = false;
        } elseif ($starts) {
            $at = $start;
        } elseif ($ends) {
            $at = $wholeLength - $length;
        } elseif ($scanned > 4 * $wholeLength) {
            $at = false;
        } else {
            $at = strpos($whole, $part, min($cursor, $wholeLength));
            $scanned += (false === $at ? $wholeLength - $cursor : $at - $cursor) + $length;
            if (false === $at && $cursor > $start) {
                $at = strpos($whole, $part, $start);
                $scanned += (false === $at ? $wholeLength - $start : $at - $start) + $length;
            }
        }
        $words = false !== $at
            && ($at === $start || ' ' === $part[0] || ' ' === $whole[$at - 1])
            && ($at + $length === $wholeLength || ' ' === $part[$length - 1] || ' ' === $whole[$at + $length]);
        if (false !== $at) {
            $cursor = $at + $length;
        }
        $this->scannedBytes += $scanned - $entry[3];
        $this->texts[$node] = [$whole, $lead, $cursor, $scanned];

        return [$starts, $ends, $words];
    }

    private static function normalize(string $text): string
    {
        return (string) preg_replace('/[\t\n\r\f ]+/', ' ', $text);
    }
}
