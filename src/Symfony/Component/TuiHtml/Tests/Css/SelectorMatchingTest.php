<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\Selector;

final class SelectorMatchingTest extends TestCase
{
    // Each element is deeper than the parent the selectors name: the native engine only tested the nearest ancestor
    private const HTML = '<!doctype html><div class="a"><section class="b"><p id="x"></p></section></div><div class="c"><section class="b"><span><p id="y"></p></span></section></div><nav><a><span><p id="z"></p></span></a></nav><ul><li><ol><li id="w"></li></ol></li></ul>';

    #[DataProvider('provideSelectors')]
    public function testLogicalPseudoClassesMatchBeforeACombinator(string $selector, array $ids)
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML, \LIBXML_NOERROR);
        $matched = \array_map(static fn (\Dom\Element $element) => $element->id, iterator_to_array($document->querySelectorAll(Selector::parse($selector)->forHtml())));
        $this->assertSame($ids, $matched);
    }

    public static function provideSelectors(): iterable
    {
        yield 'is' => [':is(.a) p', ['x']];
        yield 'is list' => [':is(.a, .c) p', ['x', 'y']];
        yield 'is with complex arguments' => [':is(nav a, footer) p', ['z']];
        yield 'is with a child combinator inside' => [':is(nav > a) p', ['z']];
        yield 'is twice' => [':is(ul, ol) :is(ol) > li', ['w']];
        yield 'where' => [':where(.a) p', ['x']];
        yield 'not' => [':not(.b) p', ['x', 'y', 'z']];
        yield 'not of a complex selector' => ['p:not(:is(div section p))', ['z']];
        yield 'has' => [':has(> section) p', ['x', 'y']];
        yield 'nth-child of a selector' => [':nth-last-child(1 of .c) p', ['y']];
        yield 'nested' => [':is(div :is(section)) p', ['x', 'y']];
        yield 'in a compound' => ['div:is(.a, .c) p', ['x', 'y']];
        yield 'lang, rewritten to :is()' => [':lang(fr) p', []];
    }

    public function testAnImplicitUniversalSelectorMatchesDeeperAncestors()
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML, \LIBXML_NOERROR);
        $this->assertCount(1, $document->querySelectorAll(Selector::parse(':is(.a) p')->forHtml()));
    }

    public function testALongListIsNotExpanded()
    {
        // 8^6 = 262,144 selectors were it expanded
        $selector = str_repeat(':is(.a, .b, .c, .d, .e, .f, .g, .h) ', 6).'p';
        $this->assertLessThan(2 * \strlen($selector), \strlen(Selector::parse($selector)->forHtml()));
    }

    public function testTheSpecificityIsTheOneOfTheSource()
    {
        // :is() takes its most specific argument: an id, and :where() nothing
        $this->assertSame(Selector::parse('#b p')->specificity, Selector::parse(':is(.a, #b) p')->specificity);
        $this->assertSame(Selector::parse('nav a p')->specificity, Selector::parse(':is(nav a, footer) p')->specificity);
        $this->assertSame(Selector::parse('p')->specificity, Selector::parse(':where(nav a) p')->specificity);
    }

    #[DataProvider('provideStructuralQueries')]
    public function testStructuralQueriesKeepTheirSubjects(string $selector, array $ids)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><section><span></span><p id="a" title="x > p"></p><p id="b"><em id="e"></em></p></section>', \LIBXML_NOERROR);
        $native = implode(', ', \array_map(static fn (Selector $part) => $part->forHtml(), Selector::parseList($selector)));
        $elements = Selector::queryAll($document, $native);
        $this->assertSame($ids, \array_map(static fn (\Dom\Element $element) => $element->id, iterator_to_array($elements, false)));
    }

    public static function provideStructuralQueries(): iterable
    {
        yield 'typed subject' => ['p:nth-child(2)', ['a']];
        yield 'ancestor' => ['section > p:nth-child(3)', ['b']];
        yield 'attribute subject' => ['[title="x > p"]:nth-child(2)', ['a']];
        yield 'quoted combinator' => ['p:nth-child(2):is([title="x > p"])', ['a']];
        yield 'functional ancestor' => [':is(section) > p:nth-child(2)', ['a']];
        yield 'selector list' => ['p:nth-child(2), em', ['a', 'e']];
        yield 'functional list' => [':is(p:nth-child(2), em)', ['a', 'e']];
        yield 'escaped uppercase type' => ['\50:nth-child(2)', ['a']];
    }
}
