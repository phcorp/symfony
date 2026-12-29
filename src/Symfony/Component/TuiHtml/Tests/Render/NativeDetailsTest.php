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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeDetailsTest extends TestCase
{
    public function testNativeToggleFocusAndBodyInstancesSurviveSemanticHeaderProjection()
    {
        $view = (new HtmlBuilder())->build('<details id="details" open><summary>Header</summary><p id="message" style="margin:0">Body unique</p><input id="field"></details>');
        $details = $view->getById('details');
        $message = $view->getById('message');
        $field = $view->getById('field');
        $details->removeAttribute('open');
        $events = [];
        $view->getSession()->on('toggle', static function (DocumentEvent $event) use (&$events): void { $events[] = $event->target; }, $details);
        $tui = new Tui(null, new VirtualTerminal(32, 12));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertSame(1, substr_count($this->text($view), 'Header'));
            $this->assertStringNotContainsString('Body unique', $this->text($view));
            $bodyNode = $view->getSession()->getDocument()->getElementById('message');
            $this->assertNotNull($bodyNode);
            $this->assertSame([], $view->getSession()->render()->getBounds($field));
            $summary = $details->querySelector('summary');
            $view->getSession()->focus($summary);
            $tui->handleInput(' ');
            $tui->processRender();
            $this->assertSame([$details], $events);
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertSame($summary, $view->getSession()->getFocusedElement());
            $this->assertSame($field, $view->getById('field'));
            $this->assertNotEmpty($view->getSession()->render()->getBounds($field));
            $this->assertNotNull($tui->getWidgetRect($view->getRoot()));
            $this->assertSame(1, substr_count($this->text($view), 'Body unique'));
            $this->assertSame($bodyNode, $view->getSession()->getDocument()->getElementById('message'));
            $message->textContent = 'Updated body';
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(1, substr_count($this->text($view), 'Updated body'));
            $details->removeAttribute('open');
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame([], $view->getSession()->render()->getBounds($field));
            $this->assertSame($bodyNode, $view->getSession()->getDocument()->getElementById('message'));
            $this->assertStringNotContainsString('Updated body', $this->text($view));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testExplicitRenderDetectsNestedClosedBodyChangesAndForgetsRemovedOwners()
    {
        $view = (new HtmlBuilder())->build('<details id="outer" open><summary>Outer</summary><details id="inner" open><summary>Inner</summary><p id="leaf">Leaf</p></details></details>');
        $outer = $view->getById('outer');
        $inner = $view->getById('inner');
        $leaf = $view->getById('leaf');
        $inner->removeAttribute('open');
        $outer->removeAttribute('open');
        $tui = new Tui(null, new VirtualTerminal(32, 12));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $node = $view->getSession()->getDocument()->getElementById('leaf');
            $this->assertNotNull($node);
            $leaf->textContent = '';
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($node, $view->getSession()->getDocument()->getElementById('leaf'));
            $this->assertSame('', $node->textContent);
            $outer->remove();
            $tui->requestRender();
            $tui->processRender();
            $result = $view->getSession()->render();
            $this->assertNull($result->getDocument()->getElementById('leaf'));
            $leaf->textContent = 'Orphan';
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($result, $view->getSession()->render());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testSummaryMarkersColorsAndRightAlignedContentUseDocumentLayout()
    {
        $html = file_get_contents(\dirname(__DIR__).'/Fixtures/Compat/html-summary.html');
        foreach (['regular' => 6, 'condensed' => 4] as $density => $summaryRow) {
            $snapshot = NativeDocumentScenario::render($html, ['density' => $density]);
            $text = AnsiUtils::stripAnsiCodes(str_replace('⟨', "\x1b[", $snapshot));
            $lines = explode("\n", $text);
            $this->assertSame('+ A question with a + marker', $lines[0]);
            $this->assertSame('− An open one, with a − marker', $lines[1]);
            $this->assertSame('No marker at all', $lines[$summaryRow - 1]);
            $this->assertSame('▾ pub fn new(), like rustdoc: its source at   1.0.0 · Source', $lines[$summaryRow]);
            $this->assertSame('the end of the line, no hidden ::after', $lines[$summaryRow + 1]);
            $this->assertStringContainsString('Constructs a new value.', $text);
            $this->assertStringContainsString('An open disclosure whose summary is display: none:', $text);
            foreach (['Its answer.', 'Hidden.', 'Not drawn', 'Collapse'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $text);
            }
            $cells = TerminalCellSnapshot::normalize($snapshot, 60, 80);
            $this->assertSame([96, 165, 250], $cells[0][0][1]);
            $this->assertSame([96, 165, 250], $cells[1][0][1]);
            $this->assertSame('1;4', $cells[$summaryRow - 1][0][3]);
        }
    }

    public function testAnAuthoredOutsideSummaryMarkerRetainsTheTerminalContinuationGutter()
    {
        $html = file_get_contents(\dirname(__DIR__).'/Fixtures/Compat/html-summary.html').'<style>.toggle > summary { list-style-position: outside }</style>';
        foreach (['regular' => 6, 'condensed' => 4] as $density => $summaryRow) {
            $snapshot = NativeDocumentScenario::render($html, ['density' => $density]);
            $text = AnsiUtils::stripAnsiCodes(str_replace('⟨', "\x1b[", $snapshot));
            $lines = explode("\n", $text);
            $this->assertSame('▾ pub fn new(), like rustdoc: its source at   1.0.0 · Source', $lines[$summaryRow]);
            $this->assertSame('  the end of the line, no hidden ::after', $lines[$summaryRow + 1]);
        }
    }

    private function text(HtmlView $view): string
    {
        return AnsiUtils::stripAnsiCodes(implode("\n", new DisplayListRenderer()->render($view->getSession()->render()->getDisplayList(), 32, 12)));
    }
}
