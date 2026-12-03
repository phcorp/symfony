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
final class Marquee
{
    public static function motion(\Dom\Element $element, float $viewport, float $content, float $elapsed): array
    {
        $forward = \in_array(strtolower($element->getAttribute('direction') ?? 'left'), ['right', 'down'], true);
        $behavior = strtolower($element->getAttribute('behavior') ?? 'scroll');
        $behavior = \in_array($behavior, ['slide', 'alternate'], true) ? $behavior : 'scroll';
        $amount = self::integer($element->getAttribute('scrollamount')) ?? 6;
        if (0 === $amount) {
            return [0.0, false];
        }
        $delay = self::integer($element->getAttribute('scrolldelay')) ?? 85;
        if ($delay < 60 && !$element->hasAttribute('truespeed')) {
            $delay = 85;
        }
        if (0 === $delay) {
            return [0.0, false];
        }
        $speed = $amount / $delay * 1000;
        $loops = self::integer($element->getAttribute('loop')) ?? 0;
        $loops = $loops > 0 ? $loops : ('slide' === $behavior ? 1 : -1);
        $travel = 'alternate' === $behavior ? abs($viewport - $content) : ('slide' === $behavior ? $viewport : $viewport + $content);
        if (0.0 === $travel) {
            return [0.0, false];
        }
        $duration = $travel / $amount * $delay / 1000;
        $endTime = $loops > 0 ? $loops * $duration : \INF;
        if (is_finite($endTime) && $elapsed >= $endTime - 8 * \PHP_FLOAT_EPSILON * $endTime) {
            $end = 'scroll' === $behavior ? ($forward ? $viewport : -$content) : ($forward ? $viewport - $content : 0.0);
            if ('alternate' === $behavior) {
                $end = min(0.0, $viewport - $content) + (($forward === (1 === $loops % 2)) ? $travel : 0.0);
            }

            return [$end, false];
        }
        $period = 'alternate' === $behavior ? 2 * $duration : $duration;
        $phase = is_finite($period) && $period > 0 ? fmod($elapsed, $period) : $elapsed;
        if (is_finite($period) && $period > 0 && (($elapsed >= $period && $phase <= 8 * \PHP_FLOAT_EPSILON * $period) || $period - $phase <= 8 * \PHP_FLOAT_EPSILON * $period)) {
            $phase = $period;
        }
        $moved = $phase * $speed;
        $position = $moved;
        if (0.0 === $position && $elapsed > 0) {
            $position = $travel;
        }
        if ('slide' === $behavior) {
            return [$forward ? -$content + $position : $viewport - $position, true];
        }
        if ('alternate' === $behavior) {
            $span = $travel;
            $position = fmod($moved, 2 * $span);
            $position = $position > $span ? 2 * $span - $position : $position;

            return [$forward ? min(0.0, $viewport - $content) + $position : min(0.0, $viewport - $content) + $span - $position, true];
        }

        return [$forward ? -$content + $position : $viewport - $position, true];
    }

    private static function integer(?string $value): ?int
    {
        if (null === $value || !preg_match('/^[\t\n\f\r ]*\+?([0-9]+)/', $value, $match)) {
            return null;
        }
        $digits = ltrim($match[1], '0');
        if (\strlen($digits) > 10 || 10 === \strlen($digits) && strcmp($digits, '2147483647') > 0) {
            return null;
        }

        return (int) $digits;
    }
}
