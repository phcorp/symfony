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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NativeOpenStateTest extends TestCase
{
    #[DataProvider('provideElements')]
    public function testNativeOpenAttributeMatchesOnlyEligibleHtmlElements(string $tag, bool $matches)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>:open{color:red}:not(:open){color:blue}</style><'.$tag.' id="target" open>Text</'.$tag.'>', new RenderingContext(300, 200));
        $element = $session->getDocument()->getElementById('target');
        $this->assertSame($matches ? 'red' : 'blue', $session->render()->getComputedStyle($element)['color']);
        $element->removeAttribute('open');
        $this->assertSame('blue', $session->render()->getComputedStyle($element)['color']);
        $element->setAttribute('open', '');
        $this->assertSame($matches ? 'red' : 'blue', $session->render()->getComputedStyle($element)['color']);
    }

    public function testForeignElementsWithHtmlLocalNamesDoNotMatchOpen()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>:open{color:red}:not(:open){color:blue}</style><svg><g id="target" open></g></svg>', new RenderingContext(300, 200));
        $document = $session->getDocument();
        $element = $document->createElementNS('http://www.w3.org/2000/svg', 'details');
        $element->setAttribute('open', '');
        $document->getElementById('target')->appendChild($element);
        $this->assertSame('blue', $session->render()->getComputedStyle($element)['color']);
    }

    public static function provideElements(): iterable
    {
        yield 'details' => ['details', true];
        yield 'dialog' => ['dialog', true];
        yield 'ordinary element' => ['div', false];
    }
}
