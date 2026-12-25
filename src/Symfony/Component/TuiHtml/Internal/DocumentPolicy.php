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

use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\TuiHtml\Style\Density;

/**
 * The terminal policies of a document, the density states and the control styles, applied by the session before each
 * new frame it computes: an unchanged document keeps them, at no cost per frame.
 *
 * @internal
 */
final class DocumentPolicy
{
    public readonly ControlStyles $controls;
    /** @var \SplObjectStorage<\Dom\Element, true> The elements of the document when the policies were last applied */
    public \SplObjectStorage $elements;
    /** @var list<\Dom\Element> */
    public array $frames = [];
    /** @var \SplObjectStorage<\Dom\Element, Density> */
    public \SplObjectStorage $densities;

    public function __construct(
        public Density $inheritedDensity,
    ) {
        $this->controls = new ControlStyles();
        $this->elements = new \SplObjectStorage();
        $this->densities = new \SplObjectStorage();
    }

    public function apply(RenderSession $session, bool $controls): void
    {
        $elements = iterator_to_array($session->getComposedElements(), false);
        $this->controls->synchronize($session, $controls, $elements);
        $this->elements = new \SplObjectStorage();
        $this->densities = new \SplObjectStorage();
        $this->frames = [];
        foreach ($elements as [$element, $parent]) {
            if (!$session->containsElement($element)) {
                continue;
            }
            $this->elements[$element] = true;
            if ('iframe' === $element->localName) {
                $this->frames[] = $element;
            }
            $inherited = null === $parent ? $this->inheritedDensity : ($this->densities[$parent] ?? $this->inheritedDensity);
            $density = Density::tryFrom($element->getAttribute('data-density') ?? '') ?? $inherited;
            $this->densities[$element] = $density;
            $session->setState($element, 'condensed', Density::Condensed === $density);
            if ($session->containsElement($element)) {
                $session->setState($element, 'regular', Density::Regular === $density);
            }
        }
    }
}
