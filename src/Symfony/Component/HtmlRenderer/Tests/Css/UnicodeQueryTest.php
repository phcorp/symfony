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

final class UnicodeQueryTest extends TestCase
{
    private const CONTENT = '<div id="été" class="café été" title="été,a" data-key="a"></div><p id="été2" class="café" data-key="b"></p><div id="a\é" data-key="slash"></div><div id="a&quot;é" data-key="quote"></div><div id="ascii" data-key="ascii"></div>';

    #[DataProvider('provideSelectors')]
    public function testQueriesPreserveIdentityOrderAndRepeatableTraversal(string $selector, array $keys)
    {
        foreach ([\Dom\HTMLDocument::createFromString('<!doctype html>'.self::CONTENT), \Dom\XMLDocument::createFromString('<root>'.self::CONTENT.'</root>')] as $document) {
            $elements = [];
            foreach ($document->getElementsByTagName('*') as $element) {
                if ($element->hasAttribute('data-key')) {
                    $elements[$element->getAttribute('data-key')] = $element;
                }
            }
            $expected = \array_map(static fn (string $key): \Dom\Element => $elements[$key], $keys);
            $source = $document->saveXml();
            $matches = Selector::queryAll($document, $selector);
            $this->assertSame($expected, iterator_to_array($matches, false));
            $this->assertSame($expected, iterator_to_array($matches, false));
            $this->assertSame($expected[0] ?? null, Selector::queryFirst($document, $selector));
            $this->assertSame($source, $document->saveXml());
        }
    }

    #[DataProvider('provideSelectors')]
    public function testStylesheetMatchingUsesTheSameEscapeSemantics(string $selector, array $keys)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$selector.'{color:#123456}</style>'.self::CONTENT);
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $actual = [];
        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element->hasAttribute('data-key') && '#123456' === ($result->getComputedStyle($element)['color'] ?? null)) {
                $actual[] = $element->getAttribute('data-key');
            }
        }
        $this->assertSame($keys, $actual);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testInvalidSelectorsRemainErrors()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.self::CONTENT);
        foreach (['[', '#été[', '#été,', '#été >'] as $selector) {
            foreach ([Selector::queryAll(...), Selector::queryFirst(...)] as $query) {
                try {
                    $query($document, $selector);
                    $this->fail('Invalid selector accepted: '.$selector);
                } catch (\DOMException) {
                    self::addToAssertionCount(1);
                }
            }
        }
    }

    public function testNativeEquivalentEofGrammarIsPreserved()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.self::CONTENT);
        try {
            $document->querySelectorAll('#\e9 t\e9 \\');
            $rejectsEofEscape = false;
        } catch (\DOMException) {
            $rejectsEofEscape = true;
        }
        foreach ([
            [static fn (): array => iterator_to_array(Selector::queryAll($document, '#été\\'), false), []],
            [static fn (): ?\Dom\Element => Selector::queryFirst($document, '#été\\'), null],
        ] as [$query, $expected]) {
            if ($rejectsEofEscape) {
                try {
                    $query();
                    $this->fail('The native ASCII-equivalent EOF grammar rejects this selector.');
                } catch (\DOMException) {
                    self::addToAssertionCount(1);
                }
            } else {
                $this->assertSame($expected, $query());
            }
        }
    }

    public static function provideSelectors(): iterable
    {
        yield 'leading identifier' => ['#été', ['a']];
        yield 'leading class' => ['.été', ['a']];
        yield 'internal identifier' => ['.café', ['a', 'b']];
        yield 'simple escaped unicode' => ['#\\été', ['a']];
        yield 'internal simple escape' => ['.caf\\é', ['a', 'b']];
        yield 'hex and raw unicode' => ['#\\e9 té', ['a']];
        yield 'hex unicode' => ['#\\e9 t\\e9 ', ['a']];
        yield 'literal backslash followed by unicode' => ['#a\\\\é', ['slash']];
        yield 'literal backslash and escaped unicode' => ['#a\\\\\\é', ['slash']];
        yield 'escaped quote outside strings' => ['#a\\"é', ['quote']];
        yield 'quoted unicode and comma' => ['[title="été,a"]', ['a']];
        yield 'quoted escaped quote' => ['[id="a\\"é"]', ['quote']];
        yield 'quoted comma selector list' => ['[title="été,a"], .café', ['a', 'b']];
        yield 'overlapping list' => ['#été, .café', ['a', 'b']];
        yield 'reversed list' => ['.café, #été', ['a', 'b']];
        yield 'nested logical list' => [':is(#été,.café)', ['a', 'b']];
        yield 'ascii hex escapes' => ['#\\61 sci\\69 ', ['ascii']];
        yield 'ascii simple escape' => ['#asc\\ii', ['ascii']];
        yield 'comment quote' => ['/*é"*/#été', ['a']];
        yield 'empty' => ['#absenté', []];
    }
}
