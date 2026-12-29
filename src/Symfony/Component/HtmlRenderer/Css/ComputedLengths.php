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

use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;

/**
 * @internal
 */
final class ComputedLengths
{
    public function __construct(
        private readonly TypographyResolver $typography,
        private readonly ColorResolver $colors,
        private readonly bool $allowUnitlessLengths,
        private readonly ?LayoutMetricsInterface $layoutMetrics,
    ) {
    }

    public function prepareDropShadow(array &$values): bool
    {
        if (!isset($values['filter']) || false === stripos($values['filter'], 'drop-shadow(')) {
            return false;
        }
        if (\strlen($values['filter']) > 65536 || \count(ValueTokenizer::split($values['filter'])) > 128) {
            unset($values['filter']);

            return false;
        }

        return true;
    }

    public function clipValues(array $values, array $fontStyle, array $root, float $width, float $height): array
    {
        if (!isset($values['clip']) || 'auto' === strtolower(trim($values['clip']))) {
            return $values;
        }
        $font = $this->typography->queryFont($fontStyle);
        $rootFont = $this->typography->queryFont($root);
        $lengths = [];
        $sides = RectClipParser::parse($values['clip'], function (string $value) use (&$lengths, $width, $height, $font, $rootFont): bool {
            $length = Length::evaluate($value, fn (string $primitive): ?float => $this->typography->mediaLength($primitive, $width, $height, $font, $rootFont, null, null, true), null, 'length');
            if (null !== $length && is_nan($length)) {
                $length = 0.0;
            }
            if (null === $length || !is_finite($length)) {
                return false;
            }
            $lengths[$value] = $length;

            return true;
        });
        if (null === $sides) {
            unset($values['clip']);
        } elseif ($sides) {
            $values['clip'] = 'rect('.implode(', ', \array_map(static fn (string $value): string => 'auto' === $value ? 'auto' : \sprintf('%.17H', $lengths[$value]).'px', $sides)).')';
        }

        return $values;
    }

    public function shadowValues(array $values, array $fontStyle, array $root, string $scheme, float $width, float $height): array
    {
        if ($this->prepareDropShadow($values)) {
            $values = $this->filterValues($values, $fontStyle, $root, $scheme, $width, $height);
        }
        foreach (['box-shadow' => false, 'text-shadow' => true] as $property => $text) {
            if (!isset($values[$property])) {
                continue;
            }
            $font = $this->typography->queryFont($fontStyle);
            $rootFont = $this->typography->queryFont($root);
            $length = fn (string $value): ?float => $this->typography->mediaLength($value, $width, $height, $font, $rootFont, null, null, true);
            $layers = ShadowParser::parse(
                $values[$property],
                fn (string $value, bool $positive): bool => (
                    $this->allowUnitlessLengths || !is_numeric($value) || 0.0 === (float) $value)
                    && null !== ($n = $length($value))
                    && (!$positive || Length::isMath($value) || $n >= 0),
                fn (string $value): bool => \is_array($this->colors->parse(
                    CurrentColor::replace($value, $fontStyle['color'] ?? 'black'),
                    $scheme,
                )),
                $text,
            );
            if (null === $layers) {
                unset($values[$property]);
                continue;
            }
            $computed = [];
            foreach ($layers as $layer) {
                $computedLength = function (string $value, bool $blur = false, bool $vertical = false) use ($length): string {
                    $resolved = $length($value);
                    if ($this->allowUnitlessLengths && is_numeric($value)) {
                        $resolved = $this->layoutMetrics?->resolveUnit((float) $value, '', $vertical, $resolved) ?? $resolved;
                    }

                    $resolved = $blur ? max(0.0, $resolved) : $resolved;

                    return \sprintf('%.17H', 0.0 === $resolved ? 0.0 : $resolved).'px';
                };
                $parts = [$computedLength($layer['x']), $computedLength($layer['y'], false, true), $computedLength($layer['blur'], true)];
                if (!$text) {
                    $parts[] = $computedLength($layer['spread']);
                }
                if (null !== $layer['color']) {
                    $origin = ColorValue::atOrigin($layer['color'], $scheme, fn (string $value): array|false|null => $this->colors->parse($value, $scheme));
                    if (false === $origin) {
                        unset($values[$property]);
                        continue 2;
                    }
                    $parts[] = $origin;
                }
                if ($layer['inset']) {
                    $parts[] = 'inset';
                }
                $computed[] = implode(' ', $parts);
            }
            $values[$property] = $computed ? implode(', ', $computed) : 'none';
        }

        return $values;
    }

    public function inheritedLength(?\Dom\Element $owner, string $property, string $value, array $origin, float $width, float $height, ?\SplObjectStorage &$inheritedLengths): string
    {
        if (null === $owner || !preg_match('/^(?:(?:scroll-)?(?:margin|padding)-(?:top|right|bottom|left)|width|text-indent)$/D', $property) || \strlen($value) > 65536) {
            return $value;
        }
        $pattern = '/(?<![\\w.%-])([+\\-]?(?:\\d+\\.?\\d*|\\.\\d+)(?:e[+\\-]?\\d+)?)(em|ch|ex|cap|ic|lh)(?![\\w-])/i';
        $at = ValueTokenizer::findOutsideStrings($value, $pattern);
        if (null === $at) {
            return $value;
        }
        $vertical = str_ends_with($property, '-top') || str_ends_with($property, '-bottom') || 'text-indent' === $property && str_starts_with($origin['writing-mode'] ?? '', 'vertical');
        $font = $this->typography->queryFont($origin);
        $facts = [];
        $bytes = \strlen($value);
        $offset = $tokens = 0;
        $basis = null;
        while (null !== $at) {
            if (++$tokens > 2048 || !preg_match($pattern, $value, $match, 0, $at)) {
                return $value;
            }
            $number = (float) $match[1];
            $unit = strtolower($match[2]);
            $amount = $this->typography->mediaLength($match[0], $width, $height, $font, $font, $vertical, null, false, false);
            if (null === $amount || !is_finite($amount)) {
                return $value;
            }
            $zero = null;
            if (null === $this->layoutMetrics) {
                $replacement = \sprintf('%.17H', 0.0 === $amount ? 0.0 : $amount).'px';
            } elseif (0.0 === $amount && 0.0 === ($zero = $this->layoutMetrics->resolveUnit(0.0, 'px', $vertical, 0.0))) {
                $replacement = '0px';
            } else {
                $basis ??= $this->layoutMetrics->resolveUnit(1.0, 'px', $vertical, 1.0);
                if (!is_finite($basis) || $basis <= 0.0 || !is_finite($factor = $amount / $basis) || $factor * $basis !== $amount) {
                    return $value;
                }
                $replacement = 'calc('.\sprintf('%.17H', 0.0 === $factor ? 0.0 : $factor).' * 1px)';
            }
            $length = \strlen($match[0]);
            $bytes += \strlen($replacement) - $length;
            $facts[] = [$at, $length, $replacement, pack('d', $amount), null !== $basis ? pack('d', $basis) : null, null !== $zero ? pack('d', $zero) : null];
            $offset = $at + $length;
            $at = ValueTokenizer::findOutsideStrings($value, $pattern, $offset, $offset);
        }
        if ($bytes > 65536) {
            return $value;
        }
        $records = null !== $inheritedLengths ? ($inheritedLengths[$owner] ?? []) : [];
        $record = $records[$property] ?? null;
        if (null !== $record && $record[0] === $value && $record[1] === $facts) {
            return $record[2];
        }
        $parts = [];
        $offset = 0;
        foreach ($facts as [$at, $length, $replacement]) {
            $parts[] = substr($value, $offset, $at - $offset);
            $parts[] = $replacement;
            $offset = $at + $length;
        }
        $parts[] = substr($value, $offset);
        $resolved = implode('', $parts);
        if (null === DeclarationExpander::resolvedValue($property, $property, $resolved, null, $this->allowUnitlessLengths)) {
            return $value;
        }
        $inheritedLengths ??= new \SplObjectStorage();
        $records[$property] = [$value, $facts, $resolved];
        $inheritedLengths[$owner] = $records;

        return $resolved;
    }

    private function filterValues(array $values, array $fontStyle, array $root, string $scheme, float $width, float $height): array
    {
        if (\strlen($values['filter']) > 65536 || \count($parts = ValueTokenizer::split($values['filter'])) > 128) {
            unset($values['filter']);

            return $values;
        }
        foreach ($parts as &$part) {
            if (!preg_match('/^drop-shadow\(\s*(.*?)\s*\)$/is', $part, $match)) {
                continue;
            }
            $computed = $this->shadowValues(['text-shadow' => $match[1]], $fontStyle, $root, $scheme, $width, $height);
            if (!isset($computed['text-shadow']) || 'none' === $computed['text-shadow'] || 1 !== \count(Selector::splitTopLevel($computed['text-shadow']))) {
                unset($values['filter']);

                return $values;
            }
            $part = 'drop-shadow('.$computed['text-shadow'].')';
        }
        unset($part);
        $values['filter'] = implode(' ', $parts);

        return $values;
    }
}
