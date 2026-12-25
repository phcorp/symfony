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

final class LengthGrammarTest extends TestCase
{
    #[DataProvider('lengths')]
    public function testDefaultCssLengthGrammarKeepsEarlierValidDeclarations(string $value, float $width, string $supported)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}#probe{width:20px;width:'.$value.';--supports:no}@supports(width:'.$value.'){#probe{--supports:yes}}</style><p id="probe">A</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(160, 160));
        $element = $document->getElementById('probe');
        $this->assertSame($width, $result->getBounds($element)[0]->width);
        $this->assertSame($supported, $result->getComputedStyle($element)['--supports']);
    }

    public function testUnitlessSyntaxRequiresAnExplicitContextPolicy()
    {
        $html = '<!doctype html><style>html,body,p{margin:0}p{width:20px;width:3;--supported:no}@supports(width:3){p{--supported:yes}}</style><p id="probe">A</p>';
        $context = new RenderingContext(160, 160, null, null, null, null, [], null, [], null, null, null, true);
        $session = new HtmlRenderer()->createSession($html, $context);
        $element = $session->getDocument()->getElementById('probe');
        $this->assertSame(3.0, $session->render()->getBounds($element)[0]->width);
        $this->assertSame('yes', $session->render()->getComputedStyle($element)['--supported']);
        $session->setContext($context->withViewport(320, 160));
        $this->assertSame(3.0, $session->render()->getBounds($element)[0]->width);
        $session->setContext(new RenderingContext(320, 160, $context->textMeasurer, $context->resourceLoader, $context->layoutMetrics, $context->defaultFont, $context->mediaFeatures, $context->userAgentStylesheet, $context->colors, $context->hyphenator, $context->replacedContentResolver, $context->colorLookup));
        $this->assertSame(20.0, $session->render()->getBounds($element)[0]->width);
        $this->assertSame('no', $session->render()->getComputedStyle($element)['--supported']);
        $session->setContext($context);
        $this->assertSame(3.0, $session->render()->getBounds($element)[0]->width);
    }

    public function testInvalidComputedLengthDoesNotRestoreEarlierDeclaration()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0}p{--length:3;width:20px;width:var(--length)}</style><p>A</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(160, 160));
        $this->assertSame(160.0, $result->getBounds($document->querySelector('p'))[0]->width);
    }

    #[DataProvider('lengthProperties')]
    public function testLengthGrammarAlsoAppliesToShorthandsAndResolvedValues(string $property, string $valid, string $invalid, string $longhand)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}#probe{border-style:solid;'.$property.':'.$valid.';'.$property.':'.$invalid.'}</style><div id="probe">A</div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(160, 160));
        $this->assertSame($valid, $result->getComputedStyle($document->getElementById('probe'))[$longhand]);
    }

    public static function lengthProperties(): iterable
    {
        yield 'width' => ['width', '20px', '3', 'width'];
        yield 'height' => ['height', '20px', '3', 'height'];
        yield 'padding' => ['padding', '20px', '3', 'padding-left'];
        yield 'margin' => ['margin', '20px', '3', 'margin-left'];
        yield 'border width' => ['border-width', '20px', '3', 'border-left-width'];
        yield 'gap' => ['gap', '20px', '3', 'column-gap'];
        yield 'logical padding' => ['padding-inline', '20px', '3', 'padding-left'];
        yield 'shorthand length math' => ['padding', '20px', 'calc(1px + 2)', 'padding-left'];
    }

    #[DataProvider('svgLengths')]
    public function testSvgAttributesAndInlineStylesRetainTheirPrimitiveLengthGrammar(string $value, string $inlineSize, string $sheetSize)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>text.sheet{font-size:20px;font-size:'.$value.'}#html{font-size:20px;font-size:'.$value.'}</style><svg><text id="attribute" font-size="7">A</text><text id="inline" style="--length:3;font-size:20px;font-size:'.$value.'">B</text><text id="sheet" class="sheet">C</text></svg><div id="html">D</div>');
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(160, 160));
        $this->assertSame('7px', $result->getComputedStyle($document->getElementById('attribute'))['font-size']);
        $this->assertSame($inlineSize, $result->getComputedStyle($document->getElementById('inline'))['font-size']);
        $this->assertSame($sheetSize, $result->getComputedStyle($document->getElementById('sheet'))['font-size']);
        $this->assertSame($sheetSize, $result->getComputedStyle($document->getElementById('html'))['font-size']);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function svgLengths(): iterable
    {
        yield 'primitive' => ['3', '3px', '20px'];
        yield 'zero' => ['0', '0px', '0px'];
        yield 'numeric math' => ['calc(1 + 2)', '20px', '20px'];
        yield 'mixed math' => ['calc(1px + 2)', '20px', '20px'];
        yield 'length factor' => ['calc(2 * 3px)', '6px', '6px'];
    }

    public function testSvgInlineCustomLengthsRetainTheirDeclaringGrammar()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>text.sheet{--length:3;font-size:20px;font-size:var(--length)}</style><svg><text id="inline" style="--length:3;font-size:20px;font-size:var(--length)">A</text><text class="sheet">B</text></svg>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(160, 160));
        $this->assertSame('3px', $result->getComputedStyle($document->getElementById('inline'))['font-size']);
        $this->assertSame('16px', $result->getComputedStyle($document->querySelector('.sheet'))['font-size']);
    }

    public static function lengths(): iterable
    {
        yield 'nonzero unitless' => ['3', 20.0, 'no'];
        yield 'unitless zero' => ['0', 0.0, 'yes'];
        yield 'mixed number and length' => ['calc(1px + 2)', 20.0, 'no'];
        yield 'numeric math is not a length' => ['calc(1 + 2)', 20.0, 'no'];
        yield 'length factor' => ['calc(2 * 3px)', 6.0, 'yes'];
        yield 'length sum' => ['calc(1px + 2px)', 3.0, 'yes'];
    }
}
