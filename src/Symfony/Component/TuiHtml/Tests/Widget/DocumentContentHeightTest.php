<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DocumentContentHeightTest extends TestCase
{
    public function testContentMeasurementRetainsFlowSpaceAndPaintOverflow()
    {
        foreach (['<p style="margin:0">a</p>' => 1, '<p style="margin:0;text-shadow:1ch 2lh red">a</p>' => 3, '<div style="height:64px"></div>' => 4, '<div style="height:64px;background:red"></div>' => 4, '' => 0] as $html => $rows) {
            $view = (new HtmlBuilder())->build($html);
            $widget = $view->getRoot();
            $widget->setMediaContext(new MediaContext());
            $this->assertCount($rows, $widget->render(new RenderContext(20, 8)), $html);
        }
    }

    public function testRootFillUsesTheEntireAllocation()
    {
        $view = (new HtmlBuilder())->build('<p style="margin:0">a</p>');
        $this->assertCount(8, $view->getRoot()->render(new RenderContext(20, 8, null, null, true)));
    }

    public function testCachedRasterSupportsBothFillPoliciesAndLaterEmptyContent()
    {
        $view = (new HtmlBuilder())->build('<p style="margin:0">a</p>');
        $widget = $view->getRoot();
        $widget->setMediaContext(new MediaContext());
        $content = $widget->render(new RenderContext(20, 8));
        $full = $widget->render(new RenderContext(20, 8, null, null, true));
        $this->assertCount(1, $content);
        $this->assertCount(8, $full);
        $this->assertSame($content, \array_slice($full, 0, 1));
        $this->assertSame($content, $widget->render(new RenderContext(20, 8)));
        $view->getSession()->getDocument()->querySelector('body')->innerHTML = '';
        $view->getSession()->invalidate();
        $this->assertSame([], $widget->render(new RenderContext(20, 8)));
        $this->assertCount(8, $widget->render(new RenderContext(20, 8, null, null, true)));
    }

    public function testBufferExtentCountsOnlyActualWritesAndCursorPositions()
    {
        $buffer = new \Symfony\Component\TuiHtml\Render\CellBuffer(10, 8);
        $this->assertSame(0, $buffer->getPaintedRows());
        $buffer->writeAnsiLines(['   '], 7, 0, true);
        $this->assertSame(0, $buffer->getPaintedRows());
        $buffer->writeAnsiLines([' '], 2);
        $this->assertSame(3, $buffer->getPaintedRows());
        $buffer->tint(4, 0, 0, '41');
        $this->assertSame(3, $buffer->getPaintedRows());
        $buffer->tint(4, 0, 1, '41');
        $this->assertSame(5, $buffer->getPaintedRows());
        $buffer->writeScaledText('A', 2, 5, 0);
        $this->assertSame(7, $buffer->getPaintedRows());
        $buffer->writeAnsiLines([\Symfony\Component\Tui\Ansi\AnsiUtils::cursorMarker()], 7);
        $this->assertSame(8, $buffer->getPaintedRows());
    }

    public function testBackendExtentResetsForEachFrameWithoutChangingFullOutput()
    {
        $metrics = new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer();
        $renderer = new \Symfony\Component\TuiHtml\Render\DisplayListRenderer($metrics, new MediaContext());
        $result = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render('<p style="margin:0;line-height:16px;filter:opacity(1);text-shadow:1ch 2lh red">a</p>', new \Symfony\Component\HtmlRenderer\RenderingContext(160, 128, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics)));
        $this->assertCount(8, $renderer->render($result->getDisplayList(), 20, 8));
        $this->assertSame(3, $renderer->getPaintedRows());
        $this->assertSame([], $renderer->render($result->getDisplayList(), 0, 0));
        $this->assertSame(0, $renderer->getPaintedRows());
        $this->assertCount(8, $renderer->render($result->getDisplayList(), 20, 8));
        $this->assertCount(8, $renderer->render(new \Symfony\Component\HtmlRenderer\Paint\DisplayList(), 20, 8));
        $this->assertSame(0, $renderer->getPaintedRows());
        $this->assertSame([], $renderer->render($result->getDisplayList(), 0, 0));
        $this->assertSame(0, $renderer->getPaintedRows());
    }
}
