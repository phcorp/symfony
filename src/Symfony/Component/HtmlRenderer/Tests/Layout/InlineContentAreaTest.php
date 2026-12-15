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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

/**
 * The client rects of inline boxes span the ascent and descent of their font, as Chrome gives them, where no Chrome
 * reference shows it.
 */
final class InlineContentAreaTest extends TestCase
{
    public function testTheBoxesOfGeneratedContentSpanTheAscentAndDescentOfItsFont()
    {
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0;font:16px/30px monospace}span::before{content:"ab"}</style><p><span id="s">x</span></p>', new RenderingContext(200, 100));
        $result = $session->render();
        $span = $session->getDocument()->getElementById('s');
        [$text] = $result->getBounds($span->firstChild);
        $before = $result->getBounds($span, 'before');
        $this->assertNotEmpty($before);
        foreach ($before as $bounds) {
            $this->assertSame([$text->y, $text->height], [$bounds->y, $bounds->height]);
        }
    }

    public function testAnInlineBoxLaidOutOverSeveralLinesInAComposedTreeSpansThem()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0;font:16px/21px monospace}</style><p><span id="host"><template shadowrootmode="open"><b>aaa bbb ccc ddd eee fff</b></template></span></p>', new RenderingContext(60, 100));
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('host'));
        // Its box spans its three lines, not one line at the bottom of the last
        $this->assertEquals([new Rect(0.0, 16.0, 60.0, 63.0)], $bounds);
    }

    public function testAnInlineBoxEndingInAnAtomicInlineOverSeveralLinesInAComposedTreeSpansThem()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0;font:16px/21px monospace}</style><p><span id="host"><template shadowrootmode="open"><b>aaa bbb ccc ddd eee<img src="data:," width="5" height="5"></b></template></span></p>', new RenderingContext(60, 100));
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('host'));
        $this->assertEquals([new Rect(0.0, 16.0, 60.0, 63.0)], $bounds);
    }

    public function testTheTopOfAnInlineBoxWhoseBaselineATallerChildMovesIsOnTheGridOfTheLayoutMetrics()
    {
        // The grid moves the top of a text in its line box, which the baseline moves as a whole
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0;font:16px/21px monospace}</style><p>Say <span id="s" style="position:relative">a<big style="font-size:32px">B</big></span></p>', new RenderingContext(200, 100, null, null, self::rowMetrics()));
        $result = $session->render();
        $span = $session->getDocument()->getElementById('s');
        [$text] = $result->getBounds($span->firstChild);
        [$box] = $result->getBounds($span);
        $this->assertSame($text->y, $box->y);
    }

    public function testTheTopOfAnInlineBoxMovesOnTheGridOfTheLayoutMetricsAsThatOfItsText()
    {
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0;font:16px/31px monospace}</style><p>Say <span id="s" style="position:relative">one</span></p>', new RenderingContext(200, 100, null, null, self::rowMetrics()));
        $result = $session->render();
        $span = $session->getDocument()->getElementById('s');
        [$text] = $result->getBounds($span->firstChild);
        [$box] = $result->getBounds($span);
        $this->assertSame([$text->y, $text->height], [$box->y, $box->height]);
    }

    /**
     * Metrics that put the top of a text at the top of its row, as a terminal does.
     */
    private static function rowMetrics(): LayoutMetricsInterface
    {
        return new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return 'text-hit-top' === $property ? 0.0 : $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }

    public function testTouchingRunsJoinRightToLeftAsLeftToRight()
    {
        $joined = (new \ReflectionMethod(RenderingResult::class, 'joinedParts'))->invoke(null, [new Rect(30.0, 0.0, 10.0, 16.0), new Rect(20.0, 0.0, 10.0, 16.0), new Rect(5.0, 0.0, 10.0, 16.0)]);
        $this->assertEquals([new Rect(20.0, 0.0, 20.0, 16.0), new Rect(5.0, 0.0, 10.0, 16.0)], $joined);
    }

    public function testTheItemsOfNestedInlineBoxesWithoutABoxOfTheirOwnCostInProportionToTheirLevels()
    {
        $reads = [];
        foreach ([20, 40] as $levels) {
            $html = '<style>html,body{margin:0;font:16px/21px monospace}</style><p>'.str_repeat('<span>', $levels).'a'.str_repeat('</span>', $levels).'</p>';
            $session = new HtmlRenderer()->createSession($html, new RenderingContext(2000, 100));
            $result = $session->render();
            $styles = new class extends \SplObjectStorage {
                public int $reads = 0;

                public function offsetExists($object): bool
                {
                    ++$this->reads;

                    return parent::offsetExists($object);
                }

                public function offsetGet($object): mixed
                {
                    ++$this->reads;

                    return parent::offsetGet($object);
                }
            };
            $original = (new \ReflectionProperty(RenderingResult::class, 'styles'))->getValue($result);
            foreach ($original as $node) {
                $styles[$node] = $original[$node];
            }
            $property = static fn (string $name): mixed => (new \ReflectionProperty(RenderingResult::class, $name))->getValue($result);
            $counted = new RenderingResult($property('document'), $styles, $property('layout'), $property('displayList'));
            $counted->getBounds($session->getDocument()->documentElement);
            $styles->reads = 0;
            // Its only item is the text of the innermost
            $this->assertCount(1, $counted->getBounds($session->getDocument()->querySelector('p > span')));
            $reads[$levels] = $styles->reads;
        }
        // Twice as many levels read the styles about twice as often, not four times
        $this->assertLessThan(3 * $reads[20], $reads[40]);
    }
}
