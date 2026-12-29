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

use Symfony\Component\HtmlRenderer\Animation\Animation;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;

/**
 * @internal
 */
final class AnimationValues
{
    public function __construct(
        private readonly TypographyResolver $typography,
        private readonly ColorResolver $colors,
        private readonly FontStyle $defaultFont,
    ) {
    }

    public function keyframeValues(array $keyframes, array $values, string $scheme, array $registered, array $inherited): array
    {
        // Without keyframes no animation has any: most pages have none, and then do not load the animations
        if (!$keyframes) {
            return $keyframes;
        }
        foreach (Animation::listFromDeclarations($values) as $animation) {
            if (!isset($keyframes[$animation->name])) {
                continue;
            }
            foreach ($keyframes[$animation->name] as $index => [$offset, $declarations]) {
                $frame = [];
                foreach ($declarations as $property => $value) {
                    try {
                        $frame[$property] = CustomProperties::substitute($value, $values);
                        if (!str_starts_with($property, '--') && null !== $base = $keyframes[$animation->name][$index][2] ?? null) {
                            $frame[$property] = UrlValue::resolve($frame[$property], $base);
                        }
                        if (isset($registered[$property])) {
                            $syntax = $registered[$property][2];
                            if (!PropertySyntax::matches($syntax, $frame[$property], fn (string $color): bool => \is_array($this->colors->parse($color, $scheme)))) {
                                unset($frame[$property]);
                                continue;
                            }
                            if ('<color>' === trim($syntax)) {
                                $frame[$property] = $this->colors->resolve(['color' => $frame[$property]], $values, $scheme)['color'];
                            }
                        }
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                }
                $frame = $this->typography->fontSizeValues(ComputedValues::opacity(ComputedValues::flexFactors($frame)), (float) ($inherited['font-size'] ?? $this->defaultFont->size), TypographyResolver::isMonospace($frame['font-family'] ?? $values['font-family'] ?? $this->defaultFont->family));
                if (isset($frame['font-weight'])) {
                    $frame['font-weight'] = TypographyResolver::computedFontWeight($frame['font-weight'], (float) ($inherited['font-weight'] ?? $this->defaultFont->weight));
                }
                $resolved = $this->colors->resolve(array_replace(['color' => $values['color']], $frame), $values, $scheme);
                $keyframes[$animation->name][$index] = [$offset, array_intersect_key($resolved, $declarations)];
            }
        }

        return $keyframes;
    }

    public function animatedProperties(array $applied, array $parent, array $cascaded, array $declarations, array $inheritedProperties, array $resolved, bool $fontDependentLineHeight): array
    {
        $animated = array_fill_keys($applied, true);
        foreach ($parent as $property => $_) {
            $value = strtolower(trim($cascaded[$property] ?? ''));
            if (isset($inheritedProperties[$property]) || 'color' === $property && 'currentcolor' === $value) {
                $animated[$property] = true;
            }
            if ('font-size' === $property && preg_match('/(?:[\d.](?:em|%)\b|%)/i', $cascaded['font-size'] ?? '') && ($declarations['font-size']['valid'] ?? false)) {
                $animated['font-size'] = true;
            }
            if ('font-weight' === $property && \in_array(strtolower($cascaded['font-weight'] ?? ''), ['bolder', 'lighter'], true)) {
                $animated['font-weight'] = true;
            }
        }
        foreach (CustomProperties::dependents($cascaded, $resolved, $animated) as $property => $_) {
            if (isset($animated[$property]) || ($declarations[$property]['valid'] ?? false)) {
                $animated[$property] = true;
            }
        }
        foreach ($cascaded as $property => $value) {
            if (isset($animated['color']) && ($declarations[$property]['valid'] ?? false) && preg_match('/\\bcurrentcolor\\b/i', $resolved[$property] ?? $value)) {
                $animated[$property] = true;
            }
        }
        if ($fontDependentLineHeight && isset($animated['font-size'])) {
            $animated['line-height'] = true;
        }

        return $animated;
    }

    /** @return list<string> */
    public static function importantProperties(array $winners): array
    {
        $important = [];
        foreach ($winners as $property => [, $rank]) {
            if ($rank[0]) {
                $important[] = $property;
            }
        }

        return $important;
    }
}
