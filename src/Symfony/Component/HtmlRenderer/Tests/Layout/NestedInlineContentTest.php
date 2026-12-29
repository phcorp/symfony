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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\BlockFlowLayout;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NestedInlineContentTest extends TestCase
{
    public function testLineStartCheckReadsEachNestedInlineFragmentOnce()
    {
        $class = new \ReflectionClass(Fragment::class);
        $reads = 0;
        $levels = [];
        $fragment = new Fragment(null, new Rect(0.0, 0.0, 8.0, 16.0), ['display' => 'inline'], 'x');
        for ($depth = 0; $depth < 64; ++$depth) {
            $proxy = $class->newLazyProxy(static function () use (&$reads, $fragment): Fragment {
                ++$reads;

                return $fragment;
            });
            $levels[] = [$proxy, $fragment];
            $fragment = new Fragment(null, new Rect(0.0, 0.0, 8.0, 16.0), ['display' => 'inline'], null, [$proxy]);
        }
        $contentless = new \ReflectionMethod(BlockFlowLayout::class, 'contentless');
        foreach ($levels as [$proxy]) {
            foreach ($levels as [$other, $target]) {
                if ($class->isUninitializedLazyObject($other)) {
                    continue;
                }
                $class->resetAsLazyProxy($other, static function () use (&$reads, $target): Fragment {
                    ++$reads;

                    return $target;
                });
            }
            $this->assertFalse($contentless->invoke(null, $proxy));
        }

        $this->assertSame(\count($levels), $reads);
    }

    public function testInlineWidthsOfNestedPaddedInlinesReadEachBoxOnce()
    {
        $class = new \ReflectionClass(Box::class);
        $reads = 0;
        $levels = [];
        $style = ['padding-left' => '1px', 'border-left-width' => '1px', 'border-left-style' => 'solid'];
        $box = new Box(null, 'inline', [], [], 'word');
        for ($depth = 0; $depth < 64; ++$depth) {
            $proxy = $class->newLazyProxy(static function () use (&$reads, $box): Box {
                ++$reads;

                return $box;
            });
            $levels[] = [$proxy, $box];
            $box = new Box(null, 'inline', $style, [$proxy]);
        }
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $font = new FontStyle('monospace', 16, 16);
        $this->assertSame(4.0 * 8 + 128.0, $engine->inlineOuterWidth($box, 800.0, $font));
        foreach (array_reverse($levels) as $index => [$proxy]) {
            foreach ($levels as [$other, $target]) {
                if ($class->isUninitializedLazyObject($other)) {
                    continue;
                }
                $class->resetAsLazyProxy($other, static function () use (&$reads, $target): Box {
                    ++$reads;

                    return $target;
                });
            }
            $engine->inlineOuterWidth($proxy, 800.0 - $index, $font);
        }

        $this->assertLessThanOrEqual(3 * \count($levels), $reads);
    }

    /**
     * The run of boxes joined to a text that breaks is measured up to the next box that breaks: boxes each joined to
     * the next cost a scan of them, not one per box. A font family too long to key its measurements by keeps every
     * measurement of the scans visible.
     */
    #[DataProvider('joinedRuns')]
    public function testJoinedRunsAreMeasuredInProportionToTheirBoxes(\Closure $html)
    {
        $calls = [];
        foreach ([32, 64] as $count) {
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
            $result = (new HtmlRenderer())->render('<p style="margin:0;width:100000px;font-family:'.str_repeat('f', 300).'">'.$html($count).'</p>', new RenderingContext(400, 300, $measurer));
            $calls[] = $measurer->calls;
        }

        $this->assertCount(1, $result->getBounds($result->getDocument()->querySelector('p')));
        $this->assertLessThan(2.5 * $calls[0], $calls[1]);
    }

    public static function joinedRuns(): iterable
    {
        yield 'boxes that break, each joined to the next' => [static fn (int $count): string => str_repeat('<span>a b</span>', $count)];
        yield 'boxes joined to a text that breaks' => [static fn (int $count): string => 'x y'.str_repeat('<b>c</b>', $count)];
    }

    public function testInlineWidthsKeepTheAdvanceOfTabsAndTheBaseOfPercentages()
    {
        $font = new FontStyle('monospace', 16, 16);
        $cases = [
            [new Box(null, 'inline', ['white-space' => 'pre'], [], "\tx"), 800.0, 13.0],
            [new Box(null, 'inline', ['padding-left' => '10%'], [], 'x'), 400.0, 0.0],
        ];
        foreach ($cases as [$content, $width, $advance]) {
            $inner = new Box(null, 'inline', ['padding-left' => '1px'], [$content]);
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $engine->inlineOuterWidth($inner, 800.0, $font);

            $this->assertSame((new LayoutEngine(new MonospaceTextMeasurer()))->inlineOuterWidth($inner, $width, $font, $advance), $engine->inlineOuterWidth($inner, $width, $font, $advance));
        }
    }
}
