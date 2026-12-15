<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Paint\BorderImageSource;
use Symfony\Component\HtmlRenderer\Paint\FieldsetGeometry;
use Symfony\Component\HtmlRenderer\Paint\MaskGeometry;
use Symfony\Component\HtmlRenderer\Paint\OutlineGeometry;
use Symfony\Component\HtmlRenderer\Paint\ShadowGeometry;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Text\TextRun;

/**
 * @internal
 */
final class Fragment
{
    /**
     * Clip and mask geometry are relative to the border box and move with their owning fragment.
     * The paint order ranks the fragment among its siblings when stacking contexts are ordered.
     *
     * @param array<string, string> $style
     * @param list<self>            $children
     */
    public function __construct(
        public readonly ?\Dom\Node $node,
        public readonly Rect $bounds,
        public readonly array $style = [],
        public readonly ?string $text = null,
        public readonly array $children = [],
        public readonly ?ImageResource $image = null,
        public readonly ?array $transform = null,
        public readonly array $backgrounds = [],
        public readonly ?TextRun $run = null,
        public readonly ?string $pseudoElement = null,
        public readonly ?int $topLayer = null,
        public readonly ?ScrollGeometry $scroll = null,
        public readonly ?BorderImageSource $borderImage = null,
        public readonly ?\Dom\Element $anchor = null,
        public readonly ?ContentLayout $content = null,
        public readonly string|array|null $surfaceBackground = null,
        public readonly ?OutlineGeometry $outline = null,
        public readonly ?ShadowGeometry $shadows = null,
        public readonly ?FieldsetGeometry $fieldset = null,
        public readonly ?Rect $clip = null,
        public readonly ?MaskGeometry $mask = null,
        public readonly ?int $paintOrder = null,
    ) {
    }

    /**
     * Returns a copy with other bounds, style or children.
     *
     * @param array<string, string>|null $style
     * @param list<self>|null            $children
     */
    public function with(?Rect $bounds = null, ?array $style = null, ?array $children = null): self
    {
        return new self(
            $this->node,
            $bounds ?? $this->bounds,
            $style ?? $this->style,
            $this->text,
            $children ?? $this->children,
            $this->image,
            $this->transform,
            $this->backgrounds,
            $this->run,
            $this->pseudoElement,
            $this->topLayer,
            $this->scroll,
            $this->borderImage,
            $this->anchor,
            $this->content,
            $this->surfaceBackground,
            $this->outline,
            $this->shadows,
            $this->fieldset,
            $this->clip,
            $this->mask,
            $this->paintOrder,
        );
    }

    public function getPaddingBox(): Rect
    {
        return self::paddingBox($this->style, $this->bounds);
    }

    /**
     * The padding box of a fragment with that style and those bounds.
     *
     * @param array<string, string> $style
     */
    public static function paddingBox(array $style, Rect $bounds): Rect
    {
        $insets = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $insets[] = (float) ($style['border-'.$side.'-width'] ?? 0);
        }

        return new Rect($bounds->x + $insets[3], $bounds->y + $insets[0], max(0.0, $bounds->width - $insets[1] - $insets[3]), max(0.0, $bounds->height - $insets[0] - $insets[2]));
    }

    public function getContentBox(): Rect
    {
        return self::contentBox($this->style, $this->scroll->port ?? self::paddingBox($this->style, $this->bounds));
    }

    /**
     * The content box of a fragment with that style inside that padding box, or scroll port.
     *
     * @param array<string, string> $style
     */
    public static function contentBox(array $style, Rect $padding): Rect
    {
        $insets = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $insets[] = (float) ($style['padding-'.$side] ?? 0);
        }

        return new Rect($padding->x + $insets[3], $padding->y + $insets[0], max(0.0, $padding->width - $insets[1] - $insets[3]), max(0.0, $padding->height - $insets[0] - $insets[2]));
    }
}
