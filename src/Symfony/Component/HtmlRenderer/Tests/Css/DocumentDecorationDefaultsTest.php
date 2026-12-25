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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class DocumentDecorationDefaultsTest extends TestCase
{
    #[DataProvider('provideSchemes')]
    public function testDocumentMarkersUseLinkPaletteDecorationAndCursor(string $scheme, string $color)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>:root{color-scheme:'.$scheme.'}#s{height:8lh;overflow:auto;scroll-marker-group:after}#s::scroll-marker-group{color:gray}p{color:red}p::scroll-marker{content:attr(data-label)}</style><div id="s"><p id="origin" data-label="One">First</p></div>');
        $source = $document->saveHtml();
        $origin = $document->getElementById('origin');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 500, 500);
        $style = $resolver->getPseudoStyle($origin, 'scroll-marker');
        $this->assertSame($color, $style['color']);
        $this->assertSame('underline', $style['text-decoration-line']);
        $this->assertSame('pointer', $style['cursor']);
        $record = $resolver->getCascadeRecord($origin, 'scroll-marker');
        $this->assertSame('user-agent', $record['declarations']['color']['origin']);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(500, 500));
        $markers = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'One' === $op['text']));
        $this->assertCount(1, $markers);
        $this->assertSame($color, $markers[0]['color']);
        $this->assertSame('underline', $markers[0]['text-decoration-line']);
        $this->assertNotEmpty($result->getBounds($origin, 'scroll-marker'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideSchemes(): iterable
    {
        yield ['light', '#0000ee'];
        yield ['dark', '#9e9eff'];
    }

    #[DataProvider('provideInlineTags')]
    public function testInlineDocumentDecorationAppearsInActualPaint(string $tag, string $decoration)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="color:rgb(210,30,10)"><'.$tag.' id="decorated">Decorated</'.$tag.'><span id="plain">Plain</span></div>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(500, 200));
        $this->assertSame($decoration, $result->getComputedStyle($document->getElementById('decorated'))['text-decoration-line'] ?? 'none');
        $this->assertSame('none', $result->getComputedStyle($document->getElementById('plain'))['text-decoration-line'] ?? 'none');
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'Decorated' === $op['text']));
        $this->assertCount(1, $texts);
        $this->assertSame($decoration, $texts[0]['text-decoration-line']);
        $this->assertSame('#d21e0a', $texts[0]['color']);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideInlineTags(): iterable
    {
        yield ['u', 'underline'];
        yield ['ins', 'underline'];
        yield ['s', 'line-through'];
        yield ['del', 'line-through'];
        yield ['strike', 'line-through'];
    }

    #[DataProvider('provideOverrides')]
    public function testAuthorValuesAndCssWideKeywordsKeepTheirPriority(string $declaration, string $color, string $decoration, string $cursor)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#s{scroll-marker-group:after}p{color:red}p::scroll-marker{content:"One";'.$declaration.'}u,ins,s,del,strike{text-decoration:none}</style><div id="s"><p id="origin">First</p></div><u>U</u><ins>Ins</ins><s>S</s><del>Del</del><strike>Strike</strike>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 500, 500);
        $pseudo = $resolver->getPseudoStyle($document->getElementById('origin'), 'scroll-marker');
        $this->assertSame($color, $pseudo['color']);
        $this->assertSame($decoration, $pseudo['text-decoration-line'] ?? 'none');
        $this->assertSame($cursor, $pseudo['cursor'] ?? 'auto');
        foreach ($document->querySelectorAll('u,ins,s,del,strike') as $element) {
            $this->assertSame('none', $styles[$element]['text-decoration-line']);
        }
    }

    public static function provideOverrides(): iterable
    {
        yield ['color:cyan;text-decoration:none;cursor:crosshair', 'cyan', 'none', 'crosshair'];
        yield ['color:inherit', 'red', 'underline', 'pointer'];
        yield ['color:unset', 'red', 'underline', 'pointer'];
        yield ['color:revert', '#0000ee', 'underline', 'pointer'];
        yield ['all:unset', 'red', 'none', 'auto'];
        yield ['all:revert', '#0000ee', 'underline', 'pointer'];
    }

    public function testCustomUserAgentReplacesDocumentPolicy()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#s{scroll-marker-group:after}p{color:red}p::scroll-marker{content:"One"}</style><div id="s"><p id="origin">First</p></div><u>U</u><ins>Ins</ins><s>S</s><del>Del</del><strike>Strike</strike>');
        foreach (['' => ['red', 'none', 'auto'], '::scroll-marker{color:cyan;cursor:crosshair}' => ['cyan', 'none', 'crosshair']] as $ua => $expected) {
            $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], $ua);
            $styles = $resolver->resolve($document, 500, 500);
            $pseudo = $resolver->getPseudoStyle($document->getElementById('origin'), 'scroll-marker');
            $this->assertSame($expected, [$pseudo['color'], $pseudo['text-decoration-line'] ?? 'none', $pseudo['cursor'] ?? 'auto']);
            foreach ($document->querySelectorAll('u,ins,s,del,strike') as $element) {
                $this->assertSame('none', $styles[$element]['text-decoration-line'] ?? 'none');
            }
        }
    }
}
