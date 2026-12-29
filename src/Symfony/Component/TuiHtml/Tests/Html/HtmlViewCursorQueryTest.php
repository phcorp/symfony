<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class HtmlViewCursorQueryTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testOriginalCursorQueriesUseTerminalKeywords(Density $density)
    {
        [$view] = $this->mount('<style>.help { cursor: url(help.png), help }</style><main>
            <p id="text">text</p>
            <input id="input" aria-label="Input">
            <button id="button">Go</button>
            <button id="off" disabled>Off</button>
            <p id="help" class="help">help</p>
        </main>', $density);
        foreach (['text' => 'default', 'input' => 'text', 'button' => 'pointer', 'off' => 'default', 'help' => 'help'] as $id => $cursor) {
            $bounds = $view->getSession()->render()->getBounds($view->getById($id))[0];
            $this->assertSame($cursor, $view->getCursorAt((int) ($bounds->y / 16), (int) ($bounds->x / 8)));
        }
        $this->assertNull($view->getCursorAt(50, 0));
        [$view] = $this->mount('<p id="evil" style="cursor: pointer\x1b]52;c;Zm9v\x07">evil</p>', $density);
        $this->assertSame('default', $view->getCursorAt(0, 0));
    }

    #[DataProvider('provideCursors')]
    public function testRawCssNeverBecomesAnUnsafeTerminalKeyword(string $css, string $expected)
    {
        [$view] = $this->mount('<input id="p" style="'.$css.'">');
        $this->assertSame($expected, $view->getCursorAt(0, 0));
    }

    public static function provideCursors(): iterable
    {
        yield ['cursor:auto', 'text'];
        yield ['cursor:default', 'default'];
        yield ['cursor:none', 'none'];
        yield ['cursor:url(help.png), help', 'help'];
        yield ['cursor:url(one.png),url(two.png),crosshair', 'crosshair'];
        yield ['cursor:bogus', 'default'];
        yield ["cursor:pointer\x1b]22;evil\x07", 'default'];
    }

    public function testDirtySourceQueriesDoNotRenderOrDispatch()
    {
        [$view] = $this->mount('<div id="live" aria-live="polite">Old</div><input id="p" style="cursor:auto">');
        $session = $view->getSession();
        $cache = $view->getRoot()->getDrawnLines();
        $events = [];
        foreach (['liveregionchange', 'pointermove', 'focus', 'click'] as $type) {
            $session->on($type, static function ($event) use (&$events): void { $events[] = $event->type; });
        }
        $view->querySelector('#live')->textContent = 'New';
        $this->assertSame('text', $view->getCursorAt(1, 0));
        $this->assertSame([], $events);
        $this->assertSame($cache, $view->getRoot()->getDrawnLines());
        $this->assertNull($session->getFocusedElement());
        $view->querySelector('#p')->setAttribute('type', 'checkbox');
        $this->assertSame('default', $view->getCursorAt(1, 0));
        $this->assertSame([], $events);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($view->getCursorAt(1, 0));
        $this->assertSame(['liveregionchange'], $events);
    }

    public function testNativeChromeOffsetsAndPaintedLinkPriority()
    {
        [$view, $tui] = $this->mount('<p style="cursor:help"><a href="https://example.com/" style="cursor:crosshair">Link</a></p><input id="p" style="cursor:auto">', Density::Regular, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        $this->assertSame('pointer', $view->getCursorAt($rect->row + 2, $rect->col + 2));
        $this->assertSame('text', $view->getCursorAt($rect->row + 3, $rect->col + 2));
        $this->assertNull($view->getCursorAt(-1, 0));
        $view->getRoot()->invalidate();
        $this->assertNull($view->getCursorAt($rect->row + 3, $rect->col + 2));
        $view->unmount();
        $this->assertNull($view->getCursorAt(0, 0));
    }

    #[DataProvider('provideControlCursors')]
    public function testTerminalAutoPolicyUsesTheCoreSemanticFact(string $html, ?string $expected)
    {
        [$view] = $this->mount($html);
        $source = $view->getDocument()->saveHtml();
        $result = $view->getSession()->render();
        $cache = $view->getRoot()->getDrawnLines();
        $this->assertSame($expected, $view->getCursorAt(0, 0));
        $this->assertSame($result, $view->getSession()->render());
        $this->assertSame($cache, $view->getRoot()->getDrawnLines());
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideControlCursors(): iterable
    {
        foreach (['text', 'search', 'email', 'tel', 'url', 'password', 'number', 'date', 'time', 'datetime-local', 'month', 'week', 'color', 'file', 'bogus'] as $type) {
            yield $type => ['<input type="'.$type.'" style="cursor:auto">', 'text'];
        }
        foreach (['checkbox', 'radio', 'button', 'submit', 'reset', 'image', 'range'] as $type) {
            yield $type => ['<input type="'.$type.'" style="cursor:auto">', 'default'];
        }
        yield 'readonly' => ['<input readonly style="cursor:auto">', 'text'];
        yield 'disabled' => ['<input disabled>', 'default'];
        yield 'textarea' => ['<textarea style="cursor:auto"></textarea>', 'text'];
        yield 'hidden' => ['<input type="hidden">', null];
        yield 'contenteditable' => ['<p contenteditable>Text</p>', 'default'];
    }

    public function testForeignControlNamesDoNotBecomeTextCursors()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>', \LIBXML_NOERROR);
        $element = $document->createElementNS('urn:foreign', 'input');
        $element->setAttribute('style', 'display:block;width:100px;height:16px;cursor:auto');
        $document->body->appendChild($element);
        $view = (new HtmlBuilder())->build($document);
        $tui = new Tui(null, new VirtualTerminal(40, 8));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();
        $this->assertSame('default', $view->getCursorAt(0, 0));
        $this->assertSame($element, $view->getSession()->render()->getElementAt(1, 1));
    }

    public function testWeakResultExpiresAndIsRecapturedByTheNextNativeFrame()
    {
        [$view, $tui] = $this->mount('<input id="p" style="cursor:auto">');
        $weak = \WeakReference::create($view->getSession()->render());
        $this->assertSame('text', $view->getCursorAt(0, 0));
        $view->querySelector('#p')->setAttribute('value', 'changed');
        $view->getSession()->render();
        gc_collect_cycles();
        $this->assertNull($weak->get());
        $this->assertNull($view->getCursorAt(0, 0));
        $view->getRoot()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame('text', $view->getCursorAt(0, 0));
    }

    public function testThePublicGeometryAndChromeOfAnotherRendererAreReused()
    {
        $native = new \Symfony\Component\Tui\Render\Renderer();
        $renderer = $this->createStub(\Symfony\Component\Tui\Render\RendererInterface::class);
        foreach (['addStyleSheet', 'resolveElement', 'renderFrame', 'renderUnplacedWidgetLines', 'resolveStyle', 'getWidgetRect'] as $method) {
            $renderer->method($method)->willReturnCallback(static fn (...$arguments) => $native->$method(...$arguments));
        }
        $view = (new HtmlBuilder())->build('<input style="cursor:auto">');
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui = new Tui(null, new VirtualTerminal(40, 8), null, null, $renderer);
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        $this->assertSame('text', $view->getCursorAt($rect->row + 2, $rect->col + 2));
        $this->assertNull($view->getCursorAt($rect->row - 1, $rect->col));
    }

    public function testLiveNativeChromeAndBlankCellsUseTheDefaultPointerHint()
    {
        [$view, $tui] = $this->mount('<p>Text</p><input id="p">', Density::Regular, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        foreach ([[0, 0], [0, $rect->columns - 1], [$rect->rows - 1, 0], [$rect->rows - 1, $rect->columns - 1], [1, 1], [2, 0], [2, $rect->columns - 1], [3, $rect->columns - 2], [2, 2]] as [$row, $col]) {
            $this->assertSame('default', $view->getCursorAt($rect->row + $row, $rect->col + $col));
        }
        $this->assertSame('text', $view->getCursorAt($rect->row + 3, $rect->col + 2));
        $this->assertNull($view->getCursorAt($rect->row + $rect->rows, $rect->col));
    }

    public function testOverflowingDocumentDoesNotChangeTheCursorOnNativePadding()
    {
        [$view, $tui] = $this->mount('<div style="width:640px;height:256px;cursor:crosshair">Map</div>', Density::Regular, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());

        $this->assertSame('crosshair', $view->getCursorAt($rect->row + 1, $rect->col + 1));
        $this->assertSame('default', $view->getCursorAt($rect->row + 1, $rect->col + $rect->columns - 1));
        $this->assertSame('default', $view->getCursorAt($rect->row + $rect->rows - 1, $rect->col + 1));
    }

    #[DataProvider('provideBlockedPaint')]
    public function testBlockedSemanticHitsStillHaveDefaultNativePaintHints(string $html, int $row, int $column, string $paint)
    {
        [$view] = $this->mount($html);
        $session = $view->getSession();
        $result = $session->render();
        if ('X' === $paint) {
            $bounds = $result->getBounds($view->querySelector('input'));
            $position = null;
            foreach ($view->getRoot()->getDrawnLines() as $paintRow => $paintLine) {
                foreach (\Symfony\Component\Tui\Ansi\AnsiUtils::walkCells($paintLine) as $cell) {
                    if ('X' === $cell['text'] && $cell['width'] > 0 && array_any($bounds, static fn ($bound) => $bound->contains($cell['col'] * 8 + 1, $paintRow * 16 + 1))) {
                        $position = [$paintRow, $cell['col']];
                    }
                }
            }
            $this->assertNotNull($position);
            [$row, $column] = $position;
        }
        $x = $column * 8 + 1;
        $y = $row * 16 + 1;
        // Like Chrome's elementFromPoint(), a point that hits no element hits the root element, inert or not hit-testable too
        $this->assertSame($result->getDocument()->documentElement, $result->getElementAt($x, $y));
        $line = $view->getRoot()->getDrawnLines()[$row];
        if ('active' === ($session->getContext()->mediaFeatures['forced-colors'] ?? 'none') && str_starts_with($paint, '48;')) {
            $this->assertSame(str_repeat(' ', 40), $line);
        } else {
            $this->assertStringContainsString($paint, $line);
        }
        $this->assertSame('default', $view->getCursorAt($row, $column));
        $this->assertSame($result, $session->render());
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('down', $x, $y));
        $this->assertNull($session->getFocusedElement());
    }

    public static function provideBlockedPaint(): iterable
    {
        yield 'inert' => ['<html inert><body><input value="X"></body></html>', 1, 2, 'X'];
        yield 'pointer none' => ['<style>*{pointer-events:none}</style><div style="background:red;width:20px;height:20px"></div>', 0, 0, '48;2;255;0;0'];
    }

    public function testRegisteredNativeContentIsNotAnHtmlTextControl()
    {
        [$view, $tui] = $this->mount('<div id="native"></div>', Density::Regular, false);
        $input = (new \Symfony\Component\Tui\Widget\InputWidget())->setValue('Native');
        $view->getNativeContentRegistry()->register($view->querySelector('#native'), $input);
        $tui->start();
        $tui->processRender();
        // The document takes the focus once it is in the cycle, after the first frame, and draws it in the next one
        $tui->processRender();
        $this->assertSame($view->getRoot(), $tui->getFocusManager()->getFocus());
        $this->assertSame('default', $view->getCursorAt(0, 0));
        $this->assertSame('Native', $input->getValue());
    }

    public function testPaintedLinksKeepPriorityWhenTheSemanticResultHasExpired()
    {
        [$view] = $this->mount('<p><a href="https://example.com/">Link</a></p><input id="p" style="cursor:auto">');
        $weak = \WeakReference::create($view->getSession()->render());
        $view->querySelector('#p')->setAttribute('value', 'changed');
        $view->getSession()->render();
        gc_collect_cycles();
        $this->assertNull($weak->get());
        $this->assertSame('pointer', $view->getCursorAt(0, 1));
        $this->assertNull($view->getCursorAt(1, 1));
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    private function mount(string $html, Density $density = Density::Regular, bool $start = true): array
    {
        $metrics = new TerminalTextMeasurer();
        $ua = '*{box-sizing:border-box}'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css');
        $context = new RenderingContext(320, 128, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], $ua);
        $view = (new HtmlBuilder($context))->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(40, 8));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        if ($start) {
            $tui->start();
            $tui->processRender();
        }

        return [$view, $tui];
    }
}
