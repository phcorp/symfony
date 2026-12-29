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

use Symfony\Component\HtmlRenderer\Css\GeneratedContent;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;
use Symfony\Component\HtmlRenderer\Vector\SvgNames;
use Symfony\Component\HtmlRenderer\Vector\SvgStyle;

/**
 * @internal
 */
final class ImageResource
{
    private const XML_FORBIDDEN_CONTROLS = '/[\x00-\x08\x0b\x0c\x0e-\x1f]/';

    public const MAX_PIXELS = 4194304;

    /** Chrome saturates a natural size at the largest of its layout units, as it does a srcset density near 0 */
    public const MAX_LENGTH = 33554431.0;

    /**
     * @param bool $naturalWidth  Whether the width is its own: an SVG document without one is 300 pixels wide by default
     * @param bool $naturalHeight Whether the height is its own: an SVG document without one is 150 pixels high by default
     * @param bool $naturalRatio  Whether it has a natural aspect ratio: an SVG document has none without a viewBox, a width
     *                            and a height
     */
    public function __construct(public readonly string $data, public readonly string $mimeType, public readonly float $width, public readonly float $height, public readonly bool $naturalWidth = true, public readonly bool $naturalHeight = true, public readonly bool $naturalRatio = true)
    {
        if (!is_finite($width) || !is_finite($height) || $width <= 0 || $height <= 0) {
            throw new InvalidArgumentException('Image dimensions must be finite and positive.');
        }
    }

    /**
     * The image drawn at a density: like Chrome, its larger side saturates at the range of the layout units, keeping its
     * aspect ratio, and its smaller side stays above 0, still keeping that ratio: an image sized on one side keeps it.
     */
    public function atDensity(float $density): self
    {
        $scale = max(min(1 / $density, self::MAX_LENGTH / max($this->width, $this->height)), \PHP_FLOAT_MIN / min($this->width, $this->height));

        return new self($this->data, $this->mimeType, max(\PHP_FLOAT_MIN, $this->width * $scale), max(\PHP_FLOAT_MIN, $this->height * $scale), $this->naturalWidth, $this->naturalHeight, $this->naturalRatio);
    }

    public static function fromString(string $data): ?self
    {
        if ('' === $data || \strlen($data) > ResourceLoader::MAX_BYTES) {
            return null;
        }
        if (null !== $svg = SvgDocument::parse($data)) {
            return self::fromSvg($svg);
        }
        $size = @getimagesizefromstring($data);
        if (false === $size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS || !\in_array($size[2], [\IMAGETYPE_GIF, \IMAGETYPE_JPEG, \IMAGETYPE_PNG, \IMAGETYPE_WEBP, \IMAGETYPE_BMP, \IMAGETYPE_AVIF], true)) {
            return null;
        }

        $rotated = ImageMetadata::orientation($data) >= 5;

        return new self($data, $size['mime'], (float) $size[$rotated ? 1 : 0], (float) $size[$rotated ? 0 : 1]);
    }

    public static function fromSvg(\Dom\Element $element, ?\Closure $cascade = null): ?self
    {
        if ('svg' !== strtolower($element->localName)) {
            return null;
        }
        $owner = $element->ownerDocument;
        if (!$owner instanceof \Dom\HTMLDocument && !$owner instanceof \Dom\XMLDocument) {
            return null;
        }
        if (!SvgDocument::isWithinBudget($element, ResourceLoader::MAX_BYTES)) {
            return null;
        }
        $source = $owner instanceof \Dom\HTMLDocument ? $owner->saveHtml($element) : $owner->saveXml($element);
        $bytes = \strlen($source);
        if ($bytes > ResourceLoader::MAX_BYTES) {
            return null;
        }
        $document = \Dom\XMLDocument::createEmpty();
        $svg = $document->importNode($element, true);
        if (!$svg instanceof \Dom\Element) {
            return null;
        }
        $document->appendChild($svg);
        if (null !== $cascade) {
            $originals = [$element, ...iterator_to_array($element->getElementsByTagName('*'), false)];
            $copies = [$svg, ...iterator_to_array($svg->getElementsByTagName('*'), false)];
            foreach ($originals as $index => $original) {
                $computed = SvgStyle::computedValues($cascade($original));
                $added = 0;
                foreach ($computed as $name => $value) {
                    if (!\is_string($value) || \strlen($value) > ResourceLoader::MAX_BYTES - $bytes) {
                        return null;
                    }
                    $added += \strlen($name) + 2 + self::attributeBytes($value);
                    if ($added > ResourceLoader::MAX_BYTES - $bytes) {
                        return null;
                    }
                }
                $values = SvgStyle::serializedStyle($original, $computed);
                if (!$values) {
                    continue;
                }
                $style = '';
                foreach ($values as $name => $value) {
                    if (!\is_string($value) || \strlen($value) > ResourceLoader::MAX_BYTES - $bytes) {
                        return null;
                    }
                    $bytes += \strlen($name) + 2 + self::attributeBytes($value);
                    if ($bytes > ResourceLoader::MAX_BYTES) {
                        return null;
                    }
                    $style .= $name.':'.$value.';';
                }
                $copies[$index]->setAttribute('style', $style);
            }
        }
        SvgNames::normalize($svg, $owner instanceof \Dom\HTMLDocument);
        if (null === $viewport = SvgDocument::viewport($svg)) {
            return null;
        }
        foreach ([$svg, ...iterator_to_array($svg->getElementsByTagName('*'), false)] as $node) {
            if (\in_array(strtolower($node->localName), ['script', 'style', 'foreignobject', 'image', 'feimage', 'animate', 'set', 'animatemotion', 'animatetransform', 'discard'])) {
                $node->remove();
                continue;
            }
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\CharacterData && preg_match(self::XML_FORBIDDEN_CONTROLS, $child->data)) {
                    $child->data = self::xmlCharacters($child->data);
                }
            }
            foreach (iterator_to_array($node->attributes, false) as $attribute) {
                if (preg_match(self::XML_FORBIDDEN_CONTROLS, $attribute->value)) {
                    $node->removeAttributeNode($attribute);
                    continue;
                }
                $name = strtolower($attribute->localName);
                if ('base' === $name || str_starts_with($name, 'on') || 'href' === $name && !str_starts_with(trim($attribute->value), '#') || self::hasExternalReference($attribute->value)) {
                    $node->removeAttributeNode($attribute);
                }
            }
        }
        $data = $document->saveXml($svg);
        if (\strlen($data) > ResourceLoader::MAX_BYTES) {
            return null;
        }

        return new self($data, 'image/svg+xml', $viewport[1], $viewport[2], ...$viewport[3]);
    }

    private static function xmlCharacters(string $value): string
    {
        return preg_replace(self::XML_FORBIDDEN_CONTROLS, '', $value) ?? $value;
    }

    private static function attributeBytes(string $value): int
    {
        return \strlen($value) + 4 * substr_count($value, '&') + 3 * (substr_count($value, '<') + substr_count($value, '>')) + 5 * (substr_count($value, '"') + substr_count($value, "'")) + 4 * (substr_count($value, "\r") + substr_count($value, "\n")) + 3 * substr_count($value, "\t");
    }

    private static function hasExternalReference(string $value): bool
    {
        preg_match_all('/url\(([^)]*)\)/i', GeneratedContent::unescape($value), $matches);
        foreach ($matches[1] as $reference) {
            if (!str_starts_with(trim($reference, " \t\r\n\"'"), '#')) {
                return true;
            }
        }

        return false;
    }
}
