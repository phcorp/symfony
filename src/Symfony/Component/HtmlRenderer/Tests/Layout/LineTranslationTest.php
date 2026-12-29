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
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutBudget;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LineMetrics;
use Symfony\Component\HtmlRenderer\Layout\LineTranslation;
use Symfony\Component\HtmlRenderer\Layout\PlacementMemo;

final class LineTranslationTest extends TestCase
{
    /**
     * Offsets added one after the other round differently than their sum: copies of copies add them in that order.
     */
    public function testCopiesAreWhereTranslatedFragmentsWouldBe()
    {
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $translation = new LineTranslation(new \SplObjectStorage(), new \WeakMap(), new \WeakMap(), new PlacementMemo(), new LayoutBudget());
        $translated = $copied = null;
        foreach ([[0.1, 0.7], [1 / 3, -0.2], [0.0, 2.9], [1e-3, 0.3], [-0.0, 1 / 7]] as $level => [$x, $y]) {
            $leaf = new Fragment(null, new Rect(0.1 * $level, 1 / 3 + $level, 8.0, 16.0), ['display' => 'inline'], 'x');
            $transformed = new Fragment(null, new Rect(0.3, 0.6, 8.0, 16.0), ['display' => 'inline'], null, [$leaf], transform: [1.0, 0.0, 0.0, 1.0, 0.1, 0.2]);
            $translated = $engine->translate(new Fragment(null, new Rect(0.2, 0.1 * $level, 8.0, 16.0), ['display' => 'inline'], null, [$leaf, $transformed, ...(null === $translated ? [] : [$translated])]), $x, $y);
            $copied = $translation->translate(new Fragment(null, new Rect(0.2, 0.1 * $level, 8.0, 16.0), ['display' => 'inline'], null, [$leaf, $transformed, ...(null === $copied ? [] : [$copied])]), $x, $y);
            // Moved again before it is read, as the lines of the inline boxes around it move it
            $translated = $engine->translate($translated, $y, $x);
            $copied = $translation->translate($copied, $y, $x);
        }

        $this->assertSame(self::geometry($translated), self::geometry($copied));
    }

    /**
     * Each level of nested inline boxes moves the lines of the levels in it: a copy is made of each fragment once per
     * level that reads it, not once per level around it. The copies count as the entries they give to a map of the
     * fragments they copy.
     */
    public function testNestedLevelsCopyEachFragmentOnce()
    {
        $copies = [];
        foreach ([32, 64] as $depth) {
            $positioned = new \SplObjectStorage();
            $translation = new LineTranslation($positioned, new \WeakMap(), new \WeakMap(), new PlacementMemo(), new LayoutBudget());
            $fragment = null;
            for ($level = 0; $level < $depth; ++$level) {
                $leaf = new Fragment(null, new Rect(0.0, 0.0, 8.0, 16.0), ['display' => 'inline'], 'x');
                $fragment = new Fragment(null, new Rect(0.0, 0.0, 8.0 * ($level + 1), 16.0), ['display' => 'inline'], null, [$leaf, ...(null === $fragment ? [] : [$fragment])]);
                $positioned[$leaf] = $positioned[$fragment] = $level;
                $fragment = $translation->translate($fragment, 0.0, 16.0);
            }
            $geometry = self::geometry($fragment);
            $copies[] = \count($positioned);
        }

        // The innermost level was moved by each level
        $this->assertSame(pack('e4', 0.0, 16.0 * 64, 8.0, 16.0), $geometry[\count($geometry) - 1][0]);
        $this->assertLessThan(2.5 * $copies[0], $copies[1]);
    }

    /**
     * The copies count against the budget of the layout, those built when they are read too: reading never fails, as
     * painters read copies after their layout, but the next copy that the layout moves stops it once the budget is spent.
     */
    public function testCopiesStopAtTheBudgetOfTheLayout()
    {
        $budget = new LayoutBudget();
        $budget->lineCopies = 30;
        $translation = new LineTranslation(new \SplObjectStorage(), new \WeakMap(), new \WeakMap(), new PlacementMemo(), $budget);
        $fragment = null;
        for ($level = 0; $level < 20; ++$level) {
            $leaf = new Fragment(null, new Rect(0.0, 0.0, 8.0, 16.0), ['display' => 'inline'], 'x');
            $fragment = $translation->translate(new Fragment(null, new Rect(0.0, 0.0, 8.0, 16.0), ['display' => 'inline'], null, [$leaf, ...(null === $fragment ? [] : [$fragment])]), 0.0, 16.0);
        }
        $this->assertSame(10, $budget->lineCopies);

        $this->assertCount(40, self::geometry($fragment));
        $this->assertLessThan(0, $budget->lineCopies);
        $this->expectException(LengthException::class);
        $translation->translate($fragment, 0.0, 16.0);
    }

    /**
     * The baseline of a copy is that of the fragment it copies, unless moving coordinates changes their differences: 0.7
     * and 0.1 moved by 0.2 are 0.59999999999999987 apart, not 0.59999999999999998.
     */
    public function testCopiesKeepTheBaselineOfTheirFragmentWhereMovingIsExact()
    {
        $placements = new PlacementMemo();
        $translation = new LineTranslation(new \SplObjectStorage(), new \WeakMap(), new \WeakMap(), $placements, new LayoutBudget());
        $baseline = new \ReflectionMethod(LineMetrics::class, 'lineBaselineOffset');
        foreach ([[0.25, 0.75, 0.5, true], [0.1, 0.7, 0.2, false], [0.25, 0.75, 0.1, false]] as [$top, $childTop, $y, $kept]) {
            $text = new Fragment(null, new Rect(0.0, $childTop, 8.0, 16.0), ['display' => 'inline', '-renderer-baseline' => '0'], 'x');
            $fragment = new Fragment(null, new Rect(0.0, $top, 8.0, 16.0), ['display' => 'inline'], null, [$text]);
            $this->assertSame($childTop - $top, $baseline->invoke(null, $fragment, $placements));
            $copy = $translation->translate($fragment, 0.0, $y);

            $found = false;
            $offset = $placements->lineBaseline($copy, static function () use (&$found, $copy, $baseline): ?float {
                $found = true;

                return $baseline->invoke(null, $copy);
            });
            $this->assertSame(!$kept, $found);
            $this->assertSame(($childTop + $y) - ($top + $y), $offset);
        }
    }

    /**
     * @return list<array{string, ?array<int, float>}>
     */
    private static function geometry(Fragment $fragment): array
    {
        $geometry = [[pack('e4', $fragment->bounds->x, $fragment->bounds->y, $fragment->bounds->width, $fragment->bounds->height), $fragment->transform]];
        foreach ($fragment->children as $child) {
            array_push($geometry, ...self::geometry($child));
        }

        return $geometry;
    }
}
