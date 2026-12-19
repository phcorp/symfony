<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Form;

/** @internal */
final class NumericControl
{
    public static function progress(\Dom\Element $element): array
    {
        $max = self::number($element, 'max', 1);
        $max = $max > 0 ? $max : 1.0;
        $value = max(0.0, min($max, self::number($element, 'value', 0)));

        return ['min' => 0.0, 'max' => $max, 'value' => $value, 'fraction' => $value / $max, 'indeterminate' => !$element->hasAttribute('value')];
    }

    public static function meter(\Dom\Element $element): array
    {
        $min = self::number($element, 'min', 0);
        $max = max($min, self::number($element, 'max', 1));
        $value = max($min, min($max, self::number($element, 'value', 0)));
        $low = max($min, min($max, self::number($element, 'low', $min)));
        $high = max($low, min($max, self::number($element, 'high', $max)));
        $optimum = max($min, min($max, self::number($element, 'optimum', $min / 2 + $max / 2)));
        $region = match (true) {
            $optimum < $low => $value < $low ? 'optimum' : ($value <= $high ? 'suboptimum' : 'even-less-good'),
            $optimum > $high => $value > $high ? 'optimum' : ($value >= $low ? 'suboptimum' : 'even-less-good'),
            default => $value >= $low && $value <= $high ? 'optimum' : 'suboptimum',
        };

        return ['min' => $min, 'max' => $max, 'value' => $value, 'fraction' => self::fraction($value, $min, $max), 'region' => $region];
    }

    public static function range(\Dom\Element $element, ?string $currentValue = null): array
    {
        $minimum = self::rangeNumber($element->getAttribute('min'));
        $initial = self::rangeNumber($element->getAttribute('value'));
        $min = $minimum ?? 0.0;
        $max = max($min, self::rangeNumber($element->getAttribute('max')) ?? 100.0);
        $step = self::rangeNumber($element->getAttribute('step')) ?? 1.0;
        $step = 'any' === strtolower($element->getAttribute('step') ?? '') ? 0.0 : ($step > 0 ? $step : 1.0);
        $base = $minimum ?? $initial ?? 0.0;
        $value = (null === $currentValue ? $initial : self::rangeNumber($currentValue)) ?? $min / 2 + $max / 2;
        $value = NumberStepper::constrain($value, $min, $max, $step, $base);

        return ['min' => $min, 'max' => $max, 'value' => $value, 'step' => $step, 'base' => $base, 'fraction' => self::fraction($value, $min, $max)];
    }

    private static function fraction(float $value, float $min, float $max): float
    {
        if ($max <= $min) {
            return 0.0;
        }
        $span = $max - $min;

        return is_finite($span) ? ($value - $min) / $span : ($value / 2 - $min / 2) / ($max / 2 - $min / 2);
    }

    private static function rangeNumber(?string $value): ?float
    {
        return null !== $value && preg_match('/^-?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value) && is_finite($number = (float) $value) ? $number : null;
    }

    private static function number(\Dom\Element $element, string $attribute, float $default): float
    {
        $value = $element->getAttribute($attribute);

        return null !== $value && preg_match('/^[\t\n\f\r ]*([+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)/', $value, $match) && is_finite($number = (float) $match[1]) ? $number : $default;
    }
}
