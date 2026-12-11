<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\SelectListWidget;

final class FilteredSelectListTest extends TestCase
{
    public function testFilteringKeepsTheOriginalVisibleItemValuesAndMetadata()
    {
        $items = [['value' => 'apple', 'label' => 'Apple'], ['value' => 'banana', 'label' => 'Banana', 'checked' => true], ['value' => 'blueberry', 'label' => 'Blueberry', 'group' => 'Berries']];
        $list = new SelectListWidget($items);
        $context = new RenderContext(30, 24);
        self::assertCount(3, $list->render($context));
        $list->setFilter('B');
        $lines = array_map(AnsiUtils::stripAnsiCodes(...), $list->render($context));
        self::assertCount(2, $lines);
        self::assertStringContainsString('Banana', $lines[0]);
        self::assertStringContainsString('Blueberry', $lines[1]);
        self::assertSame($items[1], $list->getSelectedItem());
        $list->handleInput("\x1b[B");
        self::assertSame($items[2], $list->getSelectedItem());
        $list->setFilter('nonexistent');
        self::assertNull($list->getSelectedItem());
        self::assertStringNotContainsString('Banana', implode('', $list->render($context)));
        self::assertStringNotContainsString('Blueberry', implode('', $list->render($context)));
    }
}
