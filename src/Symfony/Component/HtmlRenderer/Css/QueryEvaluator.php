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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;
use Symfony\Component\HtmlRenderer\Layout\Containment;

/**
 * @internal
 */
final class QueryEvaluator
{
    /** A number followed by a container query length unit, like 50cqw */
    public const CONTAINER_UNITS = '/(?<![\w.-])([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)cq(w|h|i|b|min|max)(?![\w-])/i';

    public function __construct(
        private readonly array $mediaFeatures,
        private readonly TypographyResolver $typography,
    ) {
    }

    /**
     * @internal Whether a media query list, like the media attribute of a <source>, matches; an invalid one does not
     */
    public function matchesMediaQuery(string $query, float $width, float $height): bool
    {
        try {
            return $this->matchesMedia([MediaQuery::parse($query)], $width, $height);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function matchesMedia(array $conditions, float $width, float $height): bool
    {
        foreach ($conditions as $condition) {
            $query = $condition instanceof MediaQuery ? $condition : MediaQuery::parse($condition);
            if (!$query->evaluate(fn (string $feature, string $operator, ?string $value): ?bool => $this->evaluateMedia($feature, $operator, $value, $width, $height))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param bool $originating Whether the element is the originating element of a pseudo-element, which is then one of its containers
     */
    public function matchesContainers(\Dom\Element $element, array $queries, ?ContainerMap $containers, float $viewportWidth, float $viewportHeight, bool $originating = false): bool
    {
        if (null === $containers) {
            return false;
        }
        foreach ($queries as $query) {
            if (!$query instanceof ContainerQuery) {
                return false;
            }
            if ($query->styles) {
                $container = $this->containerOf($element, $query->name, null, $containers, $originating);
                if (null === $container || !$query->matchesStyle($containers->value($container, 'style'))) {
                    return false;
                }
            }
            if ($query->scroll) {
                $container = $this->containerOf($element, $query->name, 'scroll-state', $containers, $originating);
                if (null === $container || !$query->matchesScrollState($containers->value($container, 'scroll') ?? [])) {
                    return false;
                }
            }
            if (null !== $query->condition) {
                if (null === $container = $this->containerOf($element, $query->name, $query->condition->usesBlockAxis() ? 'size' : 'inline-size', $containers, $originating)) {
                    return false;
                }
                // Like Chrome, a non-atomic inline box is the container of the query, whose size features are unknown
                if (self::inlineBox($container, $containers)) {
                    return false;
                }
                $font = $this->typography->queryFont($containers->value($container, 'style'));
                $rootFont = $this->typography->queryFont($containers->value($element->ownerDocument->documentElement, 'style') ?? []);
                $width = $containers->value($container, 'width');
                $height = $containers->value($container, 'height');
                if (
                    !isset($width, $height)
                    || !is_finite($width)
                    || !is_finite($height)
                    || $width < 0
                    || $height < 0
                    || !$query->condition->evaluate(fn (
                        string $feature,
                        string $operator,
                        ?string $value,
                    ): ?bool => !\in_array(
                        $feature,
                        ['width', 'height', 'inline-size', 'block-size', 'aspect-ratio', 'orientation'],
                        true,
                    )
                            ? null
                            : $this->evaluateMedia($feature, $operator, $value, $width, $height, fn (
                                string $length,
                                bool $vertical,
                            ): ?float => $this->typography->mediaLength(
                                $length,
                                $viewportWidth,
                                $viewportHeight,
                                $font,
                                $rootFont,
                                $vertical,
                                null,
                                false,
                                false,
                            )))
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Replaces the container query length units of a value with pixels, or returns null when it has none.
     *
     * Each unit takes the content box of the nearest size container on its axis: not a non-atomic inline box, and on the
     * block axis of its writing mode a size container only. Without one, it takes the small viewport.
     */
    public function containerLengths(string $value, \Dom\Element $element, ?ContainerMap $containers, float $viewportWidth, float $viewportHeight, bool $vertical, bool $originating = false): ?string
    {
        if (!preg_match_all(self::CONTAINER_UNITS, $value, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
            return null;
        }
        // Units in URLs and strings are no lengths: they are matched in the value with them masked, at the same offsets
        if (strpbrk($value, '"\'') || false !== stripos($value, 'url(')) {
            $masked = (string) preg_replace_callback('/url\(\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^)]*)\s*\)|"(?:[^"\\\\]|\\\\.)*"?|\'(?:[^\'\\\\]|\\\\.)*\'?/is', static fn (array $match): string => str_repeat("\0", \strlen($match[0])), $value);
            if (!preg_match_all(self::CONTAINER_UNITS, $masked, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE)) {
                return null;
            }
        }
        $sizes = [];
        $size = function (string $axis) use (&$sizes, $element, $containers, $viewportWidth, $viewportHeight, $vertical, $originating): float {
            if ('i' === $axis || 'b' === $axis) {
                $axis = ('i' === $axis) !== $vertical ? 'w' : 'h';
            }

            return $sizes[$axis] ??= $this->containerSize($element, 'h' === $axis, $containers, $originating) ?? ('h' === $axis ? $viewportHeight : $viewportWidth);
        };
        foreach (array_reverse($matches) as [[$token, $offset], [$number], [$unit]]) {
            $unit = strtolower($unit);
            $length = (float) $number * match ($unit) {
                'min' => min($size('i'), $size('b')),
                'max' => max($size('i'), $size('b')),
                default => $size($unit),
            } / 100;
            $value = substr_replace($value, \sprintf('%.17Hpx', $length), $offset, \strlen($token));
        }

        return $value;
    }

    /**
     * The width or height of the content box of the nearest container whose size is contained on that axis.
     */
    private function containerSize(\Dom\Element $element, bool $height, ?ContainerMap $containers, bool $originating): ?float
    {
        if (null === $containers) {
            return null;
        }
        $container = $containers->nearest($originating ? $element : $element->parentElement, $height ? 'size-height' : 'size-width', static function (\Dom\Element $ancestor) use ($height, $containers): bool {
            if (null === $style = $containers->value($ancestor, 'style')) {
                return false;
            }
            $types = ContainerQuery::containerTypesOf($style);
            $inlineAxis = $height === ('horizontal-tb' !== ($style['writing-mode'] ?? 'horizontal-tb'));
            if (!\in_array('size', $types, true) && !($inlineAxis && \in_array('inline-size', $types, true)) || self::inlineBox($ancestor, $containers)) {
                return false;
            }
            $size = $containers->value($ancestor, $height ? 'height' : 'width');

            return \is_float($size) && is_finite($size) && $size >= 0;
        });

        return null === $container ? null : $containers->value($container, $height ? 'height' : 'width');
    }

    /**
     * Whether a container is a non-atomic inline box, whose size features are unknown.
     */
    private static function inlineBox(\Dom\Element $container, ContainerMap $containers): bool
    {
        $parent = $container->parentElement;
        while (null !== $parent && 'contents' === ($containers->value($parent, 'style')['display'] ?? null)) {
            $parent = $parent->parentElement;
        }

        return Containment::inlineBox($containers->value($container, 'style') ?? [], null !== $parent ? $containers->value($parent, 'style') : null);
    }

    /**
     * The nearest container of an element that a query can address: the values of its entry that the query uses are read
     * apart, so that a frame does not depend on the others, like its position.
     */
    private function containerOf(\Dom\Element $element, ?string $name, ?string $type, ContainerMap $containers, bool $originating): ?\Dom\Element
    {
        return $containers->nearest($originating ? $element : $element->parentElement, 'container '.$type.' '.(null === $name ? '*' : '-'.$name), static function (\Dom\Element $ancestor) use ($name, $type, $containers): bool {
            // Every entry has a style
            if (null === $style = $containers->value($ancestor, 'style')) {
                return false;
            }
            $types = ContainerQuery::containerTypesOf($style);
            if (null !== $type && !\in_array($type, $types, true) && ('inline-size' !== $type || !\in_array('size', $types, true))) {
                return false;
            }

            return null === $name || \in_array($name, ContainerQuery::containerNames($style), true);
        });
    }

    private function evaluateMedia(string $feature, string $operator, ?string $value, float $width, float $height, ?\Closure $lengthResolver = null): ?bool
    {
        if ('media-type' === $feature) {
            $types = $this->mediaFeatures['type'] ?? 'screen';

            return 'all' === $value || (\is_array($types) ? \in_array($value, $types, true) : $value === $types);
        }
        if (\in_array($feature, ['width', 'inline-size', 'device-width', 'height', 'block-size', 'device-height'], true)) {
            $vertical = \in_array($feature, ['height', 'block-size', 'device-height'], true);
            $actual = $vertical ? $height : $width;

            return MediaQuery::compare($actual, $operator, null !== $value ? (null !== $lengthResolver ? $lengthResolver($value, $vertical) : $this->typography->mediaLength($value, $width, $height, null, null, $vertical, null, false, false)) : null);
        }
        if (\in_array($feature, ['aspect-ratio', 'device-aspect-ratio'], true)) {
            return MediaQuery::compare($height > 0 ? $width / $height : \INF, $operator, null !== $value ? MediaQuery::ratio($value) : null);
        }
        if ('orientation' === $feature) {
            return 'bool' === $operator || $value === ($height > $width ? 'portrait' : 'landscape');
        }
        $features = $this->mediaFeatures
        + [
            'prefers-color-scheme' => 'light',
            'prefers-reduced-motion' => 'no-preference',
            'prefers-contrast' => 'no-preference',
            'forced-colors' => 'none',
            'hover' => 'none',
            'any-hover' => 'none',
            'pointer' => 'none',
            'any-pointer' => 'none',
            'resolution' => 1.0,
            'color' => 8,
            'color-index' => 0,
            'monochrome' => 0,
            'grid' => 0,
            'scripting' => 'none',
            'overflow-block' => 'scroll',
            'overflow-inline' => 'scroll',
        ];
        // An unknown feature is unknown, not false: "not (foo)" does not match either
        if (!\array_key_exists($feature, $features)) {
            return null;
        }
        $actual = $features[$feature];
        if (\is_array($actual)) {
            return '=' === $operator && isset($actual['value']) && $actual['value'] === $value;
        }
        if (\is_int($actual) || \is_float($actual)) {
            $expected = null === $value ? null : ('resolution' === $feature ? MediaQuery::resolution($value) : (is_numeric($value) ? (float) $value : null));

            return MediaQuery::compare($actual, $operator, $expected);
        }

        return 'bool' === $operator ? !\in_array($actual, ['none', 'no-preference', false, 0, '0'], true) : '=' === $operator && $actual === $value;
    }
}
