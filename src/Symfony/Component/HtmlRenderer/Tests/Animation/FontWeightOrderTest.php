<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class FontWeightOrderTest extends TestCase
{
    public function testSessionAndStaticComputedStyleOrderAreIdenticalWithoutAnimation()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="p">X</p>');
        $context = new RenderingContext(100, 100);
        $renderer = new HtmlRenderer();
        $session = $renderer->render($document, $context);
        $direct = (new RenderingFrame())->compute($document, $context, []);
        foreach ($document->querySelectorAll('*') as $element) {
            $this->assertSame($direct->getComputedStyle($element), $session->getComputedStyle($element));
        }
    }

    public function testAnAnimatedRootWeightIsNotRemovedWithTheInjectedDefault()
    {
        $session = (new HtmlRenderer())->createSession('<style>@keyframes weight{from{font-weight:normal}to{font-weight:bold}}html{animation:weight 1s linear both}</style><p>X</p>', new RenderingContext(100, 100));
        $session->render();
        $session->advance(.4);
        $this->assertSame('520', $session->render()->getComputedStyle($session->getDocument()->documentElement)['font-weight']);
    }

    public function testPrincipalAndPseudoRecordMapsKeepTheirStaticInsertionOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p::before{content:"X";font-size:initial;font-weight:initial}</style><p id="p">Y</p>');
        $plain = new StyleResolver(new ResourceLoader());
        $session = new StyleResolver(new ResourceLoader());
        $plain->resolve($document, 100, 100);
        $session->resolve($document, 100, 100, [], new Timeline());
        foreach ($document->querySelectorAll('*') as $element) {
            foreach (['computed', 'resolved', 'cascaded'] as $key) {
                $this->assertSame($plain->getCascadeRecord($element)[$key], $session->getCascadeRecord($element)[$key]);
            }
        }
        $element = $document->getElementById('p');
        $this->assertSame($plain->getPseudoStyle($element, 'before'), $session->getPseudoStyle($element, 'before'));
        $this->assertSame($plain->getCascadeRecord($element, 'before')['computed'], $session->getCascadeRecord($element, 'before')['computed']);
    }
}
