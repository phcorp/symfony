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

use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;

/** @internal */
final class InitialLetter
{
    /** @return array{float, float}|null */
    public static function parameters(string $value): ?array
    {
        if (\strlen($value) > 65536) {
            return null;
        }
        $parts = ValueTokenizer::split($value);
        if (!\in_array(\count($parts), [1, 2], true)) {
            return null;
        }
        $number = static fn (string $token): ?float => preg_match('/^[+-]?(?:\d*\.\d+|\d+)(?:e[+-]?\d+)?$/iD', $token) ? (float) $token : null;
        $size = Length::evaluate($parts[0], $number, null, 'number');
        if (null === $size || !is_finite($size) || $size < 1.0) {
            return null;
        }
        $sinkValue = strtolower($parts[1] ?? 'drop');
        if ('raise' === $sinkValue) {
            $sink = 1.0;
        } elseif ('drop' === $sinkValue) {
            $sink = floor($size);
        } elseif (Length::isMath($sinkValue)) {
            $sink = Length::evaluate($sinkValue, $number, null, 'number');
            if (null === $sink || !is_finite($sink)) {
                return null;
            }
            $sink = max(1.0, round($sink));
        } else {
            $sink = preg_match('/^[+-]?\d+$/D', $sinkValue) ? (float) $sinkValue : null;
        }

        return null !== $sink && is_finite($sink) && $sink >= 1.0 ? [$size, $sink] : null;
    }

    public static function split(string $text): ?array
    {
        return preg_match('/^(\s*)(\p{P}*\X)(.*)$/su', $text, $matches) ? [$matches[1], $matches[2], $matches[3]] : null;
    }
}
