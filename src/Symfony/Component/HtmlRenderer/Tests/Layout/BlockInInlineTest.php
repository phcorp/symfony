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
        $this->assertSame($span, $block->parentElement);
        $this->assertSame(160.0, $result->getBounds($block)[0]->width);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['Before', 'start', 'block', 'end', 'after'], array_column($text, 'text'));
        $this->assertSame([0.0, 0.0, 17.0, 34.0, 34.0], array_column($text, 'y'));
        $this->assertSame([0.0, 48.0, 1.0, 0.0, 24.0], array_column($text, 'x'));
        // Chrome: a box per piece, and one across the block between them
        $this->assertSame([[48.0, 0.0, 40.0, 16.0], [0.0, 16.0, 160.0, 18.0], [0.0, 34.0, 24.0, 16.0]], \array_map(self::rect(...), $result->getBounds($span)));
    }

    public function testNestedInlineSplitsKeepInheritedStylesAndIdentity()
    {
        $result = (new HtmlRenderer())->render('<style>*{margin:0;font-size:16px;line-height:16px}span{color:red}</style><main>A<span>B<i>C<div>D</div>E</i>F</span>G</main>', new RenderingContext(160, 160));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_column($text, 'text'));
        $this->assertSame([0.0, 0.0, 0.0, 16.0, 32.0, 32.0, 32.0], array_column($text, 'y'));
        $this->assertSame('#ff0000', $text[3]['color']);
        $this->assertSame('#ff0000', $text[4]['color']);
        $this->assertCount(3, $result->getBounds($result->getDocument()->querySelector('i')));
    }

    public function testADecoratedInlineIsSlicedAroundItsBlocks()
    {
        // Chrome: span pieces [48.16, -1, 45.14, 17] and [0, 31, 29.08, 17] around [0, 16, 160, 16], div [0, 16, 160, 16], end at 0 and after at 29.08
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}span{border:1px solid;padding:0 4px;background:red}</style><main style="width:160px">Before<span>start<div>block</div>end</span>after</main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $document = $result->getDocument();
        $this->assertSame([[0.0, 16.0, 160.0, 16.0]], \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($document->querySelector('div'))));
        $this->assertSame([[48.0, 45.0], [0.0, 160.0], [0.0, 29.0]], \array_map(static fn ($rect): array => [$rect->x, $rect->width], $result->getBounds($document->querySelector('span'))));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame([['Before', 0.0, 0.0], ['start', 53.0, 0.0], ['block', 0.0, 16.0], ['end', 0.0, 32.0], ['after', 29.0, 32.0]], \array_map(static fn (array $operation): array => [$operation['text'], $operation['x'], $operation['y']], $text));
    }

    public function testSpacesAfterTheEdgeOfAnEmptyPieceStillStartTheLine()
    {
        // Chrome: z at 8, after the right border of the empty piece that follows the block
        foreach (['<span style="border-right:8px solid">a<div>b</div> </span> <i>z</i>', '<span style="border-right:8px solid">a<div>b</div></span> <i>z</i>'] as $html) {
            $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main style="width:160px">'.$html.'</main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
            $this->assertSame([8.0, 32.0], [$result->getBounds($result->getDocument()->querySelector('i'))[0]->x, $result->getBounds($result->getDocument()->querySelector('i'))[0]->y]);
        }
    }

    public function testSizesDoNotApplyToAnEmptyInline()
    {
        // Chrome: the span is as wide as its borders, [0, -1, 2, 17], and z follows at 2
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main style="width:160px"><span style="border:1px solid;width:96px;height:40px"></span><i>z</i></main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $document = $result->getDocument();
        $this->assertSame(2.0, $result->getBounds($document->querySelector('span'))[0]->width);
        $this->assertSame(2.0, $result->getBounds($document->querySelector('i'))[0]->x);
    }

    public function testAnEmptyInlineIsAsTallAsItsGlyphsWithoutGrowingItsLine()
    {
        // Chrome, Menlo 13.333px on 16px lines: the span at y -8, 31px tall around its 15px glyphs, the line still 16px; the empty piece after a block alike at y 24, and none on the row of its glyphs at 32
        $context = new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16));
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main><span style="border:8px solid"></span>y</main>', $context);
        $document = $result->getDocument();
        $this->assertSame([0.0, -8.0, 16.0, 32.0], self::rect($result->getBounds($document->querySelector('span'))[0]));
        $this->assertSame(16.0, $result->getBounds($document->querySelector('main'))[0]->height);

        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main><span style="border:8px solid">a<div>b</div></span><i>none</i></main>', $context);
        $document = $result->getDocument();
        $this->assertSame([0.0, 24.0, 8.0, 32.0], self::rect($result->getBounds($document->querySelector('span'))[2]));
        $this->assertSame([8.0, 32.0], \array_slice(self::rect($result->getBounds($document->querySelector('i'))[0]), 0, 2));
    }

    public function testALinkHoldingOnlyBlocksKeepsItsBoxesAndItsTabStop()
    {
        // Chrome: an empty box before and after the block, and one across the container around it, in flow as in a cell
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>*{margin:0}</style><main style="width:160px"><a id="first" href="#">first</a><table><tr><td style="padding:0"><a id="cell" href="#"><div>cell</div></a></td></tr></table><div><a id="flow" href="#">
<div>flow</div>
</a></div><div><a id="image" href="#"><img style="display:block;width:16px;height:16px"></a></div><a id="last" href="#">last</a></main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $result = $session->render();
        $document = $session->getDocument();
        $this->assertSame([[2.0, 18.0, 0.0, 0.0], [2.0, 18.0, 32.0, 16.0], [2.0, 34.0, 0.0, 0.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('cell'))));
        $this->assertSame([[0.0, 36.0, 0.0, 0.0], [0.0, 36.0, 160.0, 16.0], [0.0, 52.0, 0.0, 0.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('flow'))));
        $this->assertSame([[0.0, 52.0, 0.0, 0.0], [0.0, 52.0, 160.0, 16.0], [0.0, 68.0, 0.0, 0.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('image'))));
        $order = [];
        for ($i = 0; $i < 5; ++$i) {
            $session->focusNext();
            $order[] = $session->getFocusedElement()?->id;
        }
        $this->assertSame(['first', 'cell', 'flow', 'image', 'last'], $order);
    }

    public function testALinkWhoseBlockAColumnHoldsGetsTheBoxAroundIt()
    {
        // Like Chrome, columns keep the empty pieces of an inline before and after its block, around the box across the
        // column around the block, the one after as tall as the glyphs on the line of the text after it
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>*{margin:0}</style><div style="columns:2;width:160px"><a id="link" href="#"><div>block</div></a>text that goes on to the next column</div>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $result = $session->render();
        $bounds = $result->getBounds($session->getDocument()->getElementById('link'));
        $this->assertSame([[0.0, 0.0, 0.0, 0.0], [0.0, 0.0, 72.0, 16.0], [0.0, 16.0, 0.0, 16.0]], \array_map(self::rect(...), $bounds));
    }

    public function testEmptyInlineBoxesOfASetWidthShareTheirLine()
    {
        // Like Chrome, an inline box ignores its width, so empty ones do not wrap, and the line they make alone is empty
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>*{margin:0}a{width:120px}</style><div style="width:160px"><span></span><span><a></a><a id="last"></a><div>text</div></span></div>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $this->assertSame([[0.0, 0.0, 0.0, 0.0]], \array_map(self::rect(...), $session->render()->getBounds($session->getDocument()->getElementById('last'))));
    }

    public function testALinkWhoseBlockAColumnHoldsKeepsItsTabStopBeforeGetBounds()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>*{margin:0}</style><a id="first" href="#">first</a><div style="columns:2;width:160px"><a id="link" href="#"><div>block</div></a>text that goes on to the next column</div><a id="last" href="#">last</a>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $this->assertTrue($session->render()->hasBounds($session->getDocument()->getElementById('link')));
        $order = [];
        for ($i = 0; $i < 3; ++$i) {
            $session->focusNext();
            $order[] = $session->getFocusedElement()?->id;
        }
        $this->assertSame(['first', 'link', 'last'], $order);
    }

    public function testAnInlineInALiftedBlockGetsTheBoxAroundItsOwnBlock()
    {
        // Chrome: b, split around p, has a box across div around it, as a has one around div
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><main style="width:160px"><a id="a" href="#"><div><b id="b"><p>x</p></b></div></a></main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $document = $result->getDocument();
        $this->assertSame([[0.0, 0.0, 0.0, 0.0], [0.0, 0.0, 160.0, 16.0], [0.0, 16.0, 0.0, 0.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('a'))));
        $this->assertSame([[0.0, 0.0, 0.0, 0.0], [0.0, 0.0, 160.0, 16.0], [0.0, 16.0, 0.0, 0.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('b'))));
    }

    public function testABlockSplitAcrossColumnsGetsABoxInEachColumn()
    {
        // Chrome: a box around the piece of the block in each column, as the block has
        $result = (new HtmlRenderer())->render('<!doctype html><style>*{margin:0}</style><div style="columns:2;column-gap:0;width:160px;height:48px;column-fill:auto">x<span id="span">a<div id="div">1<br>2<br>3<br>4<br>5</div>b</span></div>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $document = $result->getDocument();
        $this->assertSame([[0.0, 16.0, 80.0, 32.0], [80.0, 0.0, 80.0, 48.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('div'))));
        $this->assertSame([[8.0, 0.0, 8.0, 16.0], [0.0, 16.0, 80.0, 32.0], [80.0, 0.0, 80.0, 48.0], [160.0, 0.0, 8.0, 16.0]], \array_map(self::rect(...), $result->getBounds($document->getElementById('span'))));
    }

    public function testAShadowHostHoldingOnlyBlocksGetsTheBoxAroundThem()
    {
        // Chrome: the host is inline, split around the blocks of its tree, the p of the shadow tree (with its default margins)
        // and the div of the slot one after the other in one box; a slot is display: contents, with no box
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>*{margin:0}</style><main style="width:160px"><x-badge><template shadowrootmode="open"><p>status</p><slot></slot></template><div>light</div></x-badge><slot id="slot"><p>fallback</p></slot></main>', new RenderingContext(400, 300, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $result = $session->render();
        $document = $session->getDocument();
        $this->assertSame([[0.0, 16.0, 0.0, 0.0], [0.0, 16.0, 160.0, 48.0], [0.0, 64.0, 0.0, 0.0]], \array_map(self::rect(...), $result->getBounds($document->querySelector('x-badge'))));
        $this->assertSame([], $result->getBounds($document->getElementById('slot')));
    }

    public function testAtomicInlineAndOutOfFlowDescendantsAreNotLifted()
    {
        $budget = 10;
        $block = new Box(null, 'block');
        $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline-block', [], [$block]), $budget));
        $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', [], [new Box(null, 'block', ['position' => 'absolute'])]), $budget));
        $this->assertSame(10, $budget);
    }

    public function testAFloatIsLiftedOutOfItsInlineBox()
    {
        $budget = 10;
        $float = new Box(null, 'block', ['float' => 'left']);
        $text = new Box(null, 'inline', [], [], 'a');
        $parts = InlineFormatting::splitBlocks(new Box(null, 'inline', [], [$float, $text]), $budget);
        $this->assertCount(2, $parts);
        $this->assertSame($float, $parts[0]);
        $this->assertSame([$text], $parts[1]->children);
        $this->assertSame(9, $budget);
    }

    public function testAnInlineBoxHoldingOnlyFloatsKeepsABoxWhereItsFirstFloatIsMet()
    {
        $budget = 10;
        $first = new Box(null, 'block', ['float' => 'left']);
        $second = new Box(null, 'block', ['float' => 'right']);
        $parts = InlineFormatting::splitBlocks(new Box(null, 'inline', [], [$first, $second]), $budget);
        $this->assertCount(3, $parts);
        $this->assertSame([], $parts[0]->children);
        $this->assertSame([$first, $second], \array_slice($parts, 1));
        $this->assertSame(9, $budget);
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
