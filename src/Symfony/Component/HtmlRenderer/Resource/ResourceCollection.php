<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Resource;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;

/** @internal */
final class ResourceCollection
{
    private array $sources = [];
    private array $sourceFrames = [];
    private array $refused = [];
    private \SplObjectStorage $svgViews;
    private array $images = [];
    private array $unorientedImages = [];
    private array $imageFrames = [];
    private int $frame = 0;
    private int $depth = 0;
    private array $released = [];
    private int $bytes = 0;
    private float $pixels = 0.0;

    public function __construct(private readonly ResourceLoader $loader, private readonly int $maxSources = 256, private readonly int $maxBytes = 67108864, private readonly int $maxPixels = 16777216)
    {
        $this->svgViews = new \SplObjectStorage();
        if ($maxSources < 1 || $maxBytes < 1 || $maxPixels < 1) {
            throw new InvalidArgumentException('Resource budgets must be positive.');
        }
    }

    public function load(string $source): ?string
    {
        $key = hash('xxh128', $source);
        if (\array_key_exists($key, $this->sources)) {
            $this->sourceFrames[$key] = $this->frame;

            return $this->sources[$key];
        }
        if (($this->refused[$key] ?? -1) === $this->frame || (\count($this->sources) + \count($this->svgViews) >= $this->maxSources && !$this->releaseSources(1, 0))) {
            return null;
        }
        $this->sources[$key] = null;
        $this->sourceFrames[$key] = $this->frame;
        $data = $this->loader->load($source);
        if (null === $data) {
            return null;
        }
        if (\strlen($data) > $this->maxBytes - $this->bytes && !$this->releaseSources(0, \strlen($data))) {
            unset($this->sources[$key], $this->sourceFrames[$key]);
            $this->refused[$key] = $this->frame;

            return null;
        }
        $this->bytes += \strlen($data);

        return $this->sources[$key] = $data;
    }

    public function image(string $source, bool $fromImage = true): ?ImageResource
    {
        $data = $this->load($source);
        if (null === $data) {
            return null;
        }
        $key = hash('xxh128', $data);
        if (!\array_key_exists($key, $this->images)) {
            $this->images[$key] = $this->reserve(ImageResource::fromString($data));
        }
        $this->imageFrames[$key] = $this->frame;

        $image = $this->images[$key];
        if ($fromImage || null === $image) {
            return $image;
        }

        return $this->unorientedImages[$key] ??= ImageMetadata::orientation($image->data) >= 5 ? new ImageResource($image->data, $image->mimeType, $image->height, $image->width) : $image;
    }

    public function beginFrame(): void
    {
        if (0 === $this->depth++) {
            ++$this->frame;
            $this->refused = [];
        }
        $removed = [];
        foreach ($this->svgViews as $element) {
            if (!$element->isConnected) {
                $removed[] = $element;
            }
        }
        foreach ($removed as $element) {
            $this->bytes -= $this->svgViews[$element]['bytes'];
            unset($this->svgViews[$element]);
        }
    }

    public function endFrame(): void
    {
        $this->depth = max(0, $this->depth - 1);
    }

    public function releaseDocument(\Dom\Document $document): void
    {
        $removed = [];
        foreach ($this->svgViews as $element) {
            if ($element->ownerDocument === $document) {
                $removed[] = $element;
            }
        }
        foreach ($removed as $element) {
            $this->bytes -= $this->svgViews[$element]['bytes'];
            unset($this->svgViews[$element]);
            $this->refused = [];
        }
    }

    public function svg(\Dom\Element $element, ?\Closure $cascade = null): ?ImageResource
    {
        if (!SvgDocument::isWithinBudget($element, ResourceLoader::MAX_BYTES)) {
            return null;
        }
        $owner = $element->ownerDocument;
        if (!$owner instanceof \Dom\HTMLDocument && !$owner instanceof \Dom\XMLDocument) {
            return null;
        }
        $source = $owner->saveXml($element);
        $signatureBytes = \strlen($source);
        if ($signatureBytes > ResourceLoader::MAX_BYTES) {
            return null;
        }
        $signature = hash_init('sha256');
        hash_update($signature, $source);
        if (null !== $cascade) {
            foreach ([$element, ...iterator_to_array($element->getElementsByTagName('*'), false)] as $node) {
                foreach (SvgStyle::computedValues($cascade($node)) as $name => $value) {
                    if (!\is_string($value)) {
                        continue;
                    }
                    $signatureBytes += \strlen($name) + \strlen($value) + 2;
                    if ($signatureBytes > ResourceLoader::MAX_BYTES) {
                        return null;
                    }
                    hash_update($signature, $name."\0".$value."\0");
                }
                hash_update($signature, "\0");
            }
        }
        $key = hash_final($signature);
        $previous = $this->svgViews[$element] ?? null;
        if (null !== $previous && hash_equals($previous['key'], $key)) {
            return $previous['image'];
        }
        if (null === $previous && \count($this->sources) + \count($this->svgViews) >= $this->maxSources && !$this->releaseSources(1, 0)) {
            return null;
        }
        $image = ImageResource::fromSvg($element, $cascade);
        $bytes = null !== $image ? \strlen($image->data) : 0;
        if ($bytes > $this->maxBytes - $this->bytes + ($previous['bytes'] ?? 0) && !$this->releaseSources(0, $bytes - ($previous['bytes'] ?? 0))) {
            return null;
        }
        $this->bytes += $bytes - ($previous['bytes'] ?? 0);
        $this->svgViews[$element] = ['key' => $key, 'bytes' => $bytes, 'image' => $image];

        return $image;
    }

    private function reserve(?ImageResource $image): ?ImageResource
    {
        if (null === $image) {
            return null;
        }
        if ('image/svg+xml' !== $image->mimeType) {
            $pixels = $image->width * $image->height;
            if ($pixels > $this->maxPixels - $this->pixels && !$this->releaseImages($pixels)) {
                return null;
            }
            $this->pixels += $pixels;
        }

        return $image;
    }

    private function releaseSources(int $slots, int $bytes): bool
    {
        $this->collectReleased();
        foreach ($this->sourceFrames as $key => $frame) {
            if ($this->sourcesFit($slots, $bytes)) {
                return true;
            }
            if ($frame < $this->frame) {
                $data = $this->sources[$key];
                unset($this->sources[$key], $this->sourceFrames[$key]);
                if (null !== $data && !$this->releaseImage(hash('xxh128', $data), \strlen($data))) {
                    $this->bytes -= \strlen($data);
                }
            }
        }

        return $this->sourcesFit($slots, $bytes);
    }

    private function releaseImages(float $pixels): bool
    {
        $this->collectReleased();
        foreach ($this->imageFrames as $key => $frame) {
            if ($pixels <= $this->maxPixels - $this->pixels) {
                return true;
            }
            if ($frame < $this->frame) {
                $this->releaseImage($key, 0);
            }
        }
        $this->collectReleased();

        return $pixels <= $this->maxPixels - $this->pixels;
    }

    private function sourcesFit(int $slots, int $bytes): bool
    {
        return \count($this->sources) + \count($this->svgViews) + $slots <= $this->maxSources && $bytes <= $this->maxBytes - $this->bytes;
    }

    private function releaseImage(string $key, int $bytes): bool
    {
        if (!\array_key_exists($key, $this->images) || $this->imageFrames[$key] >= $this->frame) {
            return false;
        }
        $image = $this->images[$key];
        $references = [\WeakReference::create($image ?? new \stdClass())];
        if (isset($this->unorientedImages[$key])) {
            $references[] = \WeakReference::create($this->unorientedImages[$key]);
        }
        unset($this->images[$key], $this->unorientedImages[$key], $this->imageFrames[$key]);
        if (null === $image) {
            return false;
        }
        $this->released[] = [$references, 'image/svg+xml' === $image->mimeType ? 0 : $image->width * $image->height, $bytes];
        $this->collectReleased();

        return true;
    }

    private function collectReleased(): void
    {
        foreach ($this->released as $i => [$references, $pixels, $bytes]) {
            if (array_all($references, static fn (\WeakReference $reference): bool => null === $reference->get())) {
                $this->pixels -= $pixels;
                $this->bytes -= $bytes;
                unset($this->released[$i]);
                $this->refused = [];
            }
        }
    }
}
