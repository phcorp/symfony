<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\HtmlRenderer\Vector\Geometry;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;

/**
 * @experimental
 *
 * @internal
 */
final class VectorClips
{
    /** The most clips of an image */
    public const MAX_CLIPS = 256;

    /** @var list<list<array{list<array{points: list<array{float, float}>, closed: bool}>, bool}>> The shapes of each clip, in the user space of the image, each with its clip-rule (evenodd or not) */
    private array $paths = [];
    /** @var array<string, int> The clips by their <clipPath> and user space */
    private array $keys = [];
    /** @var list<\Dom\Element> The <clipPath> elements being read, so that one is not read inside itself */
    private array $clipping = [];

    public function count(): int
    {
        return \count($this->paths);
    }

    /**
     * @param list<array{list<array{points: list<array{float, float}>, closed: bool}>, bool}> $shapes
     */
    public function add(array $shapes): int
    {
        $this->paths[] = $shapes;

        return \count($this->paths) - 1;
    }

    public function forget(): void
    {
        $this->keys = [];
    }

    /**
     * The clip a clip-path names, url() of a <clipPath>: the union of its shapes, in the user space of the element
     * (clipPathUnits="userSpaceOnUse") or in fractions of the box of its shape (objectBoundingBox); null for none.
     *
     * @param array{float, float, float, float, float, float} $matrix
     * @param array{float, float, float, float}               $viewBox
     */
    public function clip(VectorHost $host, \Dom\Element $path, \Dom\Element $element, string $tag, array $matrix, array $viewBox): ?int
    {
        if (\in_array($path, $this->clipping, true) || \count($this->paths) >= self::MAX_CLIPS) {
            return null;
        }
        $matrix = Geometry::multiply($matrix, Geometry::transform($path->getAttribute('transform') ?? ''));
        $byBox = 'objectboundingbox' === strtolower(trim($path->getAttribute('clipPathUnits') ?? ''));
        // The same clip path in the same user space is the same clip, like that of many shapes of a group
        $key = spl_object_id($path).':'.implode(',', $matrix);
        if (!$byBox && isset($this->keys[$key])) {
            return $this->keys[$key];
        }
        if ($byBox) {
            // The box of the shape; a group has none here: drawn without the clip
            if (null === ($subpaths = $host->geometry($element, $tag)) || null === $box = VectorShapes::bounds($subpaths)) {
                return null;
            }
            $matrix = Geometry::multiply($matrix, [$box[2] - $box[0], 0.0, 0.0, $box[3] - $box[1], $box[0], $box[1]]);
        }
        $this->clipping[] = $path;
        $shapes = [];
        $rule = $host->properties($path)['clip-rule'] ?? 'nonzero';
        for ($child = $path->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
            $this->shapes($host, $child, $matrix, $rule, $viewBox, $shapes);
        }
        array_pop($this->clipping);
        $this->paths[] = $shapes;

        return $byBox ? \count($this->paths) - 1 : $this->keys[$key] = \count($this->paths) - 1;
    }

    /**
     * The pixels inside a clip, by row, its runs merged: the union of its shapes.
     *
     * @param \Closure(array{float, float}): array{float, float} $map
     *
     * @return array<int, list<array{int, int}>>
     */
    public function spans(int $clip, \Closure $map, int $height, int &$work): array
    {
        $rows = [];
        foreach ($this->paths[$clip] as [$subpaths, $evenOdd]) {
            $subpaths = array_map(static fn (array $subpath) => ['points' => array_map($map, $subpath['points']), 'closed' => $subpath['closed']], $subpaths);
            if (null === $spans = VectorRaster::spans($subpaths, $evenOdd, $height, $work)) {
                break;
            }
            foreach ($spans as $row => $runs) {
                $rows[$row] = [...$rows[$row] ?? [], ...$runs];
            }
        }
        foreach ($rows as $row => $runs) {
            $rows[$row] = VectorRaster::merge($runs);
        }

        return $rows;
    }

    /**
     * Adds the outline of a shape of a <clipPath>, or of the one a <use> there names, to its shapes.
     *
     * @param array{float, float, float, float, float, float}                                 $matrix
     * @param array{float, float, float, float}                                               $viewBox
     * @param list<array{list<array{points: list<array{float, float}>, closed: bool}>, bool}> $shapes
     */
    private function shapes(VectorHost $host, \Dom\Element $element, array $matrix, string $rule, array $viewBox, array &$shapes, int $depth = 0): void
    {
        if (!$host->step()) {
            return;
        }
        $own = $host->properties($element);
        $visibility = strtolower(trim($own['visibility'] ?? ''));
        if ('none' === strtolower(trim($own['display'] ?? '')) || 'hidden' === $visibility || 'collapse' === $visibility) {
            return;
        }
        $rule = $own['clip-rule'] ?? $rule;
        $matrix = Geometry::multiply($matrix, Geometry::transform($element->getAttribute('transform') ?? ''));
        $tag = strtolower($element->localName);
        if ('use' === $tag && $depth < 8) {
            if (null !== ($target = $host->referenced($element)) && !$target->contains($element)) {
                $this->shapes($host, $target, Geometry::multiply($matrix, [1.0, 0.0, 0.0, 1.0, SvgDocument::length($element->getAttribute('x'), $viewBox[2]), SvgDocument::length($element->getAttribute('y'), $viewBox[3])]), $rule, $viewBox, $shapes, $depth + 1);
            }

            return;
        }
        if (null === $subpaths = $host->geometry($element, $tag)) {
            return;
        }
        foreach ($subpaths as $i => $subpath) {
            $host->spend(\count($subpath['points']));
            $subpaths[$i]['points'] = VectorShapes::transform($subpath['points'], $matrix);
        }
        $shapes[] = [$subpaths, 'evenodd' === strtolower(trim($rule))];
    }
}
