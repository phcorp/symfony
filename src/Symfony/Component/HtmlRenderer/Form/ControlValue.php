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

use Symfony\Component\HtmlRenderer\Html\Namespaces;

/** @internal */
final class ControlValue
{
    private const WHITESPACE = " \t\n\f\r";

    public static function initial(\Dom\Element $element): string
    {
        if ('textarea' === $element->localName) {
            // Like the textarea raw value, line breaks are normalized to LF
            return str_replace(["\r\n", "\r"], "\n", $element->textContent ?? '');
        }
        if ('select' === $element->localName) {
            $selected = SelectOptions::selected($element);

            return isset($selected[0]) ? SelectOptions::value($selected[0]) : '';
        }
        $type = 'input' === $element->localName ? strtolower($element->getAttribute('type') ?? 'text') : '';

        return 'file' === $type ? '' : self::sanitize($element, $element->getAttribute('value') ?? '', $type);
    }

    public static function sanitize(\Dom\Element $element, string $value, ?string $type = null): string
    {
        $type ??= 'input' === $element->localName ? strtolower($element->getAttribute('type') ?? 'text') : '';

        return match ($type) {
            '', 'textarea', 'hidden', 'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button' => $value,
            'email' => $element->hasAttribute('multiple') ? implode(',', \array_map(static fn (string $address): string => trim($address, self::WHITESPACE), explode(',', $value))) : trim(str_replace(["\r", "\n"], '', $value), self::WHITESPACE),
            'url' => trim(str_replace(["\r", "\n"], '', $value), self::WHITESPACE),
            'number' => 1 === preg_match('/^-?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $value) && is_finite((float) $value) ? $value : '',
            'range' => self::range($element, $value),
            'color' => self::colorSwatch(trim($value, self::WHITESPACE)) ?? '#000000',
            'date', 'month', 'week', 'time' => $value === trim($value) && null !== ConstraintValidator::temporal($type, $value) ? $value : '',
            'datetime-local' => self::localDateTime($value),
            default => str_replace(["\r", "\n"], '', $value),
        };
    }

    public static function displayLabel(\Dom\Element $element): ?string
    {
        if ('button' === $element->localName) {
            return $element->textContent;
        }
        if ('input' !== $element->localName) {
            return null;
        }
        $type = strtolower($element->getAttribute('type') ?? 'text');
        if (!\in_array($type, ['submit', 'reset', 'button', 'image'], true)) {
            return null;
        }

        // An image button falls back to its title before its value, like Chrome
        return ('image' === $type ? $element->getAttribute('alt') ?? $element->getAttribute('title') : null) ?? $element->getAttribute('value') ?? match ($type) {
            'submit','image' => 'Submit',
            'reset' => 'Reset',
            default => '',
        };
    }

    public static function supportsPlaceholder(\Dom\Element $element): bool
    {
        return 'textarea' === $element->localName || 'input' === $element->localName && !\in_array(strtolower($element->getAttribute('type') ?? 'text'), ['hidden', 'date', 'month', 'week', 'time', 'datetime-local', 'range', 'checkbox', 'radio', 'submit', 'image', 'reset', 'button'], true);
    }

    /**
     * Returns an explicit input size or textarea cols preference.
     */
    public static function preferredCharacters(\Dom\Element $element): ?int
    {
        if (Namespaces::HTML !== $element->namespaceURI) {
            return null;
        }
        if ('textarea' === $element->localName) {
            return self::positiveInteger($element->getAttribute('cols'));
        }
        if ('input' !== $element->localName || null === $value = $element->getAttribute('size')) {
            return null;
        }
        if (\in_array(strtolower($element->getAttribute('type') ?? 'text'), ['hidden', 'date', 'month', 'week', 'time', 'datetime-local', 'number', 'range', 'color', 'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button'], true)) {
            return null;
        }

        return self::positiveInteger($value);
    }

    public static function colorSwatch(string $value): ?string
    {
        return 1 === preg_match('/^#[0-9a-f]{6}$/iD', $value) ? strtolower($value) : null;
    }

    public static function positiveInteger(?string $value, float $maximum = 2147483647): ?int
    {
        $number = self::nonNegativeInteger($value, $maximum);

        return 0 === $number ? null : $number;
    }

    /** An integer by the HTML rules for parsing non-negative integers: digits after white space, whatever follows them. */
    public static function nonNegativeInteger(?string $value, float $maximum = 2147483647): ?int
    {
        if (null === $value || !preg_match('/^[\t\n\f\r ]*\+?([0-9]+)/', $value, $match)) {
            return null;
        }
        $number = (float) $match[1];

        return $number <= $maximum ? (int) min($number, \PHP_INT_MAX) : null;
    }

    private static function range(\Dom\Element $element, string $value): string
    {
        $model = NumericControl::range($element, $value);

        return NumberStepper::format($model['value'], $model['step'], $model['base']);
    }

    /**
     * The text a date, time, month, week or local date and time input shows for its value, or for none its placeholders,
     * like Chrome's in English (United States): MM/dd/yyyy, hh:mm with its seconds and milliseconds when its step, its
     * minimum or its value has them and AM or PM, MMMM yyyy, and Week ww, yyyy.
     */
    public static function temporalDisplay(\Dom\Element $element, string $type, string $value): ?string
    {
        if (!\in_array($type, ['date', 'datetime-local', 'month', 'week', 'time'], true)) {
            return null;
        }
        $parts = '' === $value ? null : ConstraintValidator::temporal($type, $value);
        $time = 'time' === $type ? $parts : (null === $parts || 'datetime-local' !== $type ? null : \array_slice($parts, 3));
        [$seconds, $milliseconds] = self::timeFields($element, $type, $time);
        $pad = static fn (int $number, int $digits): string => str_pad((string) $number, $digits, '0', \STR_PAD_LEFT);
        $date = null === $parts || !\in_array($type, ['date', 'datetime-local'], true) ? 'mm/dd/yyyy' : $pad($parts[1], 2).'/'.$pad($parts[2], 2).'/'.$pad($parts[0], 4);
        $clock = null === $time
            ? '--:--'.($seconds ? ':--'.($milliseconds ? '.---' : '') : '').' --'
            : $pad(0 === $time[0] % 12 ? 12 : $time[0] % 12, 2).':'.$pad($time[1], 2).($seconds ? ':'.$pad($time[2], 2).($milliseconds ? '.'.$pad($time[3], 3) : '') : '').($time[0] < 12 ? ' AM' : ' PM');
        $months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

        return match ($type) {
            'date' => $date,
            'datetime-local' => $date.', '.$clock,
            'time' => $clock,
            'month' => null === $parts ? '--------- ----' : $months[$parts[1] - 1].' '.$pad($parts[0], 4),
            'week' => null === $parts ? 'Week --, ----' : 'Week '.$pad($parts[1], 2).', '.$pad($parts[0], 4),
        };
    }

    /**
     * Whether a time or local date and time input has a field for its seconds and one for its milliseconds, like Chrome's:
     * when its step, its minimum or its value has them.
     *
     * @param list<int>|null $time The hours, minutes, seconds and milliseconds of its value
     *
     * @return array{bool, bool}
     */
    public static function timeFields(\Dom\Element $element, string $type, ?array $time = null): array
    {
        $step = trim($element->getAttribute('step') ?? '');
        $step = is_numeric($step) && (float) $step > 0 ? (float) $step : 60.0;
        $minimum = \in_array($type, ['time', 'datetime-local'], true) ? ConstraintValidator::temporal($type, $element->getAttribute('min') ?? '') : null;
        $minimum = null === $minimum || 'time' === $type ? $minimum : \array_slice($minimum, 3);
        $seconds = 0.0 !== fmod($step, 60);
        $milliseconds = 0.0 !== fmod($step, 1);
        foreach ([$time, $minimum] as $fields) {
            if (null !== $fields) {
                $seconds = $seconds || 0 !== $fields[2] || 0 !== $fields[3];
                $milliseconds = $milliseconds || 0 !== $fields[3];
            }
        }

        return [$seconds, $milliseconds];
    }

    private static function localDateTime(string $value): string
    {
        if ($value !== trim($value) || null === ConstraintValidator::temporal('datetime-local', $value) || !preg_match('/^(\d{4,}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2})(?:\.(\d{1,3}))?)?$/', $value, $match)) {
            return '';
        }
        $fraction = rtrim($match[4] ?? '', '0');
        $seconds = '' !== $fraction ? ':'.$match[3].'.'.$fraction : ('' !== ($match[3] ?? '') && '00' !== $match[3] ? ':'.$match[3] : '');

        return $match[1].'T'.$match[2].$seconds;
    }
}
