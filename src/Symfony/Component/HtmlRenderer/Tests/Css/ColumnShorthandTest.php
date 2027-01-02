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
use Symfony\Component\HtmlRenderer\Css\Declaration;
use Symfony\Component\HtmlRenderer\Css\DeclarationExpander;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ColumnShorthandTest extends TestCase
{
    /**
     * @param array<string, string>|null $expected
     */
    #[DataProvider('provideColumns')]
    public function testColumnsSetsBothLonghands(string $value, ?array $expected)
    {
        $values = array_column(DeclarationExpander::expand(new Declaration('columns', $value)), 'value', 'property');
        $this->assertSame($expected, $expected ? array_intersect_key($values, $expected) : ($values ?: null));
    }

    public static function provideColumns(): iterable
    {
        yield 'count' => ['2', ['column-width' => 'auto', 'column-count' => '2']];
        yield 'width' => ['10em', ['column-width' => '10em', 'column-count' => 'auto']];
        yield 'both in any order' => ['3 10em', ['column-width' => '10em', 'column-count' => '3']];
        yield 'auto and count' => ['auto 2', ['column-width' => 'auto', 'column-count' => '2']];
        yield 'two counts' => ['2 2', null];
        yield 'zero count' => ['0', null];
        yield 'three parts' => ['auto auto auto', null];
    }

    public function testColumnRuleSetsEveryLonghand()
    {
        $values = array_column(DeclarationExpander::expand(new Declaration('column-rule', 'blue 4px')), 'value', 'property');
        $this->assertSame('4px', $values['column-rule-width'] ?? null);
        $this->assertSame('none', $values['column-rule-style'] ?? null);
        $this->assertSame('blue', $values['column-rule-color'] ?? null);
        $this->assertSame([], DeclarationExpander::expand(new Declaration('column-rule', 'solid solid')));
    }

    public function testLaterShorthandsOverrideEarlierLonghands()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#a{column-count:3;columns:2}#b{column-rule-color:red;column-rule:4px solid blue}#c{column-rule:4px solid blue;column-rule-color:red}</style><div id="a"></div><div id="b"></div><div id="c"></div>');
        $styles = (new StyleResolver())->resolve($document, 100, 100);
        $this->assertSame('2', $styles[$document->getElementById('a')]['column-count'] ?? null);
        $this->assertSame('blue', $styles[$document->getElementById('b')]['column-rule-color'] ?? null);
        $this->assertSame('red', $styles[$document->getElementById('c')]['column-rule-color'] ?? null);
    }

    public function testShorthandDecidesTheColumnCountOverAnEarlierLonghand()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:300px;column-gap:0;column-count:3;columns:2"><p style="margin:0">a</p><p style="margin:0">b</p><p style="margin:0">c</p></div>');
        $result = (new HtmlRenderer())->createSession($document, new RenderingContext(400, 300))->render();
        $xs = \array_map(static fn (\Dom\Element $p): float => $result->getBounds($p)[0]->x, iterator_to_array($document->querySelectorAll('p')));
        $this->assertSame([8.0, 8.0, 158.0], $xs);
    }
}
