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

final class RetainedStyleSheetSelectorListTest extends TestCase
{
    #[DataProvider('provideSelectors')]
    public function testSelectorListsReturnUniqueIdentitiesInDocumentOrder(string $selector, array $indices, bool $xml)
    {
        $source = '<root><tui-text class="item first" title="a,b">same</tui-text><div><tui-text class="item second">same</tui-text></div></root>';
        $document = $xml ? \Dom\XMLDocument::createFromString($source) : \Dom\HTMLDocument::createFromString('<!doctype html>'.$source);
        $elements = iterator_to_array($document->getElementsByTagName('tui-text'), false);
        $expected = \array_map(static fn (int $index): \Dom\Element => $elements[$index], $indices);
        $matches = Selector::queryAll($document, $selector);
        $this->assertSame($expected, iterator_to_array($matches, false));
        $this->assertSame($expected, iterator_to_array($matches, false));
    }

    public static function provideSelectors(): iterable
    {
        foreach ([false, true] as $xml) {
            foreach ([
                'tui-text:first-child, .item' => [0, 1],
                '.item, .item' => [0, 1],
                '.second, .first' => [0, 1],
                'tui-text[title="a,b"]' => [0],
                ':is(.item, .first), .second' => [0, 1],
                ':is(.item, .first)' => [0, 1],
                '.missing, .absent' => [],
            ] as $selector => $indices) {
                yield ($xml ? 'xml ' : 'html ').$selector => [$selector, $indices, $xml];
            }
        }
    }

    public function testDistinctElementsWithIdenticalMarkupAreNotMerged()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p class="item">same</p><p class="item">same</p>');
        $expected = iterator_to_array($document->getElementsByTagName('p'), false);
        $this->assertCount(2, $expected);
        $this->assertNotSame($expected[0], $expected[1]);
        $this->assertSame($expected, iterator_to_array(Selector::queryAll($document, '.item, .item'), false));
    }
}
