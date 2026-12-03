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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class HtmlViewElementQueryTest extends TestCase
{
    private const HTML = '<style>
  .row { display: flex }
  button:hover { color: red }
  .row:hover { font-weight: bold }
</style>
<main>
  <p id="intro" title="The introduction">Intro</p>
  <div class="row" title="Actions"><button id="save">Save</button><button id="off" disabled>Off</button></div>
  <label><input type="checkbox" id="box"> Box</label>
  <details id="more"><summary>More</summary><p>Hidden</p></details>
</main>';
    private array $mounted = [];
    private bool $rendererCycle = false;

    #[DataProvider('densities')]
    public function testOriginalCellTargetsAreNativeSourceNodes(Density $density)
    {
        [$view] = $this->mount(self::HTML, $density, 50, 12);
        $source = $view->getDocument()->saveHtml();
        $cache = $view->getRoot()->getCurrentRenderCache();
        self::assertNotNull($cache);
        self::assertSame('intro', $view->elementAt(0, 2)?->id);
        self::assertSame('save', $view->elementAt(1, 2)?->id);
        self::assertSame('off', $view->elementAt(1, 10)?->id);
        self::assertSame('row', $view->elementAt(1, 25)?->getAttribute('class'));
        self::assertNull($view->elementAt(50, 0));
        self::assertSame($view->getById('save'), $view->elementAt(1, 2));
        self::assertSame($cache, $view->getRoot()->getCurrentRenderCache());
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testDocumentContentBelowTheNativeViewportCannotBeQueried(Density $density)
    {
        [$view, $tui] = $this->mount(str_repeat('<p>Row</p>', 18).'<button id="below">Below</button>', $density, 20, 4);
        $result = $view->getSession()->render();
        $below = $view->getById('below');
        $bounds = $result->getBounds($below)[0];
        self::assertSame($below, $result->hitTest($bounds->x + 16, $bounds->y));
        self::assertGreaterThanOrEqual(64, $bounds->y);
        $rect = $tui->getWidgetRect($view->getRoot());
        self::assertNotNull($rect);
        self::assertFalse($rect->contains((int) ($bounds->y / 16), 2));
        self::assertNull($view->elementAt((int) ($bounds->y / 16), 2));
    }

    #[DataProvider('densities')]
    public function testNativeParentPositionAndOwnChromeAreNotDocumentCells(Density $density)
    {
        $view = $this->build('<div id="target" style="width:1ch;height:1lh;background:red">A</div>'.str_repeat('<p>Row</p>', 18), $density, 30, 8);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $parent = new ContainerWidget();
        $tui->add(new TextWidget('Above'));
        $tui->add($parent);
        $view->mount($tui, $parent);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        self::assertNotNull($rect);
        self::assertSame(1, $rect->row);
        self::assertSame($view->getById('target'), $view->elementAt($rect->row + 2, $rect->col + 2));
        foreach ([[0, 0], [0, $rect->columns - 1], [$rect->rows - 1, 0], [$rect->rows - 1, $rect->columns - 1], [1, 1], [2, 0], [2, $rect->columns - 1], [$rect->rows - 1, 2]] as [$row, $col]) {
            self::assertNull($view->elementAt($rect->row + $row, $rect->col + $col));
        }
        self::assertNull($view->elementAt($rect->row - 1, $rect->col + 2));
    }

    #[DataProvider('densities')]
    public function testUnpaintedInvalidatedAndUnmountedViewsHaveNoTarget(Density $density)
    {
        $view = $this->build('<p id="target">Target</p>', $density, 20, 4);
        self::assertSame($view->getById('target'), $view->getSession()->render()->hitTest(0, 0));
        $view->getRoot()->render(new RenderContext(20, 4));
        self::assertNull($view->elementAt(0, 0));
        $tui = new Tui(null, new VirtualTerminal(20, 4));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        self::assertNull($view->elementAt(0, 0));
        $tui->start();
        $tui->processRender();
        $result = $view->getSession()->render();
        self::assertSame($view->getById('target'), $view->elementAt(0, 0));
        $view->getRoot()->invalidate();
        self::assertSame($view->getById('target'), $result->hitTest(0, 0));
        self::assertNull($view->elementAt(0, 0));
        $tui->requestRender();
        $tui->processRender();
        self::assertSame($view->getById('target'), $view->elementAt(0, 0));
        $view->unmount();
        self::assertNull($view->elementAt(0, 0));
    }

    public function testDirtyQueriesDoNotComputeFramesDispatchInputOrMoveFocus()
    {
        [$view, $tui] = $this->mount('<div id="live" aria-live="polite">Old</div><button id="target">Hit</button>');
        $session = $view->getSession();
        $result = $session->render();
        $cache = $view->getRoot()->getCurrentRenderCache();
        self::assertNotNull($cache);
        $events = [];
        foreach (['pointermove', 'pointerdown', 'pointerup', 'focus', 'click', 'liveregionchange'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void { $events[] = $event->type; });
        }
        $view->getById('live')->textContent = 'New';
        self::assertSame($view->getById('target'), $view->elementAt(1, 2));
        self::assertSame([], $events);
        self::assertNull($session->getFocusedElement());
        self::assertNull($tui->getFocus());
        self::assertSame($cache, $view->getRoot()->getCurrentRenderCache());
        self::assertNotSame($result, $session->render());
        self::assertSame(['liveregionchange'], $events);
        $session->invalidate();
        self::assertNull($view->elementAt(1, 2));
    }

    public function testCollectedPaintedResultsAreNotRetainedByTheQuery()
    {
        [$view, $tui] = $this->mount('<p id="target">Old</p>');
        self::assertSame($view->getById('target'), $view->elementAt(0, 0));
        $weak = \WeakReference::create($view->getSession()->render());
        $view->getById('target')->textContent = 'New';
        $view->getSession()->render();
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertNull($view->elementAt(0, 0));
        $view->getRoot()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        self::assertSame($view->getById('target'), $view->elementAt(0, 0));
    }

    #[DataProvider('cellSizes')]
    public function testCustomCellMeasurementsAreUsedForTheQuery(float $cellWidth, float $cellHeight)
    {
        $metrics = new TerminalTextMeasurer($cellWidth, $cellHeight);
        $view = $this->build('<div id="target" style="position:absolute;left:1ch;top:1lh;width:1ch;height:1lh;background:red">X</div>', Density::Regular, 20, 4, $metrics);
        $tui = new Tui(null, new VirtualTerminal(20, 4));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();
        self::assertSame(20 * $cellWidth, $view->getSession()->getContext()->width);
        $bounds = $view->getSession()->render()->getBounds($view->getById('target'))[0];
        self::assertSame($cellWidth, $bounds->x);
        self::assertSame($cellHeight, $bounds->y);
        self::assertSame($view->getById('target'), $view->elementAt(1, 1));
        self::assertNotSame($view->getById('target'), $view->elementAt(0, 0));
    }

    public function testNativeClippingIsIndependentOfDocumentHitTesting()
    {
        $native = new \Symfony\Component\Tui\Render\Renderer();
        $renderer = $this->createStub(\Symfony\Component\Tui\Render\RendererDecoratorInterface::class);
        foreach (['addStyleSheet', 'resolveElement', 'invalidateStyles', 'createFrameWriter', 'renderFrame', 'renderWidgetLines', 'resolveStyle'] as $method) {
            $renderer->method($method)->willReturnCallback(static fn (...$arguments) => $native->$method(...$arguments));
        }
        $renderer->method('getWidgetRect')->willReturnCallback(static fn ($widget) => $native->getWidgetRect($widget)?->withClip([0, 1, 4, 20]));
        $renderer->method('getDecoratedRenderer')->willReturn($native);
        [$view] = $this->mount('<p id="target">Target</p>', Density::Regular, 20, 4, true, $renderer);
        $target = $view->getById('target');
        self::assertSame($target, $view->getSession()->render()->hitTest(0, 0));
        self::assertNull($view->elementAt(0, 0));
        self::assertSame($target, $view->elementAt(0, 1));
    }

    public function testNativeDecoratorsPreserveChromeConversion()
    {
        $native = new \Symfony\Component\Tui\Render\Renderer();
        $renderer = $this->createStub(\Symfony\Component\Tui\Render\RendererDecoratorInterface::class);
        foreach (['addStyleSheet', 'resolveElement', 'invalidateStyles', 'createFrameWriter', 'renderFrame', 'renderWidgetLines', 'resolveStyle', 'getWidgetRect'] as $method) {
            $renderer->method($method)->willReturnCallback(static fn (...$arguments) => $native->$method(...$arguments));
        }
        $renderer->method('getDecoratedRenderer')->willReturn($native);
        [$view, $tui] = $this->mount('<div id="target" style="width:1ch;height:1lh">A</div>', Density::Regular, 20, 8, false, $renderer);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        self::assertNotNull($rect);
        self::assertSame($view->getById('target'), $view->elementAt($rect->row + 2, $rect->col + 2));
        self::assertNull($view->elementAt($rect->row, $rect->col));
    }

    public function testUnknownNativeGeometryDoesNotGuessAContentOffset()
    {
        $native = new \Symfony\Component\Tui\Render\Renderer();
        $renderer = $this->createStub(RendererInterface::class);
        foreach (['addStyleSheet', 'resolveElement', 'invalidateStyles', 'createFrameWriter', 'renderFrame', 'renderWidgetLines', 'resolveStyle', 'getWidgetRect'] as $method) {
            $renderer->method($method)->willReturnCallback(static fn (...$arguments) => $native->$method(...$arguments));
        }
        [$view] = $this->mount('<a id="target" href="https://example.com/">Link</a>', Density::Regular, 20, 4, true, $renderer);
        self::assertNotNull($view->getRoot()->getCurrentRenderCache());
        self::assertSame($view->getById('target'), $view->getSession()->render()->hitTest(8, 0));
        self::assertNull($view->elementAt(0, 1));
        self::assertSame('https://example.com/', $view->hrefAt(0, 1));
        self::assertSame('pointer', $view->cursorAt(0, 1));
    }

    public function testARepeatingDecoratorDoesNotLoopOrChangePaintedLinkPriority()
    {
        $native = new \Symfony\Component\Tui\Render\Renderer();
        $renderer = $this->createStub(\Symfony\Component\Tui\Render\RendererDecoratorInterface::class);
        foreach (['addStyleSheet', 'resolveElement', 'invalidateStyles', 'createFrameWriter', 'renderFrame', 'renderWidgetLines', 'resolveStyle', 'getWidgetRect'] as $method) {
            $renderer->method($method)->willReturnCallback(static fn (...$arguments) => $native->$method(...$arguments));
        }
        $renderer->method('getDecoratedRenderer')->willReturnCallback(fn () => $this->rendererCycle ? $renderer : $native);
        [$view] = $this->mount('<a id="target" href="https://example.com/">Link</a>', Density::Regular, 20, 4, true, $renderer);
        self::assertSame($view->getById('target'), $view->elementAt(0, 1));
        $this->rendererCycle = true;
        self::assertNull($view->elementAt(0, 1));
        self::assertSame('pointer', $view->cursorAt(0, 1));
    }

    public function testOwnChromeCannotHitDocumentContentAtNegativeCoordinates()
    {
        [$view, $tui] = $this->mount('<div id="negative" style="position:absolute;left:-8px;top:-16px;width:24px;height:32px">N</div><p>Visible</p>', Density::Regular, 20, 8, false);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $result = $view->getSession()->render();
        $negative = $view->getById('negative');
        self::assertSame($negative, $result->hitTest(0, -16));
        self::assertSame($negative, $result->hitTest(-8, 0));
        $rect = $tui->getWidgetRect($view->getRoot());
        self::assertNotNull($rect);
        self::assertNull($view->elementAt($rect->row + 1, $rect->col + 2));
        self::assertNull($view->elementAt($rect->row + 2, $rect->col + 1));
    }

    #[DataProvider('semanticLayers')]
    public function testSemanticTargetsAreIndependentOfPaintedLinkMetadata(string $overlay, string $expected, ?string $painted)
    {
        [$view] = $this->mount('<a id="under" href="https://example.com/">Under</a>'.$overlay);
        self::assertSame($view->getById($expected), $view->getSession()->render()->hitTest(8, 0));
        self::assertSame($view->getById($expected), $view->elementAt(0, 1));
        self::assertSame($painted, $view->hrefAt(0, 1));
    }

    public static function semanticLayers(): iterable
    {
        yield 'inert' => ['<div id="front" inert style="position:absolute;top:0;left:0">Over</div>', 'under', null];
        yield 'pointer none' => ['<div id="front" style="position:absolute;top:0;left:0;pointer-events:none">Over</div>', 'under', null];
        yield 'transparent' => ['<div id="front" style="position:absolute;top:0;left:0;opacity:0">Over</div>', 'front', 'https://example.com/'];
        yield 'opaque' => ['<div id="front" style="position:absolute;top:0;left:0">Over</div>', 'front', null];
    }

    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('gd')]
    public function testImageMapQueriesReuseTheTerminalCellCenter()
    {
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        [$view] = $this->mount('<img id="image" src="'.$png.'" width="16" height="16" usemap="#nav"><map name="nav"><area id="area" shape="rect" coords="4,0,8,16" href="#x"></map>');
        $result = $view->getSession()->render();
        self::assertSame($view->getById('image'), $result->hitTest(0, 0));
        self::assertSame($view->getById('area'), $result->hitTest(4, 8));
        self::assertSame($view->getById('area'), $view->elementAt(0, 0));
    }

    public function testActiveShadowSourceNodesDoNotNeedNativeDocumentConnection()
    {
        [$view, $tui] = $this->mount('<section id="host"><template shadowrootmode="open"><button id="inner">Inner</button></template></section>');
        $inner = null;
        foreach ($view->getSession()->getComposedElements() as [$element]) {
            if ('inner' === $element->id) {
                $inner = $element;
            }
        }
        self::assertNotNull($inner);
        self::assertFalse($inner->isConnected);
        self::assertSame($inner, $view->getSession()->render()->hitTest(16, 0));
        self::assertSame($inner, $view->elementAt(0, 2));
        $view->getById('host')->remove();
        $view->getSession()->invalidate();
        self::assertNull($view->elementAt(0, 2));
        $tui->processRender();
        self::assertNull($view->elementAt(0, 2));
    }

    public function testPixelDensityDoesNotChangeTheRequestedTerminalDensity()
    {
        $metrics = new TerminalTextMeasurer(16, 32);
        $view = $this->build('<style>#target:regular{--test-density:regular}#target:condensed{--test-density:condensed}@media(resolution:2dppx){#target{--test-resolution:double}}</style><div id="target" style="position:absolute;left:1ch;top:1lh;width:1ch;height:1lh">X</div>', Density::Regular, 20, 4, $metrics);
        $view->getRoot()->setMediaContext(new MediaContext(20, 4, ColorScheme::Dark, Density::Regular, false, false, false, new \Symfony\Component\TuiHtml\Style\CellSize(16, 32)));
        $tui = new Tui(null, new VirtualTerminal(20, 4));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();
        $target = $view->getById('target');
        $result = $view->getSession()->render();
        self::assertSame('regular', $result->getComputedStyle($target)['--test-density']);
        self::assertSame('double', $result->getComputedStyle($target)['--test-resolution']);
        self::assertSame($target, $view->elementAt(1, 1));
        self::assertNotSame($target, $view->elementAt(2, 2));
    }

    public function testAttachingTheWidgetAloneDoesNotMountTheViewQuery()
    {
        $view = $this->build('<p id="target">Target</p>', Density::Regular, 20, 4);
        $tui = new Tui(null, new VirtualTerminal(20, 4));
        $tui->add($view->getRoot());
        $this->mounted[] = [$view, $tui];
        try {
            $tui->start();
            $tui->processRender();
            self::assertTrue((new \ReflectionProperty(Tui::class, 'renderRequested'))->getValue($tui));
            $tui->processRender();
            self::assertNotNull($view->getRoot()->getContext());
            self::assertNotNull($view->getRoot()->getCurrentRenderCache());
            self::assertSame($view->getById('target'), $view->getRoot()->getElementAt(0, 0));
            self::assertNull($view->elementAt(0, 0));
        } finally {
            $tui->remove($view->getRoot());
        }
    }

    public static function cellSizes(): iterable
    {
        yield 'integer' => [10.0, 20.0];
        yield 'fractional' => [8.5, 17.25];
    }

    public static function densities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function build(string $html, Density $density, int $columns, int $rows, TerminalTextMeasurer $metrics = new TerminalTextMeasurer()): HtmlView
    {
        $ua = '*{box-sizing:border-box}'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css');
        $context = new RenderingContext($columns * $metrics->cellWidth, $rows * $metrics->cellHeight, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, $metrics->cellHeight), [], $ua);
        $view = (new HtmlBuilder($context, new HtmlRenderer(), $metrics))->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext($columns, $rows, ColorScheme::Dark, $density));

        return $view;
    }

    private function mount(string $html, Density $density = Density::Regular, int $columns = 20, int $rows = 6, bool $start = true, ?RendererInterface $renderer = null): array
    {
        $view = $this->build($html, $density, $columns, $rows);
        $tui = new Tui(null, new VirtualTerminal($columns, $rows), null, null, $renderer);
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        if ($start) {
            $tui->start();
            $tui->processRender();
        }

        return [$view, $tui];
    }
}
