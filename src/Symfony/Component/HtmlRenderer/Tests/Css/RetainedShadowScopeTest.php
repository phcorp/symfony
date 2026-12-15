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
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedShadowScopeTest extends TestCase
{
    #[DataProvider('provideScenes')]
    public function testOriginalTreeRulesRetainNativeOwnersAndComputedValues(string $html, array $checks, int $width, int $height, int $resolution)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html>'.$html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $elements = [];
        foreach ($session->getComposedElements() as [$element]) {
            if ($element->hasAttribute('id')) {
                $elements[$element->getAttribute('id')] = $element;
            }
        }
        foreach ($checks as [$id, $property, $expected]) {
            $this->assertArrayHasKey($id, $elements);
            $element = $elements[$id];
            $this->assertSame($document, $element->ownerDocument);
            $this->assertFalse($element->hasAttribute(Selector::TREE_ATTRIBUTE));
            $this->assertSame($expected, $result->getComputedStyle($element)[$property] ?? null, $id.' '.$property);
        }
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideSelectors')]
    public function testSelectorsKeepEachCompoundInItsOwnTree(string $selector, int $tree, string $expected)
    {
        $this->assertSame($expected, Selector::inTree($selector, $tree));
    }

    public static function provideScenes(): iterable
    {
        foreach ([
            'testTheRulesOfEachTreeMatchInItOnly' => [<<<'HTML'
                <style>p { color: #00ff00 } x-card::part(label) { font-weight: bold }</style>
                <x-card class="dark">
                  <template shadowrootmode="open">
                    <style>p { color: #ff0000 } :host(.dark) { color: #0000ff } ::slotted(p) { text-decoration: underline }</style>
                    <p part="label" id="inner">inner</p><slot></slot><div id="inherited">inherited</div>
                  </template>
                  <p id="light">light</p>
                </x-card>
                HTML, [
                ['inner', 'color', '#ff0000'],
                ['inner', 'font-weight', '700'],
                ['light', 'color', '#00ff00'],
                ['light', 'text-decoration', 'underline'],
                ['inherited', 'color', '#0000ff'],
            ]],
            'testThePageWinsOverTheTreeOnItsHostButForImportantDeclarations' => [<<<'HTML'
                <style>x-card { color: #00ff00 } x-card { background-color: #222222 } p { font-style: normal }</style>
                <x-card id="host" class="more specific">
                  <template shadowrootmode="open">
                    <style>:host(#host.more.specific) { color: #ff0000 } :host { background-color: #333333 !important } ::slotted(p) { font-style: italic }</style>
                    <slot></slot>
                  </template>
                  <p id="light" class="x">light</p>
                </x-card>
                HTML, [
                ['host', 'color', '#00ff00'],
                ['host', 'background-color', '#333333'],
                ['light', 'font-style', 'normal'],
            ]],
            'testTheRulesOfATreeDoNotReachThePage' => [<<<'HTML'
                <div class="page"><x-a id="host"><template shadowrootmode="open">
                  <style>.page div { color: #ff0000 } :is(:host, .x) { font-weight: bold } :host(#host) ::slotted(p) { font-style: italic } section ::slotted(p) { text-decoration: underline }</style>
                  <div id="in">in</div><section><div><slot></slot></div></section>
                </template><p id="light">light</p></x-a></div>
                <p class="x" id="x">page</p>
                <x-b><template shadowrootmode="open"><style>#d { text-align: left }</style><div id="d" align="center">x</div></template></x-b>
                HTML, [
                ['in', 'color', '#000000'],
                ['host', 'font-weight', '700'],
                ['x', 'font-weight', '400'],
                ['light', 'font-style', 'italic'],
                ['light', 'text-decoration', 'underline'],
                ['d', 'text-align', 'left'],
            ]],
            'testThePartsOfNestedTreesAreThoseTheirHostsExport' => [<<<'HTML'
                <style>x-outer::part(own) { color: #ff0000 } x-outer::part(icon) { color: #00ff00 } x-outer::part(renamed) { color: #0000ff } x-outer::part(hidden) { font-weight: bold }</style>
                <x-outer><template shadowrootmode="open">
                  <div part="own" id="own">own</div>
                  <x-inner exportparts="icon, label: renamed"><template shadowrootmode="open">
                    <div part="icon" id="icon">icon</div><div part="label" id="label">label</div><div part="hidden" id="hidden">hidden</div>
                  </template></x-inner>
                </template></x-outer>
                HTML, [
                ['own', 'color', '#ff0000'],
                ['icon', 'color', '#00ff00'],
                ['label', 'color', '#0000ff'],
                ['hidden', 'font-weight', '400'],
            ]],
        ] as $name => [$html, $checks]) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $name.' '.$viewport.' @'.$resolution => [$html, $checks, $width, $height, $resolution];
                }
            }
        }
    }

    public static function provideSelectors(): iterable
    {
        yield 'a rule of the document: outside the trees, its ancestors too' => ['main p', 0, 'main:not([data-html-renderer-tree]) p:not([data-html-renderer-tree])'];
        yield 'a rule of a tree stays in its tree' => ['.title > b', 2, '.title[data-html-renderer-tree="2"] > b[data-html-renderer-tree="2"]'];
        yield 'before a pseudo-element' => ['p::before', 2, 'p[data-html-renderer-tree="2"]::before'];
        yield ':host' => [':host', 1, '[data-html-renderer-host="1"]:is([data-html-renderer-host="1"], [data-html-renderer-tree="1"])'];
        yield ':host() and a descendant' => [':host(.dark) p', 1, '[data-html-renderer-host="1"]:is(.dark):is([data-html-renderer-host="1"], [data-html-renderer-tree="1"]) p[data-html-renderer-tree="1"]'];
        yield ':host-context(): ancestors anywhere' => [':host-context(.page)', 1, ':is(.page):not([data-html-renderer-context]) [data-html-renderer-host="1"]:is([data-html-renderer-host="1"], [data-html-renderer-tree="1"])'];
        yield '::slotted()' => ['::slotted(span)', 1, '[data-html-renderer-slotted="1"]:is(span)'];
        yield '::slotted() of a slot' => ['slot[name=a]::slotted(*)', 1, 'slot[name=a][data-html-renderer-tree="1"] > [data-html-renderer-slotted="1"]:is(*)'];
        yield '::slotted() of a slot in an element' => ['section ::slotted(div)', 1, 'section[data-html-renderer-tree="1"] *[data-html-renderer-tree="1"] > [data-html-renderer-slotted="1"]:is(div)'];
        yield ':host() before ::slotted()' => [':host(.d) ::slotted(div)', 1, '[data-html-renderer-host="1"]:is(.d):is([data-html-renderer-host="1"], [data-html-renderer-tree="1"]) *[data-html-renderer-tree="1"] > [data-html-renderer-slotted="1"]:is(div)'];
        yield '::part()' => ['my-card::part(title)', 0, 'my-card:not([data-html-renderer-tree]) [data-html-renderer-part-0~="title"]'];
        yield 'an escape is not a combinator' => ['#\31 st', 1, '#\31 st[data-html-renderer-tree="1"]'];
        yield ':host in :is(): not the page' => [':is(:host, .x)', 1, ':is([data-html-renderer-host="1"], .x):is([data-html-renderer-host="1"], [data-html-renderer-tree="1"])'];
    }
}
