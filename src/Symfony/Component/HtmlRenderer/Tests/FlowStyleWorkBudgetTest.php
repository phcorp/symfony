<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

final class FlowStyleWorkBudgetTest extends TestCase
{
    #[DataProvider('lineCounts')]
    public function testSharingBoundsRepeatedStyleWorkWithoutRejectingLayout(int $lines, bool $retained)
    {
        $style = ['white-space' => 'pre', 'font-family' => str_repeat('m', 32768), 'font-size' => '16px', 'line-height' => '16px'];
        $box = new Box(null, 'block', $style, [], implode("\n", array_fill(0, $lines, 'A')));
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, null, true);
        $result = $engine->layout($box, 200, 100);
        $this->assertSame($retained, $engine->hasRetainedFlow());
        $this->assertCount($lines, $result->children);
        $this->assertSame('A', $result->children[0]->text);
        $this->assertSame(8.0, $result->children[0]->bounds->width);
        $this->assertSame(16.0 * ($lines - 1), $result->children[$lines - 1]->bounds->y);
        $minimumBytes = 0;
        foreach ($result->children as $child) {
            $minimumBytes += \strlen($child->style['font-family']);
        }
        $this->assertSame(32768 * $lines, $minimumBytes);
    }

    public static function lineCounts(): iterable
    {
        yield 'bounded repeated data' => [128, true];
        yield 'small shared graph with excessive serialization work' => [2048, false];
    }
}
