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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class RetainedImageMapDocumentTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
        $this->mounted = [];
    }

    #[DataProvider('provideDensities')]
    public function testTheAreasOfAnImageMapAreLinks(Density $density)
    {
        $png = 'data:image/png;base64,'.base64_encode(self::png(32, 16));
        [$view, $tui] = $this->mount('<base href="https://example.com/"><img id="map" src="'.$png.'" alt="Map" width="32" height="16" usemap="#nav"><map name="nav"><area shape="rect" coords="0,0,16,16" href="#top" alt="Top"><area shape="circle" coords="24,8,4" href="docs" alt="Docs"><area href="" alt="Nothing"></map><img id="plain" src="'.$png.'" alt="Plain" width="32" height="16">', $density, 40, 5);
        $source = $view->getDocument()->saveHtml();
        $image = $view->getById('map');
        self::assertInstanceOf(\Dom\HTMLElement::class, $image);
        self::assertSame('img', $image->localName);
        $result = $view->getSession()->render();
        $bounds = $result->getBounds($image)[0];
        $line = $view->getRoot()->render(new RenderContext(40, 5))[(int) ($bounds->y / 16)];
        $cells = \array_slice(self::cells($line), (int) ($bounds->x / 8), 4);
        self::assertSame(['▀', '▀', '▀', '▀'], array_column($cells, 'text'));
        self::assertSame(['#top', '#top', 'https://example.com/docs', 'https://example.com/docs'], array_column($cells, 'href'));
        self::assertMatchesRegularExpression('/^tui-fragment:id=tui-area-\d+-0$/D', $cells[0]['parameters']);
        self::assertSame($cells[0]['parameters'], $cells[1]['parameters']);
        self::assertMatchesRegularExpression('/^id=tui-area-\d+-1$/D', $cells[2]['parameters']);
        self::assertSame($cells[2]['parameters'], $cells[3]['parameters']);
        self::assertStringContainsString("\x1b]8;tui-fragment:", $line);
        self::assertSame($cells, \array_slice(self::cells($view->getRoot()->render(new RenderContext(40, 5))[(int) ($bounds->y / 16)]), (int) ($bounds->x / 8), 4));
        $plain = $result->getBounds($view->getById('plain'))[0];
        $plainLine = $view->getRoot()->render(new RenderContext(40, 5))[(int) ($plain->y / 16)];
        $plainCells = \array_slice(self::cells($plainLine), (int) ($plain->x / 8), 4);
        self::assertSame(['▀', '▀', '▀', '▀'], array_column($plainCells, 'text'));
        self::assertSame([null, null, null, null], array_column($plainCells, 'href'));
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertNull($tui->getFocus());
    }

    #[DataProvider('provideDensities')]
    public function testAnImageMapTakesTheFocusAndFollowsItsAreas(Density $density)
    {
        $png = 'data:image/png;base64,'.base64_encode(self::png(32, 16));
        [$view, $tui] = $this->mount('<img id="map" src="'.$png.'" alt="Map" width="32" height="16" usemap="#nav"><map name="nav"><area shape="rect" coords="0,0,16,16" href="#top" alt="Top"><area shape="rect" coords="16,0,32,16" href="https://example.com" alt="Out"></map>', $density, 40, 5);
        $areas = iterator_to_array($view->getDocument()->querySelectorAll('map area'), false);
        $source = $view->getDocument()->saveHtml();
        $followed = $targets = [];
        $view->getSession()->on('link', static function (DocumentEvent $event) use (&$followed, &$targets): void {
            $followed[] = $event->data['href'];
            $targets[] = $event->target;
        });
        $line = $view->getRoot()->render(new RenderContext(40, 5))[0];
        self::assertStringNotContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, $line);
        $tui->setFocus($view->getRoot());
        $line = $view->getRoot()->render(new RenderContext(40, 5))[0];
        self::assertSame($areas[0], $view->getSession()->getFocusedElement());
        self::assertSame('#top', $view->getSession()->getFocusedElement()->getAttribute('href'));
        self::assertLessThan(strpos($line, ';https://'), strpos($line, AnsiUtils::CURSOR_MARKER_PREFIX));
        self::assertStringContainsString("\x1b[7m", $line);
        $tui->handleInput("\t");
        self::assertSame($areas[1], $view->getSession()->getFocusedElement());
        self::assertSame('https://example.com', $view->getSession()->getFocusedElement()->getAttribute('href'));
        $tui->handleInput("\r");
        self::assertSame(['https://example.com'], $followed);
        self::assertSame([$areas[1]], $targets);
        self::assertSame($view->getRoot(), $tui->getFocus());
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testAClickOnAnAreaOfAnImageMapFollowsIt(Density $density)
    {
        $image = imagecreatetruecolor(64, 32);
        imagefilledrectangle($image, 0, 0, 63, 31, imagecolorallocate($image, 0, 200, 0));
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        [$view, $tui] = $this->mount('<p>Intro</p><img id="map" src="'.$png.'" alt="Map" width="64" height="32" usemap="#nav"><map name="nav"><area shape="rect" coords="0,0,32,32" href="https://example.com/a" alt="A"><area shape="rect" coords="32,0,64,32" href="https://example.com/b" alt="B"></map>', $density, 50, 6, true);
        $areas = iterator_to_array($view->getDocument()->querySelectorAll('map area'), false);
        $source = $view->getDocument()->saveHtml();
        $followed = $targets = [];
        $view->getSession()->on('link', static function (DocumentEvent $event) use (&$followed, &$targets): void {
            $followed[] = $event->data['href'];
            $targets[] = $event->target;
        });
        $bounds = $view->getSession()->render()->getBounds($view->getById('map'))[0];
        $row = (int) ($bounds->y / 16);
        $column = (int) ($bounds->x / 8);
        self::assertSame(64.0, $bounds->width);
        self::assertSame(32.0, $bounds->height);
        self::assertSame('pointer', $view->cursorAt($row, $column + 1));
        self::assertSame('https://example.com/b', $view->hrefAt($row, $column + 6));
        self::assertSame($areas[0], $view->getRoot()->handlePointer($row, $column + 1));
        self::assertSame([], $followed, 'Hover does not activate an area.');
        self::assertSame('pointer', $view->getSession()->render()->getComputedStyle($areas[0])['cursor']);
        $cells = self::cells($view->getRoot()->render(new RenderContext(50, 6))[$row]);
        self::assertSame('https://example.com/b', $cells[$column + 6]['href']);
        self::assertSame($areas[1], $view->getRoot()->handlePointer($row, $column + 6, true));
        self::assertSame(['https://example.com/b'], $followed);
        self::assertSame($view->getRoot(), $tui->getFocus());
        self::assertSame($areas[1], $view->getSession()->getFocusedElement());
        self::assertSame($areas[0], $view->getRoot()->handlePointer($row + 1, $column, true));
        self::assertSame(['https://example.com/b', 'https://example.com/a'], $followed);
        self::assertSame([$areas[1], $areas[0]], $targets);
        self::assertSame($areas[0], $view->getSession()->getFocusedElement());
        self::assertNull($view->cursorAt(0, 1));
        $tui->processRender();
        self::assertSame('default', $view->cursorAt(0, 1));
        self::assertNotContains($view->getRoot()->handlePointer(0, 1), $areas);
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideDensities(): iterable
    {
        yield 'regular' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function mount(string $html, Density $density, int $columns, int $rows, bool $withoutDocumentSpacing = false): array
    {
        $context = null;
        if ($withoutDocumentSpacing) {
            $metrics = new TerminalTextMeasurer();
            $context = new RenderingContext($columns * 8, $rows * 16, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], '* { box-sizing: border-box }'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css'));
        }
        $view = new HtmlBuilder($context)->build($html);
        $view->getRoot()->setDensity($density);
        $view->getRoot()->setMediaContext(new MediaContext($columns, $rows)->withForcedColors(false));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }

    private static function cells(string $line): array
    {
        $href = null;
        $parameters = '';
        $cells = [];
        foreach (AnsiUtils::walkCells($line) as $cell) {
            if (preg_match('/^\x1b\]8;([^;]*);([^\x07]*)\x07$/', $cell['text'], $match)) {
                $href = '' === $match[2] ? null : $match[2];
                $parameters = $match[1];
            } elseif ($cell['width'] > 0) {
                $cells[] = ['text' => $cell['text'], 'href' => $href, 'parameters' => $parameters];
            }
        }

        return $cells;
    }

    private static function png(int $width, int $height, ?\Closure $draw = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        if (null === $draw) {
            imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 0, 200, 0));
        } else {
            $draw($image);
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
