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
            self::assertSame($cursor, $view->cursorAt((int) ($bounds->y / 16), (int) ($bounds->x / 8)));
        }
        self::assertNull($view->cursorAt(50, 0));
        [$view] = $this->mount('<p id="evil" style="cursor: pointer\x1b]52;c;Zm9v\x07">evil</p>', $density);
        self::assertSame('default', $view->cursorAt(0, 0));
    }

    #[DataProvider('provideCursors')]
    public function testRawCssNeverBecomesAnUnsafeTerminalKeyword(string $css, string $expected)
    {
        [$view] = $this->mount('<input id="p" style="'.$css.'">');
        self::assertSame($expected, $view->cursorAt(0, 0));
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
        self::assertSame('text', $view->cursorAt(1, 0));
        self::assertSame([], $events);
        self::assertSame($cache, $view->getRoot()->getDrawnLines());
        self::assertNull($session->getFocusedElement());
        $view->querySelector('#p')->setAttribute('type', 'checkbox');
        self::assertSame('default', $view->cursorAt(1, 0));
        self::assertSame([], $events);
        $session->render();
        gc_collect_cycles();
        self::assertNull($view->cursorAt(1, 0));
        self::assertSame(['liveregionchange'], $events);
    }

    public function testNativeChromeOffsetsAndPaintedLinkPriority()
    {
        [$view, $tui] = $this->mount('<p style="cursor:help"><a href="https://example.com/" style="cursor:crosshair">Link</a></p><input id="p" style="cursor:auto">', Density::Regular, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        self::assertSame('pointer', $view->cursorAt($rect->row + 2, $rect->col + 2));
        self::assertSame('text', $view->cursorAt($rect->row + 3, $rect->col + 2));
        self::assertNull($view->cursorAt(-1, 0));
        $view->getRoot()->invalidate();
        self::assertNull($view->cursorAt($rect->row + 3, $rect->col + 2));
        $view->unmount();
        self::assertNull($view->cursorAt(0, 0));
    }

    #[DataProvider('provideControlCursors')]
    public function testTerminalAutoPolicyUsesTheCoreSemanticFact(string $html, ?string $expected)
    {
        [$view] = $this->mount($html);
        $source = $view->getDocument()->saveHtml();
        $result = $view->getSession()->render();
        $cache = $view->getRoot()->getDrawnLines();
        self::assertSame($expected, $view->cursorAt(0, 0));
        self::assertSame($result, $view->getSession()->render());
        self::assertSame($cache, $view->getRoot()->getDrawnLines());
        self::assertSame($source, $view->getDocument()->saveHtml());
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
        self::assertSame('default', $view->cursorAt(0, 0));
        self::assertSame($element, $view->getSession()->render()->hitTest(1, 1));
    }

    public function testWeakResultExpiresAndIsRecapturedByTheNextNativeFrame()
    {
        [$view, $tui] = $this->mount('<input id="p" style="cursor:auto">');
        $weak = \WeakReference::create($view->getSession()->render());
        self::assertSame('text', $view->cursorAt(0, 0));
        $view->querySelector('#p')->setAttribute('value', 'changed');
        $view->getSession()->render();
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertNull($view->cursorAt(0, 0));
        $view->getRoot()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $tui->requestRender();
        $tui->processRender();
        self::assertSame('text', $view->cursorAt(0, 0));
    }

    public function testThePublicGeometryAndChromeOfAnotherRendererAreReused()
    {
        $native = new \Symfony\Component\Tui\Render\Renderer();
        $renderer = $this->createStub(\Symfony\Component\Tui\Render\RendererInterface::class);
        foreach (['addStyleSheet', 'resolveElement', 'renderFrame', 'renderWidgetLines', 'resolveStyle', 'getWidgetRect'] as $method) {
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
        self::assertSame('text', $view->cursorAt($rect->row + 2, $rect->col + 2));
        self::assertNull($view->cursorAt($rect->row - 1, $rect->col));
    }

    public function testLiveNativeChromeAndBlankCellsUseTheDefaultPointerHint()
    {
        [$view, $tui] = $this->mount('<p>Text</p><input id="p">', Density::Regular, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        foreach ([[0, 0], [0, $rect->columns - 1], [$rect->rows - 1, 0], [$rect->rows - 1, $rect->columns - 1], [1, 1], [2, 0], [2, $rect->columns - 1], [3, $rect->columns - 2], [2, 2]] as [$row, $col]) {
            self::assertSame('default', $view->cursorAt($rect->row + $row, $rect->col + $col));
        }
        self::assertSame('text', $view->cursorAt($rect->row + 3, $rect->col + 2));
        self::assertNull($view->cursorAt($rect->row + $rect->rows, $rect->col));
    }

    public function testOverflowingDocumentDoesNotChangeTheCursorOnNativePadding()
    {
        [$view, $tui] = $this->mount('<div style="width:640px;height:256px;cursor:crosshair">Map</div>', Density::Regular, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());

        self::assertSame('crosshair', $view->cursorAt($rect->row + 1, $rect->col + 1));
        self::assertSame('default', $view->cursorAt($rect->row + 1, $rect->col + $rect->columns - 1));
        self::assertSame('default', $view->cursorAt($rect->row + $rect->rows - 1, $rect->col + 1));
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
            self::assertNotNull($position);
            [$row, $column] = $position;
        }
        $x = $column * 8 + 1;
        $y = $row * 16 + 1;
        self::assertNull($result->hitTest($x, $y));
        $line = $view->getRoot()->getDrawnLines()[$row];
        if ('active' === ($session->getContext()->mediaFeatures['forced-colors'] ?? 'none') && str_starts_with($paint, '48;')) {
            self::assertSame(str_repeat(' ', 40), $line);
        } else {
            self::assertStringContainsString($paint, $line);
        }
        self::assertSame('default', $view->cursorAt($row, $column));
        self::assertSame($result, $session->render());
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('down', $x, $y));
        self::assertNull($session->getFocusedElement());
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
        self::assertSame($view->getRoot(), $tui->getFocusManager()->getFocus());
        self::assertSame('default', $view->cursorAt(0, 0));
        self::assertSame('Native', $input->getValue());
    }

    public function testPaintedLinksKeepPriorityWhenTheSemanticResultHasExpired()
    {
        [$view] = $this->mount('<p><a href="https://example.com/">Link</a></p><input id="p" style="cursor:auto">');
        $weak = \WeakReference::create($view->getSession()->render());
        $view->querySelector('#p')->setAttribute('value', 'changed');
        $view->getSession()->render();
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertSame('pointer', $view->cursorAt(0, 1));
        self::assertNull($view->cursorAt(1, 1));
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
        $view->getRoot()->setDensity($density);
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
