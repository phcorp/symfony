<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\TableGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Internal\BorderJunctions;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedLayoutPrimitiveContractTest extends TestCase
{
    public function testOriginalSpanningMinimumInputsKeepFractionalSlackAndColumnKeys()
    {
        self::assertSame([0.5, 2.5], TableGeometry::floorShares([1, 1], [2, 6], 0, 2, 5));
        $shares = TableGeometry::floorShares([2, 1, 3], [2, 3, 10], 1, 2, 9);
        self::assertSame([1, 2], array_keys($shares));
        self::assertEqualsWithDelta(10 / 9, $shares[1], 1.0E-12);
        self::assertEqualsWithDelta(35 / 9, $shares[2], 1.0E-12);
        self::assertSame([1 => 2, 2 => 7], TableGeometry::floorShares([2, 1, 3], [2, 3, 10], 1, 2, 100));
        self::assertSame([], TableGeometry::floorShares([2, 3], [2, 3], 0, 2, 100));
    }

    public function testSpanningMinimumUsesFractionalCoreWidthsBeforeCellRounding()
    {
        $source = '<!doctype html><style>html,body,table,tbody,tr,td{margin:0;padding:0;border:0;box-sizing:border-box;font:16px/16px monospace}table{width:11ch;border-spacing:0}td{vertical-align:top}</style><table><tr><td id="c0">aa</td><td id="c1">b b</td><td id="c2">ccc ddd ee</td></tr><tr><td>aa</td><td colspan="2">xxxxxxxxx</td></tr></table>'."\n";
        $document = \Dom\HTMLDocument::createFromString($source);
        $result = new HtmlRenderer()->render($document, new RenderingContext(88, 128, new MonospaceTextMeasurer(), null, null, null, [], ''));
        self::assertSame($document, $result->getDocument());
        foreach (['c0' => 16.0, 'c1' => 8 * 19 / 9, 'c2' => 8 * 62 / 9] as $id => $width) {
            self::assertEqualsWithDelta($width, $result->getBounds($document->getElementById($id))[0]->width, 1.0E-10);
        }
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $metrics = new TerminalTextMeasurer(8, 16);
            $result = new HtmlRenderer()->render($document, new RenderingContext(88, 128, $metrics, null, new TerminalLayoutMetrics($metrics), null, [], ''));
            $widths = array_map(static fn (string $id): float => $result->getBounds($document->getElementById($id))[0]->width, ['c0', 'c1', 'c2']);
            self::assertSame([16.0, 16.0, 56.0], $widths);
            self::assertSame(88.0, array_sum($widths));
            self::assertLessThanOrEqual(24.0, $widths[1]);
            self::assertLessThanOrEqual(80.0, $widths[2]);
            $lines = new DisplayListRenderer($metrics, new MediaContext(11, 8)->withDensity($density)->withForcedColors(false))->render($result->getDisplayList(), 11, 8);
            $screen = new ScreenBuffer(11, 8);
            $screen->write(implode("\r\n", $lines));
            self::assertSame(['aab ccc ddd', '  b ee', 'aaxxxxxxxxx'], explode("\n", $screen->getScreen()));
            self::assertSame('xxxxxxxxx', $document->querySelector('td[colspan]')->textContent);
        }
    }

    public function testBoxArmsAndTheOriginalHyperlinkKeepTheirIndependentCellCoordinates()
    {
        self::assertSame('├', BorderJunctions::glyphOf(BorderJunctions::ARMS['│'] | BorderJunctions::ARMS['└'], '│'));
        self::assertSame('┤', BorderJunctions::glyphOf(BorderJunctions::ARMS['│'] | BorderJunctions::ARMS['┘'], '│'));
        $link = "\x1b]8;id=a;https://example.com/\x1b\\L\x1b]8;;\x1b\\";
        $buffer = new CellBuffer(5, 1);
        $buffer->writeAnsiLines(['│'.$link.'  │']);
        $line = $buffer->toLines()[0];
        self::assertSame('│L  │', AnsiUtils::stripAnsiCodes($line));
        self::assertSame(5, AnsiUtils::visibleWidth($line));
        self::assertSame('│', AnsiUtils::sliceToWidth($line, 0, 1));
        self::assertStringContainsString("\x1b]8;id=a;https://example.com/\x07L\x1b]8;;\x07", $line);
        self::assertSame('│', AnsiUtils::stripAnsiCodes(AnsiUtils::sliceToWidth($line, 4, 1)));
    }
}
