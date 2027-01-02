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

use Symfony\Component\HtmlRenderer\Html\Namespaces;

/**
 * @internal
 */
final class ComputedValues
{
    public static function physical(array $values, array $winners, array $inherited = []): array
    {
        $values = self::writingMode($values);
        $physicalWinners = $winners;
        $inheritedOverflow = [];
        foreach ($winners as $property => $winner) {
            $physical = LogicalProperties::physical($property, $values['writing-mode'] ?? 'horizontal-tb', $values['direction'] ?? 'ltr');
            if (\in_array($property, ['overflow-inline', 'overflow-block'], true) && 'inherit' === strtolower($values[$property] ?? '')) {
                $inheritedOverflow[$property] = $physical;
            }
            if ($physical !== $property && (!isset($physicalWinners[$physical]) || $winner[1] >= $physicalWinners[$physical][1])) {
                if (isset($values[$property])) {
                    $value = $values[$property];
                    if ('inherit' === strtolower($value) && \in_array($property, ['overflow-inline', 'overflow-block'], true)) {
                        $values[$property] = $value = $inherited[$physical] ?? 'visible';
                    }
                    $values[$physical] = $value;
                } else {
                    unset($values[$physical]);
                }
                $physicalWinners[$physical] = $winner;
            }
        }

        if ($inheritedOverflow) {
            $computed = self::overflow($values);
            foreach ($inheritedOverflow as $logical => $physical) {
                $values[$logical] = $computed[$physical] ?? 'visible';
            }
        }

        return [$values, $physicalWinners];
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function writingMode(array $values): array
    {
        if (isset($values['writing-mode']) && 'tb-rl' === strtolower(trim($values['writing-mode']))) {
            $values['writing-mode'] = 'vertical-rl';
        }

        return $values;
    }

    /**
     * The overflow of a style along one axis, also when only the shorthand is set.
     *
     * @param array<string, string> $style
     */
    public static function overflowAxis(array $style, bool $vertical): string
    {
        return $style[$vertical ? 'overflow-y' : 'overflow-x'] ?? $style['overflow'] ?? 'visible';
    }

    /**
     * The first body child of an HTML root element, whose overflow can propagate to the viewport.
     */
    public static function viewportBody(\Dom\Element $root): ?\Dom\Element
    {
        if ('html' !== $root->localName || Namespaces::HTML !== $root->namespaceURI) {
            return null;
        }
        for ($child = $root->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            if ('body' === $child->localName && Namespaces::HTML === $child->namespaceURI) {
                return $child;
            }
        }

        return null;
    }

    /**
     * The overflow of the viewport, as CSS Overflow 3 propagates it: that of the root element unless it is visible, else
     * that of the body of an HTML root when neither has layout or paint containment, with visible used as auto and clip
     * as hidden. The element it comes from then uses visible.
     *
     * @param array<string, string>      $root
     * @param array<string, string>|null $body The style of the body child of an HTML root, if it has one with a box
     *
     * @return array{string, string, bool} The overflow along x and y, and whether it comes from the body
     */
    public static function viewportOverflow(array $root, ?array $body): array
    {
        $contained = static fn (array $style): bool => (bool) preg_match('/(?:^|\s)(?:layout|paint|strict|content)(?:\s|$)/i', $style['contain'] ?? '');
        $fromBody = null !== $body && 'visible' === strtolower(self::overflowAxis($root, false)) && 'visible' === strtolower(self::overflowAxis($root, true)) && !$contained($root) && !$contained($body);
        $source = $fromBody ? $body : $root;
        $used = static fn (string $value): string => match (strtolower(trim($value))) {
            'hidden', 'clip' => 'hidden',
            'scroll' => 'scroll',
            default => 'auto',
        };

        return [$used(self::overflowAxis($source, false)), $used(self::overflowAxis($source, true)), $fromBody];
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function overflow(array $values): array
    {
        if (!isset($values['overflow-x']) && !isset($values['overflow-y'])) {
            return $values;
        }
        $x = strtolower(trim($values['overflow-x'] ?? 'visible'));
        $y = strtolower(trim($values['overflow-y'] ?? 'visible'));
        $coupled = !\in_array($x, ['visible', 'clip'], true) || !\in_array($y, ['visible', 'clip'], true);
        foreach (['overflow-x' => $x, 'overflow-y' => $y] as $property => $value) {
            if ($coupled || isset($values[$property])) {
                $values[$property] = $coupled ? match ($value) {
                    'visible' => 'auto',
                    default => $value,
                } : $value;
            }
        }

        return $values;
    }

    /**
     * A border width computes to zero on a side whose style is none or hidden, the initial style unless the element has a
     * default one (the native border of a form control).
     *
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function borderWidths(array $values, string $defaultStyle = 'none'): array
    {
        if (!isset($values['border-width']) && !isset($values['border-top-width']) && !isset($values['border-right-width']) && !isset($values['border-bottom-width']) && !isset($values['border-left-width'])) {
            return $values;
        }
        $styles = ValueTokenizer::split($values['border-style'] ?? $defaultStyle);
        $styles = [$styles[0] ?? $defaultStyle, $styles[1] ?? $styles[0] ?? $defaultStyle, $styles[2] ?? $styles[0] ?? $defaultStyle, $styles[3] ?? $styles[1] ?? $styles[0] ?? $defaultStyle];
        foreach (['top', 'right', 'bottom', 'left'] as $index => $edge) {
            if (!isset($values['border-'.$edge.'-width']) && !isset($values['border-width'])) {
                continue;
            }
            $style = $values['border-'.$edge.'-style'] ?? $styles[$index];
            if (\in_array(strtolower(trim($style)), ['none', 'hidden'], true)) {
                $values['border-'.$edge.'-width'] = '0';
            }
        }

        return $values;
    }

    public static function textJustify(array $values): array
    {
        // A legacy alias, computed like browsers do
        if (isset($values['text-justify']) && 'distribute' === strtolower(trim($values['text-justify']))) {
            $values['text-justify'] = 'inter-character';
        }

        return $values;
    }

    public static function display(array $values, ?\Dom\Element $element = null): array
    {
        $display = strtolower(trim($values['display'] ?? ''));
        if ($display !== ($values['display'] ?? '')) {
            $values['display'] = $display;
        }
        if ('contents' === $display && null !== $element && Namespaces::HTML === $element->namespaceURI && \in_array($element->localName, ['br', 'wbr', 'meter', 'progress', 'canvas', 'embed', 'object', 'audio', 'iframe', 'img', 'video', 'input', 'textarea', 'select'], true)) {
            $values['display'] = 'none';
        }

        return $values;
    }

    public static function opacity(array $values, bool $clamp = false): array
    {
        if (!isset($values['opacity'])) {
            return $values;
        }
        $number = DeclarationExpander::opacity($values['opacity']);
        if (null === $number) {
            unset($values['opacity']);
        } elseif ($clamp && (is_nan($number) || $number < 0 || $number > 1)) {
            $values['opacity'] = is_nan($number) || $number < 0 ? '0' : '1';
        } elseif (is_finite($number) && !is_numeric($values['opacity'])) {
            $values['opacity'] = \sprintf('%.17H', $number);
        }

        return $values;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    public static function flexFactors(array $values): array
    {
        foreach (['flex-grow', 'flex-shrink'] as $property) {
            if (isset($values[$property]) && is_numeric($values[$property]) && (float) $values[$property] > 3.4028234663852886E38) {
                $values[$property] = '3.4028234663852886e38';
            }
        }

        return $values;
    }
}
