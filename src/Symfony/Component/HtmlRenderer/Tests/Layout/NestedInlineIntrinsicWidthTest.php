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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

final class NestedInlineIntrinsicWidthTest extends TestCase
{
    public function testNestedInlineBoxesAreMeasuredALinearNumberOfTimes()
    {
        $measurer = new class implements TextMeasurerInterface {
            public int $calls = 0;
            private MonospaceTextMeasurer $measurer;

            public function __construct()
            {
                $this->measurer = new MonospaceTextMeasurer();
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                ++$this->calls;

                return $this->measurer->measure($text, $font);
            }
        };
        $depth = 120;
        $box = null;
        for ($level = $depth; $level > 0; --$level) {
            $children = [new Box(null, 'inline', [], [], str_repeat(\chr(97 + $level % 26), 300))];
            if (null !== $box) {
                $children[] = $box;
            }
            $box = new Box(null, 'inline', [], $children);
        }

        (new LayoutEngine($measurer))->layout(new Box(null, 'block', [], [$box]), 100000.0, 600.0);

        $this->assertLessThan(20 * $depth, $measurer->calls);
    }
}
