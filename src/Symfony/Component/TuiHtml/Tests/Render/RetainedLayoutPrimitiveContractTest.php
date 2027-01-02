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
    public function testSpanningMinimumUsesFractionalCoreWidthsBeforeCellRounding()
    {
        $source = '<!doctype html><style>html,body,table,tbody,tr,td{margin:0;padding:0;border:0;box-sizing:border-box;font:16px/16px monospace}table{width:11ch;border-spacing:0}td{vertical-align:top}</style><table><tr><td id="c0">aa</td><td id="c1">b b</td><td id="c2">ccc ddd ee</td></tr><tr><td>aa</td><td colspan="2">xxxxxxxxx</td></tr></table>'."\n";
        $document = \Dom\HTMLDocument::createFromString($source);
        $result = new HtmlRenderer()->render($document, new RenderingContext(88, 128, new MonospaceTextMeasurer(), null, null, null, [], ''));
        $this->assertSame($document, $result->getDocument());
        foreach (['c0' => 16.0, 'c1' => 8 * 19 / 9, 'c2' => 8 * 62 / 9] as $id => $width) {
            $this->assertEqualsWithDelta($width, $result->getBounds($document->getElementById($id))[0]->width, 1.0E-10);
        }
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $metrics = new TerminalTextMeasurer(8, 16);
            $result = new HtmlRenderer()->render($document, new RenderingContext(88, 128, $metrics, null, new TerminalLayoutMetrics($metrics), null, [], ''));
            $widths = \array_map(static fn (string $id): float => $result->getBounds($document->getElementById($id))[0]->width, ['c0', 'c1', 'c2']);
            $this->assertSame([16.0, 16.0, 56.0], $widths);
            $this->assertSame(88.0, array_sum($widths));
            $this->assertLessThanOrEqual(24.0, $widths[1]);
            $this->assertLessThanOrEqual(80.0, $widths[2]);
            $lines = new DisplayListRenderer($metrics, new MediaContext()->withDensity($density)->withForcedColors(false))->render($result->getDisplayList(), 11, 8);
            $screen = new ScreenBuffer(11, 8);
            $screen->write(implode("\r\n", $lines));
            $this->assertSame(['aab ccc ddd', '  b ee', 'aaxxxxxxxxx'], explode("\n", $screen->getScreen()));
            $this->assertSame('xxxxxxxxx', $document->querySelector('td[colspan]')->textContent);
        }
    }

    public function testBoxArmsAndTheOriginalHyperlinkKeepTheirIndependentCellCoordinates()
    {
        $this->assertSame('├', BorderJunctions::glyphOf(BorderJunctions::ARMS['│'] | BorderJunctions::ARMS['└'], '│'));
        $this->assertSame('┤', BorderJunctions::glyphOf(BorderJunctions::ARMS['│'] | BorderJunctions::ARMS['┘'], '│'));
        $link = "\x1b]8;id=a;https://example.com/\x1b\\L\x1b]8;;\x1b\\";
        $buffer = new CellBuffer(5, 1);
        $buffer->writeAnsiLines(['│'.$link.'  │']);
        $line = $buffer->toLines()[0];
        $this->assertSame('│L  │', AnsiUtils::stripAnsiCodes($line));
        $this->assertSame(5, AnsiUtils::visibleWidth($line));
        $this->assertSame('│', AnsiUtils::sliceToWidth($line, 0, 1));
        $this->assertStringContainsString("\x1b]8;id=a;https://example.com/\x07L\x1b]8;;\x07", $line);
        $this->assertSame('│', AnsiUtils::stripAnsiCodes(AnsiUtils::sliceToWidth($line, 4, 1)));
    }
}
