<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

use Symfony\Component\HtmlRenderer\Content\BlankContent;
use Symfony\Component\HtmlRenderer\Form\ControlValue;

/** @internal */
final class EmbeddedContent
{
    public static function alternative(\Dom\Element $element, ?\Closure $attribute = null): string
    {
        if ('true' === strtolower(trim($element->getAttribute('aria-hidden') ?? ''))) {
            return '';
        }
        $attribute ??= $element->getAttribute(...);
        if ('img' === strtolower($element->localName)) {
            return $attribute('alt') ?? '';
        }
        $alternative = $attribute('aria-label') ?? $attribute('title');
        if (null === $alternative) {
            for ($child = $element->firstElementChild; null !== $child; $child = $child->nextElementSibling) {
                if ('title' === strtolower($child->localName)) {
                    return $child->textContent ?? '';
                }
            }
        }

        return $alternative ?? '';
    }

    public static function hasFallback(\Dom\Element $element): bool
    {
        if (!\in_array(strtolower($element->localName), ['canvas', 'object', 'video', 'audio'], true)) {
            return false;
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof \Dom\Text && '' !== trim($child->data) || $child instanceof \Dom\Element && !\in_array(strtolower($child->localName), ['source', 'track', 'param'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The content of an element that a user agent stylesheet sizes like Chrome's, with --html-object-size: a <canvas>, a
     * <video> without a poster to show, an <audio> (which the stylesheet sizes itself), an <object> without data or
     * fallback content, an <embed> of a plugin or an <iframe>, of the natural size that property gives in pixels and no aspect ratio. A canvas takes its
     * natural size, and an aspect ratio, from its width and height attributes. Their fallback content is not rendered.
     *
     * @param \Closure(): bool $showsImage Whether the element shows an image of its own, a poster or the data of an object
     */
    public static function blank(\Dom\Node $node, array $style, \Closure $showsImage): ?BlankContent
    {
        if (!isset($style['--html-object-size']) || !$node instanceof \Dom\Element || Namespaces::HTML !== $node->namespaceURI || !preg_match('/^\s*(\d+(?:\.\d+)?)px\s+(\d+(?:\.\d+)?)px\s*$/', $style['--html-object-size'], $size)) {
            return null;
        }
        $width = (float) $size[1];
        $height = (float) $size[2];

        return match ($node->localName) {
            'canvas' => new BlankContent((float) (ControlValue::nonNegativeInteger($node->getAttribute('width')) ?? $width), (float) (ControlValue::nonNegativeInteger($node->getAttribute('height')) ?? $height), true),
            'video' => '' !== trim($node->getAttribute('poster') ?? '') && $showsImage() ? null : new BlankContent($width, $height, false),
            'audio' => new BlankContent($width, $height, false),
            'object' => '' === trim($node->getAttribute('data') ?? '') && !str_starts_with(strtolower(trim($node->getAttribute('type') ?? '')), 'image/') && !self::hasFallback($node) ? new BlankContent($width, $height, false) : null,
            'embed' => self::pluginEmbed($node) && !$showsImage() ? new BlankContent($width, $height, false) : null,
            'iframe' => new BlankContent($width, $height, false),
            default => null,
        };
    }

    /**
     * Whether an <embed> holds a plugin, which Chrome sizes like an <object> without data: one of a type that is no
     * image type, or of a source whose extension or data URL names no image. An <embed> of an image that does not load
     * is empty.
     */
    private static function pluginEmbed(\Dom\Element $element): bool
    {
        $type = strtolower(trim(explode(';', $element->getAttribute('type') ?? '')[0]));
        $source = trim($element->getAttribute('src') ?? '');
        if ('' !== $type) {
            return !str_starts_with($type, 'image/');
        }

        return '' !== $source && !preg_match('/\.(?:apng|avif|bmp|gif|ico|jpe?g|png|svg|webp)(?:[?#]|$)|^data:image\//i', $source);
    }
}
