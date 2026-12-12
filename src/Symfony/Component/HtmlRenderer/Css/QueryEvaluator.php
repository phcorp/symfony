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

/**
 * @internal
 */
final class QueryEvaluator
{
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
            if (!$query->evaluate(fn (string $feature, string $operator, ?string $value): bool => $this->evaluateMedia($feature, $operator, $value, $width, $height))) {
                return false;
            }
        }

        return true;
    }

    public function matchesContainers(\Dom\Element $element, array $queries, ?\SplObjectStorage $containers, float $viewportWidth, float $viewportHeight): bool
    {
        if (null === $containers) {
            return false;
        }
        foreach ($queries as $query) {
            if (!$query instanceof ContainerQuery) {
                return false;
            }
            if ($query->styles) {
                $style = $this->containerOf($element, $query->name, null, $containers);
                if (null === $style || !$query->matchesStyle($style['style'])) {
                    return false;
                }
            }
            if ($query->scroll) {
                $scroll = $this->containerOf($element, $query->name, 'scroll-state', $containers);
                if (null === $scroll || !$query->matchesScrollState($scroll['scroll'] ?? [])) {
                    return false;
                }
            }
            if (null !== $query->condition) {
                $box = $this->containerOf($element, $query->name, $query->condition->usesBlockAxis() ? 'size' : 'inline-size', $containers);
                $font = $this->typography->queryFont($box['style'] ?? []);
                $rootFont = $this->typography->queryFont(($containers[$element->ownerDocument->documentElement] ?? [])['style'] ?? []);
                if (null === $box || !isset($box['width'], $box['height']) || !is_finite($box['width']) || !is_finite($box['height']) || $box['width'] < 0 || $box['height'] < 0 || !$query->condition->evaluate(fn (string $feature, string $operator, ?string $value): bool => \in_array($feature, ['width', 'height', 'inline-size', 'block-size', 'aspect-ratio', 'orientation'], true) && $this->evaluateMedia($feature, $operator, $value, $box['width'], $box['height'], fn (string $length, bool $vertical): ?float => $this->typography->mediaLength($length, $viewportWidth, $viewportHeight, $font, $rootFont, $vertical, null, false, false)))) {
                    return false;
                }
            }
        }

        return true;
    }

    private function containerOf(\Dom\Element $element, ?string $name, ?string $type, \SplObjectStorage $containers): ?array
    {
        for ($ancestor = $element->parentElement; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            if (!isset($containers[$ancestor])) {
                continue;
            }
            $box = $containers[$ancestor];
            $style = $box['style'] ?? [];
            $types = ContainerQuery::containerTypesOf($style);
            if (null !== $type && !\in_array($type, $types, true) && ('inline-size' !== $type || !\in_array('size', $types, true))) {
                continue;
            }
            if (null === $name || \in_array($name, ContainerQuery::containerNames($style), true)) {
                return $box + ['style' => $style];
            }
        }

        return null;
    }

    private function evaluateMedia(string $feature, string $operator, ?string $value, float $width, float $height, ?\Closure $lengthResolver = null): bool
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
        $features = $this->mediaFeatures + ['prefers-color-scheme' => 'light', 'prefers-reduced-motion' => 'no-preference', 'prefers-contrast' => 'no-preference', 'forced-colors' => 'none', 'hover' => 'none', 'any-hover' => 'none', 'pointer' => 'none', 'any-pointer' => 'none', 'resolution' => 1.0, 'color' => 8, 'color-index' => 0, 'monochrome' => 0, 'grid' => 0, 'scripting' => 'none', 'overflow-block' => 'scroll', 'overflow-inline' => 'scroll'];
        if (!\array_key_exists($feature, $features)) {
            return false;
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
