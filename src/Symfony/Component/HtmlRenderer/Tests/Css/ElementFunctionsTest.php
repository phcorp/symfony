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
use Symfony\Component\HtmlRenderer\Animation\Animation;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ElementFunctionsTest extends TestCase
{
    public function testSiblingIndexAndCount()
    {
        $view = $this->build('li { --i: sibling-index(); --n: sibling-count(); order: calc(sibling-count() - sibling-index()) }', '<ul><li id="a">a</li><li id="b">b</li><li id="c">c</li></ul>');
        $value = static fn (string $id, string $property) => $view->getComputedStyle($view->getDocument()->getElementById($id))[$property] ?? null;
        $this->assertSame('1', $value('a', '--i'));
        $this->assertSame('3', $value('c', '--i'));
        $this->assertSame('3', $value('b', '--n'));
        $this->assertSame('1', $value('b', 'order'));
    }

    public function testSiblingIndexIsInheritedAsTheValueOfTheParent()
    {
        $view = $this->build('li { --i: sibling-index() }', '<ul><li>a</li><li><p id="p">b</p><p id="q">c</p></li></ul>');
        $this->assertSame('2', $view->getComputedStyle($view->getDocument()->getElementById('q'))['--i'] ?? null);
    }

    public function testElementsMatchingTheSameRulesDoNotShareTheirValues()
    {
        $view = $this->build('p { color: attr(data-color type(<color>), gray) }', '<div><p id="a" data-color="red">a</p><p id="b" data-color="blue">b</p><p id="c" data-color="nope">c</p><p id="d">d</p></div>');
        $value = static fn (string $id) => $view->getComputedStyle($view->getDocument()->getElementById($id))['color'] ?? null;
        $this->assertSame('red', $value('a'));
        $this->assertSame('blue', $value('b'));
        $this->assertSame('gray', $value('c'), 'Not of the type: the fallback.');
        $this->assertSame('gray', $value('d'), 'Missing: the fallback.');
    }

    public function testAttrTypes()
    {
        $view = $this->build(<<<'CSS'
            #p {
                --string: attr(title);
                --raw: attr(title raw-string);
                --number: attr(data-n number);
                --unit: attr(data-n ch);
                --percent: attr(data-n %);
                --list: attr(data-sizes type(<length>+));
                --nested: attr(data-missing, attr(data-n number));
            }
            CSS, '<p id="p" title=\'say "hi"\' data-n="12" data-sizes="1ch 2ch">a</p>');
        $value = static fn (string $property) => $view->getComputedStyle($view->getDocument()->getElementById('p'))[$property] ?? null;
        $this->assertSame('"say \"hi\""', $value('--string'));
        $this->assertSame('"say \"hi\""', $value('--raw'));
        $this->assertSame('12', $value('--number'));
        $this->assertSame('12ch', $value('--unit'));
        $this->assertSame('12%', $value('--percent'));
        $this->assertSame('1ch 2ch', $value('--list'));
        $this->assertSame('12', $value('--nested'), 'A fallback takes attr() too.');
    }

    public function testAnAttrWithoutValueNorFallbackIsInvalidAtComputedValueTime()
    {
        $view = $this->build('div { color: green } p { color: attr(data-color type(<color>)); --n: attr(data-n number) }', '<div><p id="p" data-n="x">a</p></div>');
        $sheet = $view;
        $this->assertSame('green', $sheet->getComputedStyle($view->getDocument()->getElementById('p'))['color'] ?? null, 'Invalid: it inherits, like unset.');
        $this->assertNull($sheet->getComputedStyle($view->getDocument()->getElementById('p'))['--n'] ?? null);
    }

    public function testAttrInAStringIsText()
    {
        $view = $this->build('p { --v: "attr(data-v)" attr(data-v) }', '<p id="p" data-v="x">a</p>');
        $this->assertSame('"attr(data-v)" "x"', $view->getComputedStyle($view->getDocument()->getElementById('p'))['--v'] ?? null);
    }

    public function testAnAttributeValueIsNotSubstitutedAgain()
    {
        $view = $this->build('p { --v: attr(data-v) }', '<p id="p" data-v="attr(data-v)">a</p>');
        $this->assertSame('"attr(data-v)"', $view->getComputedStyle($view->getDocument()->getElementById('p'))['--v'] ?? null);
    }

    public function testAttrOnInlineElementsAndContentKeepsItsOwn()
    {
        $view = $this->build('a { --href: attr(href) } a::after { content: " (" attr(href) ")" }', '<p id="p">see <a href="x.html">this</a></p>');
        $this->assertSame('see this (x.html)', implode('', array_column($view->getDisplayList()->getOperations(), 'text')));
    }

    public function testIntegersAndTimesTakeMathFunctions()
    {
        $this->assertEqualsWithDelta(0.3, Animation::time('calc(3 * 100ms)'), 1.0E-9);
        $this->assertEqualsWithDelta(1.5, Animation::time('calc(1s + 500ms)'), 1.0E-9);
        $this->assertEqualsWithDelta(0.2, Animation::time('min(200ms, 1s)'), 1.0E-9);
        $this->assertNull(Animation::time('calc(3 * 100px)'));
        $view = $this->build('.bar { display: flex } span { order: calc(sibling-count() - sibling-index()); animation-delay: calc(sibling-index() * 100ms) }', '<div class="bar"><span id="a">a</span><span id="b">b</span></div>');
        $this->assertSame('1', $view->getComputedStyle($view->getDocument()->getElementById('a'))['order'] ?? null);
        $this->assertEqualsWithDelta(0.2, Animation::time(($view->getComputedStyle($view->getDocument()->getElementById('b'))['animation-delay'] ?? null) ?? ''), 1.0E-9);
    }

    public function testOrderTakesMathFunctions()
    {
        foreach (['calc(5 - 3)' => '2', 'round(-0.6)' => '-1', 'calc(1ch)' => '0'] as $value => $expected) {
            $result = $this->build('main{display:flex}#a{order:'.$value.'}#b{order:1}', '<main><span id="a">a</span><span id="b">b</span></main>');
            $document = $result->getDocument();
            $first = $document->getElementById('a');
            $this->assertSame($expected, $result->getComputedStyle($first)['order'] ?? '0');
            $a = $result->getBounds($first)[0]->x;
            $b = $result->getBounds($document->getElementById('b'))[0]->x;
            $this->assertSame((int) $expected < 1, $a < $b);
        }
    }

    private function build(string $css, string $html): RenderingResult
    {
        $document = \Dom\HTMLDocument::createFromString('<style>'.$css.'</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(800, 600));
        $this->assertSame($source, $document->saveHtml());

        return $result;
    }
}
