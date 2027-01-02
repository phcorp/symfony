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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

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
        $this->assertSame(90.0, $layout->children[0]->bounds->x);
        $this->assertSame(40.0, $layout->children[0]->bounds->y);
    }

    public static function provideItemStyles(): iterable
    {
        yield 'implicit' => [[]];
        yield 'explicit align-self' => [['align-self' => 'auto']];
        yield 'explicit justify-self' => [['justify-self' => 'auto']];
        yield 'both explicit' => [['align-self' => 'auto', 'justify-self' => 'auto']];
    }

    /**
     * Like Chrome, which lays the field out in a vertical writing mode this does not, auto margins keep a field of a grid
     * in a vertical writing mode from stretching, and align it.
     */
    public function testAutoMarginsKeepAFieldOfAVerticalGridFromStretching()
    {
        $grid = '<div style="display:grid;writing-mode:vertical-rl;height:200px;width:300px">%s</div>';
        $result = new HtmlRenderer()->render('<!DOCTYPE html><body style="margin:0">'.\sprintf($grid, '<input style="margin-left:auto;margin-right:auto">').\sprintf($grid, '<input style="margin-top:auto">'), new RenderingContext(800, 600));
        [$centered, $lowered] = \array_map(static fn (\Dom\Element $input) => $result->getBounds($input)[0], iterator_to_array($result->getDocument()->querySelectorAll('input')));

        $this->assertLessThan(300.0, $centered->width);
        $this->assertEqualsWithDelta((300.0 - $centered->width) / 2, $centered->x, 0.01);
        $this->assertLessThan(200.0, $lowered->height);
        $this->assertEqualsWithDelta(400.0, $lowered->y + $lowered->height, 0.01);
    }
}
