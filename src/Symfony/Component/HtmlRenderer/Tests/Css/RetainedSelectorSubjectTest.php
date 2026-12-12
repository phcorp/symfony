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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedSelectorSubjectTest extends TestCase
{
    public function testWhatRulesMayDeclareGoesBySubjects()
    {
        $css = <<<'CSS'
            .a .b, #x > span, div.c, :is(em, strong).d, section u, .Up, .e\:f, p + i, [data-x] s { display: block }
            .a .g, span.c { display: flex }
            .nav li { display: inline-block }
            .menu > .item { display: inline-block }
            .a
            .n { display: block }
            CSS;
        $document = \Dom\HTMLDocument::createFromString(<<<'HTML'
            <!doctype html><div class="a"><span class="b" id="ab"></span><span id="a-only" class="a"></span><span class="g" id="ag"></span><span class="n" id="an"></span></div>
            <span class="b" id="b-only"></span><span class="g" id="g-only"></span>
            <div id="x"><span id="x-span"></span></div><p id="x-like"><span id="not-child-of-x"></span></p>
            <div class="c" id="div-c"></div><span class="c" id="span-c"></span><p class="c" id="p-c"></p>
            <strong class="d" id="strong-d"></strong><b class="d" id="b-d"></b>
            <section><u id="section-u"></u></section><u id="lone-u"></u>
            <b class="up" id="up"></b><b class="e:f" id="escaped"></b>
            <p></p><i id="after-p"></i><i id="lone-i"></i><div data-x><s id="in-data-x"></s></div><s id="lone-s"></s>
            <ul class="nav"><li id="nav-li"></li></ul><ul><li id="lone-li"></li></ul>
            HTML, \LIBXML_NOERROR);
        // Remove native block defaults so only the original selector subjects become blocks.
        $style = $document->createElement('style');
        $style->textContent = '* { display: inline }'.$css;
        $document->head->append($style);
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(800, 600, null, null, null, null, [], ''));
        $result = $session->render();
        $blocks = [];
        $flexes = [];
        foreach ($document->querySelectorAll('[id]') as $element) {
            $blocks[$element->id] = \in_array($result->getComputedStyle($element)['display'] ?? 'inline', ['block', 'flex'], true);
            $flexes[$element->id] = 'flex' === ($result->getComputedStyle($element)['display'] ?? null);
        }
        $this->assertSame(['ab', 'ag', 'an', 'x-span', 'div-c', 'span-c', 'strong-d', 'section-u', 'escaped', 'after-p', 'in-data-x'], array_keys(array_filter($blocks)), 'The selectors whose subject is the element: not those another compound of which is, like .a of .a .b.');
        $this->assertSame(['ag', 'span-c'], array_keys(array_filter($flexes)));
        $this->assertSame('inline-block', $result->getComputedStyle($document->getElementById('nav-li'))['display']);
        $this->assertSame('inline', $result->getComputedStyle($document->getElementById('lone-li'))['display']);
        $other = \Dom\HTMLDocument::createFromString('<!doctype html><div class="menu"><span class="item" id="menu-item"></span></div>', \LIBXML_NOERROR);
        $other->head->append($other->importNode($style, true));
        $otherResult = new HtmlRenderer()->render($other, new RenderingContext(800, 600, null, null, null, null, [], ''));
        $this->assertSame('inline-block', $otherResult->getComputedStyle($other->getElementById('menu-item'))['display']);
    }
}
