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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class ContextCaretVisibilityTest extends TestCase
{
    #[DataProvider('devices')]
    public function testFocusBeforeTheFirstFrameUsesTheActiveTerminalMetrics(Density $density, int $scale)
    {
        $this->renderFocusedControl($density, $scale, false);
    }

    #[DataProvider('devices')]
    public function testChangedCellMetricsRevealTheExistingCaretWithoutAnotherKey(Density $density, int $scale)
    {
        $this->renderFocusedControl($density, $scale, true);
    }

    #[DataProvider('devices')]
    public function testManualScrollSurvivesUnchangedFramesAndForegroundChanges(Density $density, int $scale)
    {
        $this->renderFocusedControl($density, $scale, false, true);
    }

    public static function devices(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function renderFocusedControl(Density $density, int $scale, bool $resize, bool $manualScroll = false): void
    {
        $terminal = new VirtualTerminal(14, 8);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>textarea{box-sizing:content-box;width:10ch;height:2lh;padding:0;border:0;margin:0;font:16px/16px monospace;scrollbar-width:none}</style><textarea id="t" wrap="off"></textarea>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $textarea = $view->getById('t');
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            if ($resize) {
                $tui->processRender();
            }
            $session = $view->getSession();
            $session->setValue($textarea, 'a日本語のテキスト');
            $session->focus($textarea);
            $tui->requestRender();
            $tui->processRender();
            $screen = new ScreenBuffer(14, 8);
            $screen->write($terminal->consumeOutput());
            $this->assertCaretAndVisibleSuffix($view, $tui, $screen, $scale);
            if ($resize) {
                $scale = 3 - $scale;
                $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
                $tui->requestRender();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $this->assertCaretAndVisibleSuffix($view, $tui, $screen, $scale);
            }
            if ($manualScroll) {
                $session->scroll($textarea, 0, 0);
                $tui->requestRender();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $this->assertSame([0.0, 0.0], $session->getScroll($textarea));
                $this->assertStringContainsString('a日本語の', explode("\n", $screen->getScreen())[0]);
                $view->getRoot()->setStyle(($view->getRoot()->getStyle() ?? new Style())->withColor('red'));
                $tui->requestRender();
                $tui->processRender();
                $this->assertSame([0.0, 0.0], $session->getScroll($textarea));
                $this->assertSame([9, 9], $session->getTextSelection($textarea));
            }
            $this->assertSame($textarea, $view->getById('t'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function assertCaretAndVisibleSuffix(HtmlView $view, Tui $tui, ScreenBuffer $screen, int $scale): void
    {
        $session = $view->getSession();
        $textarea = $view->getById('t');
        $result = $session->render();
        $port = $result->getScrollGeometry($textarea)->port;
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame((float) (80 * $scale), $port->width);
        $this->assertGreaterThanOrEqual($port->x, $carets[0]['x']);
        $this->assertLessThanOrEqual($port->x + $port->width, $carets[0]['x'] + $carets[0]['width']);
        $this->assertSame([64.0 * $scale, 0.0], $session->getScroll($textarea));
        $this->assertSame([9, 9], $session->getTextSelection($textarea));
        $this->assertSame('a日本語のテキスト', $session->getValue($textarea));
        $this->assertSame($textarea, $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertStringContainsString(' テキスト', explode("\n", $screen->getScreen())[0]);
    }
}
