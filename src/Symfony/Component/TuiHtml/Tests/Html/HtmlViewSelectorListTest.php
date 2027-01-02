<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class HtmlViewSelectorListTest extends TestCase
{
    #[DataProvider('provideSelectors')]
    public function testPublicQueriesKeepUniqueSourceElementsBeforeAndAfterRender(string $selector, array $indices)
    {
        $view = (new HtmlBuilder())->build('<!doctype html><tui-root><tui-text class="item first" title="a,b">same</tui-text><div><tui-text class="item second">same</tui-text></div></tui-root>');
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $elements = iterator_to_array($document->getElementsByTagName('tui-text'), false);
        $expected = \array_map(static fn (int $index): \Dom\Element => $elements[$index], $indices);
        $this->assertSame($expected, $view->querySelectorAll($selector));
        $this->assertSame($expected[0] ?? null, $view->querySelector($selector));
        $view->getSession()->render();
        $this->assertSame($expected, $view->querySelectorAll($selector));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideSelectors(): iterable
    {
        yield 'original overlapping selector' => ['tui-text:first-child, .item', [0, 1]];
        yield 'repeated selector' => ['.item, .item', [0, 1]];
        yield 'reversed alternatives' => ['.second, .first', [0, 1]];
        yield 'attribute comma' => ['tui-text[title="a,b"]', [0]];
        yield 'logical list' => [':is(.item, .first), .second', [0, 1]];
        yield 'empty' => ['.missing, .absent', []];
    }
}
