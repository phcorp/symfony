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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class TerminalImageMapTest extends TestCase
{
    public function testPointerActivationUsesTheSameRegionAsThePaintedCell()
    {
        $source = file_get_contents(__DIR__.'/../Fixtures/ImageMap.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $view = new \Symfony\Component\TuiHtml\Html\HtmlBuilder()->build($source);
            $view->getRoot()->setDensity($density);
            // The empty line of the <map> after the image takes a third row, which a shorter viewport would scroll to
            $view->getRoot()->setMediaContext(new MediaContext(8, 3)->withForcedColors(false));
            $tui = new \Symfony\Component\Tui\Tui(null, new \Symfony\Component\Tui\Terminal\VirtualTerminal(8, 3));
            $view->mount($tui);
            $links = [];
            $view->getSession()->on('link', static function ($event) use (&$links) { $links[] = $event->target; });
            try {
                $tui->start();
                $tui->processRender();
                $area = $view->getById('b');
                self::assertSame($area, $view->getRoot()->handlePointer(0, 4, true));
                self::assertSame([$area], $links);
                self::assertSame($area, $view->getSession()->getFocusedElement());
                self::assertSame($view->getRoot(), $tui->getFocus());
                $frame = implode("\n", $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(8, 3)));
                self::assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, $frame);
                self::assertSame(8, substr_count($frame, "\x1b[7m"));
                $view->getRoot()->handleInput("\x1b[Z");
                self::assertSame($view->getById('a'), $view->getSession()->getFocusedElement());
                $view->getRoot()->handleInput("\r");
                self::assertSame([$area, $view->getById('a')], $links);
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    public function testTheFocusedAreaIsFoundInLinksEndedByStringTerminators()
    {
        $metrics = new TerminalTextMeasurer(8, 16);
        $session = (new HtmlRenderer())->createSession(file_get_contents(__DIR__.'/../Fixtures/ImageMap.html'), new RenderingContext(64, 32, $metrics));
        $area = $session->getDocument()->querySelector('#b');
        $href = \Symfony\Component\HtmlRenderer\Resource\UrlResolver::resolve($area->getAttribute('href'), \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($area));
        // OSC 8 ended by ST (ESC \) instead of BEL, as terminals and other programs write them
        $lines = ["\x1b]8;;".$href."\x1b\\xxxxxxxx\x1b]8;;\x1b\\", "\x1b]8;;".$href."\x1b\\xxxxxxxx\x1b]8;;\x1b\\"];

        $marked = \Symfony\Component\TuiHtml\Widget\DocumentPointer::linkCursor($session->render(), $lines, [], $area, $metrics, null);

        self::assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, implode("\n", $marked));
    }

    public function testExplicitDoubleCellMetricsResolveAreaCoordinatesInTheDocumentSpace()
    {
        $source = file_get_contents(__DIR__.'/../Fixtures/ImageMap.html');
        $metrics = new TerminalTextMeasurer(16, 32);
        $context = new RenderingContext(128, 64, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics));
        $session = (new HtmlRenderer())->createSession($source, $context);
        $operations = $session->render()->getDisplayList()->getOperations();
        $image = array_values(array_filter($operations, static fn (array $operation) => isset($operation['image-map'])))[0];
        self::assertSame(128.0, $image['width']);
        self::assertSame([0.0, 0.0, 64.0, 64.0], $image['image-map'][0]['coords']);
        self::assertSame([64.0, 0.0, 128.0, 64.0], $image['image-map'][1]['coords']);
        self::assertSame($session->getDocument()->querySelector('#b'), $session->render()->hitTest(72, 16));
    }

    public function testTerminalCellCentersUseTheEngineRegionsInBothDensities()
    {
        $image = imagecreatetruecolor(64, 32);
        imagefilledrectangle($image, 0, 0, 63, 31, imagecolorallocate($image, 0, 200, 0));
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode(ob_get_clean());
        $source = '<style>body{margin:0}img{display:block}</style><img width="64" height="32" usemap="#nav" src="'.$png.'"><map name="nav"><area shape="rect" coords="0,0,32,32" href="https://example.com/a"><area shape="rect" coords="32,0,64,32" href="https://example.com/b"></map>';
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $metrics = new TerminalTextMeasurer();
            $session = (new HtmlRenderer())->createSession($source, new RenderingContext(64, 32, $metrics));
            $renderer = new DisplayListRenderer($metrics, new MediaContext(8, 2)->withDensity($density)->withForcedColors(false));
            $lines = $renderer->render($session->render()->getDisplayList(), 8, 2);
            self::assertCount(2, $lines);
            foreach ($lines as $line) {
                self::assertMatchesRegularExpression('/\x1b\]8;id=tui-area-\d+-0;https:\/\/example\.com\/a\x07/', $line);
                self::assertMatchesRegularExpression('/\x1b\]8;id=tui-area-\d+-1;https:\/\/example\.com\/b\x07/', $line);
                $href = null;
                $targets = [];
                foreach (AnsiUtils::walkCells($line) as $cell) {
                    if (preg_match('/^\x1b\]8;[^;]*;([^\x07]*)\x07$/', $cell['text'], $match)) {
                        $href = '' === $match[1] ? null : $match[1];
                    } elseif ($cell['width'] > 0) {
                        self::assertSame('▀', $cell['text']);
                        $targets[] = $href;
                    }
                }
                self::assertSame([...array_fill(0, 4, 'https://example.com/a'), ...array_fill(0, 4, 'https://example.com/b')], $targets);
            }
        }
    }
}
