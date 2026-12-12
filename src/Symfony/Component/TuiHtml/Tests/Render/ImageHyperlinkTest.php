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
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class ImageHyperlinkTest extends TestCase
{
    public function testLinkedImagesAnnotateOnlyClippedPaintedCellsInBothDensities()
    {
        foreach ([16, 8] as $height) {
            foreach (self::images() as [$type, $data]) {
                $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8, $height), new MediaContext(5, 3, ColorScheme::Dark, 8 === $height ? Density::Condensed : Density::Regular, false, false));
                $ops = [
                    ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 8.0, 'height' => (float) $height],
                    ['type' => $type, 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => (float) $height, 'data' => $data, 'href' => 'https://example.test/image'],
                    ['type' => 'pop-clip'],
                    ['type' => 'text', 'x' => 24.0, 'y' => 0.0, 'text' => 'U', 'color' => '#ffffff'],
                ];
                $lines = $renderer->render(new DisplayList($ops), 5, 3);
                $buffer = new CellBuffer(5, 3, true, true);
                $buffer->writeAnsiLines($lines);
                $cells = iterator_to_array($buffer->getCoveredCells());
                self::assertNotEmpty($cells);
                $linked = array_values(array_filter($cells, static fn (array $cell): bool => '' !== $cell['link']));
                self::assertCount(1, $linked, $type);
                self::assertSame([0, 1], [$linked[0]['row'], $linked[0]['column']]);
                self::assertSame(';https://example.test/image', $linked[0]['link']);
                foreach ($cells as $cell) {
                    if ('U' === $cell['text']) {
                        self::assertSame('', $cell['link']);
                    }
                }
            }
        }
    }

    public function testSourceLinksSurviveFilterShadowAndMaskCopies()
    {
        $axis = BackgroundGeometry::axis(0, 16, 16, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
        $mask = ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'source' => ['mime-type' => 'image/svg+xml', 'data' => '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect x="8" width="8" height="16"/></svg>'], 'pattern' => ['x' => $axis, 'y' => $axis], 'clip' => ['x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0], 'mode' => 'alpha'];
        foreach ([
            [[['type' => 'push-filter', 'functions' => [['invert', 1.0]]]], [['type' => 'pop-filter']], [0, 1]],
            [[['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => 'red']], [['type' => 'pop-drop-shadow']], [0, 1]],
            [[$mask], [['type' => 'pop-mask']], [1]],
        ] as [$open, $close, $columns]) {
            $image = ['type' => 'svg', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'data' => '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>', 'href' => 'https://example.test/image'];
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(4, 2, ColorScheme::Dark, Density::Regular, false, false));
            $lines = $renderer->render(new DisplayList([...$open, $image, ...$close]), 4, 2);
            $buffer = new CellBuffer(4, 2, true, true);
            $buffer->writeAnsiLines($lines);
            $linked = array_values(array_filter(iterator_to_array($buffer->getCoveredCells()), static fn (array $cell): bool => '' !== $cell['link']));
            self::assertSame($columns, array_column($linked, 'column'), json_encode($open));
            foreach ($linked as $cell) {
                self::assertSame(';https://example.test/image', $cell['link']);
            }
        }
    }

    public function testImageTargetsUseTheExistingTextLinkAndIdValidation()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(4, 2, ColorScheme::Dark, Density::Regular, false, false));
        foreach (self::images() as [$type, $data]) {
            $image = ['type' => $type, 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'data' => $data];
            $unlinked = $renderer->render(new DisplayList([$image]), 4, 2);
            foreach ([
                ['https://example.test/image', 'image-7', 'id=image-7;https://example.test/image'],
                ['#section', 'image-7', 'tui-fragment:id=image-7;#section'],
                ['mailto:hello@example.test', '', ';mailto:hello@example.test'],
                ['https://example.test/image', 'bad;id', ';https://example.test/image'],
                ['javascript:alert(1)', 'image-7', null],
                ['#bad;fragment', 'image-7', null],
                ["https://example.test/\x1b]8;;bad\x07", 'image-7', null],
                ['https://example.test/with space', 'image-7', null],
                [42, 'image-7', null],
            ] as [$href, $id, $expected]) {
                $lines = $renderer->render(new DisplayList([$image + ['href' => $href, 'link-id' => $id]]), 4, 2);
                if (null === $expected) {
                    self::assertSame($unlinked, $lines);
                    continue;
                }
                $buffer = new CellBuffer(4, 2, true, true);
                $buffer->writeAnsiLines($lines);
                $linked = array_values(array_filter(iterator_to_array($buffer->getCoveredCells()), static fn (array $cell): bool => '' !== $cell['link']));
                self::assertNotEmpty($linked);
                self::assertSame([$expected], array_values(array_unique(array_column($linked, 'link'))));
            }
        }
    }

    public function testSvgLabelsAndWideGlyphClippingKeepTheirImageLink()
    {
        $image = ['type' => 'svg', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'data' => '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="16"><rect width="24" height="16" fill="red"/><text x="0" y="12" font-size="8" fill="black">界</text></svg>', 'href' => 'https://example.test/image'];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(4, 2, ColorScheme::Dark, Density::Regular, false, false));
        $lines = $renderer->render(new DisplayList([$image]), 4, 2);
        self::assertStringContainsString('界', implode('', $lines));
        $buffer = new CellBuffer(4, 2, true, true);
        $buffer->writeAnsiLines($lines);
        $wide = array_values(array_filter(iterator_to_array($buffer->getCoveredCells()), static fn (array $cell): bool => '界' === $cell['text']));
        self::assertCount(1, $wide);
        self::assertSame(2, $wide[0]['width']);
        self::assertSame(';https://example.test/image', $wide[0]['link']);
        $clip = ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0];
        $lines = $renderer->render(new DisplayList([$clip, $image, ['type' => 'pop-clip']]), 4, 2);
        self::assertStringNotContainsString('界', implode('', $lines));
    }

    public function testNativeDocumentImagesEmitOscLinksWithoutChangingSourceActivation()
    {
        foreach ([16, 8] as $height) {
            foreach (self::images() as [$type, $data]) {
                $mime = 'image' === $type ? 'image/png' : 'image/svg+xml';
                $metrics = new TerminalTextMeasurer(8, $height);
                $context = new \Symfony\Component\HtmlRenderer\RenderingContext(64, 4 * $height, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics), new \Symfony\Component\HtmlRenderer\Font\FontStyle('monospace', 16, $height), [], '');
                $html = '<!doctype html><style>*{margin:0}img{width:16px;height:16px}</style><a id="link" href="https://example.test/image" target="_blank" download="saved"><img src="data:'.$mime.';base64,'.base64_encode($data).'"></a><span>U</span>';
                $view = (new \Symfony\Component\TuiHtml\Html\HtmlBuilder($context, new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics))->build($html);
                $density = 8 === $height ? Density::Condensed : Density::Regular;
                $view->getRoot()->setMediaContext(new MediaContext(8, 4, ColorScheme::Dark, $density, false, false, false, new \Symfony\Component\TuiHtml\Style\CellSize(8, $height)))->setDensity($density);
                $source = $view->getDocument()->saveHtml();
                $anchor = $view->getById('link');
                $image = $view->getDocument()->querySelector('img');
                $events = [];
                $view->getSession()->on('link', static function ($event) use (&$events) {
                    $events[] = $event;
                    $event->preventDefault();
                });
                $terminal = new \Symfony\Component\Tui\Terminal\VirtualTerminal(8, 4);
                $tui = new \Symfony\Component\Tui\Tui(null, $terminal);
                try {
                    $view->mount($tui);
                    $tui->setFocus(null);
                    $tui->start();
                    $tui->processRender();
                    self::assertStringContainsString("\x1b]8;;https://example.test/image\x07", $terminal->getOutput());
                    $bounds = $view->getSession()->render()->getBounds($image)[0];
                    $view->getSession()->pointer($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2, true);
                    self::assertCount(1, $events);
                    self::assertSame($anchor, $events[0]->target);
                    self::assertSame(['href' => 'https://example.test/image', 'target' => '_blank', 'download' => 'saved'], $events[0]->data);
                    self::assertSame($image, $view->getDocument()->querySelector('img'));
                    self::assertSame($source, $view->getDocument()->saveHtml());
                } finally {
                    $tui->stop();
                }
            }
        }
    }

    public function testImageLinkDoesNotEscapeIntoShadowOrFollowingUnlinkedText()
    {
        $image = ['type' => 'svg', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'data' => '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>', 'href' => 'https://example.test/image'];
        $ops = [
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
            $image,
            ['type' => 'pop-drop-shadow'],
            ['type' => 'text', 'x' => 24.0, 'y' => 0.0, 'text' => 'U', 'color' => '#ffffff'],
        ];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(5, 3, ColorScheme::Dark, Density::Regular, false, false));
        $buffer = new CellBuffer(5, 3, true, true);
        $buffer->writeAnsiLines($renderer->render(new DisplayList($ops), 5, 3));
        $shadow = false;
        foreach ($buffer->getCoveredCells() as $cell) {
            if (1 === $cell['row']) {
                $shadow = $shadow || '' !== $cell['background'];
                self::assertSame('', $cell['link']);
            } elseif (0 === $cell['row'] && 3 === $cell['column']) {
                self::assertSame('U', $cell['text']);
                self::assertSame('', $cell['link']);
            } elseif (0 === $cell['row'] && $cell['column'] < 2) {
                self::assertSame(';https://example.test/image', $cell['link']);
            }
        }
        self::assertTrue($shadow);
    }

    public function testFullyClippedTransparentAndUnavailableImagesEmitNoLink()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(4, 2, ColorScheme::Dark, Density::Regular, false, false));
        foreach ([
            [[['type' => 'push-clip', 'x' => 40.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0]], '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>'],
            [[], '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" opacity="0"/></svg>'],
            [[], '<svg'],
        ] as [$open, $data]) {
            $ops = [...$open, ['type' => 'svg', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'data' => $data, 'href' => 'https://example.test/image']];
            if ($open) {
                $ops[] = ['type' => 'pop-clip'];
            }
            self::assertStringNotContainsString('https://example.test/image', implode('', $renderer->render(new DisplayList($ops), 4, 2)));
        }
    }

    private static function images(): array
    {
        return [
            ['image', file_get_contents(__DIR__.'/../../../HtmlRenderer/Tests/Fixtures/quadrants.png')],
            ['svg', '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="16"><rect width="24" height="16" fill="red"/></svg>'],
        ];
    }
}
