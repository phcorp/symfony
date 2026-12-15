<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

final class GridSelfAlignmentAutoTest extends TestCase
{
    /**
     * @param array<string, string> $item
     */
    #[DataProvider('provideItemStyles')]
    public function testAutoSelfAlignmentUsesTheItemsAlignmentOfTheGrid(array $item)
    {
        $grid = ['width' => '200px', 'height' => '100px', 'grid-template-rows' => '100px', 'align-items' => 'center', 'justify-items' => 'center', 'font-size' => '10px', 'line-height' => '10px'];
        $root = new Box(null, 'grid', $grid, [new Box(null, 'block', ['width' => '20px', 'height' => '20px'] + $item, [], '')]);
        $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($root, 200, 100);
        self::assertSame(90.0, $layout->children[0]->bounds->x);
        self::assertSame(40.0, $layout->children[0]->bounds->y);
    }

    public static function provideItemStyles(): iterable
    {
        yield 'implicit' => [[]];
        yield 'explicit align-self' => [['align-self' => 'auto']];
        yield 'explicit justify-self' => [['justify-self' => 'auto']];
        yield 'both explicit' => [['align-self' => 'auto', 'justify-self' => 'auto']];
    }
}
