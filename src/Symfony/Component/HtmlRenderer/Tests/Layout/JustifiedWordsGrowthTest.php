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
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\InlineJustification;

final class JustifiedWordsGrowthTest extends TestCase
{
    /**
     * The words of a justified text are placed by their advances in its run, each measured between the graphemes around
     * it: a text twice as long measures about twice as many bytes, not four times as many.
     */
    public function testTheWordsOfALongJustifiedTextAreMeasuredInLinearTime()
    {
        $bytes = [];
        foreach ([400, 800] as $words) {
            $text = str_repeat('AVA ', $words).'end';
            $node = \Dom\HTMLDocument::createFromString('<!doctype html><p>'.$text.'</p>')->querySelector('p')->firstChild;
            $count = 0;
            $width = static fn (string $text): float => 8.0 * mb_strlen($text) - 0.5 * substr_count($text, 'AV');
            $measure = static function (string $text) use (&$count, $width): TextMetrics {
                $count += \strlen($text);

                return new TextMetrics($width($text), 12.8, 3.2);
            };
            $kerning = static function (string $previous, string $text, string $next) use (&$count, $width): float {
                $count += \strlen($previous.$text.$next);

                return $width($previous.$text.$next) - $width($previous.$next) - $width($text);
            };
            $remaining = 100000;
            $fragment = new Fragment($node, new Rect(0.0, 0.0, $width($text), 16.0), [], $text);
            $line = InlineJustification::apply([$fragment], 100.0, $measure, static fn (Fragment $part): Fragment => $part, static fn (array $lengths): array => $lengths, $remaining, 'auto', $kerning);
            $bytes[] = $count;
            // The words keep their kerning with the spaces, and the line its width plus the space given to it
            $children = $line[0]->children;
            $last = end($children);
            $this->assertEqualsWithDelta($width($text) + 100.0, $last->bounds->x + $last->bounds->width, 0.01);
        }

        $this->assertLessThan(2.5 * $bytes[0], $bytes[1], json_encode($bytes));
    }
}
