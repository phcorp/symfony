<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Vector\SvgDocument;

final class SvgControlCharactersTest extends TestCase
{
    public function testImportedSvgDropsOnlyCharactersXmlCannotRepresent()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="32" height="16"><g><rect width="32" height="16"/><text/></g></svg>');
        $svg = $document->querySelector('svg');
        $text = $document->querySelector('text');
        $forbidden = '';
        foreach (range(1, 31) as $byte) {
            if (!\in_array($byte, [9, 10, 13])) {
                $forbidden .= \chr($byte);
            }
        }
        $legal = "A\tB\nC\rD\u{009b}é😀";
        $text->textContent = $forbidden.$legal;
        $svg->setAttribute('data-value', $legal);
        $svg->setAttribute('data-invalid', $forbidden.$legal);
        $comment = $document->createComment($forbidden.'comment');
        $svg->appendChild($comment);
        $cdata = $document->adoptNode(\Dom\XMLDocument::createEmpty()->createCDATASection($forbidden.'cdata'));
        $svg->appendChild($cdata);
        $before = $document->saveHtml();
        $resource = ImageResource::fromSvg($svg);
        $this->assertNotNull($resource);
        $copy = SvgDocument::parse($resource->data);
        $this->assertNotNull($copy);
        $this->assertStringContainsString($legal, $resource->data);
        $this->assertSame(str_replace("\r", "\n", $legal), $copy->querySelector('text')->textContent);
        $this->assertSame($legal, $copy->getAttribute('data-value'));
        $this->assertNull($copy->getAttribute('data-invalid'));
        $this->assertSame($forbidden.$legal, $svg->getAttribute('data-invalid'));
        $this->assertSame('comment', $copy->lastChild->previousSibling->textContent);
        $this->assertSame('cdata', $copy->lastChild->textContent);
        $this->assertSame($text, $svg->querySelector('text'));
        $this->assertSame($comment, $svg->lastChild->previousSibling);
        $this->assertSame($cdata, $svg->lastChild);
        $this->assertSame($forbidden.$legal, $text->textContent);
        $this->assertSame($before, $document->saveHtml());
    }

    public function testSvgDisplayListKeepsAnsiRemainderAndSourceIdentity()
    {
        $document = \Dom\HTMLDocument::createFromString("<!doctype html><svg viewBox=\"0 0 320 64\" width=\"320\"><rect width=\"320\" height=\"64\" fill=\"#123456\"/><text x=\"8\" y=\"32\" fill=\"white\">A\x1b[2J\u{009b}31mB\x07C</text></svg>", \LIBXML_NOERROR);
        $svg = $document->querySelector('svg');
        $text = $document->querySelector('text');
        $before = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 64));
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(1, $operations);
        $copy = SvgDocument::parse($operations[0]['data']);
        $this->assertNotNull($copy);
        $this->assertSame("A[2J\u{009b}31mBC", $copy->querySelector('text')->textContent);
        $this->assertSame($svg, $document->querySelector('svg'));
        $this->assertSame($text, $document->querySelector('text'));
        $this->assertSame($before, $document->saveHtml());
    }

    public function testCleanupPrecedesExternalReferenceValidation()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="16" height="16"><rect width="16" height="16"/></svg>');
        $rect = $document->querySelector('rect');
        $rect->setAttribute('fill', "u\x07rl(https://example.org/paint)");
        $resource = ImageResource::fromSvg($document->querySelector('svg'), static fn (\Dom\Element $element): array => 'rect' === $element->localName ? ['stroke' => "u\x1brl(https://example.org/stroke)"] : []);
        $this->assertNotNull($resource);
        $this->assertNotNull(SvgDocument::parse($resource->data));
        $this->assertStringNotContainsString('example.org', $resource->data);
        $this->assertSame("u\x07rl(https://example.org/paint)", $rect->getAttribute('fill'));
    }

    public function testInvalidAttributesDoNotBecomeNewFunctionalValues()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="100" height="30"><rect width="20" height="20" fill="blue"/><use/></svg>');
        $rect = $document->querySelector('rect');
        $rect->setAttribute('width', "1\x012");
        $rect->setAttribute('fill', "r\x01ed");
        $rect->setAttribute('id', "r\x01ed");
        $document->querySelector('use')->setAttribute('href', "#r\x01ed");
        $before = $document->saveHtml();
        $resource = ImageResource::fromSvg($document->querySelector('svg'));
        $this->assertNotNull($resource);
        $this->assertSame(100.0, $resource->width);
        $this->assertSame(30.0, $resource->height);
        $copy = SvgDocument::parse($resource->data);
        $this->assertNotNull($copy);
        foreach (['width', 'fill', 'id'] as $name) {
            $this->assertNull($copy->querySelector('rect')->getAttribute($name));
        }
        $this->assertSame('20', $copy->querySelector('rect')->getAttribute('height'));
        $this->assertNull($copy->querySelector('use')->getAttribute('href'));
        $this->assertSame($before, $document->saveHtml());
    }

    public function testInvalidRootWidthKeepsTheExistingFallbackWithoutJoiningDigits()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg width="100" height="30"><rect width="20" height="20"/></svg>');
        $svg = $document->querySelector('svg');
        $svg->setAttribute('width', "1\x012");
        $before = $document->saveHtml();
        $resource = ImageResource::fromSvg($svg);
        $this->assertNotNull($resource);
        $this->assertSame(300.0, $resource->width);
        $this->assertNull(SvgDocument::parse($resource->data)->getAttribute('width'));
        $result = (new HtmlRenderer())->render($document, new RenderingContext(640, 100));
        $this->assertSame(300.0, $result->getBounds($svg)[0]->width);
        $this->assertSame("1\x012", $svg->getAttribute('width'));
        $this->assertSame($before, $document->saveHtml());
    }

    public function testImportedHtmlSvgKeepsAdjustedNamesAndSourceIdentity()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><svg viewBox="0 0 30 10"><defs><linearGradient id="paint"><stop offset="0"/></linearGradient></defs><rect width="30" height="10" fill="url(#paint)"/></svg>');
        $svg = $document->querySelector('svg');
        $gradient = $document->querySelector('linearGradient,lineargradient');
        $before = $document->saveHtml();
        $seen = [];
        $resource = ImageResource::fromSvg($svg, static function (\Dom\Element $element) use (&$seen): array {
            $seen[] = $element;

            return 'stop' === $element->localName ? ['stop-color' => 'blue'] : [];
        });
        $this->assertNotNull($resource);
        $this->assertSame(30.0, $resource->width);
        $this->assertSame(10.0, $resource->height);
        $copy = SvgDocument::parse($resource->data);
        $this->assertNotNull($copy);
        $this->assertSame('0 0 30 10', $copy->getAttribute('viewBox'));
        $this->assertCount(1, $copy->getElementsByTagName('linearGradient'));
        $this->assertSame('stop-color:blue;', $copy->querySelector('stop')->getAttribute('style'));
        $this->assertSame([$svg, ...iterator_to_array($svg->getElementsByTagName('*'), false)], $seen);
        $this->assertSame($gradient, $document->querySelector('linearGradient,lineargradient'));
        $this->assertSame($before, $document->saveHtml());
    }

    public function testRealXmlRetainsItsOriginalCase()
    {
        $source = '<svg xmlns="http://www.w3.org/2000/svg" width="30" height="10" viewbox="0 0 30 10"><lineargradient/></svg>';
        $svg = \Dom\XMLDocument::createFromString($source)->documentElement;
        $this->assertSame($source, ImageResource::fromSvg($svg)->data);
    }

    public function testOrdinarySvgBytesAreUnchanged()
    {
        $source = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><!--ok--><rect width="16" height="16" fill="red"/><text>é</text></svg>';
        $svg = \Dom\XMLDocument::createFromString($source)->documentElement;
        $this->assertSame($source, ImageResource::fromSvg($svg)->data);
    }
}
