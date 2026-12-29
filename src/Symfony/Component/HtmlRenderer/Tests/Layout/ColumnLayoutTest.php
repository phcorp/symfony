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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ColumnLayoutTest extends TestCase
{
    private function render(string $content, string $css = '', float $viewportWidth = 200)
    {
        return (new HtmlRenderer())->render('<style>main{width:100.5px;columns:2;column-gap:.5px;font-size:10px;line-height:10px}p,h2{margin:0;font-size:10px;line-height:10px}'.$css.'</style><main>'.$content.'</main>', new RenderingContext($viewportWidth, 200, null, null, null, null, [], ''));
    }

    public function testBalancedColumnsRetainFractionalWidthsAndDocumentOrder()
    {
        $result = $this->render('<p>a</p><p>b</p><p>c</p><p>d</p>');
        $elements = $result->getDocument()->querySelectorAll('p');
        $this->assertSame(50.0, $result->getBounds($elements[0])[0]->width);
        $this->assertSame(0.0, $result->getBounds($elements[1])[0]->x);
        $this->assertSame(50.5, $result->getBounds($elements[2])[0]->x);
        $this->assertSame(0.0, $result->getBounds($elements[2])[0]->y);
        $this->assertSame($elements[2], $result->getElementAt(51, 1));
        $this->assertSame('abcd', implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
    }

    public function testAutoFillUsesDefiniteHeightAndForcedBreaksStartNewColumns()
    {
        $result = $this->render('<p>a</p><p>b</p><p>c</p><p>d</p>', 'main{height:30.25px;column-fill:auto}');
        $elements = $result->getDocument()->querySelectorAll('p');
        $this->assertSame(0.0, $result->getBounds($elements[2])[0]->x);
        $this->assertSame(50.5, $result->getBounds($elements[3])[0]->x);
        $result = $this->render('<p>a</p><p style="break-before:column">b</p><p>c</p>');
        $elements = $result->getDocument()->querySelectorAll('p');
        $this->assertSame(50.5, $result->getBounds($elements[1])[0]->x);
        $this->assertSame(10.0, $result->getBounds($elements[2])[0]->y);
    }

    public function testAvoidKeepsBlockTogetherAndWidowsConstrainTextFragments()
    {
        $result = $this->render('<section style="break-inside:avoid"><p>a</p><p>b</p><p>c</p></section><p>d</p>');
        $elements = $result->getDocument()->querySelectorAll('p');
        $this->assertSame(0.0, $result->getBounds($elements[2])[0]->x);
        $this->assertSame(50.5, $result->getBounds($elements[3])[0]->x);
        $result = $this->render('<p id="text">1<br>2<br>3<br>4</p>', 'p{orphans:1;widows:3}');
        $bounds = $result->getBounds($result->getDocument()->querySelector('#text'));
        $this->assertCount(2, $bounds);
        $this->assertSame(30.0, $bounds[0]->height);
        $this->assertSame(30.0, $bounds[1]->height);
    }

    public function testNestedSpannerSeparatesBalancedRunsWithoutLosingContent()
    {
        $result = $this->render('<section><p>a</p><p>b</p><h2>Title</h2><p>c</p><p>d</p></section>', 'h2{column-span:all}');
        $heading = $result->getBounds($result->getDocument()->querySelector('h2'))[0];
        $this->assertSame(100.5, $heading->width);
        $this->assertSame(10.0, $heading->y);
        $elements = $result->getDocument()->querySelectorAll('p');
        $this->assertSame(20.0, $result->getBounds($elements[2])[0]->y);
        $this->assertSame(50.5, $result->getBounds($elements[3])[0]->x);
        $this->assertSame('abTitlecd', implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
    }

    public function testCjkTextIsFragmentedAtItsMeasuredLines()
    {
        $result = $this->render('<p>日本語中文日本語中文日本語中文日本語中文</p>', 'main{width:40px;column-gap:0}p{orphans:1;widows:1}');
        $bounds = $result->getBounds($result->getDocument()->querySelector('p'));
        $this->assertCount(2, $bounds);
        $this->assertSame(20.0, $bounds[1]->x);
        $this->assertSame('日本語中文日本語中文日本語中文日本語中文', implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
    }

    public function testRtlColumnOrderAndRulesOnlyBetweenOccupiedColumns()
    {
        $result = $this->render('<p>a</p><p>b</p><p>c</p><p>d</p>', 'main{columns:3;column-gap:2px;direction:rtl;height:30px;column-fill:auto;column-rule:1px dashed red}');
        $elements = $result->getDocument()->querySelectorAll('p');
        $this->assertGreaterThan($result->getBounds($elements[3])[0]->x, $result->getBounds($elements[0])[0]->x);
        $rules = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        $this->assertCount(1, $rules);
        $this->assertSame('dashed', $rules[0]['sides']['left']['style']);
        $this->assertSame(30.0, $rules[0]['height']);
    }

    public function testDefiniteHeightCreatesVisibleOverflowColumnsWithoutLosingText()
    {
        // The viewport is wide enough for the overflow columns: hit testing ends at its port
        $result = $this->render('<p>a</p><p>b</p><p>c</p><p>d</p><p>e</p>', 'main{height:10px;column-fill:auto;overflow:visible}', 300);
        $elements = $result->getDocument()->querySelectorAll('p');
        $last = $result->getBounds($elements[4])[0];
        $this->assertSame(202.0, $last->x);
        $this->assertSame(0.0, $last->y);
        $this->assertSame($elements[4], $result->getElementAt(203, 1));
        $this->assertSame('abcde', implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
    }

    /**
     * What overflows a box of a fixed height in a float goes on in as many columns as its lines at most, also when a spanner
     * leaves the columns a sliver of their height, or none of it.
     */
    #[TestWith(['39.99px'])]
    #[TestWith(['40px'])]
    public function testWhatOverflowsABoxOfAFixedHeightInAFloatTakesAColumnForEachOfItsLinesAtMostBelowASpanner(string $spanner)
    {
        $result = $this->render('<h2 style="column-span:all;height:'.$spanner.'">s</h2><div style="float:left;width:40px"><div style="height:10px"><p>a</p><p>b</p><p>c</p><p>d</p><p>e</p><p>f</p></div></div>', 'main{height:40px;column-fill:auto;overflow:visible}', 2000);
        $box = $result->getDocument()->querySelector('div div');
        $this->assertLessThanOrEqual(6, \count($result->getBounds($box)));
        $this->assertSame('abcdefs', implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
    }

    public function testContentWiderThanItsColumnIsNotClipped()
    {
        $result = $this->render('<p>aaaaaaaaaaaaaaaaaaaa</p><p>bbbbbbbbbbbbbbbbbbbb</p>', 'main{columns:5}');
        $operations = $result->getDisplayList()->getOperations();
        $this->assertFalse(array_any($operations, static fn (array $op): bool => 'push-clip' === $op['type']));
        $this->assertSame(['aaaaaaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbb'], array_column(array_values(array_filter($operations, static fn (array $op): bool => 'text' === $op['type'])), 'text'));
    }

    public function testARuleOfZeroWidthIsNotDrawnWhenItsWidthIsAlsoAColorName()
    {
        $context = new RenderingContext(200, 200, null, null, null, null, [], '', [], null, null, static fn (string $name): ?array => '0' === $name ? [[0.0, 0.0, 0.0], 1.0] : null);
        $result = (new HtmlRenderer())->render('<style>main{width:100px;column-count:2;column-rule:0 solid}p{margin:0}</style><main><p>a</p><p>b</p></main>', $context);
        $this->assertFalse(array_any($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
    }

    public function testATableIsNotBrokenInTheSpacingBelowItsRows()
    {
        $result = (new HtmlRenderer())->render('<div style="columns:2"><table id="t" style="border:1px solid"><tr><td>x</td></tr></table></div>', new RenderingContext(240, 160));
        $bounds = $result->getBounds($result->getDocument()->getElementById('t'));
        $this->assertCount(1, $bounds);
        $this->assertSame(8.0, $bounds[0]->x);
    }

    public function testAnEmptyPaddedPartOfAnInlineBoxHoldingOnlyAPositionedBoxIsALine()
    {
        // Chrome 159 puts the block in the first column below the line of that part, and the two lines after it in the second
        // column; the line of that part is not compared, as it is taller than in Chrome. A margin makes a line in standards
        // mode only
        foreach (['padding-left:3px', 'border-left:3px solid', 'margin-left:5px'] as $edge) {
            $result = (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/18px monospace}main{width:200px;columns:2;column-gap:0}</style><main><span style="'.$edge.'"><i style="position:absolute">f</i><div id="b">blk</div><span id="x">ab</span><br><span id="y">cd</span></span></main>', new RenderingContext(400, 300));
            $document = $result->getDocument();
            $block = $result->getBounds($document->getElementById('b'))[0];
            $first = $result->getBounds($document->getElementById('x'))[0];
            $second = $result->getBounds($document->getElementById('y'))[0];
            $this->assertSame(0.0, $block->x, $edge);
            $this->assertGreaterThan(0.0, $block->y, $edge);
            $this->assertSame(100.0, $first->x, $edge);
            $this->assertSame(100.0, $second->x, $edge);
            $this->assertEqualsWithDelta(18.0, $second->y - $first->y, 1e-9, $edge);
        }
    }
}
