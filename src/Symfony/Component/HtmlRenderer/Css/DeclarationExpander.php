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

use Symfony\Component\HtmlRenderer\Animation\SizeInterpolation;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;
use Symfony\Component\HtmlRenderer\Paint\BlendMode;
use Symfony\Component\HtmlRenderer\Paint\Transform;
use Symfony\Component\HtmlRenderer\Text\InitialLetter;
use Symfony\Component\HtmlRenderer\Text\TextTransform;

/** @internal */
final class DeclarationExpander
{
    public const SIDE_SHORTHANDS = [
        'margin-top' => ['margin', 0],
        'margin-right' => ['margin', 1],
        'margin-bottom' => ['margin', 2],
        'margin-left' => ['margin', 3],
        'padding-top' => ['padding', 0],
        'padding-right' => ['padding', 1],
        'padding-bottom' => ['padding', 2],
        'padding-left' => ['padding', 3],
        'top' => ['inset', 0],
        'right' => ['inset', 1],
        'bottom' => ['inset', 2],
        'left' => ['inset', 3],
        'border-top-width' => ['border-width', 0],
        'border-right-width' => ['border-width', 1],
        'border-bottom-width' => ['border-width', 2],
        'border-left-width' => ['border-width', 3],
        'border-top-style' => ['border-style', 0],
        'border-right-style' => ['border-style', 1],
        'border-bottom-style' => ['border-style', 2],
        'border-left-style' => ['border-style', 3],
        'border-top-color' => ['border-color', 0],
        'border-right-color' => ['border-color', 1],
        'border-bottom-color' => ['border-color', 2],
        'border-left-color' => ['border-color', 3],
        'border-top-left-radius' => ['border-radius', 0],
        'border-top-right-radius' => ['border-radius', 1],
        'border-bottom-right-radius' => ['border-radius', 2],
        'border-bottom-left-radius' => ['border-radius', 3],
    ];

    private const PENDING_FUNCTION = '/(?:var|env|if|attr|sibling-index|sibling-count|--[\w-]+)\(/i';
    /** Legacy names that browsers parse as the standard property (word-wrap is the legacy name of overflow-wrap) */
    private const LEGACY_ALIASES = ['-webkit-box-decoration-break' => 'box-decoration-break', '-webkit-appearance' => 'appearance', 'word-wrap' => 'overflow-wrap'];
    private const OVERFLOW_VALUES = ['visible', 'hidden', 'clip', 'scroll', 'auto'];
    /** Shorthands whose readers parse the shorthand value: they reset their longhands, so that an earlier longhand gives way */
    private const RESET_LONGHANDS = [
        'transition' => ['transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay', 'transition-behavior'],
        'animation' => ['animation-name', 'animation-duration', 'animation-timing-function', 'animation-delay', 'animation-iteration-count', 'animation-direction', 'animation-fill-mode', 'animation-play-state', 'animation-timeline', 'animation-range', 'animation-range-start', 'animation-range-end'],
        'container' => ['container-name', 'container-type'],
    ];

    public static function expand(Declaration $declaration, ?\Closure $colorValidator = null, bool $allowUnitlessLengths = false, bool $allowUnitlessNumbers = false): array
    {
        $property = self::LEGACY_ALIASES[$declaration->property] ?? $declaration->property;
        $value = trim($declaration->value);
        if (str_starts_with($property, '--')) {
            return [$declaration];
        }
        $pending = 1 === preg_match(self::PENDING_FUNCTION, $value);
        if ($pending) {
            $pending = null !== ValueTokenizer::findOutsideStrings($value, self::PENDING_FUNCTION);
        }
        $wide = \in_array(strtolower($value), ['inherit', 'initial', 'unset', 'revert', 'revert-layer'], true);
        if ('box-decoration-break' === $property && !$pending) {
            $value = strtolower($value);
            if (!$wide && !\in_array($value, ['slice', 'clone'], true)) {
                return [];
            }
        }
        if ('writing-mode' === $property && !$pending) {
            $value = strtolower($value);
            if (!$wide) {
                $value = match ($value) {
                    'lr', 'lr-tb', 'rl', 'rl-tb' => 'horizontal-tb',
                    'tb', 'tb-rl' => 'vertical-rl',
                    default => $value,
                };
                if (!\in_array($value, ['horizontal-tb', 'vertical-rl', 'vertical-lr', 'sideways-rl', 'sideways-lr'], true)) {
                    return [];
                }
            }
        }
        if (!$pending) {
            $value = self::unprefixedSize($property, $value);
        }
        if (str_starts_with($property, 'overscroll-behavior') && !$pending) {
            $value = strtolower($value);
        }
        if (
            \in_array($property, ['box-shadow', 'text-shadow'], true)
            && !$pending
            && !$wide
            && null === ShadowParser::parse(
                $value,
                static fn (string $part, bool $positive): bool => (
                    $allowUnitlessLengths || !is_numeric($part) || 0.0 === (float) $part)
                    && 'auto' !== strtolower($part)
                    && !str_contains($part, '%')
                    && self::isLength($part, !$positive),
                static fn (string $part): bool => null !== $colorValidator
                    ? $colorValidator($part)
                    : \is_array(ColorValue::parse(CurrentColor::replace($part, 'black'))),
                'text-shadow' === $property,
            )
        ) {
            return [];
        }
        if ('filter' === $property && !$pending && !$wide && false !== stripos($value, 'drop-shadow') && !self::validDropShadows($value, $colorValidator, $allowUnitlessLengths)) {
            return [];
        }
        $values = self::longhands($property, $value, $pending || $wide, $colorValidator, $allowUnitlessLengths, $allowUnitlessNumbers);
        if (null === $values) {
            return [];
        }

        if (!$allowUnitlessLengths && !$pending && !$wide) {
            foreach ($values as $name => $component) {
                if (!self::validLengthSyntax($name, $component, $allowUnitlessNumbers)) {
                    return [];
                }
            }
        }

        return \array_map(static fn (string $name, string $component) => new Declaration($name, $component, $declaration->important), array_keys($values), array_values($values));
    }

    /**
     * @return array<string, string>|null The declared property with the longhands it sets, or null when its value is invalid
     */
    private static function longhands(string $property, string $value, bool $verbatim, ?\Closure $colorValidator, bool $allowUnitlessLengths, bool $allowUnitlessNumbers): ?array
    {
        $values = [$property => $value];
        // Most properties are no side shorthand: finding that in C spares a callback per side
        $sideProperties = \in_array($property, array_column(self::SIDE_SHORTHANDS, 0), true) ? array_filter(self::SIDE_SHORTHANDS, static fn (array $source) => $source[0] === $property) : [];
        if ($sideProperties) {
            return self::sideShorthand($values, $sideProperties, $property, $value, $verbatim, $colorValidator);
        } elseif (preg_match('/^(margin|padding|inset|scroll-margin|scroll-padding)-(inline|block)$/', $property)) {
            return self::logicalSideShorthand($values, $property, $value, $verbatim);
        } elseif (preg_match('/^border(?:-(top|right|bottom|left|(?:inline|block)(?:-start|-end)?))?$/', $property, $m)) {
            return self::borderShorthand($values, $m[1] ?? null, $value, $verbatim, $colorValidator);
        } elseif ('outline' === $property) {
            return self::outlineShorthand($values, $value, $verbatim, $colorValidator);
        } elseif (isset(self::RESET_LONGHANDS[$property])) {
            $keyword = strtolower($value);
            foreach (self::RESET_LONGHANDS[$property] as $longhand) {
                $values[$longhand] = $verbatim && \in_array($keyword, ['inherit', 'initial', 'unset', 'revert', 'revert-layer'], true) ? $keyword : 'initial';
            }
        } elseif ('column-rule' === $property) {
            $rule = $verbatim ? ['width' => $value, 'style' => $value, 'color' => $value] : self::border($value, $colorValidator);
            if (null === $rule) {
                return null;
            }
            foreach ($rule as $part => $component) {
                $values['column-rule-'.$part] = $component;
            }
        } elseif ('columns' === $property) {
            $columns = $verbatim ? ['column-width' => $value, 'column-count' => $value] : self::columns($value);
            if (null === $columns) {
                return null;
            }
            $values += $columns;
        } elseif ('caret' === $property) {
            return self::caretShorthand($values, $value, $verbatim, $colorValidator);
        } elseif ('marker' === $property) {
            foreach (['start', 'mid', 'end'] as $part) {
                $values['marker-'.$part] = $value;
            }
        } elseif ('white-space' === $property) {
            $components = $verbatim ? [$value, $value] : WhiteSpace::components($value);
            if (null === $components) {
                return null;
            }
            $values['white-space-collapse'] = $components[0];
            $values['text-wrap-mode'] = $components[1];
        } elseif ('text-wrap' === $property) {
            $parts = ValueTokenizer::split(strtolower($value));
            if (!$verbatim && (!$parts || array_diff($parts, ['wrap', 'nowrap', 'balance', 'pretty', 'stable']))) {
                return null;
            }
            $values['text-wrap-mode'] = $verbatim ? $value : (\in_array('nowrap', $parts, true) ? 'nowrap' : 'wrap');
        } elseif ('text-emphasis' === $property) {
            $values += TextEmphasis::parse($value);
        } elseif (\in_array($property, ['text-decoration', '-webkit-text-decoration'], true)) {
            return self::textDecorationShorthand($values, $value, $verbatim, $colorValidator);
        } elseif ('border-image' === $property) {
            $source = $verbatim ? $value : ImageSource::border($value);
            if (null === $source) {
                return null;
            }
            $values['border-image-source'] = $source;
        } elseif ('flex' === $property) {
            $flex = $verbatim ? [$value, $value, $value] : self::flex($value);
            if (null === $flex) {
                return null;
            }
            $values += array_combine(['flex-grow', 'flex-shrink', 'flex-basis'], $flex);
        } elseif (\in_array($property, ['gap', 'overflow', 'overscroll-behavior', 'place-items', 'place-self', 'place-content'], true)) {
            return self::axisPairShorthand($values, $property, $value, $verbatim);
        } elseif ('flex-flow' === $property) {
            return self::flexFlowShorthand($values, $value);
        } elseif ('grid' === $property) {
            $defaults = ['grid-template-rows' => 'none', 'grid-template-columns' => 'none', 'grid-template-areas' => 'none', 'grid-auto-flow' => 'row', 'grid-auto-rows' => 'auto', 'grid-auto-columns' => 'auto'];
            $grid = $verbatim ? array_fill_keys(array_keys($defaults), $value) : self::grid($value, $defaults, $colorValidator, $allowUnitlessLengths, $allowUnitlessNumbers);
            if (null === $grid) {
                return null;
            }
            $values += $grid;
        } elseif (\in_array($property, ['grid-column', 'grid-row', 'grid-area', 'grid-template'], true)) {
            return self::gridPlacementShorthand($values, $property, $value, $verbatim, $allowUnitlessLengths);
        } elseif ('font-variant' === $property) {
            return self::fontVariantShorthand($values, $value, $verbatim);
        } elseif (\in_array($property, ['font-variant-caps', 'font-variant-numeric', 'font-variant-position'], true) && !$verbatim) {
            $variant = match ($property) {
                'font-variant-caps' => FontVariant::caps($value),
                'font-variant-position' => FontVariant::position($value),
                default => FontVariant::numeric($value),
            };
            if (null === $variant) {
                return null;
            }
            $values[$property] = \is_array($variant) ? (implode(' ', $variant) ?: 'normal') : $variant;
        } elseif ('font' === $property) {
            return self::fontShorthand($values, $value, $verbatim);
        } elseif ('list-style' === $property) {
            return self::listStyleShorthand($values, $value, $verbatim);
        } elseif ('-webkit-mask-image' === $property) {
            $values['mask-image'] = $value;
        } elseif (\in_array($property, ['mask', '-webkit-mask'], true)) {
            $names = ['mask-image', 'mask-position', 'mask-size', 'mask-repeat', 'mask-origin', 'mask-clip', 'mask-mode', 'mask-composite'];
            $components = $verbatim ? array_fill_keys($names, $value) : BackgroundParser::maskComponents($value);
            if (null === $components) {
                return null;
            }
            $values += $components;
        } elseif ('background' === $property) {
            $components = BackgroundParser::components($value);
            $values += $verbatim ? array_fill_keys(['background-image', 'background-position', 'background-size', 'background-repeat', 'background-origin', 'background-clip', 'background-attachment'], $value) : $components;
            $color = $verbatim ? $value : BackgroundColor::fromShorthand($value, static fn (string $color) => self::isColor($color, $colorValidator));
            if (false !== $color) {
                $values['background-color'] = $color;
            }
        } elseif (!$verbatim && !self::validLonghand($property, $value, $colorValidator, $allowUnitlessLengths)) {
            return null;
        }

        return $values;
    }

    /** Margin, padding, inset, border width, style, color and radius shorthands, over their four physical sides. */
    private static function sideShorthand(array $values, array $sideProperties, string $property, string $value, bool $verbatim, ?\Closure $colorValidator): ?array
    {
        $parts = ValueTokenizer::split($value);
        if (!$verbatim && (\count($parts) < 1 || 'border-radius' !== $property && \count($parts) > 4 || !self::validSides($property, $parts, $colorValidator))) {
            return null;
        }
        foreach ($sideProperties as $side => $_) {
            $values[$side] = $verbatim ? $value : self::parentValue([$property => $value], $side);
        }

        return $values;
    }

    /** Logical margin, padding, inset and scroll spacing shorthands, over their start and end sides. */
    private static function logicalSideShorthand(array $values, string $property, string $value, bool $verbatim): ?array
    {
        $parts = ValueTokenizer::split($value);
        if (!$verbatim && (\count($parts) < 1 || \count($parts) > 2)) {
            return null;
        }
        $values[$property.'-start'] = $verbatim ? $value : $parts[0];
        $values[$property.'-end'] = $verbatim ? $value : ($parts[1] ?? $parts[0]);

        return $values;
    }

    /** The border shorthand and its per-side variants, over width, style and color. */
    private static function borderShorthand(array $values, ?string $edge, string $value, bool $verbatim, ?\Closure $colorValidator): ?array
    {
        $border = $verbatim ? ['width' => $value, 'style' => $value, 'color' => $value] : self::border($value, $colorValidator);
        if (null === $border) {
            return null;
        }
        foreach (null !== $edge ? (\in_array($edge, ['inline', 'block'], true) ? [$edge.'-start', $edge.'-end'] : [$edge]) : ['top', 'right', 'bottom', 'left'] as $side) {
            foreach ($border as $part => $component) {
                $values['border-'.$side.'-'.$part] = $component;
            }
        }
        if (null === $edge) {
            foreach ($border as $part => $component) {
                $values['border-'.$part] = $component;
            }
        }

        return $values;
    }

    private static function outlineShorthand(array $values, string $value, bool $verbatim, ?\Closure $colorValidator): ?array
    {
        $parts = ValueTokenizer::split($value);
        $auto = 'auto' === OutlineParser::components($value, static fn (string $part): bool => self::isLength($part, false, true))['style'];
        $outline = $verbatim ? ['width' => $value, 'style' => $value, 'color' => $value] : self::border(implode(' ', \array_map(static fn (string $part): string => 'auto' === strtolower($part) ? 'solid' : $part, $parts)), $colorValidator);
        if (null === $outline) {
            return null;
        }
        if ($auto && !$verbatim) {
            $outline['style'] = 'auto';
        }
        foreach ($outline as $part => $component) {
            $values['outline-'.$part] = $component;
        }

        return $values;
    }

    /** The caret shorthand, whose components may come in any order. */
    private static function caretShorthand(array $values, string $value, bool $verbatim, ?\Closure $colorValidator): ?array
    {
        $caret = array_fill_keys(['caret-color', 'caret-animation', 'caret-shape'], 'auto');
        $seen = [];
        $autos = 0;
        foreach (ValueTokenizer::split($value) as $part) {
            $lower = strtolower($part);
            if ($verbatim) {
                $caret = array_fill_keys(array_keys($caret), $value);
                break;
            }
            if ('auto' === $lower) {
                ++$autos;
                continue;
            }
            $name = \in_array($lower, ['bar', 'block', 'underscore'], true) ? 'caret-shape' : ('manual' === $lower ? 'caret-animation' : (self::isColor($part, $colorValidator) ? 'caret-color' : null));
            if (null === $name || isset($seen[$name])) {
                return null;
            }
            $seen[$name] = true;
            $caret[$name] = 'caret-color' === $name ? $part : $lower;
        }
        if (!$value || !$verbatim && $autos + \count($seen) > 3) {
            return null;
        }
        $values += $caret;

        return $values;
    }

    private static function textDecorationShorthand(array $values, string $value, bool $verbatim, ?\Closure $colorValidator): ?array
    {
        $decoration = $verbatim ? array_fill_keys(['line', 'style', 'color', 'thickness'], $value) : TextDecoration::parse($value, $colorValidator);
        if (null === $decoration) {
            return null;
        }
        $decoration += ['line' => 'none', 'style' => 'solid', 'color' => 'currentcolor', 'thickness' => 'auto'];
        foreach ($decoration as $part => $component) {
            $values['text-decoration-'.$part] = $component;
        }

        return $values;
    }

    /** Shorthands of two axes, where the second value defaults to the first. */
    private static function axisPairShorthand(array $values, string $property, string $value, bool $verbatim): ?array
    {
        $parts = ValueTokenizer::split($value);
        if ('overflow' === $property && !$verbatim) {
            $parts = \array_map('strtolower', $parts);
        }
        if (!$verbatim && (\count($parts) < 1 || \count($parts) > 2)) {
            return null;
        }
        $first = $verbatim ? $value : $parts[0];
        $second = $verbatim ? $value : ($parts[1] ?? $parts[0]);
        $names = match ($property) {
            'gap' => ['row-gap', 'column-gap'],
            'overflow' => ['overflow-x', 'overflow-y'],
            'overscroll-behavior' => ['overscroll-behavior-x', 'overscroll-behavior-y'],
            'place-items' => ['align-items', 'justify-items'],
            'place-self' => ['align-self', 'justify-self'],
            default => ['align-content', 'justify-content'],
        };
        if (!$verbatim && ('gap' === $property && array_any($parts, static fn (string $part) => 'normal' !== $part && !self::isLength($part, false)) || 'overflow' === $property && array_any($parts, static fn (string $part) => !\in_array($part, self::OVERFLOW_VALUES, true)))) {
            return null;
        }
        if ('overscroll-behavior' === $property && !$verbatim && array_any($parts, static fn (string $part): bool => !\in_array(strtolower($part), ['auto', 'contain', 'none'], true))) {
            return null;
        }
        if (\in_array($property, ['place-items', 'place-self'], true) && !$verbatim && array_any($parts, static fn (string $part): bool => !\in_array(strtolower($part), ['normal', 'stretch', 'start', 'end', 'self-start', 'self-end', 'flex-start', 'flex-end', 'center', 'baseline', 'left', 'right', ...('place-self' === $property ? ['auto'] : [])], true))) {
            return null;
        }
        $values += array_combine($names, [$first, $second]);

        return $values;
    }

    private static function flexFlowShorthand(array $values, string $value): ?array
    {
        $values += ['flex-direction' => 'row', 'flex-wrap' => 'nowrap'];
        foreach (ValueTokenizer::split($value) as $part) {
            if (\in_array($part, ['row', 'column', 'row-reverse', 'column-reverse'], true)) {
                $values['flex-direction'] = $part;
            } elseif (\in_array($part, ['nowrap', 'wrap', 'wrap-reverse'], true)) {
                $values['flex-wrap'] = $part;
            } else {
                return null;
            }
        }

        return $values;
    }

    /** Grid placement and template shorthands, split on slashes. */
    private static function gridPlacementShorthand(array $values, string $property, string $value, bool $verbatim, bool $allowUnitlessLengths): ?array
    {
        $parts = Selector::splitTopLevel($value, '/');
        $names = match ($property) {
            'grid-column' => ['grid-column-start', 'grid-column-end'],
            'grid-row' => ['grid-row-start', 'grid-row-end'],
            'grid-area' => ['grid-row-start', 'grid-column-start', 'grid-row-end', 'grid-column-end'],
            default => ['grid-template-rows', 'grid-template-columns'],
        };
        if (\count($parts) > \count($names)) {
            return null;
        }
        $templateAreas = $verbatim ? $value : 'none';
        if ('grid-template' === $property) {
            if (!$verbatim && 'none' === strtolower($value)) {
                $parts = ['none', 'none'];
            }
            if (!$verbatim && false !== strpbrk($parts[0] ?? '', "\"'")) {
                if (str_ends_with($value, '/') || null === $template = self::gridTemplate($parts, $allowUnitlessLengths)) {
                    return null;
                }
                $parts = [$template['grid-template-rows'], $template['grid-template-columns']];
                $templateAreas = $template['grid-template-areas'];
            }
        }
        if ('grid-template' !== $property) {
            if (!$verbatim && (!$parts || str_ends_with(rtrim($value), '/') || \in_array('', \array_map(trim(...), $parts), true))) {
                return null;
            }
            foreach ($names as $index => $name) {
                if (!isset($parts[$index])) {
                    $start = $parts['grid-area' === $property && 3 === $index ? 1 : 0];
                    $parts[$index] = preg_match('/^(?!auto$|span$|default$)[a-z_][a-z0-9_-]*$/iD', $start) ? $start : 'auto';
                }
            }
        }
        foreach ($names as $index => $name) {
            $values[$name] = $verbatim ? $value : ($parts[$index] ?? 'auto');
        }
        if ('grid-template' === $property) {
            $values['grid-template-areas'] = $templateAreas;
        }

        return $values;
    }

    private static function fontVariantShorthand(array $values, string $value, bool $verbatim): ?array
    {
        $variant = $verbatim ? [] : FontVariant::parse($value);
        if (null === $variant) {
            return null;
        }
        foreach (['caps', 'numeric', 'position'] as $part) {
            $values['font-variant-'.$part] = $verbatim ? $value : ($variant[$part] ?? 'normal');
        }

        return $values;
    }

    private static function fontShorthand(array $values, string $value, bool $verbatim): ?array
    {
        $font = $verbatim ? array_fill_keys(['font-style', 'font-weight', 'font-variant', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'font-size', 'line-height', 'font-family'], $value) : self::font($value);
        if (null === $font) {
            return null;
        }
        foreach (['caps', 'numeric', 'position'] as $part) {
            $font['font-variant-'.$part] = $verbatim ? $value : (FontVariant::parse($font['font-variant'])[$part] ?? 'normal');
        }
        $values += $font;

        return $values;
    }

    private static function listStyleShorthand(array $values, string $value, bool $verbatim): array
    {
        $list = ['list-style-type' => 'disc', 'list-style-position' => 'outside', 'list-style-image' => 'none'];
        foreach (ValueTokenizer::split($value) as $part) {
            if (\in_array(strtolower($part), ['inside', 'outside'], true)) {
                $list['list-style-position'] = $part;
            } elseif (preg_match('/^(?:url|image-set|-webkit-image-set|(?:repeating-)?(?:linear|radial|conic)-gradient)\(/i', $part)) {
                $list['list-style-image'] = $part;
            } else {
                $list['list-style-type'] = $part;
            }
        }
        $values += $verbatim ? array_fill_keys(array_keys($list), $value) : $list;

        return $values;
    }

    public static function resolvedValue(string $property, string $source, string $value, ?\Closure $colorValidator = null, bool $allowUnitlessLengths = false, bool $allowUnitlessNumbers = false): ?string
    {
        if ($property === $source) {
            if (\in_array($property, ['writing-mode', 'box-decoration-break'], true)) {
                return self::expand(new Declaration($property, $value), $colorValidator, $allowUnitlessLengths, $allowUnitlessNumbers)[0]->value ?? null;
            }
            if (\in_array($property, ['order', 'reading-order'], true)) {
                $number = self::integer($value);

                return null !== $number ? (string) $number : null;
            }

            $value = self::unprefixedSize($property, $value);

            return ($allowUnitlessLengths || self::validLengthSyntax($property, $value, $allowUnitlessNumbers)) && self::validLonghand($property, $value, $colorValidator, $allowUnitlessLengths) ? (str_starts_with($property, 'overscroll-behavior') ? strtolower($value) : $value) : null;
        }
        foreach (self::expand(new Declaration($source, $value), $colorValidator, $allowUnitlessLengths, $allowUnitlessNumbers) as $expanded) {
            if ($expanded->property === $property) {
                return $expanded->value;
            }
        }

        return null;
    }

    /**
     * Like Chrome, the prefixed content sizes are those sizes, in the physical and logical sizes, also when they come
     * from a custom property, and -webkit-fill-available is stretch.
     */
    private static function unprefixedSize(string $property, string $value): string
    {
        if ('-' !== ($value[0] ?? '') && 7 !== \strlen($value) || !preg_match('/^(?:-webkit-(?:fit-content|min-content|max-content|fill-available)|stretch)$/iD', $value) || !preg_match('/^(?:min-|max-)?(?:width|height|inline-size|block-size)$/D', $property)) {
            return $value;
        }
        $value = strtolower($value);

        return '-webkit-fill-available' === $value ? 'stretch' : str_replace('-webkit-', '', $value);
    }

    public static function flex(string $value): ?array
    {
        $parts = ValueTokenizer::split($value);
        $keyword = strtolower($parts[0] ?? '');
        if (\in_array($keyword, ['none', 'auto', 'initial'], true)) {
            return 1 === \count($parts) ? ['auto' === $keyword ? '1' : '0', 'none' === $keyword ? '0' : '1', 'auto'] : null;
        }
        $numbers = array_values(array_filter($parts, 'is_numeric'));
        $rest = array_values(array_filter($parts, static fn (string $part) => !is_numeric($part)));
        if (3 === \count($numbers) && !$rest) {
            $rest = [array_pop($numbers)];
        }
        if (!$parts || \count($numbers) > 2 || \count($rest) > 1 || array_any($numbers, static fn (string $number) => (float) $number < 0) || isset($rest[0]) && !\in_array($rest[0], ['auto', 'content', 'min-content', 'max-content', 'fit-content'], true) && !self::isLength($rest[0], false)) {
            return null;
        }

        return [$numbers[0] ?? '1', $numbers[1] ?? '1', $rest[0] ?? '0'];
    }

    public static function opacity(string $value): ?float
    {
        $resolve = static fn (string $token): ?float => is_numeric($token) ? (float) $token : (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?%$/iD', $token) ? (float) substr($token, 0, -1) / 100 : null);

        return Length::evaluate($value, $resolve, null, 'number') ?? Length::evaluate($value, $resolve, null, 'length');
    }

    public static function fontStyle(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (\in_array($value, ['normal', 'italic', 'oblique'], true)) {
            return $value;
        }
        $parts = ValueTokenizer::split($value);
        if (2 !== \count($parts) || 'oblique' !== $parts[0]) {
            return null;
        }
        $angle = Length::evaluate($parts[1], static fn (string $token): ?float => is_numeric($token) && 0.0 === (float) $token ? 0.0 : null, 'deg', 'angle');
        if (null === $angle || !Length::isMath($parts[1]) && ($angle < -90 || $angle > 90)) {
            return null;
        }
        $angle = is_nan($angle) ? 0.0 : max(-90, min(90, $angle));

        return 0.0 === $angle ? 'normal' : 'oblique '.\sprintf('%.17H', $angle).'deg';
    }

    /** @return array<string, true> */
    public static function implicitDefaults(string $property, string $value, ?\Closure $colorValidator = null): array
    {
        if (!preg_match('/^border(?:-(top|right|bottom|left|(?:inline|block)(?:-start|-end)?))?$/D', $property, $match) || null === self::border($value, $colorValidator, $seen)) {
            return [];
        }
        $implicit = [];
        foreach (array_diff(['width', 'style', 'color'], array_keys($seen)) as $component) {
            foreach (isset($match[1]) ? (\in_array($match[1], ['inline', 'block'], true) ? [$match[1].'-start', $match[1].'-end'] : [$match[1]]) : ['top', 'right', 'bottom', 'left'] as $side) {
                $implicit['border-'.$side.'-'.$component] = true;
            }
            if (!isset($match[1])) {
                $implicit['border-'.$component] = true;
            }
        }

        return $implicit;
    }

    public static function parentValue(array $parent, string $property): ?string
    {
        [$shorthand, $index] = self::SIDE_SHORTHANDS[$property] ?? [null, 0];
        if (null === $shorthand || !isset($parent[$shorthand])) {
            return $parent[$property] ?? null;
        }
        // The one declared last wins, like in the cascade
        $keys = array_flip(array_keys($parent));
        if (isset($parent[$property]) && $keys[$property] > $keys[$shorthand]) {
            return $parent[$property];
        }
        $value = $parent[$shorthand];
        if (preg_match('/^\s*(?:inherit|initial|unset|revert|revert-layer)\s*$/i', $value)) {
            return $value;
        }
        // One to four values, for the top, right, bottom and left, or the corners from the top left; for a radius, the
        // horizontal ones, then the vertical ones after a slash
        $halves = [];
        foreach ('border-radius' === $shorthand ? Selector::splitTopLevel($value, '/') : [$value] as $half) {
            $parts = ValueTokenizer::split(trim($half));
            $halves[] = match (\count($parts)) {
                0 => '',
                1 => $parts[0],
                2 => $parts[$index % 2],
                3 => $parts[[0, 1, 2, 1][$index]],
                default => $parts[$index],
            };
        }

        return implode(' / ', $halves);
    }

    public static function fontWeight(string $value): float
    {
        if (Length::isMath($value)) {
            $number = Length::number($value, null, 'number');
            if (null !== $number) {
                return is_nan($number) ? 1.0 : max(1.0, min(1000.0, $number));
            }
        }
        $value = strtolower(trim($value));

        return match (true) {
            'bold' === $value => 700,
            is_numeric($value) && $value >= 1 && $value <= 1000 => (float) $value,
            default => 400,
        };
    }

    public static function relativeFontWeight(string $relative, float $parent): float
    {
        if ('bolder' === $relative) {
            return match (true) {
                $parent < 350 => 400,
                $parent < 550 => 700,
                default => 900,
            };
        }

        return match (true) {
            $parent < 100 => $parent,
            $parent < 550 => 100,
            $parent < 750 => 400,
            default => 700,
        };
    }

    private static function validSides(string $property, array $parts, ?\Closure $colorValidator = null): bool
    {
        if ('border-radius' === $property) {
            foreach (Selector::splitTopLevel(implode(' ', $parts), '/') as $half) {
                $radii = ValueTokenizer::split($half);
                if (\count($radii) < 1 || \count($radii) > 4 || array_any($radii, static fn (string $part) => !self::isLength($part, false))) {
                    return false;
                }
            }

            return true;
        }
        foreach ($parts as $part) {
            if ('border-style' === $property ? !self::isBorderStyle($part) : ('border-color' === $property ? !self::isColor($part, $colorValidator) : !self::isLength($part, 'margin' === $property || 'inset' === $property, str_starts_with($property, 'border-')))) {
                return false;
            }
        }

        return true;
    }

    private static function validLonghand(string $property, string $value, ?\Closure $colorValidator = null, bool $allowUnitlessLengths = false): bool
    {
        if ('initial-letter' === $property) {
            return 'normal' === strtolower($value) || null !== InitialLetter::parameters($value);
        }
        if ('display' === $property) {
            // Like Chrome, which has the legacy boxes of WebKit but not those of Gecko
            return !\in_array(strtolower(trim($value)), ['-moz-box', '-moz-inline-box'], true);
        }
        if ('line-height' === $property) {
            // A number, a length or a percentage, none negative: Chrome drops anything else, like `130%%`
            return 'normal' === strtolower($value) || is_numeric($value) && $value >= 0 || Length::isMath($value) || self::isLength($value, false, false, true);
        }
        if ('text-indent' === $property) {
            $indent = TextIndent::parse($value);

            return null !== $indent && self::isLength($indent[0], true, false, !$allowUnitlessLengths, false);
        }
        if (\in_array($property, ['overflow-inline', 'overflow-block'], true)) {
            return 'inherit' === strtolower($value) || \in_array(strtolower($value), self::OVERFLOW_VALUES, true);
        }
        if ('font-style' === $property) {
            return null !== self::fontStyle($value);
        }
        if ('font-weight' === $property) {
            if (\in_array(strtolower($value), ['normal', 'bold', 'bolder', 'lighter'], true)) {
                return true;
            }
            $number = Length::number($value, null, 'number');

            return null !== $number && (Length::isMath($value) || $number >= 1 && $number <= 1000);
        }
        if ('flex-direction' === $property) {
            return \in_array(strtolower($value), ['row', 'row-reverse', 'column', 'column-reverse'], true);
        }
        if (\in_array($property, ['opacity', 'shape-image-threshold'], true)) {
            return null !== self::opacity($value);
        }
        if (\in_array($property, ['flex-grow', 'flex-shrink'], true)) {
            $number = Length::number($value);

            return null !== $number && ($number >= 0 || Length::isMath($value));
        }
        if ('caret-shape' === $property) {
            return \in_array(strtolower($value), ['auto', 'bar', 'block', 'underscore'], true);
        }
        if ('caret-animation' === $property) {
            return \in_array(strtolower($value), ['auto', 'manual'], true);
        }
        if ('caret-color' === $property && 'auto' === strtolower($value)) {
            return true;
        }
        if ('background-position' === $property) {
            return array_all(Selector::splitTopLevel($value), static fn (string $layer): bool => null !== BackgroundParser::part('background-position', $layer, static fn (string $part, bool $vertical): ?float => self::isLength($part, true) ? 0.0 : null));
        }
        if ('transform' === $property) {
            return 'none' === strtolower($value) || null !== Transform::resolve(['transform' => $value], new Rect(0, 0, 100, 100), static fn (string $part, bool $vertical): ?float => self::isLength($part, true) ? 0.0 : null);
        }
        if ('field-sizing' === $property) {
            return \in_array(strtolower($value), ['fixed', 'content'], true);
        }
        if ('reading-flow' === $property) {
            return \in_array(strtolower($value), ['normal', 'flex-visual', 'flex-flow', 'grid-rows', 'grid-columns', 'grid-order', 'source-order'], true);
        }
        if (\in_array($property, ['order', 'reading-order'], true)) {
            return null !== self::integer($value);
        }
        if ('tab-size' === $property) {
            $number = Length::number($value);
            if (null !== $number) {
                return is_finite($number) && (Length::isMath($value) || $number >= 0);
            }

            return !str_contains($value, '%') && self::isLength($value, false, false, true);
        }
        if ('shape-outside' === $property) {
            return 'none' === strtolower($value)
                || null !== ImageSource::url($value)
                || null !== ImageSource::imageSet($value)
                || null !== GradientParser::parse(
                    $value,
                    static fn (string $part, bool $vertical): ?float => self::isLength($part, true, false, !$allowUnitlessLengths, false) ? 0.0 : null,
                )
                || null !== FloatShapeParser::parse(
                    $value,
                    static fn (string $part, bool $negative): bool => self::isLength($part, $negative, false, !$allowUnitlessLengths, false),
                );
        }
        if ('shape-margin' === $property) {
            return self::isLength($value, false, false, !$allowUnitlessLengths, false);
        }
        if ('clip-path' === $property) {
            return null !== RectClipParser::parsePath($value, static fn (string $part, bool $negative): bool => self::isLength($part, $negative, false, true, false));
        }
        if ('clip' === $property) {
            return null !== RectClipParser::parse($value, static fn (string $part): bool => self::isLength($part, true, false, true, false));
        }
        if ('quotes' === $property) {
            return null !== ContentResolver::quotePairs($value);
        }
        if ('background-blend-mode' === $property) {
            return null !== BlendMode::fromList($value);
        }
        if ('white-space-collapse' === $property) {
            return \in_array(strtolower($value), ['collapse', 'preserve', 'preserve-breaks', 'preserve-spaces', 'break-spaces'], true);
        }
        if ('text-wrap-mode' === $property) {
            return \in_array(strtolower($value), ['wrap', 'nowrap'], true);
        }
        if ('text-transform' === $property) {
            return null !== TextTransform::keywords($value);
        }
        if (\in_array($property, ['overscroll-behavior-x', 'overscroll-behavior-y', 'overscroll-behavior-inline', 'overscroll-behavior-block'], true)) {
            return \in_array(strtolower($value), ['auto', 'contain', 'none'], true);
        }
        if ('color-scheme' === $property) {
            return ColorScheme::valid($value);
        }
        if ('text-decoration-style' === $property) {
            return \in_array(strtolower($value), TextDecoration::STYLES, true);
        }
        if ('text-decoration-line' === $property) {
            return (bool) preg_match('/^(?:none|(?:underline|line-through|overline|blink)(?:\s+(?:underline|line-through|overline|blink))*)$/iD', $value);
        }
        if ('text-decoration-thickness' === $property) {
            return \in_array(strtolower($value), ['auto', 'from-font'], true) || TextDecoration::thickness($value) || (bool) preg_match('/^\d*\.?\d+%$/D', $value);
        }
        if ('scrollbar-color' === $property) {
            $parts = ValueTokenizer::split($value);

            return 'auto' === strtolower($value) || 2 === \count($parts) && array_all($parts, static fn (string $part) => self::isColor($part, $colorValidator));
        }
        if ('color' === $property || str_ends_with($property, '-color')) {
            return self::isColor($value, $colorValidator);
        }
        if (preg_match('/^(?:width|height|min-width|max-width|min-height|max-height|top|right|bottom|left|margin-(?:top|right|bottom|left)|padding-(?:top|right|bottom|left)|border-(?:top|right|bottom|left)-width|row-gap|column-gap)$/', $property)) {
            $keywords = match (true) {
                \in_array($property, ['width', 'height', 'min-width', 'min-height'], true) => ['auto', 'min-content', 'max-content', 'fit-content', 'stretch'],
                \in_array($property, ['max-width', 'max-height'], true) => ['none', 'min-content', 'max-content', 'fit-content', 'stretch'],
                \in_array($property, ['row-gap', 'column-gap'], true) => ['normal'],
                str_starts_with($property, 'margin-'), \in_array($property, ['top', 'right', 'bottom', 'left'], true) => ['auto'],
                default => [],
            };

            return \in_array(strtolower($value), $keywords, true)
                || \in_array($property, ['height', 'min-height', 'max-height'], true) && null !== SizeInterpolation::calculation($value)
                || preg_match('/^(?:anchor(?:-size)?|fit-content)\([^()]+\)$/iD', $value)
                || self::isLength(
                    $value,
                    str_starts_with($property, 'margin-') || \in_array($property, ['top', 'right', 'bottom', 'left'], true),
                    str_starts_with($property, 'border-'),
                );
        }

        return true;
    }

    private static function isLength(string $value, bool $negative, bool $border = false, bool $typed = false, bool $allowInfiniteMath = true): bool
    {
        if ($negative && 'auto' === strtolower($value) || $border && isset(Length::LINE_WIDTHS[strtolower($value)])) {
            return true;
        }
        $geometry = preg_replace('/\\banchor(?:-size)?\\([^()]*\\)/i', $typed ? '0px' : '0', $value);
        if ($geometry !== $value) {
            return self::isLength($geometry, $negative, $border, $typed, $allowInfiniteMath);
        }
        $length = Length::evaluate($value, static fn (string $token): ?float => preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?(?:%|px|em|rem|r?ex|r?cap|r?ic|r?ch|lh|rlh|pt|pc|in|cm|mm|q|cq(?:w|h|i|b|min|max)|[sld]?v(?:w|h|i|b|min|max))?$/i', $token) ? (float) $token : null, null, $typed ? 'length' : null);

        return null !== $length && (is_finite($length) || Length::isMath($value) && ($allowInfiniteMath || is_nan($length))) && ($negative || Length::isMath($value) || $length >= 0);
    }

    /**
     * The columns shorthand: a column width and a column count in any order, each `auto` when left out.
     *
     * @return array{column-width: string, column-count: string}|null
     */
    private static function columns(string $value): ?array
    {
        $parts = ValueTokenizer::split($value);
        $columns = ['column-width' => 'auto', 'column-count' => 'auto'];
        $autos = 0;
        foreach ($parts as $part) {
            if ('auto' === strtolower($part)) {
                ++$autos;
            } elseif (ctype_digit($part) && 'auto' === $columns['column-count'] && (int) $part > 0) {
                $columns['column-count'] = $part;
            } elseif ('auto' === $columns['column-width'] && !is_numeric($part) && self::isLength($part, false)) {
                $columns['column-width'] = $part;
            } else {
                return null;
            }
        }

        return $parts && \count($parts) <= 2 ? $columns : null;
    }

    /** @param-out array<string, true> $seen */
    private static function border(string $value, ?\Closure $colorValidator = null, ?array &$seen = null): ?array
    {
        $border = ['width' => 'medium', 'style' => 'none', 'color' => 'currentcolor'];
        $seen = [];
        foreach (ValueTokenizer::split($value) as $part) {
            $kind = self::isBorderStyle($part) ? 'style' : (self::isLength($part, false, true) && !isset($seen['width']) ? 'width' : (self::isColor($part, $colorValidator) ? 'color' : null));
            if (null === $kind || isset($seen[$kind])) {
                return null;
            }
            $border[$kind] = $part;
            $seen[$kind] = true;
        }

        return $seen ? $border : null;
    }

    private static function isBorderStyle(string $value): bool
    {
        return \in_array(strtolower($value), ['none', 'hidden', 'solid', 'dotted', 'dashed', 'double', 'groove', 'ridge', 'inset', 'outset'], true);
    }

    private static function isColor(string $value, ?\Closure $colorValidator = null): bool
    {
        return 'currentcolor' === strtolower(trim($value)) || (null !== $colorValidator ? $colorValidator($value) : \is_array(ColorValue::parse($value)));
    }

    private static function font(string $value): ?array
    {
        $font = ['font-style' => 'normal', 'font-weight' => 'normal', 'font-variant' => 'normal', 'line-height' => 'normal'];
        $parts = ValueTokenizer::split($value);
        foreach ($parts as $index => $part) {
            $size = Selector::splitTopLevel($part, '/');
            $keyword = \in_array($lowercase = strtolower($size[0]), ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large', 'smaller', 'larger'], true);
            if ($keyword || self::isLength($size[0], false) && (!is_numeric($size[0]) || 0.0 === (float) $size[0])) {
                $font['font-size'] = $keyword ? $lowercase : $size[0];
                $rest = \array_slice($parts, $index + 1);
                if (isset($size[1])) {
                    $font['line-height'] = $size[1];
                } elseif ('/' === ($rest[0] ?? null)) {
                    array_shift($rest);
                    $font['line-height'] = array_shift($rest) ?? 'normal';
                }
                // Like Chrome, a line height that the longhand drops, like `130%%`, drops the whole declaration
                if (!$rest || !self::validLonghand('line-height', $font['line-height'])) {
                    return null;
                }
                $font['font-family'] = implode(' ', $rest);

                return $font;
            }
            if (\in_array($part, ['italic', 'oblique'], true)) {
                $font['font-style'] = $part;
            } elseif (\in_array($part, ['bold', 'bolder', 'lighter'], true) || is_numeric($part) && $part >= 1 && $part <= 1000) {
                $font['font-weight'] = $part;
            } elseif ('small-caps' === $part) {
                $font['font-variant'] = $part;
            } elseif ('normal' !== $part) {
                return null;
            }
        }

        return null;
    }

    private static function integer(string $value): ?int
    {
        if (!preg_match('/^[+-]?\d+$/D', $value) && !Length::isMath($value)) {
            return null;
        }
        $number = Length::number($value);

        return null === $number ? null : (int) floor(max(-2147483648.0, min(2147483647.0, is_nan($number) ? 0.0 : $number)) + .5);
    }

    private static function validLengthSyntax(string $property, string $value, bool $allowUnitlessNumbers): bool
    {
        // Like Chrome, a track list with a length of no unit is invalid, as the declaration of a grid shorthand is
        if (preg_match('/^grid-(?:template|auto)-(?:rows|columns)$/D', $property)) {
            return (bool) preg_match('/^(?:none|subgrid|masonry)\b/i', trim($value)) || [] !== self::gridTracks($value, false);
        }
        if (!preg_match(
            '/^(?:width|height|(?:min|max)-(?:width|height)|(?:inline|block)-size|(?:min|max)-(?:inline|'
            .'block)-size|top|right|bottom|left|(?:margin|padding|inset|scroll-margin|scroll-padding)(?:-(?:top|'
            .'right|bottom|left|inline|block)(?:-(?:start|end))?)?|border(?:-(?:top|right|bottom|left|(?:inline|'
            .'block)(?:-start|-end)?))?-width|border-(?:top-left|top-right|bottom-left|bottom-right)-radius|'
            .'(?:row|column)-gap|gap|flex-basis|font-size|outline-(?:width|offset)|text-indent|letter-spacing|'
            .'word-spacing)$/D',
            $property,
        )) {
            return true;
        }
        if ('text-indent' === $property) {
            $indent = TextIndent::parse($value);

            return null !== $indent && ($allowUnitlessNumbers && is_numeric($indent[0]) || self::isLength($indent[0], true, false, true));
        }
        $value = str_ends_with($property, '-radius') ? implode(' ', Selector::splitTopLevel($value, '/')) : $value;
        foreach (ValueTokenizer::split($value) as $part) {
            if ($allowUnitlessNumbers && is_numeric($part) || preg_match('/^(?:auto|none|normal|content|min-content|max-content|fit-content|stretch|thin|medium|thick|xx-small|x-small|small|large|x-large|xx-large|xxx-large|smaller|larger)$/iD', $part) || preg_match('/^(?:anchor(?:-size)?|fit-content|calc-size)\(/i', $part)) {
                continue;
            }
            if (!self::isLength($part, true, false, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $parts
     *
     * @return array{grid-template-rows: string, grid-template-columns: string, grid-template-areas: string}|null
     */
    private static function gridTemplate(array $parts, bool $allowUnitlessLengths): ?array
    {
        $tokens = [];
        $group = [];
        foreach (ValueTokenizer::split($parts[0]) as $token) {
            if ($group || str_starts_with($token, '[')) {
                $group[] = $token;
                if (str_ends_with($token, ']')) {
                    $tokens[] = implode(' ', $group);
                    $group = [];
                }
            } else {
                $tokens[] = $token;
            }
        }
        if ($group) {
            return null;
        }
        $areas = $rows = [];
        $pending = false;
        foreach ($tokens as $token) {
            if (str_starts_with($token, '[')) {
                if ($pending) {
                    $rows[] = 'auto';
                    $pending = false;
                }
                $rows[] = $token;
            } elseif (str_starts_with($token, '"') || str_starts_with($token, "'")) {
                if (!str_ends_with($token, $token[0]) || '' === trim(substr($token, 1, -1))) {
                    return null;
                }
                if ($pending) {
                    $rows[] = 'auto';
                }
                $areas[] = $token;
                $pending = true;
            } else {
                if (!$pending || str_starts_with(strtolower($token), 'repeat(') || 1 !== \count(self::gridTracks($token, $allowUnitlessLengths))) {
                    return null;
                }
                $rows[] = $token;
                $pending = false;
            }
        }
        if ($pending) {
            $rows[] = 'auto';
        }
        $area = implode(' ', $areas);
        if (!$areas || null === GridGeometry::areas($area)) {
            return null;
        }
        $columns = $parts[1] ?? 'none';
        if (isset($parts[1]) && (preg_match('/(?:^|\s)repeat\(/i', $columns) || !self::gridTracks($columns, $allowUnitlessLengths))) {
            return null;
        }

        return ['grid-template-rows' => implode(' ', $rows), 'grid-template-columns' => $columns, 'grid-template-areas' => $area];
    }

    /**
     * @param array<string, string> $defaults
     *
     * @return array<string, string>|null
     */
    private static function grid(string $value, array $defaults, ?\Closure $colorValidator, bool $allowUnitlessLengths, bool $allowUnitlessNumbers): ?array
    {
        $parts = Selector::splitTopLevel($value, '/');
        if (!$parts || \count($parts) > 2 || str_ends_with($value, '/')) {
            return null;
        }
        $tokens = \array_map(ValueTokenizer::split(...), $parts);
        $flows = \array_map(static fn (array $side): bool => \in_array('auto-flow', \array_map(strtolower(...), $side), true), $tokens);
        if (!\in_array(true, $flows, true)) {
            if (1 === \count($parts) && 'none' !== strtolower($value) && false === strpbrk($value, "\"'")) {
                return null;
            }
            $template = self::expand(new Declaration('grid-template', $value), $colorValidator, $allowUnitlessLengths, $allowUnitlessNumbers);
            if (!$template) {
                return null;
            }
            foreach ($template as $component) {
                if (\array_key_exists($component->property, $defaults)) {
                    if (\in_array($component->property, ['grid-template-rows', 'grid-template-columns'], true) && !\in_array(strtolower($component->value), ['none', 'subgrid'], true) && !self::gridTracks($component->value, $allowUnitlessLengths)) {
                        return null;
                    }
                    $defaults[$component->property] = $component->value;
                }
            }

            return $defaults;
        }
        if (2 !== \count($parts) || $flows[0] && $flows[1]) {
            return null;
        }
        $row = $flows[0];
        $automatic = $tokens[$row ? 0 : 1];
        $explicit = $parts[$row ? 1 : 0];
        $flags = [];
        $tracks = [];
        foreach ($automatic as $token) {
            $lower = strtolower($token);
            if (\in_array($lower, ['auto-flow', 'dense'], true)) {
                if (isset($flags[$lower])) {
                    return null;
                }
                $flags[$lower] = true;
            } else {
                $tracks[] = $token;
            }
        }
        $implicit = $tracks ? implode(' ', $tracks) : 'auto';
        if (str_contains($implicit, '[') || preg_match('/(?:^|\s)repeat\(/i', $implicit) || !self::gridTracks($implicit, $allowUnitlessLengths) || !\in_array(strtolower($explicit), ['none', 'subgrid'], true) && !self::gridTracks($explicit, $allowUnitlessLengths)) {
            return null;
        }
        $defaults[$row ? 'grid-template-columns' : 'grid-template-rows'] = $explicit;
        $defaults['grid-auto-flow'] = ($row ? 'row' : 'column').(isset($flags['dense']) ? ' dense' : '');
        $defaults[$row ? 'grid-auto-rows' : 'grid-auto-columns'] = $implicit;

        return $defaults;
    }

    private static function gridTracks(string $value, bool $allowUnitlessLengths): array
    {
        return GridGeometry::tracks($value, 100, 0, static fn (string $part): ?float => self::isLength($part, false, false, !$allowUnitlessLengths) ? 0.0 : null);
    }

    private static function validDropShadows(string $value, ?\Closure $colorValidator, bool $allowUnitlessLengths): bool
    {
        if (\strlen($value) > 65536 || \count($parts = ValueTokenizer::split($value)) > 128) {
            return false;
        }
        foreach ($parts as $part) {
            if (!preg_match('/^drop-shadow\(\s*(.*?)\s*\)$/is', $part, $match)) {
                if (preg_match('/^drop-shadow\b/i', $part)) {
                    return false;
                }
                continue;
            }
            $layers = ShadowParser::parse(
                $match[1],
                static fn (string $part, bool $positive): bool => (
                    $allowUnitlessLengths || !is_numeric($part) || 0.0 === (float) $part)
                    && 'auto' !== strtolower($part)
                    && !str_contains($part, '%')
                    && self::isLength($part, !$positive, false, !$allowUnitlessLengths),
                static fn (string $part): bool => null !== $colorValidator
                    ? $colorValidator($part)
                    : \is_array(ColorValue::parse(CurrentColor::replace($part, 'black'))),
                true,
            );
            if (null === $layers || 1 !== \count($layers)) {
                return false;
            }
        }

        return true;
    }
}
