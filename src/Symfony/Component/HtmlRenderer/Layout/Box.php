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

use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

/**
 * @internal
 */
final class Box
{
    /** @var array{colspan?: int, rowspan?: int, span?: int} */
    public readonly array $tableSpans;

    /**
     * @param array<string, string>                            $style
     * @param list<self>                                       $children
     * @param array<string, ?\Dom\Element>                     $anchorReferences
     * @param list<array{array<string, string>, list<string>}> $positionTries
     * @param array<array-key, mixed>                          $tableSpans
     */
    public function __construct(
        public readonly ?\Dom\Node $node,
        public readonly string $display,
        public readonly array $style = [],
        public readonly array $children = [],
        public readonly ?string $text = null,
        public readonly ?ImageResource $image = null,
        public readonly ?TextSelection $selection = null,
        public readonly ?string $pseudoElement = null,
        public readonly ?int $topLayer = null,
        public readonly ?ImageResource $borderImage = null,
        public readonly ?\Dom\Element $anchor = null,
        public readonly ?ReplacedContentInterface $replacedContent = null,
        public readonly array $anchorReferences = [],
        public readonly array $positionTries = [],
        array $tableSpans = [],
    ) {
        $owned = [];
        foreach ($tableSpans as $attribute => $span) {
            if (!\in_array($attribute, ['colspan', 'rowspan', 'span'], true) || !\is_int($span)) {
                throw new InvalidArgumentException('Table spans require integer colspan, rowspan or span values.');
            }
            $owned[$attribute] = $span;
        }
        $this->tableSpans = $owned;
    }

    /**
     * A copy with another style or other children.
     *
     * @param array<string, string>|null $style
     * @param list<Box>|null             $children
     */
    public function with(?array $style = null, ?array $children = null): self
    {
        return new self($this->node, $this->display, $style ?? $this->style, $children ?? $this->children, $this->text, $this->image, $this->selection, $this->pseudoElement, $this->topLayer, $this->borderImage, $this->anchor, $this->replacedContent, $this->anchorReferences, $this->positionTries, $this->tableSpans);
    }

    /**
     * @param array<string, string> $style
     */
    public static function isAbsolutelyPositioned(array $style): bool
    {
        return \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true);
    }

    public function hasUnretainableParts(): bool
    {
        return null !== $this->image || null !== $this->replacedContent || null !== $this->selection || null !== $this->topLayer || null !== $this->borderImage || null !== $this->anchor || $this->anchorReferences || $this->positionTries || $this->tableSpans;
    }
}
