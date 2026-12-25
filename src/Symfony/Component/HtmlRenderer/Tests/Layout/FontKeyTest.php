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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

class FontKeyTest extends TestCase
{
    public function testManyDistinctFontsRemainDistinctWhenTheEngineAndProvidersAreReused()
    {
        $measurer = new class implements TextMeasurerInterface {
            public float $factor = 1;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(mb_strlen($text) * $font->size * $this->factor, 8, 2);
            }
        };
        $children = [];
        // Sizes 1/64 pixel apart, which layout units keep apart
        for ($index = 0; $index < 600; ++$index) {
            $children[] = new Box(null, 'block', ['width' => '1ch', 'height' => '1px', 'font-size' => (8 + $index / 64).'px']);
        }
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], $children);
        $engine = new LayoutEngine($measurer);
        foreach ([1.0, 2.0, 1.0] as $factor) {
            $measurer->factor = $factor;
            $layout = $engine->layout($box, 400, 200);
            foreach ($layout->children as $index => $child) {
                $this->assertEqualsWithDelta((8 + $index / 64) * $factor, $child->bounds->width, 1e-10);
            }
        }
    }

    public function testFractionalFontKeysStayDistinctAtLowSerializationPrecision()
    {
        $previous = ini_set('serialize_precision', '3');
        try {
            $measurer = new class implements TextMeasurerInterface {
                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    return new TextMetrics(mb_strlen($text) * $font->size, 8, 2);
                }
            };
            $box = new Box(null, 'block', [], [
                // Both are 16 at this precision, and stay apart in layout units of 1/64 pixel
                new Box(null, 'block', ['width' => '1ch', 'height' => '1px', 'font-size' => '16.015625px']),
                new Box(null, 'block', ['width' => '1ch', 'height' => '1px', 'font-size' => '16.03125px']),
            ]);
            $layout = new LayoutEngine($measurer)->layout($box, 100, 100);
            $this->assertSame(16.015625, $layout->children[0]->bounds->width);
            $this->assertSame(16.03125, $layout->children[1]->bounds->width);
        } finally {
            if (false !== $previous) {
                ini_set('serialize_precision', $previous);
            }
        }
    }
}
