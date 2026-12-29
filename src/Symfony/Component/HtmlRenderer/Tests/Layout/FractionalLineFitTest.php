<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;
use Symfony\Component\HtmlRenderer\RenderingContext;

/**
 * A shrink-to-fit box is as wide as its content added up, and its lines must hold that content again: the line
 * subtracts positions from that sum, which rounds apart at fractional font sizes, and it places the words of a text
 * one by one, which a shaper measures wider than the whole text.
 */
final class FractionalLineFitTest extends TestCase
{
    #[DataProvider('provideShrinkToFitBoxes')]
    public function testContentOfAShrinkToFitBoxStaysOnOneLine(string $fontSize, string $boxStyle)
    {
        $html = '<!doctype html><body style="margin:0;font-size:'.$fontSize.'"><div id=x style="'.$boxStyle.'"><span>Edit </span>it</div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(390, 300));
        $document = $result->getDocument();
        $box = $result->getBounds($document->getElementById('x'))[0];
        $span = $result->getBounds($document->querySelector('span'))[0];
        $text = $result->getBounds($document->getElementById('x')->lastChild)[0];

        $line = (new HtmlRenderer())->render('<!doctype html><body style="margin:0;font-size:'.$fontSize.'"><div id=x style="'.$boxStyle.'">x</div>', new RenderingContext(390, 300));

        $this->assertSame($span->y, $text->y);
        $this->assertEqualsWithDelta($line->getBounds($line->getDocument()->getElementById('x'))[0]->height, $box->height, 1e-9);
    }

    public static function provideShrinkToFitBoxes(): iterable
    {
        foreach (['13.333333px', '13.333333333px'] as $fontSize) {
            foreach (['float:left', 'display:inline-block', 'position:absolute', 'width:max-content', 'width:fit-content', 'display:inline-block;padding:0 6px;border:2px solid'] as $box) {
                yield $fontSize.' '.$box => [$fontSize, $box];
            }
        }
    }

    public function testItemsOfAShrinkToFitWrappingFlexContainerStayOnOneLine()
    {
        $html = '<!doctype html><body style="margin:0;font-size:9.3px"><div id=x style="float:left;display:flex;flex-wrap:wrap;column-gap:.1px"><span>Edit </span><span>it</span><span>xyz</span><span id=last>abc</span></div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(390, 300));
        $document = $result->getDocument();

        $this->assertSame(0.0, $result->getBounds($document->getElementById('last'))[0]->y);
    }

    #[DataProvider('provideKernedTexts')]
    public function testWordsOfAShrinkToFitBoxStayOnOneLineWhenTheirTextIsNarrowerThanTheWords(string $content)
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                // Each space kerns with the word it touches, which words measured apart lose
                $width = mb_strlen($text) * $font->size / 2 - .01 * preg_match_all('/(?<=\S) |(?<! ) (?=\S)/', $text);

                return new TextMetrics(max(0.0, $width), $font->size * .8, $font->size * .2);
            }
        };
        $html = '<!doctype html><body style="margin:0;font-size:16px"><div id=x style="float:left">'.$content.'</div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(390, 300, $measurer));
        $document = $result->getDocument();
        $box = $result->getBounds($document->getElementById('x'))[0];

        $this->assertSame(19.203125, $box->height);
        $top = $result->getBounds($document->getElementById('x')->firstChild)[0]->y;
        foreach ($document->getElementById('x')->childNodes as $node) {
            foreach ($result->getBounds($node) as $bounds) {
                $this->assertSame($top, $bounds->y);
                $this->assertLessThanOrEqual($box->width + .02, $bounds->x + $bounds->width);
            }
        }
    }

    public static function provideKernedTexts(): iterable
    {
        yield 'space after an element' => ['<span>the</span> file'];
        yield 'words after an element' => ['<span>the</span> file is here'];
        yield 'words between elements' => ['<b>Open</b> <span>the</span> file <i>now</i>'];
    }

    public function testPartsSizedByTheirBoxStillWrap()
    {
        // In quirks mode, the alternative text of a broken image is laid out in parts as wide as the image, not their text
        $image = '<img alt="alt text" usemap="#m" width="20" height="10">';
        $result = (new HtmlRenderer())->render('<div style="width:59px;line-height:6px">'.$image.'<b>'.$image.'</b>'.$image.'</div>', new RenderingContext(240, 160));
        $rects = $result->getBounds($result->getDocument()->querySelectorAll('img')[2]);

        $this->assertSame(8.0, end($rects)->x);
    }

    public function testOverflowAllowsOnlyRoundoff()
    {
        $this->assertFalse(LayoutUnits::overflows(46.6666655, 46.66666549999999));
        $this->assertFalse(LayoutUnits::overflows(13.333333, 46.66666549999999 - 33.3333325));
        $this->assertTrue(LayoutUnits::overflows(13.3334, 13.3333));
        $this->assertTrue(LayoutUnits::overflows(1e-6, 0.0));
        $this->assertTrue(LayoutUnits::overflows(2e-12, 1e-12));
        $this->assertFalse(LayoutUnits::overflows(1e-12, 1e-12));
    }
}
