<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Font;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * @experimental
 */
final class TextMetrics
{
    /** @var list<int|float>|null Visual advances indexed by logical grapheme boundary. */
    public readonly ?array $caretPositions;

    /** @var list<int>|null Logical grapheme boundaries between provider-declared atomic measurement clusters. */
    public readonly ?array $atomicClusterBoundaries;

    /** @var list<array{start: int, end: int, bounds: Rect, direction?: 'ltr'|'rtl'}>|null Run-relative bounds for typographic units mapped to source grapheme ranges. */
    public readonly ?array $glyphClusters;

    /**
     * normalLineHeight is the font's preferred normal line box in the same document units as ascent/descent,
     * independent of authored line-height. Null preserves the engine's fallback.
     * lineBaseline optionally supplies the baseline from the top of the requested FontStyle line box, including device-dependent leading placement.
     * Ink bounds are relative to the text origin on its baseline; cap height describes the font's capital alignment line.
     * x-height is the height of the font's lowercase letters above the baseline, used by vertical-align: middle and the
     * ex unit; null preserves the engine's fallback of half the font size.
     *
     * @param list<int>|null       $atomicClusterBoundaries
     * @param list<int|float>|null $caretPositions          Visual advances indexed by logical grapheme boundary
     */
    public function __construct(
        public readonly float $width,
        public readonly float $ascent,
        public readonly float $descent,
        ?array $caretPositions = null,
        ?array $atomicClusterBoundaries = null,
        public readonly ?float $normalLineHeight = null,
        ?array $glyphClusters = null,
        public readonly ?float $capHeight = null,
        public readonly ?Rect $inkBounds = null,
        public readonly ?float $lineBaseline = null,
        public readonly ?float $xHeight = null,
    ) {
        if (!is_finite($width) || !is_finite($ascent) || !is_finite($descent) || $width < 0 || $ascent < 0 || $descent < 0) {
            throw new InvalidArgumentException('Text metrics must be finite and non-negative.');
        }
        if (null !== $normalLineHeight && (!is_finite($normalLineHeight) || $normalLineHeight < 0)) {
            throw new InvalidArgumentException('Normal line height must be finite and non-negative.');
        }
        if (null !== $capHeight && (!is_finite($capHeight) || $capHeight < 0)) {
            throw new InvalidArgumentException('Cap height must be finite and non-negative.');
        }
        if (null !== $xHeight && (!is_finite($xHeight) || $xHeight < 0)) {
            throw new InvalidArgumentException('An x-height must be finite and non-negative.');
        }
        if (null !== $lineBaseline && !is_finite($lineBaseline)) {
            throw new InvalidArgumentException('A line baseline must be finite.');
        }
        $carets = null;
        if (null !== $caretPositions) {
            if (!array_is_list($caretPositions)) {
                throw new InvalidArgumentException('Caret positions must be a list of finite advances.');
            }
            $carets = [];
            foreach ($caretPositions as $position) {
                if (!\is_int($position) && !\is_float($position) || !is_finite($position)) {
                    throw new InvalidArgumentException('Caret positions must be a list of finite advances.');
                }
                $carets[] = $position;
            }
        }
        $this->caretPositions = $carets;
        $owned = null;
        if (null !== $atomicClusterBoundaries) {
            if (!array_is_list($atomicClusterBoundaries) || [] === $atomicClusterBoundaries || 0 !== $atomicClusterBoundaries[0]) {
                throw new InvalidArgumentException('Atomic cluster boundaries must be a list beginning at zero.');
            }
            $previous = -1;
            $owned = [];
            foreach ($atomicClusterBoundaries as $boundary) {
                if (!\is_int($boundary) || $boundary <= $previous) {
                    throw new InvalidArgumentException('Atomic cluster boundaries must be strictly increasing integers.');
                }
                $owned[] = $previous = $boundary;
            }
        }
        $this->atomicClusterBoundaries = $owned;
        $clusters = null;
        if (null !== $glyphClusters) {
            if (!array_is_list($glyphClusters)) {
                throw new InvalidArgumentException('Glyph clusters must be a list of source ranges and bounds.');
            }
            $clusters = [];
            foreach ($glyphClusters as $cluster) {
                if (!\is_array($cluster) || !\is_int($cluster['start'] ?? null) || !\is_int($cluster['end'] ?? null) || $cluster['start'] < 0 || $cluster['end'] <= $cluster['start'] || !($cluster['bounds'] ?? null) instanceof Rect) {
                    throw new InvalidArgumentException('Glyph clusters require a non-empty source range and immutable bounds.');
                }
                $glyph = ['start' => $cluster['start'], 'end' => $cluster['end'], 'bounds' => $cluster['bounds']];
                if (\array_key_exists('direction', $cluster)) {
                    if (!\in_array($cluster['direction'], ['ltr', 'rtl'], true)) {
                        throw new InvalidArgumentException('A glyph direction must be ltr or rtl.');
                    }
                    $glyph['direction'] = $cluster['direction'];
                }
                $clusters[] = $glyph;
            }
        }
        $this->glyphClusters = $clusters;
    }
}
