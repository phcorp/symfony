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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class BlockFormattingClearanceTest extends TestCase
{
    #[DataProvider('provideCases')]
    public function testClearanceUsesTheBlockFormattingRootsBorderEdge(string $html, float $x, float $y, float $width)
    {
        $result = new HtmlRenderer()->render($html, new RenderingContext(200, 5000, null, null, null, null, [], ''));
        $subject = $result->getDocument()->getElementById('subject');
        $bounds = $result->getBounds($subject)[0];
        $this->assertSame($x, $bounds->x);
        $this->assertSame($y, $bounds->y);
        $this->assertSame($width, $bounds->width);
        $this->assertSame(16.0, $bounds->height);
        $this->assertSame('S', $subject->textContent);
    }

    public static function provideCases(): iterable
    {
        $start = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}main{display:flow-root;width:160px}</style><main>';
        foreach (['block', 'flow-root', 'flex', 'grid', 'table'] as $display) {
            foreach (['left', 'right'] as $side) {
                foreach ([32, 0, -16] as $margin) {
                    yield $display.' '.$side.' '.$margin => [$start.'<div style="float:'.$side.';width:40px;height:48px">F</div><div id="subject" style="display:'.$display.';clear:both;margin-top:'.$margin.'px;width:80px;height:16px">S</div></main>', 0.0, 48.0, 80.0];
                }
            }
        }
        foreach (['flow-root', 'flex', 'grid', 'table'] as $display) {
            foreach (['left', 'right'] as $clear) {
                foreach ([[48, 96, 32], [48, 32, 32], [48, 96, -1000], [2048, 4096, 1024]] as [$end, $otherEnd, $margin]) {
                    foreach ([110, 130] as $width) {
                        $other = 'left' === $clear ? 'right' : 'left';
                        $y = $otherEnd > $end && $width > 120 ? $otherEnd : $end;
                        $x = $y < $otherEnd && 'right' === $clear ? 40.0 : 0.0;
                        yield implode('-', [$display, $clear, $end, $otherEnd, $margin, $width]) => [
                            $start
                                .'<div style="float:'
                                .$clear
                                .';width:40px;height:'
                                .$end
                                .'px">F</div><div style="float:'
                                .$other
                                .';width:40px;height:'
                                .$otherEnd
                                .'px">G</div><div id="subject" style="display:'
                                .$display
                                .';clear:'
                                .$clear
                                .';margin-top:'
                                .$margin
                                .'px;width:'
                                .$width
                                .'px;height:16px">S</div></main>',
                            $x,
                            (float) $y,
                            (float) $width,
                        ];
                    }
                }
            }
        }
    }
}
