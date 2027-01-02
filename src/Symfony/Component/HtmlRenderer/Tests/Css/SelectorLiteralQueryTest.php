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

class SelectorLiteralQueryTest extends TestCase
{
    #[DataProvider('provideLiteralSelectors')]
    public function testLiteralNthTextDoesNotCheckSubjectsIndividually(string $selector, array $ids)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><a id="a" title=":nth-child(1 of x)"></a><p id="p"></p><a id="b" title=":nth-last-child(1 of y)"></a>');
        $document->registerNodeClass(\Dom\HTMLElement::class, SelectorQueryElement::class);
        SelectorQueryElement::$matches = 0;

        $this->assertSame($ids, \array_map(static fn (\Dom\Element $element): string => $element->id, iterator_to_array(Selector::queryAll($document, $selector))));
        $this->assertSame(0, SelectorQueryElement::$matches);
    }

    public static function provideLiteralSelectors(): iterable
    {
        yield 'literal child before sibling' => ['a[title=":nth-child(1 of x)"] + p', ['p']];
        yield 'literal last child' => ['a[title=":nth-last-child(1 of y)"]', ['b']];
        yield 'literal nested in logical selector' => [':is(a[title=":nth-child(1 of x)"]) + p', ['p']];
        yield 'nonmatching literal' => ['p[title=":nth-child(1)"]', []];
    }

    public function testStructuralNthStillFindsSubjectsWithLiteralAttributes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><section><i></i><p id="one" title=":nth-last-child(9)"></p><p id="two"></p><i></i></section>');
        foreach (['p:nth-child(2)', 'p:nth-last-child(3)', ':is(p:nth-child(2))', 'p[title=":nth-last-child(9)"]:nth-child(2)'] as $selector) {
            $this->assertSame(['one'], \array_map(static fn (\Dom\Element $element): string => $element->id, iterator_to_array(Selector::queryAll($document, $selector))));
        }
    }
}

class SelectorQueryElement extends \Dom\HTMLElement
{
    public static int $matches = 0;

    public function matches(string $selectors): bool
    {
        ++self::$matches;

        return parent::matches($selectors);
    }
}
