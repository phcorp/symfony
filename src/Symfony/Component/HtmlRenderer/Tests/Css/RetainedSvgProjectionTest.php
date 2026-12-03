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
        self::assertSame('green', $styles[$document->querySelector('#a')]['fill']);
        self::assertSame('red', $styles[$document->querySelector('#b')]['fill']);
        self::assertSame($before, $document->saveXml());
        $document->querySelector('#b')->setAttribute('style', 'fill:blue');
        $styles = $resolver->resolve($document, 640, 384, [], null, 0, null, $stylesheet);
        self::assertSame('blue', $styles[$document->querySelector('#b')]['fill']);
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
        self::assertNotNull($svg);
        $rect = $svg->querySelector('rect');
        $result = $session->render();
        self::assertSame('red', $result->getComputedStyle($rect)['fill']);
        self::assertSame($source, $document->saveHtml());
        self::assertSame($document, $rect->ownerDocument);
        self::assertSame($result, $session->render());
    }

    public function testForeignProjectionKeepsAuthoredInheritanceAndRelativePaintColors()
    {
        $document = \Dom\XMLDocument::createFromString('<svg xmlns="http://www.w3.org/2000/svg"><g color="red"><rect id="a" fill="currentColor"/><rect id="b" style="color:currentColor" fill="currentColor"/></g><rect id="plain" fill="currentColor"/><rect id="initial" style="color:initial"/></svg>');
        $resolver = new StyleResolver();
        $source = $document->saveXml();
        $styles = $resolver->resolve($document, 640, 384);
        foreach (['a', 'b'] as $id) {
            $style = $styles[$document->querySelector('#'.$id)];
            self::assertSame('red', $style['color']);
            self::assertSame('currentColor', $style['fill']);
        }
        $plain = $document->querySelector('#plain');
        self::assertSame('currentColor', $styles[$plain]['fill']);
        self::assertSame('#000000', $styles[$plain]['color']);
        self::assertArrayNotHasKey('color', $resolver->getCascadeRecord($plain)['declarations']);
        $initial = $document->querySelector('#initial');
        self::assertSame('#000000', $styles[$initial]['color']);
        self::assertSame('initial', $resolver->getCascadeRecord($initial)['cascaded']['color']);
        self::assertSame($source, $document->saveXml());
    }

    public function testNativeSvgClassesFollowSourceEditsAndViewportChanges()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.selected rect{fill:red}@media(min-width:50ch){.selected rect{fill:blue}}</style><svg id="s" class="source" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>');
        $svg = $document->querySelector('#s');
        $rect = $svg->querySelector('rect');
        $svg->setAttribute('class', 'source selected');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 384));
        self::assertSame('red', $session->render()->getComputedStyle($rect)['fill']);
        $rect->setAttribute('height', '9');
        self::assertSame('red', $session->render()->getComputedStyle($rect)['fill']);
        $session->setContext(new RenderingContext(640, 384));
        self::assertSame('blue', $session->render()->getComputedStyle($rect)['fill']);
        $svg->setAttribute('fill', 'green');
        self::assertSame('green', $session->render()->getComputedStyle($svg)['fill']);
        $svg->setAttribute('class', 'source selected extra');
        $result = $session->render();
        self::assertSame('green', $result->getComputedStyle($svg)['fill']);
        self::assertSame('blue', $result->getComputedStyle($rect)['fill']);
        self::assertSame('green', $svg->getAttribute('fill'));
        self::assertSame($svg, $document->getElementById('s'));
        self::assertSame($rect, $svg->querySelector('rect'));
    }
}
