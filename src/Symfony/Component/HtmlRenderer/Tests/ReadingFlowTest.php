<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ReadingFlowTest extends TestCase
{
    #[DataProvider('provideChromeOrders')]
    public function testSequentialFocusUsesLogicalReadingOrder(string $html, array $expected, bool $scroll)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(480, 1280));
        $session->render();
        $session->focus(null === $expected[0] ? null : $session->getDocument()->querySelector('#'.$expected[0]));
        if ($scroll) {
            $session->scroll($session->getDocument()->querySelector('#port'), 0, 80);
        }
        $actual = [$session->getFocusedElement()?->id];
        for ($index = 1; $index < \count($expected); ++$index) {
            $this->assertTrue($session->focusNext());
            $actual[] = $session->getFocusedElement()?->id;
        }
        $this->assertSame($expected, $actual);
    }

    public static function provideChromeOrders(): iterable
    {
        yield 'fixture-cycle' => ['<!doctype html><html><body><!-- covers: css.properties.reading-flow css.properties.reading-order -->
<!-- variant: next keys=f6,f6 -->
<!-- variant: then keys=f6,f6,f6 -->
<!-- variant: visual focus=#r3 keys=f6 -->
<!-- variant: flow focus=#f2 keys=f6 -->
<!-- variant: ordered focus=#o3 keys=f6 -->
<style>
  button:focus { color: red }
  .grid { display: grid; grid-template-columns: 1fr 1fr; reading-flow: grid-rows }
  #g2 { grid-row: 1; grid-column: 1 }
  .reverse { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-visual }
  .flow { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-flow }
  #f1 { order: 1 }
  .orders { display: flex; reading-flow: source-order }
  #o3 { reading-order: -1 }
</style>
<div class="grid"><button id="g1">Grid 1 (second)</button><button id="g2">Grid 2 (placed first)</button><button id="g3">Grid 3</button></div>
<div class="reverse"><button id="r1">R1</button><button id="r2">R2</button><button id="r3">R3 (first, at the left)</button></div>
<div class="flow"><button id="f1">F1 (order: 1, last)</button><button id="f2">F2 (first)</button><button id="f3">F3</button></div>
<div class="orders"><button id="o1">O1</button><button id="o2">O2</button><button id="o3">O3 (first)</button></div>
</body></html>', [null, 'g2', 'g1', 'g3', 'r3', 'r2', 'r1', 'f2', 'f3', 'f1', 'o3', 'o1', 'o2'], false];
        yield 'fixture-next' => ['<!doctype html><html><body><!-- covers: css.properties.reading-flow css.properties.reading-order -->
<!-- variant: next keys=f6,f6 -->
<!-- variant: then keys=f6,f6,f6 -->
<!-- variant: visual focus=#r3 keys=f6 -->
<!-- variant: flow focus=#f2 keys=f6 -->
<!-- variant: ordered focus=#o3 keys=f6 -->
<style>
  button:focus { color: red }
  .grid { display: grid; grid-template-columns: 1fr 1fr; reading-flow: grid-rows }
  #g2 { grid-row: 1; grid-column: 1 }
  .reverse { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-visual }
  .flow { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-flow }
  #f1 { order: 1 }
  .orders { display: flex; reading-flow: source-order }
  #o3 { reading-order: -1 }
</style>
<div class="grid"><button id="g1">Grid 1 (second)</button><button id="g2">Grid 2 (placed first)</button><button id="g3">Grid 3</button></div>
<div class="reverse"><button id="r1">R1</button><button id="r2">R2</button><button id="r3">R3 (first, at the left)</button></div>
<div class="flow"><button id="f1">F1 (order: 1, last)</button><button id="f2">F2 (first)</button><button id="f3">F3</button></div>
<div class="orders"><button id="o1">O1</button><button id="o2">O2</button><button id="o3">O3 (first)</button></div>
</body></html>', [null, 'g2', 'g1'], false];
        yield 'fixture-then' => ['<!doctype html><html><body><!-- covers: css.properties.reading-flow css.properties.reading-order -->
<!-- variant: next keys=f6,f6 -->
<!-- variant: then keys=f6,f6,f6 -->
<!-- variant: visual focus=#r3 keys=f6 -->
<!-- variant: flow focus=#f2 keys=f6 -->
<!-- variant: ordered focus=#o3 keys=f6 -->
<style>
  button:focus { color: red }
  .grid { display: grid; grid-template-columns: 1fr 1fr; reading-flow: grid-rows }
  #g2 { grid-row: 1; grid-column: 1 }
  .reverse { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-visual }
  .flow { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-flow }
  #f1 { order: 1 }
  .orders { display: flex; reading-flow: source-order }
  #o3 { reading-order: -1 }
</style>
<div class="grid"><button id="g1">Grid 1 (second)</button><button id="g2">Grid 2 (placed first)</button><button id="g3">Grid 3</button></div>
<div class="reverse"><button id="r1">R1</button><button id="r2">R2</button><button id="r3">R3 (first, at the left)</button></div>
<div class="flow"><button id="f1">F1 (order: 1, last)</button><button id="f2">F2 (first)</button><button id="f3">F3</button></div>
<div class="orders"><button id="o1">O1</button><button id="o2">O2</button><button id="o3">O3 (first)</button></div>
</body></html>', [null, 'g2', 'g1', 'g3'], false];
        yield 'fixture-visual' => ['<!doctype html><html><body><!-- covers: css.properties.reading-flow css.properties.reading-order -->
<!-- variant: next keys=f6,f6 -->
<!-- variant: then keys=f6,f6,f6 -->
<!-- variant: visual focus=#r3 keys=f6 -->
<!-- variant: flow focus=#f2 keys=f6 -->
<!-- variant: ordered focus=#o3 keys=f6 -->
<style>
  button:focus { color: red }
  .grid { display: grid; grid-template-columns: 1fr 1fr; reading-flow: grid-rows }
  #g2 { grid-row: 1; grid-column: 1 }
  .reverse { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-visual }
  .flow { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-flow }
  #f1 { order: 1 }
  .orders { display: flex; reading-flow: source-order }
  #o3 { reading-order: -1 }
</style>
<div class="grid"><button id="g1">Grid 1 (second)</button><button id="g2">Grid 2 (placed first)</button><button id="g3">Grid 3</button></div>
<div class="reverse"><button id="r1">R1</button><button id="r2">R2</button><button id="r3">R3 (first, at the left)</button></div>
<div class="flow"><button id="f1">F1 (order: 1, last)</button><button id="f2">F2 (first)</button><button id="f3">F3</button></div>
<div class="orders"><button id="o1">O1</button><button id="o2">O2</button><button id="o3">O3 (first)</button></div>
</body></html>', ['r3', 'r2'], false];
        yield 'fixture-flow' => ['<!doctype html><html><body><!-- covers: css.properties.reading-flow css.properties.reading-order -->
<!-- variant: next keys=f6,f6 -->
<!-- variant: then keys=f6,f6,f6 -->
<!-- variant: visual focus=#r3 keys=f6 -->
<!-- variant: flow focus=#f2 keys=f6 -->
<!-- variant: ordered focus=#o3 keys=f6 -->
<style>
  button:focus { color: red }
  .grid { display: grid; grid-template-columns: 1fr 1fr; reading-flow: grid-rows }
  #g2 { grid-row: 1; grid-column: 1 }
  .reverse { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-visual }
  .flow { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-flow }
  #f1 { order: 1 }
  .orders { display: flex; reading-flow: source-order }
  #o3 { reading-order: -1 }
</style>
<div class="grid"><button id="g1">Grid 1 (second)</button><button id="g2">Grid 2 (placed first)</button><button id="g3">Grid 3</button></div>
<div class="reverse"><button id="r1">R1</button><button id="r2">R2</button><button id="r3">R3 (first, at the left)</button></div>
<div class="flow"><button id="f1">F1 (order: 1, last)</button><button id="f2">F2 (first)</button><button id="f3">F3</button></div>
<div class="orders"><button id="o1">O1</button><button id="o2">O2</button><button id="o3">O3 (first)</button></div>
</body></html>', ['f2', 'f3'], false];
        yield 'fixture-ordered' => ['<!doctype html><html><body><!-- covers: css.properties.reading-flow css.properties.reading-order -->
<!-- variant: next keys=f6,f6 -->
<!-- variant: then keys=f6,f6,f6 -->
<!-- variant: visual focus=#r3 keys=f6 -->
<!-- variant: flow focus=#f2 keys=f6 -->
<!-- variant: ordered focus=#o3 keys=f6 -->
<style>
  button:focus { color: red }
  .grid { display: grid; grid-template-columns: 1fr 1fr; reading-flow: grid-rows }
  #g2 { grid-row: 1; grid-column: 1 }
  .reverse { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-visual }
  .flow { display: flex; flex-direction: row-reverse; justify-content: flex-end; reading-flow: flex-flow }
  #f1 { order: 1 }
  .orders { display: flex; reading-flow: source-order }
  #o3 { reading-order: -1 }
</style>
<div class="grid"><button id="g1">Grid 1 (second)</button><button id="g2">Grid 2 (placed first)</button><button id="g3">Grid 3</button></div>
<div class="reverse"><button id="r1">R1</button><button id="r2">R2</button><button id="r3">R3 (first, at the left)</button></div>
<div class="flow"><button id="f1">F1 (order: 1, last)</button><button id="f2">F2 (first)</button><button id="f3">F3</button></div>
<div class="orders"><button id="o1">O1</button><button id="o2">O2</button><button id="o3">O3 (first)</button></div>
</body></html>', ['o3', 'o1'], false];
        yield 'positive-reading-scope' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual}</style><button id="outside" tabindex="1">outside</button><div class="flow"><button id="a" tabindex="3">a</button><button id="b" tabindex="2">b</button><button id="c">c</button></div><button id="after">after</button>', [null, 'outside', 'a', 'b', 'c', 'after'], false];
        yield 'positive-normal' => ['<!doctype html><style>.flow{display:flex;reading-flow:normal}</style><button id="outside" tabindex="1">outside</button><div class="flow"><button id="a" tabindex="3">a</button><button id="b" tabindex="2">b</button><button id="c">c</button></div><button id="after">after</button>', [null, 'outside', 'b', 'a', 'c', 'after'], false];
        yield 'rtl-grid' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;direction:rtl;reading-flow:grid-rows}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button><button id="d">d</button></div>', [null, 'a', 'b', 'c', 'd'], false];
        yield 'grid-columns' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;reading-flow:grid-columns}#a{grid-area:2/1}#b{grid-area:1/2}#c{grid-area:1/1}#d{grid-area:2/2}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button><button id="d">d</button></div>', [null, 'c', 'a', 'b', 'd'], false];
        yield 'transformed-grid' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;reading-flow:grid-rows}#a{transform:translateX(200px)}#b{transform:translateX(-50px)}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'a', 'b'], false];
        yield 'nested' => [
            '<!doctype html><style>.outer{display:flex;reading-flow:source-order}'
                .'.inner{display:flex;reading-flow:flex-flow}#wrapA{reading-order:2}#wrapB{reading-order:1}'
                .'#a1{order:2}#a2{order:1}</style><div class="outer"><div id="wrapA" class="inner">'
                .'<button id="a1">a1</button><button id="a2">a2</button></div><div id="wrapB">'
                .'<button id="b1">b1</button></div></div><button id="after">after</button>',
            [null, 'b1', 'a2', 'a1', 'after'],
            false,
        ];
        yield 'scrolled-sticky-grid' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px;grid-auto-rows:40px;reading-flow:grid-rows;height:50px;overflow:auto}#a{position:sticky;top:0}</style><div class="flow" id="port"><button id="a">a</button><button id="b">b</button><button id="c">c</button><button id="d">d</button></div>', [null, 'a', 'b', 'c', 'd'], true];
        yield 'block-source-order' => ['<!doctype html><style>.flow{reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'block-flex-visual' => ['<!doctype html><style>.flow{reading-flow:flex-visual}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'a', 'b'], false];
        yield 'negative-in-scope' => ['<!doctype html><style>.flow{display:flex;reading-flow:source-order}#c{reading-order:-1}</style><div class="flow"><button id="a" tabindex="-1">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'c', 'b'], false];
        yield 'vertical-grid' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;writing-mode:vertical-rl;reading-flow:grid-rows}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button><button id="d">d</button></div>', [null, 'a', 'b', 'c', 'd'], false];
        yield 'relative-grid' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;reading-flow:grid-rows}#a{position:relative;left:200px}#b{position:relative;left:-50px}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'a', 'b'], false];
        yield 'contents-group' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;reading-flow:grid-rows}#group{display:contents;reading-order:-1}#c{grid-row:1;grid-column:1}</style><div class="flow"><button id="a">a</button><div id="group"><button id="b">b</button><button id="c">c</button></div><button id="d">d</button></div>', [null, 'c', 'b', 'a', 'd'], false];
        yield 'focusable-scope' => [
            '<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style>'
                .'<button id="one" tabindex="1">one</button><div id="scope" class="flow" tabindex="2">'
                .'<button id="innerPositive" tabindex="1">p</button><button id="innerZero">z</button></div>'
                .'<button id="three" tabindex="3">three</button><button id="after">after</button>',
            [null, 'one', 'scope', 'innerPositive', 'innerZero', 'three', 'after'],
            false,
        ];
        yield 'nested-focusable-scope' => [
            '<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style>'
                .'<button id="one" tabindex="1">one</button><div id="outer" class="flow" tabindex="2">'
                .'<button id="a">a</button><div id="nested" class="flow" tabindex="4" style="reading-order:-1">'
                .'<button id="b" tabindex="5">b</button><button id="c">c</button></div></div>'
                .'<button id="three" tabindex="3">three</button><button id="after">after</button>',
            [null, 'one', 'outer', 'nested', 'b', 'c', 'a', 'three', 'after'],
            false,
        ];
        yield 'focusable-ancestor' => ['<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style><div class="flow"><div id="ancestor" tabindex="0"><button id="child">child</button></div><button id="after">after</button></div>', [null, 'ancestor', 'child', 'after'], false];
        yield 'scope-owner-negative' => [
            '<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style>'
                .'<button id="one" tabindex="1">one</button><div id="scope" class="flow" tabindex="-1">'
                .'<button id="innerPositive" tabindex="1">p</button><button id="innerZero">z</button></div>'
                .'<button id="three" tabindex="3">three</button><button id="after">after</button>',
            [null, 'one', 'three', 'after'],
            false,
        ];
        yield 'scope-owner-zero' => [
            '<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style>'
                .'<button id="one" tabindex="1">one</button><div id="scope" class="flow" tabindex="0">'
                .'<button id="innerPositive" tabindex="1">p</button><button id="innerZero">z</button></div>'
                .'<button id="three" tabindex="3">three</button><button id="after">after</button>',
            [null, 'one', 'three', 'scope', 'innerPositive', 'innerZero', 'after'],
            false,
        ];
        yield 'scope-owner-nonfocusable' => [
            '<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style>'
                .'<button id="one" tabindex="1">one</button><div id="scope" class="flow">'
                .'<button id="innerPositive" tabindex="1">p</button><button id="innerZero">z</button></div>'
                .'<button id="three" tabindex="3">three</button><button id="after">after</button>',
            [null, 'one', 'three', 'innerPositive', 'innerZero', 'after'],
            false,
        ];
        yield 'ordinary-negative-owner' => [
            '<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style>'
                .'<button id="one" tabindex="1">one</button><div id="scope" tabindex="-1">'
                .'<button id="innerPositive" tabindex="1">p</button><button id="innerZero">z</button></div>'
                .'<button id="three" tabindex="3">three</button><button id="after">after</button>',
            [null, 'one', 'innerPositive', 'three', 'innerZero', 'after'],
            false,
        ];
        yield 'nested-negative-scope' => ['<!doctype html><style>.flow{display:flex;reading-flow:source-order}</style><div class="flow"><button id="before">before</button><div id="nested" class="flow" tabindex="-1"><button id="hiddenFromCycle">hidden</button></div><button id="after">after</button></div>', [null, 'before', 'after'], false];
        yield 'source-order-positioned' => ['<!doctype html><style>.flow{reading-flow:source-order}#b{position:absolute;reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'b', 'a', 'c'], false];
        yield 'grid-rows-positioned' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;reading-flow:grid-rows}#b{position:absolute;reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'b', 'a', 'c'], false];
        yield 'flex-visual-positioned' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual}#b{position:absolute;reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'b', 'a', 'c'], false];
        yield 'source-order-positioned-normal' => ['<!doctype html><style>.flow{reading-flow:source-order}#b{position:absolute;reading-order:0}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'grid-rows-positioned-normal' => ['<!doctype html><style>.flow{display:grid;grid-template-columns:100px 100px;reading-flow:grid-rows}#b{position:absolute;reading-order:0}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'c', 'b'], false];
        yield 'flex-visual-positioned-normal' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual}#b{position:absolute;reading-order:0}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'c', 'b'], false];
        yield 'source-order-block' => ['<!doctype html><style>.flow{display:block;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-inline' => ['<!doctype html><style>.flow{display:inline;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'a', 'b'], false];
        yield 'source-order-inline-block' => ['<!doctype html><style>.flow{display:inline-block;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-contents' => ['<!doctype html><style>.flow{display:contents;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'a', 'b'], false];
        yield 'source-order-table' => ['<!doctype html><style>.flow{display:table;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-table-cell' => ['<!doctype html><style>.flow{display:table-cell;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-table-row' => ['<!doctype html><style>.flow{display:table-row;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-table-row-group' => ['<!doctype html><style>.flow{display:table-row-group;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-ruby' => ['<!doctype html><style>.flow{display:ruby;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'a', 'b'], false];
        yield 'source-order-flow-root' => ['<!doctype html><style>.flow{display:flow-root;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-list-item' => ['<!doctype html><style>.flow{display:list-item;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-flex' => ['<!doctype html><style>.flow{display:flex;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-grid' => ['<!doctype html><style>.flow{display:grid;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-inline-flex' => ['<!doctype html><style>.flow{display:inline-flex;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'source-order-inline-grid' => ['<!doctype html><style>.flow{display:inline-grid;reading-flow:source-order}#b{reading-order:-1}</style><div class="flow"><button id="a">a</button><button id="b">b</button></div>', [null, 'b', 'a'], false];
        yield 'flex-visual-ltr-row' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:ltr;flex-direction:row}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-visual-ltr-row-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:ltr;flex-direction:row-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'c', 'b', 'a'], false];
        yield 'flex-visual-ltr-column' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:ltr;flex-direction:column}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-visual-ltr-column-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:ltr;flex-direction:column-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'c', 'b', 'a'], false];
        yield 'flex-visual-rtl-row' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:rtl;flex-direction:row}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-visual-rtl-row-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:rtl;flex-direction:row-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'c', 'b', 'a'], false];
        yield 'flex-visual-rtl-column' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:rtl;flex-direction:column}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-visual-rtl-column-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;direction:rtl;flex-direction:column-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'c', 'b', 'a'], false];
        yield 'flex-flow-ltr-row' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:ltr;flex-direction:row}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-ltr-row-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:ltr;flex-direction:row-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-ltr-column' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:ltr;flex-direction:column}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-ltr-column-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:ltr;flex-direction:column-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-rtl-row' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:rtl;flex-direction:row}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-rtl-row-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:rtl;flex-direction:row-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-rtl-column' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:rtl;flex-direction:column}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-flow-rtl-column-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-flow;direction:rtl;flex-direction:column-reverse}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button></div>', [null, 'a', 'b', 'c'], false];
        yield 'flex-visual-wrap' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;flex-wrap:wrap;width:120px}button{width:60px}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button><button id="d">d</button></div>', [null, 'a', 'b', 'c', 'd'], false];
        yield 'flex-visual-wrap-reverse' => ['<!doctype html><style>.flow{display:flex;reading-flow:flex-visual;flex-wrap:wrap-reverse;width:120px}button{width:60px}</style><div class="flow"><button id="a">a</button><button id="b">b</button><button id="c">c</button><button id="d">d</button></div>', [null, 'c', 'd', 'a', 'b'], false];
        yield 'source-order-blockified-flex' => ['<!doctype html><style>.outer{display:flex}#b{reading-order:-1}</style><div class="outer"><span style="reading-flow:source-order"><button id="a">a</button><button id="b">b</button></span></div>', [null, 'b', 'a'], false];
        yield 'source-order-blockified-grid' => ['<!doctype html><style>.outer{display:grid}#b{reading-order:-1}</style><div class="outer"><span style="reading-flow:source-order"><button id="a">a</button><button id="b">b</button></span></div>', [null, 'b', 'a'], false];
    }
}
