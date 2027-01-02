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

use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;

/**
 * @internal
 */
final class StyleComputation
{
    public readonly \SplObjectStorage $result;
    public readonly \SplObjectStorage $lineHeightMultipliers;
    /** @var \SplObjectStorage<\Dom\Element, int> Where font sizes come from, see TypographyResolver::elementFontSize() */
    public readonly \SplObjectStorage $fontSizeOrigins;
    public readonly \SplObjectStorage $renderedElements;
    public readonly \SplObjectStorage $siblingPositions;
    public ?\SplObjectStorage $inheritedLengths = null;
    public ?array $lastNormalQuery = null;
    public ?array $lastPrincipalNormalization = null;
    public ?array $lastInactiveTarget = null;
    /** @var array{array<string, string>, array<string, string>}|null The values an element inherits from the last parent values, see StyleResolver::computeElement() */
    public ?array $lastInherited = null;
    /** @var array<string, list<array{array, array}>> By pseudo-element, the inputs and the declared values recently resolved, the last first, see StyleResolver::pseudoDeclaredValues() */
    public array $recentPseudoDeclared = [];
    /** @var array<string, list<array<string, string>>> The styles last computed, by pseudo-element ('' for elements), see StyleResolver::sharedStyles() */
    public array $recentStyles = [];
    /** Whether rules style logical scroll buttons, see StyleResolver::foldedButtons() */
    public ?bool $logicalButtons = null;
    /** @var array<string, \WeakMap<\Dom\Element, array>> By scroll button, the winners folded with those of its logical side */
    public array $foldedButtons = [];
    /** Whether the document uses container query length units */
    public bool $containerUnits = false;
    /** @var \SplObjectStorage<\Dom\Element, true> The elements whose values hold container query length units */
    public readonly \SplObjectStorage $containerUnitReaders;

    public function __construct(
        public readonly PreparedCascade $stage,
        public readonly ?Timeline $timeline,
        public readonly float $time,
        public readonly ?ContainerMap $containers,
        public readonly bool $hasCustomKeyframes,
    ) {
        $this->result = new \SplObjectStorage();
        $this->lineHeightMultipliers = new \SplObjectStorage();
        $this->fontSizeOrigins = new \SplObjectStorage();
        $this->renderedElements = new \SplObjectStorage();
        $this->siblingPositions = new \SplObjectStorage();
        $this->containerUnitReaders = new \SplObjectStorage();
    }
}
