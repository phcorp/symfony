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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class BlockInInlineTest extends TestCase
{
    public function testBlockDescendantSplitsAnInlineWithoutChangingItsSemanticParent()
    {
        $result = (new HtmlRenderer())->render('<style>*{margin:0;font-size:16px;line-height:16px}div{border:1px solid}</style><main>Before<span>start<div>block</div>end</span>after</main>', new RenderingContext(160, 160));
        $document = $result->getDocument();
        $span = $document->querySelector('span');
        $block = $document->querySelector('div');
        self::assertSame($span, $block->parentElement);
        self::assertSame(160.0, $result->getBounds($block)[0]->width);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame(['Before', 'start', 'block', 'end', 'after'], array_column($text, 'text'));
        self::assertSame([0.0, 0.0, 17.0, 34.0, 34.0], array_column($text, 'y'));
        self::assertSame([0.0, 48.0, 1.0, 0.0, 24.0], array_column($text, 'x'));
        self::assertCount(2, $result->getBounds($span));
    }

    public function testNestedInlineSplitsKeepInheritedStylesAndIdentity()
    {
        $result = (new HtmlRenderer())->render('<style>*{margin:0;font-size:16px;line-height:16px}span{color:red}</style><main>A<span>B<i>C<div>D</div>E</i>F</span>G</main>', new RenderingContext(160, 160));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_column($text, 'text'));
        self::assertSame([0.0, 0.0, 0.0, 16.0, 32.0, 32.0, 32.0], array_column($text, 'y'));
        self::assertSame('red', $text[3]['color']);
        self::assertSame('red', $text[4]['color']);
        self::assertCount(2, $result->getBounds($result->getDocument()->querySelector('i')));
    }

    public function testADecoratedInlineIsSlicedAroundItsBlocks()
    {
        // Chrome: span pieces [48.16, -1, 45.14, 17] and [0, 31, 29.08, 17], div [0, 16, 160, 16], end at 0 and after at 29.08
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}span{border:1px solid;padding:0 4px;background:red}</style><main style="width:160px">Before<span>start<div>block</div>end</span>after</main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $document = $result->getDocument();
        self::assertSame([[0.0, 16.0, 160.0, 16.0]], array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($document->querySelector('div'))));
        self::assertSame([[48.0, 45.0], [0.0, 29.0]], array_map(static fn ($rect): array => [$rect->x, $rect->width], $result->getBounds($document->querySelector('span'))));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame([['Before', 0.0, 0.0], ['start', 53.0, 0.0], ['block', 0.0, 16.0], ['end', 0.0, 32.0], ['after', 29.0, 32.0]], array_map(static fn (array $operation): array => [$operation['text'], $operation['x'], $operation['y']], $text));
    }

    public function testSpacesAfterTheEdgeOfAnEmptyPieceStillStartTheLine()
    {
        // Chrome: z at 8, after the right border of the empty piece that follows the block
        foreach (['<span style="border-right:8px solid">a<div>b</div> </span> <i>z</i>', '<span style="border-right:8px solid">a<div>b</div></span> <i>z</i>'] as $html) {
            $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main style="width:160px">'.$html.'</main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
            self::assertSame([8.0, 32.0], [$result->getBounds($result->getDocument()->querySelector('i'))[0]->x, $result->getBounds($result->getDocument()->querySelector('i'))[0]->y]);
        }
    }

    public function testSizesDoNotApplyToAnEmptyInline()
    {
        // Chrome: the span is as wide as its borders, [0, -1, 2, 17], and z follows at 2
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main style="width:160px"><span style="border:1px solid;width:96px;height:40px"></span><i>z</i></main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $document = $result->getDocument();
        self::assertSame(2.0, $result->getBounds($document->querySelector('span'))[0]->width);
        self::assertSame(2.0, $result->getBounds($document->querySelector('i'))[0]->x);
    }

    public function testAnEmptyInlineIsAsTallAsItsGlyphsWithoutGrowingItsLine()
    {
        // Chrome, Menlo 13.333px on 16px lines: the span at y -8, 31px tall around its 15px glyphs, the line still 16px; the empty piece after a block alike at y 24, and none on the row of its glyphs at 32
        $context = new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16));
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main><span style="border:8px solid"></span>y</main>', $context);
        $document = $result->getDocument();
        self::assertSame([0.0, -8.0, 16.0, 32.0], self::rect($result->getBounds($document->querySelector('span'))[0]));
        self::assertSame(16.0, $result->getBounds($document->querySelector('main'))[0]->height);

        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main><span style="border:8px solid">a<div>b</div></span><i>none</i></main>', $context);
        $document = $result->getDocument();
        self::assertSame([0.0, 24.0, 8.0, 32.0], self::rect($result->getBounds($document->querySelector('span'))[1]));
        self::assertSame([8.0, 32.0], \array_slice(self::rect($result->getBounds($document->querySelector('i'))[0]), 0, 2));
    }

    public function testAtomicInlineAndOutOfFlowDescendantsAreNotLifted()
    {
        $budget = 10;
        $block = new Box(null, 'block');
        self::assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline-block', [], [$block]), $budget));
        self::assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', [], [new Box(null, 'block', ['position' => 'absolute']), new Box(null, 'block', ['float' => 'left'])]), $budget));
        self::assertSame(10, $budget);
    }

    public function testGeneratedInlineFragmentsHaveABoundedAllocationBudget()
    {
        $budget = 1;
        $box = new Box(null, 'inline', [], [new Box(null, 'inline', [], [], 'before'), new Box(null, 'block'), new Box(null, 'inline', [], [], 'after')]);
        $this->expectException(\LengthException::class);
        InlineFormatting::splitBlocks($box, $budget);
    }

    private static function rect(Rect $rect): array
    {
        return [$rect->x, $rect->y, $rect->width, $rect->height];
    }
}
