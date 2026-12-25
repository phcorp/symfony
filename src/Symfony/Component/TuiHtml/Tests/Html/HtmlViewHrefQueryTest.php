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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class HtmlViewHrefQueryTest extends TestCase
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
    public function testOriginalHrefQueriesArePure(Density $density)
    {
        [$view, $tui] = $this->mount('<base href="https://example.com/"><p>Read <a href="docs">the docs</a> or <a href="#top">top</a></p>', 50, 4, $density);
        $session = $view->getSession();
        $result = $session->render();
        $cache = $view->getRoot()->getDrawnLines();
        $source = $view->getDocument()->saveHtml();
        $events = [];
        foreach (['pointermove', 'pointerover', 'focus', 'click', 'link'] as $type) {
            $session->on($type, static function ($event) use (&$events): void { $events[] = $event->type; });
        }
        $this->assertNull($view->getHrefAt(0, 1));
        $this->assertSame('https://example.com/docs', $view->getHrefAt(0, 6));
        $this->assertSame('#top', $view->getHrefAt(0, 18));
        $this->assertNull($view->getHrefAt(3, 1));
        $this->assertSame($result, $session->render());
        $this->assertSame($cache, $view->getRoot()->getDrawnLines());
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $this->assertSame([], $events);
        $this->assertNull($session->getFocusedElement());
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('provideDensities')]
    public function testOriginalImageMapTargetIsThePaintedArea(Density $density)
    {
        $image = imagecreatetruecolor(64, 32);
        imagefilledrectangle($image, 0, 0, 63, 31, imagecolorallocate($image, 0, 200, 0));
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        [$view] = $this->mount('<p>Intro</p><img id="map" src="'.$png.'" alt="Map" width="64" height="32" usemap="#nav"><map name="nav"><area shape="rect" coords="0,0,32,32" href="https://example.com/a" alt="A"><area shape="rect" coords="32,0,64,32" href="https://example.com/b" alt="B"></map>', 50, 6, $density);
        $image = $view->querySelector('#map');
        $bounds = $view->getSession()->render()->getBounds($image)[0];
        $row = (int) ($bounds->y / 16);
        $col = (int) ($bounds->x / 8);
        $this->assertSame('https://example.com/b', $view->getHrefAt($row, $col + 6));
        $this->assertSame('https://example.com/a', $view->getHrefAt($row + 1, $col));
        $this->assertSame($image, $view->querySelector('#map'));
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('provideDensities')]
    public function testOriginalCircleAndFragmentMapLinks(Density $density)
    {
        $image = imagecreatetruecolor(32, 16);
        imagefilledrectangle($image, 0, 0, 31, 15, imagecolorallocate($image, 0, 200, 0));
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        [$view] = $this->mount('<base href="https://example.com/"><img id="map" src="'.$png.'" alt="Map" width="32" height="16" usemap="#nav"><map name="nav"><area shape="rect" coords="0,0,16,16" href="#top" alt="Top"><area shape="circle" coords="24,8,4" href="docs" alt="Docs"><area href="" alt="Nothing"></map><img id="plain" src="'.$png.'" alt="Plain" width="32" height="16">', 40, 5, $density);
        $this->assertSame('#top', $view->getHrefAt(0, 0));
        $this->assertSame('#top', $view->getHrefAt(0, 1));
        $this->assertSame('https://example.com/docs', $view->getHrefAt(0, 2));
        $this->assertSame('https://example.com/docs', $view->getHrefAt(0, 3));
        $this->assertNull($view->getHrefAt(0, 4));
    }

    public function testRawMutationDoesNotComputeOrDispatch()
    {
        [$view] = $this->mount('<div id="live" aria-live="polite">Old</div><a href="https://example.com/">Link</a>', 30, 5);
        $session = $view->getSession();
        $events = [];
        $session->on('liveregionchange', static function ($event) use (&$events): void { $events[] = $event->data['text']; });
        $cache = $view->getRoot()->getDrawnLines();
        $view->querySelector('#live')->textContent = 'New';
        $this->assertSame('https://example.com/', $view->getHrefAt(1, 1));
        $this->assertSame([], $events);
        $this->assertSame($cache, $view->getRoot()->getDrawnLines());
        $this->assertNull($session->getFocusedElement());
        $session->render();
        $this->assertSame(['New'], $events);
    }

    public function testZeroWidthProtocolSequencesAndTerminatorShapes()
    {
        [$view] = $this->mount('Text', 20, 5);
        $root = $view->getRoot();
        $line = "\x1b]8;id=first;https://example.com/\x1b\\X\x1b]8;;\x1b\\ \x1b]8;;https://example.com/empty\x07\x1b]8;;\x07Z";
        $root->postRender([$line], new RenderContext(20, 5));
        $this->assertSame('https://example.com/', $view->getHrefAt(0, 0));
        $this->assertNull($view->getHrefAt(0, 1));
        $this->assertNull($view->getHrefAt(0, 2));
        $this->assertNull($view->getHrefAt(0, 3));
    }

    public function testWideCellsClippingAndInvalidLinks()
    {
        [$view] = $this->mount('<p><a href="#wide">界é</a> plain</p><p style="width:3ch;overflow:hidden;white-space:nowrap"><a href="https://example.com/clip">LONG LINK</a></p><p><a href="javascript:evil">Bad</a></p><a href="https://example.com/empty"></a>', 20, 8);
        $this->assertSame('#wide', $view->getHrefAt(0, 0));
        $this->assertSame('#wide', $view->getHrefAt(0, 1));
        $this->assertSame('#wide', $view->getHrefAt(0, 2));
        $this->assertNull($view->getHrefAt(0, 3));
        $this->assertSame('https://example.com/clip', $view->getHrefAt(1, 2));
        $this->assertNull($view->getHrefAt(1, 3));
        $this->assertNull($view->getHrefAt(2, 0));
        $this->assertNull($view->getHrefAt(-1, 0));
        $this->assertNull($view->getHrefAt(0, -1));
        $this->assertNull($view->getHrefAt(0, 20));
    }

    public function testUnmountedUnpaintedAndInvalidatedFramesHaveNoTarget()
    {
        $view = (new HtmlBuilder())->build('<a href="https://example.com/">Link</a>');
        $this->assertNull($view->getHrefAt(0, 1));
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $this->assertNull($view->getHrefAt(0, 1));
        $tui->start();
        $tui->processRender();
        $this->assertSame('https://example.com/', $view->getHrefAt(0, 1));
        $view->querySelector('a')->setAttribute('href', 'https://example.com/new');
        $this->assertSame('https://example.com/', $view->getHrefAt(0, 1));
        $view->getRoot()->invalidate();
        $this->assertNull($view->getHrefAt(0, 1));
        $tui->requestRender();
        $tui->processRender();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame('https://example.com/new', $view->getHrefAt(0, 1));
        $view->unmount();
        $this->assertNull($view->getHrefAt(0, 1));
    }

    public function testNativeChromeAndNestedPositionAreAlreadyInTheCache()
    {
        [$view, $tui] = $this->mount('<a href="https://example.com/">Link</a>', 30, 8, Density::Regular, false);
        $host = new ContainerWidget();
        $view->unmount();
        $tui->add(new TextWidget('Above'));
        $tui->add($host);
        $view->mount($tui, $host);
        $view->getRoot()->setStyle(new Style(Padding::all(1), Border::all(1)));
        $tui->start();
        $tui->processRender();
        $rect = $tui->getWidgetRect($view->getRoot());
        $this->assertSame('https://example.com/', $view->getHrefAt($rect->row + 2, $rect->col + 3));
        $this->assertNull($view->getHrefAt($rect->row, $rect->col));
        $this->assertNull($view->getHrefAt($rect->row + 2, $rect->col + 1));
    }

    public function testTheLastValidRenderCanDifferFromTheTrackedFrameSize()
    {
        [$view, $tui] = $this->mount('<p>Read <a href="https://example.com/docs">the docs</a></p>', 50, 5);
        $this->assertSame('https://example.com/docs', $view->getHrefAt(0, 6));
        $rect = $tui->getWidgetRect($view->getRoot());
        $renderer = $tui->getRenderer();
        $renderer->renderWidgetLines($view->getRoot(), new RenderContext(4, 5));
        $renderer->renderWidgetLines($view->getRoot(), new RenderContext(4, 5));
        $this->assertSame($rect, $tui->getWidgetRect($view->getRoot()));
        $this->assertNull($view->getHrefAt(0, 6));
    }

    #[DataProvider('providePaintPolicies')]
    public function testTheQueryReportsPaintedLinksRatherThanSemanticPointerTargets(string $html, ?string $href)
    {
        [$view] = $this->mount('<p style="margin:0">'.$html.'</p>', 20, 5);
        $source = $view->getDocument()->saveHtml();
        $owner = $view->querySelector('a');
        $cache = $view->getRoot()->getDrawnLines();
        $line = $cache[0];
        $this->assertSame($href, $view->getHrefAt(0, 1));
        if (null === $href) {
            $this->assertStringNotContainsString("\x1b]8;;https://example.test/docs\x07", $line);
        } else {
            $this->assertStringContainsString("\x1b]8;;".$href."\x07", $line);
        }
        $this->assertSame($cache, $view->getRoot()->getDrawnLines());
        $this->assertSame($owner, $view->querySelector('a'));
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideNativeLinks')]
    public function testRegisteredNativeLinksUseTheExistingTerminalUrlPolicy(string $uri, ?string $expected)
    {
        [$view, $tui] = $this->mount('<div id="native"></div>', 20, 5, Density::Regular, false);
        $owner = $view->querySelector('#native');
        $view->getNativeContentRegistry()->register($owner, new TextWidget("\x1b]8;;".$uri."\x07N\x1b]8;;\x07"));
        $tui->start();
        $tui->processRender();
        $this->assertSame($expected, $view->getHrefAt(0, 0));
        $this->assertSame($owner, $view->querySelector('#native'));
        $line = $view->getRoot()->getDrawnLines()[0];
        if (null === $expected) {
            $this->assertStringNotContainsString("\x1b]8;", $line);
        } else {
            $this->assertStringContainsString($expected, $line);
        }
    }

    public static function provideNativeLinks(): iterable
    {
        yield ['https://example.test/native', 'https://example.test/native'];
        yield ['#native', '#native'];
        yield ['javascript:evil', null];
        yield ["https://example.test/\x01evil", null];
        yield ["https://example.test/\x1bevil", null];
    }

    public static function providePaintPolicies(): iterable
    {
        yield 'plain' => ['<a href="https://example.test/docs">Link</a>', 'https://example.test/docs'];
        yield 'disabled' => ['<a id="a" href="https://example.test/docs" disabled>Link</a>', 'https://example.test/docs'];
        yield 'inline inert' => ['<span inert><a href="https://example.test/docs">Link</a></span>', 'https://example.test/docs'];
        yield 'inline pointer none' => ['<a style="pointer-events:none" href="https://example.test/docs">Link</a>', 'https://example.test/docs'];
        yield 'opaque overlay' => ['<a href="https://example.test/docs">Link</a><span style="position:absolute;top:0;left:0">OVER</span>', null];
        yield 'transparent overlay' => ['<a href="https://example.test/docs">Link</a><span style="position:absolute;top:0;left:0;opacity:0">OVER</span>', 'https://example.test/docs'];
        yield 'pointer none overlay' => ['<a href="https://example.test/docs">Link</a><span style="position:absolute;top:0;left:0;pointer-events:none">OVER</span>', null];
        yield 'block inert' => ['<div inert><a href="https://example.test/docs">Link</a></div>', 'https://example.test/docs'];
        yield 'block pointer none' => ['<div style="pointer-events:none"><a href="https://example.test/docs">Link</a></div>', 'https://example.test/docs'];
        yield 'hidden' => ['<span style="visibility:hidden"><a href="https://example.test/docs">Link</a></span>', null];
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    private function mount(string $html, int $columns, int $rows, Density $density = Density::Regular, bool $start = true): array
    {
        $metrics = new TerminalTextMeasurer();
        $ua = '*{box-sizing:border-box}'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css');
        $context = new RenderingContext($columns * 8, $rows * 16, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], $ua);
        $view = (new HtmlBuilder($context))->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        if ($start) {
            $tui->start();
            $tui->processRender();
        }

        return [$view, $tui];
    }
}
