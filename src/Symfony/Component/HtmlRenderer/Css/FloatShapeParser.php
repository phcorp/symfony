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
final class FloatShapeParser
{
    public static function parse(string $value, ?\Closure $isLength = null): ?array
    {
        if (\strlen($value) > 65536) {
            return null;
        }
        $shape = null;
        $box = null;
        foreach (ValueTokenizer::split(strtolower(trim($value))) as $token) {
            if (\in_array($token, ['margin-box', 'border-box', 'padding-box', 'content-box'], true) && null === $box) {
                $box = $token;
            } elseif (null === $shape && preg_match('/^(circle|ellipse|inset|polygon)\((.*)\)$/sD', $token, $match)) {
                $shape = [$match[1], trim($match[2])];
            } else {
                return null;
            }
        }
        if (null === $shape) {
            return null === $box ? null : self::validated(['kind' => 'box', 'box' => $box, 'values' => [], 'radii' => [], 'at' => []], $isLength);
        }
        [$kind, $arguments] = $shape;
        $result = ['kind' => $kind, 'box' => $box ?? 'margin-box', 'values' => [], 'radii' => [], 'at' => []];
        if ('circle' === $kind || 'ellipse' === $kind) {
            $parts = ValueTokenizer::split($arguments);
            $at = array_search('at', $parts, true);
            $result['values'] = false === $at ? $parts : \array_slice($parts, 0, $at);
            $result['at'] = false === $at ? [] : \array_slice($parts, $at + 1);
            if (\count($result['values']) > ('circle' === $kind ? 1 : 2) || 'ellipse' === $kind && 1 === \count($result['values']) || false !== $at && !$result['at']) {
                return null;
            }

            return self::validated($result, $isLength);
        }
        if ('inset' === $kind) {
            $parts = ValueTokenizer::split($arguments);
            $round = array_search('round', $parts, true);
            $sides = false === $round ? $parts : \array_slice($parts, 0, $round);
            if (!$sides || \count($sides) > 4) {
                return null;
            }
            $result['values'] = self::sides($sides);
            if (false !== $round) {
                $axes = Selector::splitTopLevel(implode(' ', \array_slice($parts, $round + 1)), '/');
                if (!$axes || \count($axes) > 2) {
                    return null;
                }
                $corners = [];
                foreach ($axes as $axis) {
                    $values = ValueTokenizer::split($axis);
                    if (!$values || \count($values) > 4) {
                        return null;
                    }
                    $corners[] = self::sides($values);
                }
                $corners[1] ??= $corners[0];
                for ($i = 0; $i < 4; ++$i) {
                    array_push($result['radii'], $corners[0][$i], $corners[1][$i]);
                }
            }

            return self::validated($result, $isLength);
        }
        $points = Selector::splitTopLevel($arguments);
        if (\in_array(trim($points[0] ?? ''), ['nonzero', 'evenodd'], true)) {
            array_shift($points);
        }
        foreach ($points as $point) {
            $xy = ValueTokenizer::split(trim($point));
            if (2 !== \count($xy)) {
                return null;
            }
            array_push($result['values'], ...$xy);
        }

        return \count($result['values']) >= 6 ? self::validated($result, $isLength) : null;
    }

    private static function validated(array $shape, ?\Closure $isLength): ?array
    {
        if (null === $isLength) {
            return $shape;
        }
        $radius = \in_array($shape['kind'], ['circle', 'ellipse'], true);
        foreach ($shape['values'] as $value) {
            if ($radius && \in_array($value, ['closest-side', 'farthest-side'], true)) {
                continue;
            }
            if (!$isLength($value, !$radius)) {
                return null;
            }
        }
        foreach ($shape['radii'] as $value) {
            if (!$isLength($value, false)) {
                return null;
            }
        }
        if ($shape['at'] && null === GradientParser::position($shape['at'], static fn (string $value, bool $vertical): ?float => $isLength($value, true) ? 0.0 : null)) {
            return null;
        }

        return $shape;
    }

    private static function sides(array $values): array
    {
        return [$values[0], $values[1] ?? $values[0], $values[2] ?? $values[0], $values[3] ?? $values[1] ?? $values[0]];
    }
}
