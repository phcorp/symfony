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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ColumnFloatPushTest extends TestCase
{
    public function testEachColumnEndPushesItsFloat()
    {
        // Each float crosses the end of its column once the floats before it are pushed: the line before it ends that column
        $result = $this->render(8, new ColumnFloatPushMetrics());
        foreach (range(1, 7) as $i) {
            $this->assertSame(65.0 * $i, $result->getFirstBounds($result->getDocument()->getElementById('f'.$i))->x, 'Float '.$i);
            $this->assertSame(65.0 * ($i - 1), $result->getFirstBounds($result->getDocument()->getElementById('m'.$i))->x, 'Line before float '.$i);
        }
    }

    public function testTheLayoutsOfARowAreBounded()
    {
        // Each push lays the row out again: past the bound, twice the floats and columns cost about twice as much
        $counts = [];
        foreach ([16, 32] as $floats) {
            $this->render($floats, $metrics = new ColumnFloatPushMetrics());
            $counts[] = $metrics->calls;
        }
        $this->assertLessThan(2.5 * $counts[0], $counts[1]);
    }

    public function testAFloatGoesOnAtTheSideOfItsColumnOnceTheFloatBeforeItEnds()
    {
        // The first long float goes on in the second column at its side, where the second pair then starts
        $result = $this->renderResumed(2, new ColumnFloatPushMetrics());
        $document = $result->getDocument();
        $this->assertSame([[20.0, 100.0], [120.0], [140.0, 200.0]], \array_map(static fn (string $id): array => \array_map(static fn ($bounds): float => $bounds->x, $result->getBounds($document->getElementById($id))), ['l1', 's2', 'l2']));
    }

    public function testTheLayoutsOfFloatsGoingOnAtTheSideOfTheirColumnAreBounded()
    {
        // Each float going on past the end of the one before lays the row out again: twice the floats cost about twice as much
        $counts = [];
        foreach ([8, 16] as $floats) {
            $this->renderResumed($floats, $metrics = new ColumnFloatPushMetrics());
            $counts[] = $metrics->calls;
        }
        $this->assertLessThan(2.5 * $counts[0], $counts[1], json_encode($counts));
    }

    public function testABalancedRowTriesTheHeightItStartsFromInABoundedNumberOfLayouts()
    {
        // A pass that makes the columns taller lays the row out with the floats moved for the height it starts from, and once
        // more when that height does not hold it: as many layouts whatever the floats, and no more than three per pass
        $layouts = [];
        foreach ([4, 8] as $pairs) {
            $this->renderBalanced($pairs, $metrics = new ColumnFloatPushMetrics());
            // each layout of the row places each float once
            $layouts[] = $metrics->properties['float-exclusion-gap'] / (2 * $pairs);
        }
        $this->assertSame($layouts[0], $layouts[1]);
        $this->assertGreaterThan(2, $layouts[0]);
        $this->assertLessThanOrEqual(3 * 12, $layouts[0]);
    }

    public function testAFloatThatDoesNotFitStartsTheNextColumnAsTheFlowGoesOn()
    {
        // The float does not fit in the rest of the first column, where the paragraph after it goes on beside nothing
        foreach (['', 'height:63.34375px;column-fill:auto'] as $height) {
            $result = $this->renderAhead(1, $height, new ColumnFloatPushMetrics());
            $document = $result->getDocument();
            $this->assertSame([120.0, 0.0], [$result->getFirstBounds($document->getElementById('f1'))->x, $result->getFirstBounds($document->getElementById('f1'))->y], $height);
            $this->assertSame([0.0, 40.0], [$result->getFirstBounds($document->getElementById('p1'))->x, $result->getFirstBounds($document->getElementById('p1'))->y], $height);
        }
    }

    public function testTheLayoutsOfFloatsThatStartTheNextColumnAsTheFlowGoesOnAreBounded()
    {
        // Pushing each float ahead of the flow lays the row out again a bounded number of times, whatever the floats
        foreach (['', 'height:63.34375px;column-fill:auto'] as $height) {
            $layouts = [];
            foreach ([4, 8] as $groups) {
                $this->renderAhead($groups, $height, $metrics = new ColumnFloatPushMetrics());
                // each layout of the row places each float once
                $layouts[] = $metrics->properties['float-exclusion-gap'] / (2 * $groups);
            }
            $this->assertSame($layouts[0], $layouts[1], $height);
            $this->assertLessThanOrEqual(3 * 12, $layouts[0], $height);
        }
    }

    public function testWidowsCountTheLinesAfterABreakAsTheColumnWouldHoldThemPastItsEnd()
    {
        // The line after the break is still beside the floats of its column and the next one past it is not: two lines, which
        // widows let go to the next column, where they take one
        $result = $this->renderWidowed(1, new ColumnFloatPushMetrics());
        $bounds = $result->getBounds($result->getDocument()->getElementById('p1'));
        $this->assertSame(20.0, end($bounds)->height);
    }

    public function testTheLayoutsOfTheFlowWithItsFloatsCutAtTheEndsOfColumnsAreBounded()
    {
        // A pass lays the row out with the floats cut at the end of a bounded number of columns, whatever the columns
        $layouts = [];
        foreach ([2, 3] as $groups) {
            $this->renderWidowed($groups, $metrics = new ColumnFloatPushMetrics());
            // each layout of the row places each float once
            $layouts[] = $metrics->properties['float-exclusion-gap'] / (2 * $groups);
        }
        $this->assertSame($layouts[0], $layouts[1]);
        $this->assertLessThanOrEqual(3 * 12, $layouts[0]);
    }

    public function testPassesThatGoRoundACycleEndTheColumnsOfAHeightWhereWhatAFloatHoldsGoesOn()
    {
        // The passes alternate between two ends of the float: the last paragraph it holds goes on at the top of the seventh column,
        // not lower in the sixth
        $result = $this->renderCycle(1, new ColumnFloatPushMetrics());
        $bounds = $result->getFirstBounds($result->getDocument()->getElementById('q1'));
        $this->assertSame([720.0, 0.0], [$bounds->x, $bounds->y]);
    }

    public function testTheLayoutsOfPassesThatGoRoundACycleAreBounded()
    {
        // Each row goes round its cycle in as many layouts, whatever the rows
        $layouts = [];
        foreach ([1, 3] as $rows) {
            $this->renderCycle($rows, $metrics = new ColumnFloatPushMetrics());
            // each layout of a row places its float once
            $layouts[] = $metrics->properties['float-exclusion-gap'] / $rows;
        }
        $this->assertSame($layouts[0], $layouts[1]);
        $this->assertLessThanOrEqual(12, $layouts[0]);
    }

    private function renderCycle(int $rows, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $flow = '';
        foreach (range(1, $rows) as $i) {
            $flow .= '<div style="columns:3;column-gap:0;width:360px;height:82px;column-fill:auto"><p>'.str_repeat('ab cd ', 13).'</p><p style="orphans:1;widows:1">'.str_repeat('ab cd ', 7).'</p><div style="float:left;width:33px"><p>w <img width="20" height="22"></p><div style="height:58px;overflow:auto"></div><p style="margin-bottom:6px">w w w w w w</p><p id="q'.$i.'">w</p></div><p style="widows:1">'.str_repeat('ab cd ', 13).'</p></div>';
        }

        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style>'.$flow, new RenderingContext(800, 400, new MonospaceTextMeasurer(0.6020508), null, $metrics));
    }

    private function renderWidowed(int $groups, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $flow = '';
        foreach (range(1, $groups) as $i) {
            $flow .= '<p style="break-before:column">ab ab ab ab ab ab ab ab ab</p><div style="float:left;width:40px;padding-bottom:6px"><p style="margin-bottom:6px">w w w</p></div><div style="float:left;width:40px;padding-bottom:29px"><p>w w</p><p style="line-height:12px;margin-bottom:16px">w w w w</p><p style="line-height:12px">w w</p><p style="line-height:12px;margin-bottom:6px">w w w w w</p><p style="line-height:30px;margin-bottom:16px">w w w w</p></div><div style="height:6px"></div><p id="p'.$i.'" style="margin-bottom:25px">ab cd ab cd ab cd ab cd ab cd</p><div style="height:31px"></div>';
        }
        $width = 360 * $groups;

        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style><div style="columns:'.(3 * $groups).';column-gap:0;width:'.$width.'px">'.$flow.'</div>', new RenderingContext($width, 400, new MonospaceTextMeasurer(0.6020508), null, $metrics));
    }

    private function renderAhead(int $groups, string $height, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $flow = '';
        foreach (range(1, $groups) as $i) {
            $flow .= '<p style="break-before:column">ab ab ab ab ab ab ab</p><div id="f'.$i.'" style="float:left;width:40px;padding-bottom:10px"><p style="margin-bottom:16px">w w w w w</p><p style="line-height:12px">w</p></div><div style="float:right;width:40px;padding-bottom:17px"><p style="margin-bottom:6px">w w w w</p></div><p id="p'.$i.'">ab cd</p><p>ab cd ab cd ab cd ab cd</p><p style="margin-bottom:10px">ab cd ab cd</p>';
        }
        $width = 360 * $groups;

        // with the advance of Chrome's monospace font, which breaks the lines beside the floats as Chrome does
        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style><div style="columns:'.(3 * $groups).';column-gap:0;width:'.$width.'px;'.$height.'">'.$flow.'</div>', new RenderingContext($width, 400, new MonospaceTextMeasurer(0.6020508), null, $metrics));
    }

    private function renderBalanced(int $pairs, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $flow = str_repeat('<p>ab ab ab ab ab ab ab ab ab</p><div style="float:left;width:40px;padding-bottom:6px"><p style="margin-bottom:6px">w w w</p></div><div style="float:left;width:40px;padding-bottom:29px"><p>w w</p><p style="line-height:12px">w w w w w w w</p></div><p>ab cd ab cd ab cd ab cd ab cd</p>', $pairs);
        $width = 360 * $pairs;

        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style><div style="columns:'.(3 * $pairs).';column-gap:0;width:'.$width.'px">'.$flow.'</div>', new RenderingContext($width, 400, null, null, $metrics));
    }

    private function renderResumed(int $floats, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $flow = '';
        foreach (range(1, $floats) as $i) {
            $flow .= '<div id="s'.$i.'" style="float:left;width:20px;height:40px"></div><div id="l'.$i.'" style="float:left;width:20px">'.str_repeat('w<br>', 7).'</div>'.str_repeat('l<br>', 5);
        }
        $width = 100 * 2 * $floats;

        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style><div style="columns:'.(2 * $floats).';column-gap:0;width:'.$width.'px;height:100px;column-fill:auto"><p>'.$flow.'z</p></div>', new RenderingContext($width, 400, null, null, $metrics));
    }

    private function render(int $floats, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $image = 'data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2730%27 height=%2730%27/%3E';
        $flow = '';
        foreach (range(1, $floats) as $i) {
            $flow .= str_repeat('l<br>', 4).'<img id="f'.$i.'" src="'.$image.'" style="float:left;width:20px;height:60px"><span id="m'.$i.'">m</span><br>';
        }
        $width = 65 * ($floats + 1);

        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style><div style="columns:'.($floats + 1).';column-gap:0;width:'.$width.'px;height:100px;column-fill:auto"><p>'.$flow.'z</p></div>', new RenderingContext($width, 400, null, null, $metrics));
    }
}

/**
 * Counts the lengths the layout constrains, which each layout of the row does again.
 */
final class ColumnFloatPushMetrics implements LayoutMetricsInterface
{
    public int $calls = 0;
    /** @var array<string, int> */
    public array $properties = [];

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        ++$this->calls;
        $this->properties[$property] = ($this->properties[$property] ?? 0) + 1;

        return $length;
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
}
