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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class RetainedSelectorCascadeTest extends TestCase
{
    public function testInTheCascade()
    {
        $view = self::session(<<<'HTML'
            <style>
              :is(nav section, footer) p { color: #ff0000 }
              :where(nav section) h2 { color: #0000ff }
              h2 { color: #111111 }
              :is(section:hover > div) p { color: #00ff00 }
            </style>
            <nav><section><div><p id="x">x</p></div><h2 id="h">h</h2></section></nav>
            <footer><div><p id="y">y</p></div></footer>
            <main><section id="s"><div><div><p id="z">z</p></div></div></section></main>
            HTML);
        $view->render();
        $this->assertSame('#ff0000', $view->render()->getComputedStyle($view->getDocument()->getElementById('x'))['color']);
        $this->assertSame('#ff0000', $view->render()->getComputedStyle($view->getDocument()->getElementById('y'))['color']);
        $this->assertSame('#111111', $view->render()->getComputedStyle($view->getDocument()->getElementById('h'))['color'], ':where() adds no specificity: the later rule wins.');
        $this->assertNoAuthorColor($view, $view->getDocument()->getElementById('z'));
        $target = $view->getDocument()->getElementById('z');
        $bounds = $view->render()->getBounds($target)[0];
        $this->assertSame($target, $view->handlePointerAt($bounds->x + 1, $bounds->y + 1));
        $view->render();
        $this->assertSame('#00ff00', $view->render()->getComputedStyle($view->getDocument()->getElementById('z'))['color'], 'A state inside :is() before a combinator.');
    }

    public function testAStateInAnAlternativeDoesNotKeepTheOthersFromMatching()
    {
        $view = self::session('<style>.a:is(:focus, .b) { color: #ff0000 } p:where(:checked, .c) { color: #00ff00 } .d:has(:hover, i) { color: #0000ff }</style><p id="x" class="a b">x</p><p id="y" class="c">y</p><p id="z" class="d"><i>z</i></p>');
        $view->render();
        $this->assertSame('#ff0000', $view->render()->getComputedStyle($view->getDocument()->getElementById('x'))['color'], 'No element is focused: .b matches.');
        $this->assertSame('#00ff00', $view->render()->getComputedStyle($view->getDocument()->getElementById('y'))['color']);
        $this->assertSame('#0000ff', $view->render()->getComputedStyle($view->getDocument()->getElementById('z'))['color']);
    }

    public function testSelectorsWithEscapesAreAlwaysQueried()
    {
        // The space ending an escape is not a combinator, nor is what follows an escaped quote a type
        $view = self::session('<style>#\31 st { color: #ff0000 } .\31 a { color: #00ff00 } [title="\"] b \""] { color: #0000ff }</style><p id="1st">x</p><p id="a" class="1a">y</p><p id="t" title=\'"] b "\'>z</p>');
        $view->render();
        $this->assertSame('#ff0000', $view->render()->getComputedStyle($view->getDocument()->getElementById('1st'))['color']);
        $this->assertSame('#00ff00', $view->render()->getComputedStyle($view->getDocument()->getElementById('a'))['color']);
        $this->assertSame('#0000ff', $view->render()->getComputedStyle($view->getDocument()->getElementById('t'))['color']);
    }

    public function testARuleMatchesOnceTheElementItNamesIsThere()
    {
        $view = self::session('<style>aside p { color: #ff0000 }</style><main><p id="p">p</p></main>');
        $view->render();
        $this->assertNoAuthorColor($view, $view->getDocument()->getElementById('p'));
        $other = self::session('<aside><p id="q">q</p></aside>');
        $aside = $view->getDocument()->importNode($other->getDocument()->querySelector('aside'), true);
        $view->getDocument()->body->append($aside);
        $view->render();
        $target = $view->getDocument()->getElementById('q');
        $this->assertInstanceOf(\Dom\Element::class, $target);
        $this->assertSame($aside, $target->parentElement);
        $this->assertSame('#ff0000', $view->render()->getComputedStyle($target)['color']);
    }

    private static function session(string $html): RenderSession
    {
        return new HtmlRenderer()->createSession($html, new RenderingContext(640, 480));
    }

    private function assertNoAuthorColor(RenderSession $session, \Dom\Element $element): void
    {
        $resolver = new StyleResolver();
        $resolver->resolve($session->getDocument(), 640, 480);
        $this->assertArrayNotHasKey('color', $resolver->getCascadeRecord($element)['declarations']);
        $this->assertSame('#000000', $session->render()->getComputedStyle($element)['color']);
    }
}
