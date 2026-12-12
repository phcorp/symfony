<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ReadingFlowGrammarTest extends TestCase
{
    public function testFlowKeywordsAreValidatedBeforeCascade()
    {
        $session = (new HtmlRenderer())->createSession('<style>#p{reading-flow:source-order;reading-flow:bogus;reading-order:3;reading-order:1.5}</style><div id="p"></div>', new RenderingContext(480, 320));
        $style = $session->render()->getComputedStyle($session->getDocument()->querySelector('#p'));
        $this->assertSame('source-order', $style['reading-flow']);
        $this->assertSame('3', $style['reading-order']);
    }

    public function testImplementedReadingGrammarSupportsQueries()
    {
        $this->assertTrue((new CssParser())->supports('(reading-flow:grid-columns)'));
        $this->assertFalse((new CssParser())->supports('(reading-flow:bogus)'));
        $this->assertTrue((new CssParser())->supports('(reading-order:calc(5 - 3))'));
        $this->assertFalse((new CssParser())->supports('(reading-order:1.5)'));
    }

    public function testAuthoredIntegerMathIsComputedAndAbsentPropertiesStayAbsent()
    {
        $session = (new HtmlRenderer())->createSession('<div id="plain"></div><div id="math" style="reading-order:calc(5 - 3)"></div>', new RenderingContext(480, 320));
        $result = $session->render();
        $this->assertSame('2', $result->getComputedStyle($session->getDocument()->querySelector('#math'))['reading-order']);
        $plain = $result->getComputedStyle($session->getDocument()->querySelector('#plain'));
        $this->assertArrayNotHasKey('reading-order', $plain);
        $this->assertArrayNotHasKey('reading-flow', $plain);
    }

    #[DataProvider('provideCssWideValues')]
    public function testCssWideValuesUseExistingInitialOmission(string $keyword, string $flow, string $order)
    {
        $session = (new HtmlRenderer())->createSession('<div style="reading-flow:source-order;reading-order:4"><div id="child" style="reading-flow:'.$keyword.';reading-order:'.$keyword.'"></div></div>', new RenderingContext(480, 320));
        $style = $session->render()->getComputedStyle($session->getDocument()->querySelector('#child'));
        $this->assertSame($flow, $style['reading-flow'] ?? 'normal');
        $this->assertSame($order, $style['reading-order'] ?? '0');
    }

    public static function provideCssWideValues(): iterable
    {
        yield 'initial' => ['initial', 'normal', '0'];
        yield 'inherit' => ['inherit', 'source-order', '4'];
        yield 'unset is not inherited' => ['unset', 'normal', '0'];
    }

    public function testAuthoredFlowKeywordsAreCaseInsensitive()
    {
        $session = (new HtmlRenderer())->createSession('<div id="p" style="reading-flow:SOURCE-ORDER"><button id="a"></button><button id="b" style="reading-order:-1"></button></div>', new RenderingContext(480, 320));
        $result = $session->render();
        $this->assertSame('source-order', $result->getComputedStyle($session->getDocument()->querySelector('#p'))['reading-flow']);
        $session->focusNext();
        $this->assertSame('b', $session->getFocusedElement()->id);
    }
}
