<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;

final class NativeInnerHtmlMutationTest extends TestCase
{
    public static function provideShapes(): iterable
    {
        $style = '<style>p + p { color: red } .hot { font-weight: bold } li:last-child { text-decoration: underline }</style>';
        yield 'block content of a <div>' => [$style.'<h1>T</h1><div id="slot"><p>one</p></div><p>after</p>', 'slot', '<p>two</p><p class="hot">three</p>'];
        yield 'items of a <ul>' => [$style.'<ul id="slot"><li>a</li></ul><p>after</p>', 'slot', '<li>b</li><li class="hot">c</li>'];
        yield 'rows of a <tbody>' => ['<table><tbody id="slot"><tr><td>a</td><td>1</td></tr></tbody></table><p>after</p>', 'slot', '<tr><td>bb</td><td>22</td></tr><tr><td>c</td><td>333</td></tr>'];
        yield 'options of a <select>' => ['<select id="slot" size="3" aria-label="s"><option>a</option></select>', 'slot', '<option>b</option><option selected>c</option>'];
        yield 'a <span> that holds a block now' => ['<div>before <span id="slot">inline</span> after</div>', 'slot', '<div>a block</div>'];
        // A <style> the splice adds or removes displays elements outside it otherwise: built again like the page
        yield 'a <style> added that makes an element outside a block' => ['<p>one <em>two</em> three</p><div id="slot"></div>', 'slot', '<style>em { display: block }</style>'];
        yield 'a <style> removed that made an element outside a block' => ['<p>one <em>two</em> three</p><div id="slot"><style>em { display: block }</style></div>', 'slot', '<p>none</p>'];
        yield 'a <style> added with the content' => ['<div id="slot"><p>one</p></div><p class="x">styled</p>', 'slot', '<style>.x { color: green; padding-left: 2ch }</style><p>two</p>'];
    }

    public static function provideStyleSplices(): iterable
    {
        $page = '<h1>T</h1><p id="p1">one <em>two</em> three <a href="#x">link</a></p><div id="wrap"><span class="tag">s</span> <b>bold</b> <input id="in" aria-label="in"></div>'
            .'<ul><li>a</li><li class="x">b <button id="bt">go</button></li></ul><table><tr><td>c1</td><td class="x">c2</td></tr></table><div class="row"><div>r1</div><div>r2</div></div><div id="slot"><p>old</p></div><p class="x">tail <a href="#y">y</a></p>';
        $boxes = '<p>a <b class="abs" style="position: absolute">abs</b> <span class="ib" style="display: inline-block">box</span> b <em>em</em> c <span class="if" style="display: inline-flex"><i>1</i><i>2</i></span></p><pre>a long line of preformatted text that goes on and on past the width of the terminal</pre><div id="slot"></div>';
        $svg = '<p>pic <svg width="8" height="2" viewBox="0 0 8 2"><rect width="8" height="2" fill="red"/></svg> after</p><div id="slot"></div>';
        $svgVar = '<style>rect { fill: var(--c, red) }</style>'.$svg;
        $styles = [
            'the review repro' => ['<p>one <em>two</em> three</p><div id="slot"></div>', 'em { display: block }'],
            'a color only' => [$page, '.x { color: green }'],
            'a padding of a block' => [$page, '.x { padding-left: 2ch }'],
            'an inline element displayed as a block' => [$page, 'em { display: block }'],
            'an inline box with a border' => [$page, '.tag { display: inline-block; border: 1px solid }'],
            'items inline' => [$page, 'li { display: inline }'],
            'cells as blocks' => [$page, 'td { display: block }'],
            'an element hidden' => [$page, '#wrap { display: none }'],
            'an element without a box' => [$page, '#wrap { display: contents }'],
            'a float' => [$page, '.tag { float: right }'],
            'out of the flow' => [$page, 'b { position: absolute }'],
            'a flex row' => [$page, '.row { display: flex }'],
            'a flex row inline' => [$page, '#wrap { display: inline-flex; flex-direction: column }'],
            'a ::before with content' => [$page, 'p::before { content: "> " }'],
            'in a state' => [$page, 'a:hover { display: block }'],
            'in a media' => [$page, '@media (min-width: 10px) { em { display: block } }'],
            'in a layer' => [$page, '@layer base { em { display: block } }'],
            'by :has() of the content' => [$page, 'body:has(#slot b) em { display: block }'],
            'an ancestor of the slot' => ['<div id="w"><span id="slot">x</span> after</div>', '#w { display: inline }'],
            'the slot itself' => ['<p>before <span id="slot">x</span> after</p>', '#slot { display: block }'],
            'a scroll container' => [$page, '#wrap { overflow: auto; max-height: 1 }'],
            'every element' => [$page, '* { display: block }'],
            'the body' => [$page, 'body { display: flex }'],
            'a width' => [$page, '.tag { display: inline-block; width: 6ch }'],
            'a scoped style' => [$page, '@scope { p { display: inline } }'],
            'an SVG shape' => [$svg, 'rect { fill: blue }'],
            'an SVG shape by a custom property' => [$svg, 'svg { --c: blue } rect { fill: var(--c) }'],
            'an SVG shape by a registered property' => [$svg, '@property --d { syntax: "<color>"; inherits: true; initial-value: blue } rect { fill: var(--d) }'],
            'an SVG shape by a custom property alone' => [$svgVar, 'svg { --c: blue }'],
            'a layout rule then an SVG one of the same element' => ['<p class="card">a <b>b</b> c</p><div id="slot"></div>', '.card { display: flex } p { fill: red }'],
            // At-rules the builder does not read: the styles only
            'a counter style' => ['<ol style="list-style-type: stars"><li>a</li><li>b</li></ol><div id="slot"></div>', '@counter-style stars { system: cyclic; symbols: "*" "+"; suffix: " " }'],
            'keyframes' => ['<style>p { animation: fade 1s paused }</style><p>a</p><div id="slot"></div>', '@keyframes fade { from { color: red } to { color: blue } }'],
            'a registered property' => ['<style>p { color: var(--q) }</style><p>a</p><div id="slot"></div>', '@property --q { syntax: "<color>"; inherits: true; initial-value: blue }'],
            'an SVG shape by a function' => ['<style>rect { fill: --pick() }</style>'.$svg, '@function --pick() { result: blue }'],
            'an SVG hidden' => [$svg, 'svg { display: none }'],
            'a border of an inline block' => [$boxes, '.ib { border: 1px solid }'],
            'a width of an inline block' => [$boxes, '.ib { width: 8ch }'],
            'a padding of an inline element' => [$boxes, 'em { padding-left: 2ch }'],
            'a ::before of an inline element' => [$boxes, 'em::before { content: "*" }'],
            'a scroll container sideways' => [$boxes, 'pre { overflow-x: auto }'],
            'a column of an inline flex' => [$boxes, '.if { flex-direction: column }'],
            'visually hidden' => [$boxes, '.abs { clip: rect(0 0 0 0) }'],
        ];
        foreach ($styles as $name => [$body, $css]) {
            yield $name.', added' => [$body, 'slot', '<style>'.$css.'</style><p>new <b>b</b></p>'];
            yield $name.', removed' => [str_replace('<div id="slot">', '<div id="slot"><style>'.$css.'</style>', str_replace('<span id="slot">', '<span id="slot"><style>'.$css.'</style>', $body)), 'slot', '<p>none</p>'];
        }
        yield 'the same style kept by another element' => ['<style>em { display: block }</style><p>one <em>two</em></p><div id="slot"><style>em { display: block }</style></div>', 'slot', ''];
        $controls = '<p>a <input id="i" aria-label="i" value="v"> b <button id="b">go</button> c <select id="s" aria-label="s"><option>x</option><option>y</option></select> d <textarea id="t" aria-label="t">t</textarea></p><div id="slot"></div><p>after</p>';
        foreach ([
            'input { display: block }',
            'button { float: left }',
            'select { display: none }',
            'textarea { display: block; width: 10ch }',
            'input { position: absolute }',
            'button { display: inline-block; border: 1px solid }',
            '#s { display: block }',
            'input, button, select, textarea { display: block }',
            'p { display: flex }',
            'p { display: grid }',
            'select { display: inline-block; width: 12ch; border: 1px solid }',
            'select, input { display: contents }',
        ] as $css) {
            yield 'a control: '.$css.', added' => [$controls, 'slot', '<style>'.$css.'</style>'];
            yield 'a control: '.$css.', removed' => [str_replace('<div id="slot">', '<div id="slot"><style>'.$css.'</style>', $controls), 'slot', ''];
        }
        yield 'a style replaced by another' => ['<p>one <em>two</em> <b>three</b></p><div id="slot"><style>em { display: block }</style></div>', 'slot', '<style>b { display: block }</style>'];
    }

    #[DataProvider('provideShapes')]
    #[DataProvider('provideStyleSplices')]
    public function testNativeInnerHtmlMatchesIndependentFreshRendering(string $body, string $id, string $html)
    {
        $session = self::session($body);
        $document = $session->getDocument();
        $target = $document->getElementById($id);
        $outside = [];
        foreach ($document->querySelectorAll('*') as $element) {
            if ($element === $target || !$target->contains($element)) {
                $outside[] = $element;
            }
        }
        $session->render();
        $target->innerHTML = $html;
        $result = $session->render();
        $clone = $document->cloneNode(true);
        $this->assertInstanceOf(\Dom\HTMLDocument::class, $clone);
        $this->assertSame($document->documentURI, $clone->documentURI);
        $this->assertSame($document->saveHtml(), $clone->saveHtml());
        $fresh = new HtmlRenderer()->createSession($clone, new RenderingContext(480, 256));
        $this->assertEquals(self::snapshot($fresh->render()), self::snapshot($result));
        $this->assertSame($target, $document->getElementById($id));
        foreach ($outside as $element) {
            $this->assertSame($document, $element->ownerDocument);
            $this->assertTrue($element->isConnected);
        }
        $this->assertSame(self::focusCycle($fresh), self::focusCycle($session));
    }

    public function testCloneKeepsTheExplicitSourceUriAndContextualNativeTree()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>before <span id="slot">x</span> after</p>');
        $document->documentURI = 'https://example.invalid/templates/page.html';
        $document->getElementById('slot')->innerHTML = '<p>nested</p>';
        $clone = $document->cloneNode(true);
        $this->assertInstanceOf(\Dom\HTMLDocument::class, $clone);
        $this->assertSame('https://example.invalid/templates/page.html', $clone->documentURI);
        $this->assertSame(1, $clone->querySelectorAll('#slot p')->length);
        $session = new HtmlRenderer()->createSession($clone, new RenderingContext(480, 256));
        $this->assertSame($clone, $session->getDocument());
        $this->assertSame($document->saveHtml(), $session->getDocument()->saveHtml());
    }

    private static function session(string $body): RenderSession
    {
        return new HtmlRenderer()->createSession('<!DOCTYPE html><html><body>'.$body.'</body></html>', new RenderingContext(480, 256));
    }

    private static function snapshot(RenderingResult $result): array
    {
        $elements = [];
        foreach ($result->getDocument()->querySelectorAll('*') as $element) {
            $elements[] = [$element->localName, $element->getAttribute('id'), $result->getComputedStyle($element), $result->getBounds($element)];
        }

        return [$elements, $result->getDisplayList()->getOperations()];
    }

    private static function focusCycle(RenderSession $session): array
    {
        $cycle = [];
        $seen = new \SplObjectStorage();
        while ($session->focusNext()) {
            $element = $session->getFocusedElement();
            if (isset($seen[$element])) {
                break;
            }
            $seen[$element] = true;
            $cycle[] = [$element->localName, $element->getAttribute('id'), $element->getAttribute('href'), $element->getAttribute('name')];
        }

        return $cycle;
    }
}
