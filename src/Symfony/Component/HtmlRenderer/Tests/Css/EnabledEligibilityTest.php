<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EnabledEligibilityTest extends TestCase
{
    #[DataProvider('provideElements')]
    public function testOnlyEligibleHtmlElementsHaveEnabledOrDisabledState(string $html, float $opacity)
    {
        $session = new HtmlRenderer()->createSession('<style>:enabled{opacity:.4}:disabled{opacity:.6}</style>'.$html, new RenderingContext(300, 200, null, null, null, null, [], ''));
        $element = $session->getDocument()->querySelector('#target');
        $source = $session->getDocument()->saveHtml();
        $this->assertSame($opacity, (float) ($session->render()->getComputedStyle($element)['opacity'] ?? 1));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function provideElements(): iterable
    {
        foreach (['p', 'div', 'a', 'form', 'label', 'legend', 'summary', 'span'] as $tag) {
            yield $tag => ['<'.$tag.' id="target">Text</'.$tag.'>', 1.0];
            yield $tag.' with irrelevant disabled attribute' => ['<'.$tag.' id="target" disabled>Text</'.$tag.'>', 1.0];
        }
        foreach (['button', 'input', 'select', 'textarea', 'fieldset', 'option', 'optgroup'] as $tag) {
            yield $tag.' enabled' => ['<'.$tag.' id="target"></'.$tag.'>', 0.4];
            yield $tag.' disabled' => ['<'.$tag.' id="target" disabled></'.$tag.'>', 0.6];
        }
    }

    public function testForeignElementWithAControlNameIsNotAnHtmlControl()
    {
        $session = new HtmlRenderer()->createSession('<style>:enabled{opacity:.4}:disabled{opacity:.6}</style>', new RenderingContext(300, 200, null, null, null, null, [], ''));
        $element = $session->getDocument()->createElementNS('urn:test', 'button');
        $session->getDocument()->body->appendChild($element);
        $this->assertSame(1.0, (float) ($session->render()->getComputedStyle($element)['opacity'] ?? 1));
        $element->setAttribute('disabled', '');
        $this->assertSame(1.0, (float) ($session->render()->getComputedStyle($element)['opacity'] ?? 1));
    }

    public function testScrollButtonsRetainTheirOwnEnabledState()
    {
        $selector = Selector::parse('.port::scroll-button(up):enabled');
        $this->assertSame('.port:not([data-html-renderer-state~="scroll-button-up-disabled"])', $selector->native);
        $this->assertSame('scroll-button(up)', $selector->pseudoElement);
        $selector = Selector::parse('.port::scroll-button(up):disabled');
        $this->assertSame('.port[data-html-renderer-state~="scroll-button-up-disabled"]', $selector->native);
    }
}
