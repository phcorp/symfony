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
    public readonly \SplObjectStorage $renderedElements;
    public readonly \SplObjectStorage $siblingPositions;
    public ?\SplObjectStorage $inheritedLengths = null;
    public ?array $lastNormalQuery = null;
    public ?array $lastPrincipalNormalization = null;
    public ?array $lastInactiveTarget = null;

    public function __construct(
        public readonly PreparedCascade $stage,
        public readonly ?Timeline $timeline,
        public readonly float $time,
        public readonly ?ContainerMap $containers,
        public readonly bool $hasCustomKeyframes,
    ) {
        $this->result = new \SplObjectStorage();
        $this->lineHeightMultipliers = new \SplObjectStorage();
        $this->renderedElements = new \SplObjectStorage();
        $this->siblingPositions = new \SplObjectStorage();
    }
}
