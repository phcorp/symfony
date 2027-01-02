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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\InlineBidi;

final class InlineBidiGrowthTest extends TestCase
{
    /**
     * A line of nested inline boxes, each holding a Hebrew and a Latin word, is put in visual order with work in
     * proportion to its boxes: the boxes share their ancestors, and each one is visited once a fragment, so twice as many
     * levels cost about twice as many steps, not four times.
     */
    public function testNestedInlineBoxesArePutInVisualOrderInProportionToTheirLevels()
    {
        $steps = [];
        foreach ([32, 64] as $depth) {
            $count = 0;
            $translate = static function (Fragment $fragment, float $dx, float $dy) use (&$count): Fragment {
                ++$count;

                return $fragment->with(new Rect($fragment->bounds->x + $dx, $fragment->bounds->y, $fragment->bounds->width, $fragment->bounds->height));
            };
            $measure = static function (string $text) use (&$count): float {
                ++$count;

                return 8.0 * mb_strlen($text);
            };
            $edges = static function () use (&$count): array {
                ++$count;

                return [0.0, 0.0, 0.0, 0.0];
            };
            $context = [];
            $remaining = 1000000;
            $ordered = InlineBidi::apply([self::nest($depth, 0.0)], 1, 'normal', $context, $measure, $edges, $translate, $remaining);
            $this->assertNotNull($ordered);
            $steps[] = $count + 1000000 - $remaining;
            $first = $ordered[0][0];
            while ($first->children) {
                $first = $first->children[0];
            }
            // Leftmost is the Latin word of the innermost box, the Hebrew words of its ancestors to its right
            $this->assertSame('a', $first->text);
        }

        $this->assertLessThan(2.5 * $steps[0], $steps[1], json_encode($steps));
    }

    private static function nest(int $depth, float $x): Fragment
    {
        $style = ['display' => 'inline', 'direction' => 'rtl'];
        $hebrew = new Fragment(null, new Rect($x, 0.0, 16.0, 16.0), $style, "\u{5D0} ");
        $inner = $depth > 1 ? [self::nest($depth - 1, $x + 16.0)] : [];
        $width = 16.0 + ($inner ? $inner[0]->bounds->width : 0.0) + 8.0;
        $latin = new Fragment(null, new Rect($x + $width - 8.0, 0.0, 8.0, 16.0), $style, 'a');

        return new Fragment(null, new Rect($x, 0.0, $width, 16.0), $style, null, [$hebrew, ...$inner, $latin]);
    }
}
