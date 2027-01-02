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

use Symfony\Component\HtmlRenderer\Text\Utf16;

/** @internal */
final class ConstraintValidator
{
    private const MAX_YEAR = 275760;
    private const EMAIL = '/^[a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*$/';

    public static function control(\Dom\Element $element, string $value, bool $checked = false, ?array $selectedValues = null, ?bool $radioValid = null, ?bool $placeholderSelected = null, bool $dirty = true): array
    {
        $type = 'textarea' === $element->localName ? 'textarea' : strtolower($element->getAttribute('type') ?? 'text');
        if (null !== $element->closest('datalist') || ControlState::isDisabled($element) || \in_array($element->localName, ['input', 'textarea'], true) && $element->hasAttribute('readonly') || 'button' === $element->localName || 'input' === $element->localName && \in_array($type, ['hidden', 'button', 'submit', 'reset', 'image'], true)) {
            return [true, null];
        }
        if ('select' === $element->localName) {
            if (!$element->hasAttribute('required')) {
                return [true, null];
            }
            $selectedValues ??= \array_map(SelectOptions::value(...), SelectOptions::selected($element));

            if ($element->hasAttribute('multiple') || SelectOptions::isListBox($element)) {
                return [[] !== $selectedValues, null];
            }
            $first = $element->querySelector('option');
            $placeholderSelected ??= null !== $first && $first->parentElement === $element && '' === SelectOptions::value($first) && \in_array($first, SelectOptions::selected($element), true);

            return [[] !== $selectedValues && ('' !== $value || !$placeholderSelected), null];
        }
        if ('input' === $element->localName && 'radio' === $type) {
            return [$radioValid ?? (!$element->hasAttribute('required') || $checked), null];
        }
        if ('input' === $element->localName && 'checkbox' === $type) {
            return [!$element->hasAttribute('required') || $checked, null];
        }

        return self::text($element, $type, $value, $dirty);
    }

    public static function text(\Dom\Element $element, string $type, string $text, bool $dirty = true): array
    {
        $raw = $text;
        $text = ControlValue::sanitize($element, $text, $type);
        $required = $element->hasAttribute('required');
        $textControl = !\in_array($type, ['hidden', 'date', 'month', 'week', 'time', 'datetime-local', 'number', 'range', 'color', 'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button'], true);
        $minLength = $textControl && $dirty ? self::integer($element->getAttribute('minlength')) : null;
        $maxLength = $textControl && $dirty ? self::integer($element->getAttribute('maxlength')) : null;
        $pattern = $textControl && 'input' === $element->localName ? self::pattern($element->getAttribute('pattern')) : null;
        $multiple = $element->hasAttribute('multiple');
        $temporal = \in_array($type, ['date', 'time', 'datetime-local', 'month', 'week'], true);
        $min = $temporal ? self::temporal($type, $element->getAttribute('min') ?? '') : (is_numeric($min = $element->getAttribute('min')) && is_finite((float) $min) ? (float) $min : null);
        $max = $temporal ? self::temporal($type, $element->getAttribute('max') ?? '') : (is_numeric($max = $element->getAttribute('max')) && is_finite((float) $max) ? (float) $max : null);
        $ranged = ('number' === $type || $temporal) && (null !== $min || null !== $max);
        if ($dirty && 'color' === $type && '' !== $raw && null === ControlValue::colorSwatch(trim($raw, " \t\n\f\r"))) {
            return [false, null];
        }
        if ('' === $text) {
            if ($dirty && '' !== $raw && ('number' === $type || $temporal)) {
                return [false, null];
            }

            return [!$required, $ranged ? true : null];
        }
        $length = Utf16::length($text);
        $valid = (null === $minLength || $length >= $minLength) && (null === $maxLength || $length <= $maxLength) && (null === $pattern || 1 === preg_match($pattern, $text)) && match ($type) {
            'email' => array_all($multiple ? \array_map('trim', explode(',', $text)) : [$text], static fn (string $address) => 1 === preg_match(self::EMAIL, $address)),
            'url' => 1 === preg_match('~^[a-z][a-z0-9+.-]*:\S+$~i', $text),
            'number' => is_numeric($text) && is_finite((float) $text),
            'color' => null !== ControlValue::colorSwatch($text),
            'date', 'time', 'datetime-local', 'month', 'week' => null !== self::temporal($type, $text),
            default => true,
        };
        $inRange = null;
        $comparable = 'number' === $type ? is_numeric($text) ? (float) $text : null : self::temporal($type, $text);
        if ($ranged && null !== $comparable) {
            $inRange = 'time' === $type && null !== $min && null !== $max && $min > $max
                ? $comparable >= $min || $comparable <= $max
                : (null === $min || $comparable >= $min) && (null === $max || $comparable <= $max);
            $valid = $valid && $inRange;
        }
        if ($valid && ('number' === $type || $temporal)) {
            $valid = !self::stepMismatch($element, $type, $text);
        }

        return [$valid, $inRange];
    }

    /**
     * @return list<int>|null Normalized date or time fields, ordered from largest to smallest
     */
    public static function temporal(string $type, string $value): ?array
    {
        $value = trim($value);
        $year = static fn (string $y): bool => (int) $y > 0 && (int) $y <= self::MAX_YEAR;
        $date = static fn (string $y, string $m, string $d): bool => $year($y) && checkdate((int) $m, (int) $d, (int) $y % 400 ?: 400);
        $time = '([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,3}))?)?';

        return match ($type) {
            'date' => preg_match('/^(\d{4,})-(\d{2})-(\d{2})$/', $value, $m) && $date($m[1], $m[2], $m[3]) ? [(int) $m[1], (int) $m[2], (int) $m[3]] : null,
            'month' => preg_match('/^(\d{4,})-(0[1-9]|1[0-2])$/', $value, $m) && $year($m[1]) ? [(int) $m[1], (int) $m[2]] : null,
            'week' => preg_match('/^(\d{4,})-W(0[1-9]|[1-4]\d|5[0-3])$/', $value, $m) && $year($m[1]) && (int) $m[2] <= self::weeksInYear((int) $m[1]) ? [(int) $m[1], (int) $m[2]] : null,
            'time' => preg_match('/^'.$time.'$/', $value, $m) ? [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0), (int) str_pad($m[4] ?? '', 3, '0')] : null,
            'datetime-local' => preg_match('/^(\d{4,})-(\d{2})-(\d{2})[T ]('.$time.')$/', $value, $m) && $date($m[1], $m[2], $m[3]) ? [(int) $m[1], (int) $m[2], (int) $m[3], ...self::temporal('time', $m[4])] : null,
            default => null,
        };
    }

    private static function stepMismatch(\Dom\Element $element, string $type, string $value): bool
    {
        $attribute = $element->getAttribute('step');
        if (null !== $attribute && 'any' === strtolower($attribute)) {
            return false;
        }
        [$step, $scale, $base] = match ($type) {
            'number' => [1.0, 1, 0.0],
            'date' => [1.0, 86400000, 0.0],
            'month' => [1.0, 1, 0.0],
            'week' => [1.0, 604800000, -259200000.0],
            default => [60.0, 1000, 0.0],
        };
        if (is_numeric($attribute) && is_finite((float) $attribute) && (float) $attribute > 0) {
            $step = (float) $attribute;
            if (\in_array($type, ['date', 'month', 'week'], true)) {
                $step = max(1.0, round($step));
            }
        }
        $step *= $scale;
        if (1000 === $scale) {
            $step = max(1.0, round($step));
        }
        $base = self::number($type, $element->getAttribute('min')) ?? self::number($type, $element->getAttribute('value')) ?? $base;
        if (null === $number = self::number($type, $value)) {
            return false;
        }
        $quotient = ($number - $base) / $step;

        return abs($quotient - round($quotient)) > max(1e-9, (abs($number) + abs($base)) / $step * 1e-14);
    }

    private static function number(string $type, ?string $value): ?float
    {
        if ('number' === $type) {
            return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
        }
        if (null === $value || null === $fields = self::temporal($type, $value)) {
            return null;
        }

        return match ($type) {
            'date' => self::days(...$fields) * 86400000.0,
            'month' => ($fields[0] - 1970) * 12.0 + $fields[1] - 1,
            'week' => (($january4 = self::days($fields[0], 1, 4)) - (($january4 % 7 + 10) % 7) + ($fields[1] - 1) * 7) * 86400000.0,
            'time' => (($fields[0] * 60 + $fields[1]) * 60 + $fields[2]) * 1000.0 + $fields[3],
            default => self::days($fields[0], $fields[1], $fields[2]) * 86400000.0 + (($fields[3] * 60 + $fields[4]) * 60 + $fields[5]) * 1000.0 + $fields[6],
        };
    }

    private static function days(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year >= 0 ? $year : $year - 399, 400);
        $yearOfEra = $year - $era * 400;
        $dayOfEra = $yearOfEra * 365 + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100) + intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;

        return $era * 146097 + $dayOfEra - 719468;
    }

    private static function weeksInYear(int $year): int
    {
        $year %= 400;
        $lastDay = ($year + intdiv($year, 4) - intdiv($year, 100)) % 7;

        return 4 === $lastDay || 5 === $lastDay && checkdate(2, 29, $year ?: 400) ? 53 : 52;
    }

    private static function integer(?string $value): ?int
    {
        return null !== $value && ctype_digit(trim($value)) ? (int) trim($value) : null;
    }

    private static function pattern(?string $pattern): ?string
    {
        if (null === $pattern) {
            return null;
        }
        // Like the HTML attribute, the whole value must match; an invalid pattern is ignored
        $regex = '~^(?:'.str_replace('~', '\~', $pattern).')$~u';

        return false !== @preg_match($regex, '') ? $regex : null;
    }
}
