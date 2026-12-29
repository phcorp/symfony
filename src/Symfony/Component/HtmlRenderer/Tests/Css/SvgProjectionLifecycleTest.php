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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;

final class SvgProjectionLifecycleTest extends TestCase
{
    public function testNativeDescendantsKeepTheirIdentityAcrossSourceAndStylesheetEdits()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>.hot rect{fill:red}.cool rect{fill:blue}</style><svg id="a" class="hot" viewBox="0 0 10 10"><rect width="10" height="10"/></svg><svg id="b" class="cool" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>', new RenderingContext(640, 384));
        $document = $session->getDocument();
        $a = $document->querySelector('#a rect');
        $b = $document->querySelector('#b rect');
        $source = $document->saveHtml();
        $first = $session->render();
        $this->assertSame('red', $first->getComputedStyle($a)['fill']);
        $this->assertSame('blue', $first->getComputedStyle($b)['fill']);
        $this->assertSame($first, $session->render());
        $this->assertSame($source, $document->saveHtml());
        $a->setAttribute('style', 'fill:green');
        $changed = $session->render();
        $this->assertSame('green', $changed->getComputedStyle($a)['fill']);
        $this->assertSame('blue', $changed->getComputedStyle($b)['fill']);
        $this->assertSame($a, $document->querySelector('#a rect'));
        $this->assertSame($b, $document->querySelector('#b rect'));
        $document->querySelector('style')->textContent .= '.cool rect{fill:purple}';
        $changed = $session->render();
        $this->assertSame('green', $changed->getComputedStyle($a)['fill']);
        $this->assertSame('purple', $changed->getComputedStyle($b)['fill']);
        $this->assertSame($a, $document->querySelector('#a rect'));
        $this->assertSame($b, $document->querySelector('#b rect'));
    }

    public function testForeignComputedStylesRetainOnlyTheCurrentTreeUntilReleased()
    {
        $resolver = new StyleResolver();
        $stylesheet = new ParsedStylesheet(new CssParser()->parse('rect{fill:red}'));
        $previousElement = null;
        foreach ([1, 2] as $index) {
            $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><rect id="r'.$index.'"/></svg>');
            $rect = $document->documentElement->firstElementChild;
            $styles = $resolver->resolve($document, 100, 100, [], null, 0, null, $stylesheet);
            $this->assertSame('red', $styles[$rect]['fill']);
            $documentReference = \WeakReference::create($document);
            $elementReference = \WeakReference::create($rect);
            unset($document, $rect, $styles);
            gc_collect_cycles();
            $this->assertNull($documentReference->get());
            $this->assertNotNull($elementReference->get());
            if (null !== $previousElement) {
                $this->assertNull($previousElement->get());
            }
            $previousElement = $elementReference;
        }
        $resolver->releaseComputedStyles();
        gc_collect_cycles();
        $this->assertNull($documentReference->get());
        $this->assertNull($elementReference->get());
    }

    public function testDetachedSvgResourcesUseTheirProvidedPaintWithoutChangingNativeNodes()
    {
        $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');
        $svg = $document->documentElement->cloneNode(true);
        $rect = $svg->firstElementChild;
        $source = $document->saveXml($svg);
        $seen = [];
        $image = ImageResource::fromSvg($svg, static function (\Dom\Element $node) use (&$seen): array {
            $seen[] = $node;

            return 'rect' === $node->localName ? ['fill' => 'red'] : [];
        });
        $this->assertNotNull($image);
        $this->assertStringContainsString('fill:red', $image->data);
        $this->assertContains($rect, $seen);
        $this->assertSame($rect, $svg->firstElementChild);
        $this->assertNull($svg->parentNode);
        $this->assertSame($document, $svg->ownerDocument);
        $this->assertSame($source, $document->saveXml($svg));
    }
}
