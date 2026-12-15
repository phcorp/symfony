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
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DocumentAnchorDefaultsTest extends TestCase
{
    #[DataProvider('provideSchemes')]
    public function testDefaultHtmlLinksKeepTheirOwnNamespaceAndPaint(string $scheme, string $color, bool $compiled)
    {
        $css = ':root{color-scheme:'.$scheme.'}#parent{color:rgb(210,30,10)}';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><div id="parent"><a id="link" href="/x">Link</a><a id="bare">Bare</a><svg><a id="svgLink" href="/x"><text>SVG</text></a><foreignObject><a id="inside" href="/x">Inside</a></foreignObject></svg></div>');
        $source = $document->saveHtml();
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 500, 300, [], null, 0, null, $compiled ? new ParsedStylesheet(new CssParser()->parse($css)) : null, null, [], null, true);
        foreach (['link', 'inside'] as $id) {
            $element = $document->querySelector('#'.$id);
            $this->assertSame('http://www.w3.org/1999/xhtml', $element->namespaceURI);
            $this->assertSame($color, $styles[$element]['color']);
            $this->assertSame('underline', $styles[$element]['text-decoration-line']);
            $this->assertSame('pointer', $styles[$element]['cursor']);
            $this->assertSame('user-agent', $resolver->getCascadeRecord($element)['declarations']['color']['origin']);
        }
        foreach (['bare', 'svgLink'] as $id) {
            $style = $styles[$document->querySelector('#'.$id)];
            $this->assertSame('#d21e0a', $style['color']);
            $this->assertSame('none', $style['text-decoration-line'] ?? 'none');
        }
        $prepared = $resolver->resolvePrepared(new Timeline(), 1);
        foreach ($document->querySelectorAll('a') as $element) {
            $this->assertSame($styles[$element], $prepared[$element]);
        }
        $result = new HtmlRenderer()->render($document, new RenderingContext(500, 300));
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'Link' === $op['text']));
        $this->assertCount(1, $texts);
        $this->assertSame($color, $texts[0]['color']);
        $this->assertSame('underline', $texts[0]['text-decoration-line']);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideSchemes(): iterable
    {
        foreach (['light' => '#0000ee', 'dark' => '#9e9eff'] as $scheme => $color) {
            foreach ([false, true] as $compiled) {
                yield [$scheme, $color, $compiled];
            }
        }
    }

    #[DataProvider('provideOverrides')]
    public function testAuthorColorAndDecorationKeepCascadePriority(string $declaration, string $color, string $decoration, string $cursor)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><div style="color:red"><a id="link" href="/x" style="'.$declaration.'">Link</a></div>', new RenderingContext(300, 100));
        $element = $session->getDocument()->getElementById('link');
        $style = $session->render()->getComputedStyle($element);
        $this->assertSame([$color, $decoration, $cursor], [$style['color'], $style['text-decoration-line'] ?? 'none', $style['cursor'] ?? 'auto']);
    }

    public static function provideOverrides(): iterable
    {
        yield ['color:lime;text-decoration:none;cursor:crosshair', 'lime', 'none', 'crosshair'];
        yield ['color:inherit', 'red', 'underline', 'pointer'];
        yield ['color:unset', 'red', 'underline', 'pointer'];
        yield ['all:unset', 'red', 'none', 'auto'];
        yield ['all:revert', '#0000ee', 'underline', 'pointer'];
    }

    public function testExplicitCustomUserAgentStillControlsBothNamespaces()
    {
        $html = '<!doctype html><div style="color:red"><a id="link" href="/x">Link</a><svg><a id="svgLink" href="/x"><text>SVG</text></a></svg></div>';
        foreach (['' => ['red', 'none'], 'a[href]{color:lime;text-decoration:underline}' => ['lime', 'underline']] as $ua => $expected) {
            $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200, null, null, null, null, [], $ua));
            foreach (['link', 'svgLink'] as $id) {
                $style = $session->render()->getComputedStyle($session->getDocument()->getElementById($id));
                $this->assertSame($expected, [$style['color'], $style['text-decoration-line'] ?? 'none']);
            }
        }
    }

    public function testHrefMutationRecomputesDefaultLinkStyleOnTheSameElement()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><div style="color:red"><a id="link" href="/x">Link</a></div>', new RenderingContext(300, 100));
        $element = $session->getDocument()->getElementById('link');
        $first = $session->render();
        $this->assertSame('#0000ee', $first->getComputedStyle($element)['color']);
        $element->removeAttribute('href');
        $this->assertSame('red', $session->render()->getComputedStyle($element)['color']);
        $element->setAttribute('href', '/y');
        $this->assertSame('#0000ee', $session->render()->getComputedStyle($element)['color']);
        $this->assertSame('#0000ee', $first->getComputedStyle($element)['color']);
        $this->assertSame($element, $session->getDocument()->getElementById('link'));
    }
}
