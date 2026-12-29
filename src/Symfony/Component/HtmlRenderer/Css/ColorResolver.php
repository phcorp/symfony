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

/**
 * @internal
 */
final class ColorResolver
{
    private array $resolvedColors = [];
    private array $initialColors = [];

    public function __construct(
        private readonly array $colorAliases,
        private readonly ?\Closure $colorLookup,
        private readonly string $defaultScheme,
    ) {
    }

    public function isColor(string $value): bool
    {
        return \is_array($this->parse($value));
    }

    public function reset(): void
    {
        $this->resolvedColors = [];
        $this->initialColors = [];
    }

    public function resolve(array $values, array $inherited, string $scheme): array
    {
        $initial = $this->initialColors[$scheme] ??= ColorValue::stringify($this->parse('CanvasText', $scheme));
        $values['color'] ??= $initial;
        foreach ($values as $property => $value) {
            if (str_starts_with($property, '--') || 'color' !== $property && !str_ends_with($property, '-color')) {
                continue;
            }
            if ('border-color' === $property && \count($parts = ValueTokenizer::split($value)) > 1) {
                $parts = \array_map(fn (string $part): string => $this->resolve(['color' => $values['color'], 'border-top-color' => $part], $inherited, $scheme)['border-top-color'], $parts);
                $values[$property] = implode(' ', $parts);
                continue;
            }
            if ('scrollbar-color' === $property) {
                if ('auto' === strtolower(trim($value))) {
                    $values[$property] = 'auto';
                    continue;
                }
                $colors = [];
                foreach (ValueTokenizer::split($value) as $part) {
                    if ('currentcolor' === strtolower(trim($part))) {
                        $colors[] = 'currentcolor';
                    } elseif (\is_array($color = $this->parse(CurrentColor::replace($part, $values['color']) ?? $part, $scheme))) {
                        $colors[] = ColorValue::stringify($color);
                    } else {
                        $colors = [];
                        break;
                    }
                }
                $values[$property] = 2 === \count($colors) ? implode(' ', $colors) : ($inherited[$property] ?? 'auto');
                continue;
            }
            $normalized = strtolower(trim($value));
            if ('currentcolor' === $normalized) {
                $values[$property] = 'color' === $property ? ($inherited['color'] ?? $initial) : $values['color'];
                // currentColor interpolates as a legacy color
                if ('color' !== $property && str_starts_with($values[$property], 'color(') && \is_array($color = $this->parse($values[$property], $scheme))) {
                    $values[$property] = ColorValue::stringify($color);
                }
                continue;
            }
            $value = CurrentColor::replace($value, 'color' === $property ? ($inherited['color'] ?? $initial) : $values['color']) ?? $value;
            $color = $this->parse($value, $scheme);
            if (false === $color) {
                if ('color' === $property) {
                    $values[$property] = $inherited['color'] ?? $initial;
                } elseif (str_starts_with($property, 'border-')) {
                    $values[$property] = $values['color'];
                } else {
                    unset($values[$property]);
                }
            } elseif (\is_array($color) && (null !== $this->colorLookup && self::ordinaryColorName($normalized) && $color != ColorValue::parse($normalized, $scheme) || isset($this->colorAliases[$normalized]) && !self::ordinaryColorName($normalized) || str_contains($value, '(') || isset(ColorValue::SYSTEM_COLORS[$normalized]) || preg_match('/^#(?:[a-f\d]{4}|[a-f\d]{8})$/i', $value))) {
                $values[$property] = ColorValue::stringify($color, ColorValue::isLegacy($value, $scheme));
            }
        }

        return $values;
    }

    public function parse(string $value, ?string $scheme = null): array|false|null
    {
        $scheme ??= $this->defaultScheme;
        // Aliases and lookup context stay fixed during this resolution pass; no results survive the next pass.
        $cacheable = \strlen($value) <= 256;
        $key = $cacheable ? $scheme.'\0'.$value : '';
        if ($cacheable && \array_key_exists($key, $this->resolvedColors)) {
            return $this->resolvedColors[$key];
        }
        $value = CurrentColor::replace($value, 'white') ?? $value;

        $resolved = ColorValue::parse($value, $scheme, function (string $alias) use ($scheme): array|false|null {
            if (null !== $this->colorLookup && \is_array($resolved = ($this->colorLookup)($alias, $scheme))) {
                return $resolved;
            }
            if (!isset($this->colorAliases[$alias]) || !isset(ColorValue::SYSTEM_COLORS[$alias]) && \is_array(ColorValue::parse($alias, $scheme))) {
                return null;
            }

            return ColorValue::parse($this->colorAliases[$alias], $scheme, null !== $this->colorLookup ? fn (string $name): array|false|null => ($this->colorLookup)($name, $scheme) : null);
        });
        if ($cacheable && \count($this->resolvedColors) < 1024) {
            $this->resolvedColors[$key] = $resolved;
        }

        return $resolved;
    }

    private static function ordinaryColorName(string $value): bool
    {
        $value = strtolower(trim($value));

        return (bool) preg_match('/^[a-z]+$/D', $value) && !isset(ColorValue::SYSTEM_COLORS[$value]) && \is_array(ColorValue::parse($value));
    }
}
