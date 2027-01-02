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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

class SvgStyleTest extends TestCase
{
    public function testPresentationAttributesAndCssWideKeywordsUseTheNativeSvgNodes()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!DOCTYPE html><style>rect.reset{fill:initial;opacity:initial;visibility:initial}'
            .' rect.inherit{fill:unset} text.authored{font-size:11px}</style><svg color="red"><g fill="green">'
            .'<rect class="inherit"/><rect class="reset" fill="red" opacity=".2" visibility="hidden"/>'
            .'<rect class="current" fill="currentColor"/></g><text font-size="7">Small</text>'
            .'<text class="authored" font-size="7">Authored</text></svg>',
        );
        $source = $document->saveHtml();
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('green', $styles[$document->querySelector('.inherit')]['fill']);
        $this->assertSame('black', $styles[$document->querySelector('.reset')]['fill']);
        $this->assertSame('1', $styles[$document->querySelector('.reset')]['opacity']);
        $this->assertSame('visible', $styles[$document->querySelector('.reset')]['visibility']);
        $this->assertSame('red', $styles[$document->querySelector('.current')]['color']);
        $this->assertSame('7px', $styles[$document->querySelector('text')]['font-size']);
        $this->assertSame('11px', $styles[$document->querySelector('.authored')]['font-size']);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testPresentationAttributeValuesCannotInjectDeclarations()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><svg><rect fill="red;color:blue!important"/></svg><div fill="red"></div>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $this->assertSame('#000000', $styles[$document->querySelector('rect')]['color']);
        $this->assertArrayNotHasKey('fill', $styles[$document->querySelector('div')]);
    }

    public function testMarkerShorthandResetsInheritedLonghandsBeforeCascadeCompetition()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>g{marker:url(#tip)}path{marker:none;marker-end:url(#end)}path.reset{marker-start:url(#start);marker:none}</style><svg><g><path/><path class="reset"/></g></svg>');
        $styles = new StyleResolver()->resolve($document, 400, 200);
        $first = $styles[$document->querySelector('path')];
        $this->assertSame('none', $first['marker-start']);
        $this->assertSame('none', $first['marker-mid']);
        $this->assertSame('url(#end)', $first['marker-end']);
        $reset = $styles[$document->querySelector('.reset')];
        foreach (['marker-start', 'marker-mid', 'marker-end'] as $property) {
            $this->assertSame('none', $reset[$property]);
        }
    }

    public function testNativeXmlSvgDocumentUsesTheSameCascadeAndPreservesRootIdentity()
    {
        $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg" color="red"><style>:root{--paint:green}rect{fill:var(--paint)}text{font-size:11px}</style><g stroke="blue"><rect fill="black"/><text font-size="7">Text</text></g></svg>');
        $source = $document->saveXml();
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 400, 200);
        $this->assertSame('green', $styles[$document->querySelector('rect')]['fill']);
        $this->assertSame('blue', $styles[$document->querySelector('rect')]['stroke']);
        $this->assertSame('red', $styles[$document->documentElement]['color']);
        $this->assertSame('11px', $styles[$document->querySelector('text')]['font-size']);
        $this->assertSame($source, $document->saveXml());
    }

    public function testCaseSensitiveSvgNamesMatchWithinXmlAndMixedHtmlDocuments()
    {
        $xml = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><style>feFlood{flood-color:red}feflood{stroke:blue}</style><filter><feFlood/></filter></svg>');
        $styles = new StyleResolver()->resolve($xml, 400, 200);
        $flood = $xml->querySelector('feFlood');
        $this->assertSame('red', $styles[$flood]['flood-color']);
        $this->assertArrayNotHasKey('stroke', $styles[$flood]);
        $html = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>DIV.outer feFlood{flood-color:red}div FEFLOOD{stroke:blue}DIV > P{color:green}</style><div class="outer"><div><svg><filter><feFlood data-html-renderer-html=""/></filter></svg></div><p>HTML</p></div>');
        \Symfony\Component\HtmlRenderer\Vector\SvgNames::normalize($html->querySelector('svg'));
        $source = $html->saveHtml();
        $styles = new StyleResolver()->resolve($html, 400, 200);
        $flood = $html->querySelector('feFlood');
        $this->assertSame('red', $styles[$flood]['flood-color']);
        $this->assertArrayNotHasKey('stroke', $styles[$flood]);
        $this->assertSame('green', $styles[$html->querySelector('p')]['color']);
        $this->assertSame($source, $html->saveHtml());
    }
}
