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

final class RetainedSvgProjectionTest extends TestCase
{
    public function testForeignSnapshotUsesNativeInheritanceAndRefreshesForSourceMutations()
    {
        $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><g fill="green"><rect id="a" style="fill:unset"/></g><rect id="b"/></svg>');
        $stylesheet = new ParsedStylesheet((new CssParser())->parse(':root{--paint:red}#b{fill:var(--paint)}'));
        $resolver = new StyleResolver();
        $before = $document->saveXml();
        $styles = $resolver->resolve($document, 640, 384, [], null, 0, null, $stylesheet);
        $this->assertSame('green', $styles[$document->querySelector('#a')]['fill']);
        $this->assertSame('red', $styles[$document->querySelector('#b')]['fill']);
        $this->assertSame($before, $document->saveXml());
        $document->querySelector('#b')->setAttribute('style', 'fill:blue');
        $styles = $resolver->resolve($document, 640, 384, [], null, 0, null, $stylesheet);
        $this->assertSame('blue', $styles[$document->querySelector('#b')]['fill']);
    }

    public function testRegisteredSvgKeepsOwnedShadowStylesheetScopes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>rect{fill:blue}</style><div><template shadowrootmode="open"><style>rect{fill:red}</style><svg id="s" width="40" height="16"><rect width="40" height="16"/></svg></template></div>');
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 384));
        $svg = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('s' === $element->getAttribute('id')) {
                $svg = $element;
            }
        }
        $this->assertNotNull($svg);
        $rect = $svg->querySelector('rect');
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($rect)['fill']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($document, $rect->ownerDocument);
        $this->assertSame($result, $session->render());
    }

    public function testForeignProjectionKeepsAuthoredInheritanceAndRelativePaintColors()
    {
        $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><g color="red"><rect id="a" fill="currentColor"/><rect id="b" style="color:currentColor" fill="currentColor"/></g><rect id="plain" fill="currentColor"/><rect id="initial" style="color:initial"/></svg>');
        $resolver = new StyleResolver();
        $source = $document->saveXml();
        $styles = $resolver->resolve($document, 640, 384);
        foreach (['a', 'b'] as $id) {
            $style = $styles[$document->querySelector('#'.$id)];
            $this->assertSame('red', $style['color']);
            $this->assertSame('currentColor', $style['fill']);
        }
        $plain = $document->querySelector('#plain');
        $this->assertSame('currentColor', $styles[$plain]['fill']);
        $this->assertSame('#000000', $styles[$plain]['color']);
        $this->assertArrayNotHasKey('color', $resolver->getCascadeRecord($plain)['declarations']);
        $initial = $document->querySelector('#initial');
        $this->assertSame('#000000', $styles[$initial]['color']);
        $this->assertSame('initial', $resolver->getCascadeRecord($initial)['cascaded']['color']);
        $this->assertSame($source, $document->saveXml());
    }

    public function testNativeSvgClassesFollowSourceEditsAndViewportChanges()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.selected rect{fill:red}@media(min-width:50ch){.selected rect{fill:blue}}</style><svg id="s" class="source" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>');
        $svg = $document->querySelector('#s');
        $rect = $svg->querySelector('rect');
        $svg->setAttribute('class', 'source selected');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 384));
        $this->assertSame('red', $session->render()->getComputedStyle($rect)['fill']);
        $rect->setAttribute('height', '9');
        $this->assertSame('red', $session->render()->getComputedStyle($rect)['fill']);
        $session->setContext(new RenderingContext(640, 384));
        $this->assertSame('blue', $session->render()->getComputedStyle($rect)['fill']);
        $svg->setAttribute('fill', 'green');
        $this->assertSame('green', $session->render()->getComputedStyle($svg)['fill']);
        $svg->setAttribute('class', 'source selected extra');
        $result = $session->render();
        $this->assertSame('green', $result->getComputedStyle($svg)['fill']);
        $this->assertSame('blue', $result->getComputedStyle($rect)['fill']);
        $this->assertSame('green', $svg->getAttribute('fill'));
        $this->assertSame($svg, $document->getElementById('s'));
        $this->assertSame($rect, $svg->querySelector('rect'));
    }
}
