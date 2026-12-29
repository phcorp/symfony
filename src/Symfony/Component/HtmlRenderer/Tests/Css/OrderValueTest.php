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

final class OrderValueTest extends TestCase
{
    #[DataProvider('orders')]
    public function testComputedOrderDrivesBothFlexAndGrid(string $value, string $expected, string $display)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}main{display:'.$display.';grid-template-columns:8px 8px}#a{order:'.$value.'}#b{order:1}</style><main><span id="a">A</span><span id="b">B</span></main>');
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(160, 160));
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $this->assertSame($expected, $result->getComputedStyle($a)['order'] ?? '0');
        $this->assertSame((int) $expected <= 1, $result->getBounds($a)[0]->x < $result->getBounds($b)[0]->x);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function orders(): iterable
    {
        foreach (['flex', 'grid'] as $display) {
            foreach (['calc(5 - 3)' => '2', 'round(-0.6)' => '-1', 'calc(1ch)' => '0', '1.5' => '0', 'calc(1.5)' => '2', 'calc(-1.5)' => '-1', 'calc(2 / 2)' => '1', '999999999999' => '2147483647', '-999999999999' => '-2147483648', 'calc(infinity)' => '2147483647', 'calc(NaN)' => '0'] as $value => $expected) {
                yield $display.' '.$value => [(string) $value, $expected, $display];
            }
        }
    }

    public function testInvalidLaterDeclarationsPreserveTheEarlierInteger()
    {
        $result = new HtmlRenderer()->render('<!doctype html><p id="a" style="order:7;order:calc(1ch)">A</p><p id="b" style="order:8;order:1.5">B</p>', new RenderingContext(160, 160));
        foreach (['a' => '7', 'b' => '8'] as $id => $expected) {
            $this->assertSame($expected, $result->getComputedStyle($result->getDocument()->getElementById($id))['order']);
        }
    }

    public function testResolvedVariablesAndInheritanceUseComputedIntegers()
    {
        $result = new HtmlRenderer()->render('<!doctype html><div style="order:calc(3 * 2)"><p id="a" style="order:inherit">A</p><p id="b" style="--n:2;order:calc(var(--n) - 3)">B</p><p id="c" style="--n:blue;order:3;order:var(--n)">C</p></div>', new RenderingContext(160, 160));
        foreach (['a' => '6', 'b' => '-1', 'c' => '0'] as $id => $expected) {
            $this->assertSame($expected, $result->getComputedStyle($result->getDocument()->getElementById($id))['order'] ?? '0');
        }
    }

    public function testSupportsUsesTheSameOrderGrammarAsDeclarations()
    {
        foreach (['calc(5 - 3)' => 'yes', 'round(-0.6)' => 'yes', 'calc(1ch)' => 'no', '1.5' => 'no'] as $value => $expected) {
            $result = new HtmlRenderer()->render('<!doctype html><style>p{--supported:no}@supports(order:'.$value.'){p{--supported:yes}}</style><p>A</p>', new RenderingContext(160, 160));
            $this->assertSame($expected, $result->getComputedStyle($result->getDocument()->querySelector('p'))['--supported']);
        }
    }

    public function testMathOrderTransitionsRetainFractionalTimeAndOldFrames()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><div id="a" style="order:calc(0);transition:order 1s linear">A</div>', new RenderingContext(160, 160));
        $element = $session->getDocument()->getElementById('a');
        $session->render();
        $element->setAttribute('style', 'order:calc(4);transition:order 1s linear');
        $session->render();
        $session->advance(.25);
        $first = $session->render();
        $this->assertSame('1', $first->getComputedStyle($element)['order']);
        $session->advance(.5);
        $this->assertSame('3', $session->render()->getComputedStyle($element)['order']);
        $this->assertSame('1', $first->getComputedStyle($element)['order']);
    }
}
