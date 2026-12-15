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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedGridTrackTest extends TestCase
{
    public function testFractionalGeometryDoesNotForceAZeroFractionToOneUnit()
    {
        $this->assertSame([10.0 / 3, 20.0 / 3], self::widths('1fr 2fr', 10));
        $this->assertSame([0.0, 10.0], self::widths('0fr 1fr', 10));
    }

    public function testFractionsShareTheRoomLeft()
    {
        $this->assertSame([10.0, 16.0, 32.0], self::widths('10px 1fr 2fr', 60, 1));
    }

    public function testAFractionMinimumIsWithinItsShare()
    {
        $this->assertSame([10.0, 20.0], self::widths('minmax(5px,1fr) 2fr', 30));
        $this->assertSame([15.0, 15.0], self::widths('minmax(15px,1fr) 2fr', 30));
        $this->assertSame([8.0, 8.0, 4.0], self::widths('minmax(8px,1fr) 2fr minmax(3px,1fr)', 20));
        $this->assertSame([4.0, 2.0], self::widths('minmax(4px,1fr) minmax(2px,1fr)', 3));
    }

    public function testAutomaticTracksTakeTheirContent()
    {
        $this->assertSame([7.0, 51.0], self::widths('auto 1fr', 60, 2, [7.0, 0.0], [7.0, 0.0]));
    }

    public function testOnlyAutomaticTracksStretch()
    {
        $css = 'min-content minmax(0,auto) min-content';
        $this->assertSame([0.0, 30.0, 0.0], self::widths($css, 30, 0, [0.0, 9.0, 0.0], [0.0, 9.0, 0.0]));
        $this->assertSame([0.0, 9.0, 0.0], self::widths($css, 30, 0, [0.0, 9.0, 0.0], [0.0, 9.0, 0.0], false));
        $this->assertSame([10.0, 10.0, 10.0], self::widths('auto auto auto', 30));
    }

    public function testAutomaticRepetitionUsesMinimumAndGap()
    {
        foreach ([60 => 3, 30 => 1, 5 => 1] as $room => $count) {
            $this->assertCount($count, GridGeometry::tracks('repeat(auto-fill,minmax(18px,1fr))', $room, 1, self::length(...)));
        }
        $widths = self::widths('repeat(auto-fill,minmax(18px,1fr))', 60, 1);
        $this->assertSame([58.0 / 3, 58.0 / 3, 58.0 / 3], $widths);
    }

    public function testNamedLinesKeepTheRepeatAtItsSourcePosition()
    {
        $tracks = GridGeometry::tracks('[edge] 4px repeat(auto-fill,[cell] 8px) [tail] 4px', 60, 1, self::length(...), null, 0, $lines);
        $this->assertSame(['edge' => [1], 'cell' => [2, 3, 4, 5, 6], 'tail' => [7]], $lines);
        $this->assertSame(7, GridGeometry::namedLine('tail', true, $lines));
        $this->assertSame(3, GridGeometry::namedLine('cell 2', true, $lines));
        $this->assertSame(6, GridGeometry::namedLine('cell -1', true, $lines));
        $this->assertNull(GridGeometry::namedLine('cell 9', true, $lines));
        $this->assertNull(GridGeometry::namedLine('cell 0', true, $lines));
        $this->assertSame([4.0, 8.0, 8.0, 8.0, 8.0, 8.0, 4.0], GridGeometry::resolve($tracks, 60, 1, [], []));
    }

    #[DataProvider('providePlacements')]
    public function testPlacementDeclarationsReachActualLayout(string $css, array $expected)
    {
        $session = new HtmlRenderer()->createSession('<main style="display:grid;width:60px;grid-template-columns:repeat(6,10px);grid-template-rows:repeat(6,10px)"><div id="item" style="'.$css.'"></div></main>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $item = $session->getDocument()->getElementById('item');
        $source = $session->getDocument()->saveHtml();
        $bounds = $session->render()->getBounds($item)[0];
        $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function providePlacements(): iterable
    {
        yield ['grid-column:span 2', [0.0, 0.0, 20.0, 10.0]];
        yield ['grid-column:1 / -1', [0.0, 0.0, 60.0, 10.0]];
        yield ['grid-column:2 / 4;grid-row:1 / span 3', [10.0, 0.0, 20.0, 30.0]];
        yield ['grid-area:2 / 3 / 4', [20.0, 10.0, 10.0, 20.0]];
        yield ['grid-column:span 2;grid-column-start:2', [10.0, 0.0, 10.0, 10.0]];
        yield ['grid-column:2 / span 2', [10.0, 0.0, 20.0, 10.0]];
    }

    public function testGapAndAreaDeclarationsReachActualLayout()
    {
        $context = new RenderingContext(100, 100, null, null, null, new FontStyle('monospace', 2, 2), [], '', [], null, null, null, true);
        $session = new HtmlRenderer()->createSession('<main style="display:grid;width:60px;grid-template-columns:repeat(3,1fr);gap:2 1ch"><div id="first" style="height:2px"></div><div id="next" style="grid-row:2;height:2px"></div></main>', $context);
        $result = $session->render();
        $document = $session->getDocument();
        $this->assertCount(3, GridGeometry::tracks('repeat(3,1fr)', 60, 1, self::length(...)));
        $style = $result->getComputedStyle($document->querySelector('main'));
        $this->assertSame(['2', '1ch'], [$style['row-gap'], $style['column-gap']]);
        $this->assertSame(58.0 / 3, $result->getBounds($document->getElementById('first'))[0]->width);
        $this->assertSame(4.0, $result->getBounds($document->getElementById('next'))[0]->y);
        $session = new HtmlRenderer()->createSession('<main style="display:grid;width:60px;grid-template-areas:&quot;head head&quot; &quot;side main&quot;;grid-template-rows:auto 5"><div id="head" style="grid-area:head;height:10px"></div><div id="side" style="grid-area:side"></div><div id="main" style="grid-area:main"></div></main>', $context);
        $result = $session->render();
        foreach (['head' => [0.0, 0.0, 60.0, 10.0], 'side' => [0.0, 10.0, 30.0, 5.0], 'main' => [30.0, 10.0, 30.0, 5.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testTracksDoNotCreateGridLayoutOnABlock()
    {
        $session = new HtmlRenderer()->createSession('<main style="display:block;width:60px;grid-template-columns:1fr 1fr"><i id="first" style="display:block;height:10px"></i><i id="next" style="display:block;height:10px"></i></main>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $result = $session->render();
        foreach (['first' => 0.0, 'next' => 10.0] as $id => $y) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame([0.0, $y, 60.0, 10.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testImplicitRowsAndColumnsRepeatTheirActualSizes()
    {
        $session = new HtmlRenderer()->createSession(
            '<main style="display:grid;width:60px;grid-template-columns:10px;grid-template-rows:2px;'
            .'grid-auto-columns:6px 12px;grid-auto-rows:1px 4px"><i id="a" style="grid-column:2;grid-row:2"></i>'
            .'<i id="b" style="grid-column:3;grid-row:3"></i><i id="c" style="grid-column:4;grid-row:4"></i>'
            .'<i id="d" style="grid-column:2;grid-row:5"></i></main>',
            new RenderingContext(100, 100, null, null, null, null, [], ''),
        );
        $result = $session->render();
        foreach (['a' => [6.0, 1.0], 'b' => [12.0, 4.0], 'c' => [6.0, 1.0], 'd' => [6.0, 4.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame($expected, [$bounds->width, $bounds->height]);
        }
    }

    public function testSingleImplicitSizesAndUnspecifiedRowHeightReachLayout()
    {
        $session = new HtmlRenderer()->createSession('<main style="display:grid;width:60px;grid-template-columns:10px;grid-template-rows:10px;grid-auto-columns:3px;grid-auto-rows:2px"><i id="first" style="grid-column:2;grid-row:2"></i><i id="later" style="grid-column:9;grid-row:7"></i></main>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $result = $session->render();
        foreach (['first', 'later'] as $id) {
            $bounds = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $this->assertSame([3.0, 2.0], [$bounds->width, $bounds->height]);
        }
        $session = new HtmlRenderer()->createSession('<main style="display:grid;width:60px"><div id="content" style="height:7px"></div></main>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $this->assertSame(7.0, $session->render()->getBounds($session->getDocument()->getElementById('content'))[0]->height);
    }

    public function testInvalidAreasAndZeroSpansAreRejected()
    {
        $this->assertNull(GridGeometry::parseLines('span 0'));
        $this->assertNull(GridGeometry::areas('"a b" "b a"'));
        $this->assertNull(GridGeometry::areas('"a b" "c"'));
        $this->assertFalse(new CssParser()->supports('(grid-row:span 0)'));
    }

    private static function widths(string $css, float $room, float $gap = 0, array $content = [], array $minimum = [], bool $stretch = true): array
    {
        return GridGeometry::resolve(GridGeometry::tracks($css, $room, $gap, self::length(...)), $room, $gap, $content, $minimum, $stretch);
    }

    private static function length(string $value): ?float
    {
        return is_numeric($value) || str_ends_with($value, 'px') ? (float) $value : null;
    }
}
