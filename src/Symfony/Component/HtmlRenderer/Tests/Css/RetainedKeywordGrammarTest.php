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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedKeywordGrammarTest extends TestCase
{
    #[DataProvider('provideValues')]
    public function testKeywordValuesPreserveValidGrammarAndRejectInvalidOverrides(string $css, string $property, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="p" style="'.$css.'">X</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100));
        $this->assertSame($expected, $result->getComputedStyle($document->getElementById('p'))[$property] ?? null);
    }

    public static function provideValues(): iterable
    {
        yield ['width:AUTO', 'width', 'AUTO'];
        yield ['font-weight:700;font-weight:heavy', 'font-weight', '700'];
        yield ['font-style:italic;font-style:slanted', 'font-style', 'italic'];
        yield ['flex-direction:column;flex-direction:diagonal', 'flex-direction', 'column'];
        yield ['font-style:italic;font-style:oblique 100deg', 'font-style', 'italic'];
        yield ['font-style:italic;font-style:oblique calc(2)', 'font-style', 'italic'];
        yield ['font-style:oblique 10deg', 'font-style', 'oblique 10deg'];
        yield ['font-style:oblique calc(10deg + 10deg)', 'font-style', 'oblique 20deg'];
        yield ['font-style:oblique calc(100deg)', 'font-style', 'oblique 90deg'];
        yield ['font-style:oblique calc(NaN * 1deg)', 'font-style', 'normal'];
        yield ['font-weight:calc(1200)', 'font-weight', '1000'];
        yield ['font-weight:calc(NaN)', 'font-weight', '1'];
        yield ['font-weight:700;font-weight:1001', 'font-weight', '700'];
    }

    public function testSupportsUsesTheSameFontGrammar()
    {
        foreach ([['font-style', 'oblique calc(10deg + 10deg)', true], ['font-style', 'oblique calc(2)', false], ['font-style', 'slanted', false], ['font-weight', 'heavy', false], ['font-weight', 'calc(1200)', true], ['font-weight', '1001', false]] as [$property, $value, $expected]) {
            $this->assertSame($expected, new CssParser()->supports('('.$property.':'.$value.')'));
        }
    }

    public function testUppercaseAutoKeepsTheOriginalMarginAndItsUsedGeometry()
    {
        $session = new HtmlRenderer()->createSession('<div style="width:100px;direction:ltr"><div id="child" style="width:20px;height:10px;margin-left:AUTO"></div></div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $element = $session->getDocument()->querySelector('#child');
        $result = $session->render();
        $this->assertArrayHasKey('margin-left', $result->getComputedStyle($element));
        $this->assertSame('auto', strtolower($result->getComputedStyle($element)['margin-left']));
        $this->assertSame(80.0, $result->getBounds($element)[0]->x);
    }

    public function testLegacyWritingModeCanonicalizesBeforeLogicalEdges()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><p id="p" style="writing-mode:tb-rl;padding-block-start:2px;padding-inline-end:3px">X</p>', new RenderingContext(200, 100));
        $style = $session->render()->getComputedStyle($session->getDocument()->getElementById('p'));
        $this->assertSame('vertical-rl', $style['writing-mode']);
        $this->assertSame('2px', $style['padding-right']);
        $this->assertSame('3px', $style['padding-bottom']);
    }
}
