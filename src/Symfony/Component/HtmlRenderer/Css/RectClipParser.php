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
final class RectClipParser
{
    /**
     * @param \Closure(string): bool $isLength
     *
     * @return list<string>|null Empty for auto; otherwise top, right, bottom and left
     */
    public static function parse(string $value, \Closure $isLength): ?array
    {
        if (\strlen($value) > 65536) {
            return null;
        }
        $value = trim($value);
        if ('auto' === strtolower($value)) {
            return [];
        }
        if (!preg_match('/^rect\((.*)\)$/isD', $value, $matches)) {
            return null;
        }
        $sides = Selector::splitTopLevel($matches[1]);
        if (1 === \count($sides)) {
            $sides = ValueTokenizer::split($matches[1]);
        }
        if (4 !== \count($sides)) {
            return null;
        }
        foreach ($sides as &$side) {
            $side = trim($side);
            if ('auto' === strtolower($side)) {
                $side = 'auto';
            } elseif (str_contains($side, '%') || is_numeric($side) && 0.0 !== (float) $side || !$isLength($side)) {
                return null;
            }
        }
        unset($side);

        return $sides;
    }

    /**
     * @param \Closure(string, bool): bool $isLength
     *
     * @return array{}|array{string, list<string>, string}|null Empty for unsupported shapes; null for malformed inset/rect
     */
    public static function parsePath(string $value, \Closure $isLength): ?array
    {
        if (\strlen($value) > 65536) {
            return null;
        }
        $tokens = ValueTokenizer::split(trim($value));
        $shape = null;
        $box = 'border-box';
        foreach ($tokens as $token) {
            if (preg_match('/^(inset|rect)\(/i', $token)) {
                if (null !== $shape || \strlen($token) > 65536) {
                    return null;
                }
                $shape = $token;
            } elseif (\in_array(strtolower($token), ['border-box', 'padding-box', 'content-box', 'margin-box', 'fill-box', 'stroke-box', 'view-box'], true) && 1 === \count($tokens)) {
                return [];
            }
        }
        if (null === $shape) {
            return array_any($tokens, static fn (string $token): bool => \in_array(strtolower($token), ['inset', 'rect'], true)) ? null : [];
        }
        if (\count($tokens) > 2) {
            return null;
        }
        foreach ($tokens as $token) {
            if ($token === $shape) {
                continue;
            }
            $box = strtolower($token);
            if (!\in_array($box, ['border-box', 'padding-box', 'content-box', 'margin-box', 'fill-box', 'stroke-box', 'view-box'], true)) {
                return null;
            }
        }
        if (!preg_match('/^(inset|rect)\((.*)\)$/isD', $shape, $match)) {
            return null;
        }
        $kind = strtolower($match[1]);
        $parts = ValueTokenizer::split($match[2]);
        $round = null;
        foreach ($parts as $index => $part) {
            if ('round' === strtolower($part)) {
                if (null !== $round) {
                    return null;
                }
                $round = $index;
            }
        }
        if (null !== $round) {
            $radiusText = trim(implode(' ', \array_slice($parts, $round + 1)));
            if ('' === $radiusText || str_starts_with($radiusText, '/') || str_ends_with($radiusText, '/') || preg_match('~/\s*/~', $radiusText)) {
                return null;
            }
            $radii = Selector::splitTopLevel($radiusText, '/');
            if (\count($radii) > 2) {
                return null;
            }
            foreach ($radii as $radius) {
                $values = ValueTokenizer::split($radius);
                if (!$values || \count($values) > 4) {
                    return null;
                }
                foreach ($values as $radiusValue) {
                    if (!$isLength($radiusValue, false)) {
                        return null;
                    }
                }
            }
            $parts = \array_slice($parts, 0, $round);
        }
        if (!$parts || \count($parts) > 4 || 'rect' === $kind && 4 !== \count($parts)) {
            return null;
        }
        foreach ($parts as &$part) {
            if ('rect' === $kind && 'auto' === strtolower($part)) {
                $part = 'auto';
            } elseif ('auto' === strtolower($part) || !$isLength($part, true)) {
                return null;
            }
        }
        unset($part);
        if ('inset' === $kind) {
            $parts = [$parts[0], $parts[1] ?? $parts[0], $parts[2] ?? $parts[0], $parts[3] ?? $parts[1] ?? $parts[0]];
        }

        return [$kind, $parts, $box];
    }
}
