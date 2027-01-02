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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class FractionalImageSamplingTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testHalfCellOriginsSampleBothVisibleColors(Density $density, int $cellWidth, int $cellHeight)
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer($cellWidth, $cellHeight), new MediaContext(ColorScheme::Dark, $density));
        $svg = '<svg width="8" height="32" viewBox="0 0 8 32"><rect width="8" height="16" fill="#ff0000"/><rect y="16" width="8" height="16" fill="#0000ff"/></svg>';
        $op = ['type' => 'svg', 'x' => 0.0, 'y' => -$cellHeight / 2, 'width' => (float) $cellWidth, 'height' => 2.0 * $cellHeight, 'color' => '#000000', 'data' => $svg];
        $lines = $renderer->render(new DisplayList([$op]), 3, 3);
        $this->assertStringContainsString('38;2;255;0;0;48;2;0;0;255', $lines[0]);
        $op['y'] = $cellHeight / 2;
        $lines = $renderer->render(new DisplayList([$op]), 3, 3);
        $this->assertStringContainsString('255;0;0', $lines[0]);
        $this->assertStringContainsString('38;2;255;0;0;48;2;0;0;255', $lines[1]);
        $this->assertStringContainsString('0;0;255', $lines[2]);
    }

    public function testFractionalBackgroundUsesItsExactOrigin()
    {
        $svg = '<svg width="8" height="32" viewBox="0 0 8 32"><rect width="8" height="16" fill="red"/><rect y="16" width="8" height="16" fill="blue"/></svg>';
        $x = BackgroundGeometry::axis(0, 8, 8, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
        $y = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
        $op = ['type' => 'background-image', 'x' => 0.0, 'y' => -8.0, 'width' => 8.0, 'height' => 32.0, 'data' => $svg, 'mime-type' => 'image/svg+xml', 'pattern' => ['x' => $x, 'y' => $y]];
        $lines = new DisplayListRenderer()->render(new DisplayList([$op]), 2, 2);
        $this->assertStringContainsString('38;2;255;0;0;48;2;0;0;255', $lines[0]);
    }

    public function testTransparentPartialEdgesDoNotCoverNeighboringTextOrLeakLinks()
    {
        $op = ['type' => 'svg', 'x' => 5.0, 'y' => 8.0, 'width' => 8.0, 'height' => 16.0, 'data' => '<svg width="8" height="16"><rect width="8" height="16" fill="red"/></svg>', 'href' => 'https://example.test/image'];
        $text = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'ABC', 'color' => '#ffffff'];
        $lines = new DisplayListRenderer()->render(new DisplayList([$text, $op]), 3, 2);
        $this->assertSame('A▄C', AnsiUtils::stripAnsiCodes($lines[0]));
        $buffer = new CellBuffer(3, 2, true);
        $buffer->writeAnsiLines($lines);
        $linked = array_values(array_filter(iterator_to_array($buffer->getCoveredCells()), static fn (array $cell): bool => '' !== $cell['link']));
        $this->assertSame([1, 1], array_column($linked, 'column'));
        $this->assertSame([0, 1], array_column($linked, 'row'));
    }

    public function testFractionalRasterPaintIsBoundedBeforeSamplingHugeExtents()
    {
        $op = ['type' => 'svg', 'x' => 1.0, 'y' => 1.0, 'width' => 1000000000.0, 'height' => 1000000000.0, 'data' => '<svg width="8" height="16"><rect width="8" height="16" fill="red"/></svg>'];
        $renderer = new DisplayListRenderer();
        $horizontal = $renderer->render(new DisplayList([$op]), 1001, 1);
        $buffer = new CellBuffer(1001, 1, true);
        $buffer->writeAnsiLines($horizontal);
        $cells = array_filter(iterator_to_array($buffer->getCoveredCells()), static fn (array $cell): bool => '' !== $cell['foreground'] || '' !== $cell['background']);
        $this->assertSame(999, max(array_column($cells, 'column')));
        $vertical = $renderer->render(new DisplayList([$op]), 1, 1001);
        $this->assertStringContainsString('255;0;0', $vertical[999]);
        $this->assertSame(' ', $vertical[1000]);
        $op['x'] = -8007.0;
        $this->assertSame(['  '], $renderer->render(new DisplayList([$op]), 2, 1));
    }

    public function testFractionalSvgLabelsKeepUnicodeLinksAndWholeGlyphClipping()
    {
        $op = ['type' => 'svg', 'x' => 4.0, 'y' => 8.0, 'width' => 48.0, 'height' => 32.0, 'data' => '<svg width="48" height="32"><rect width="48" height="32" fill="blue"/><text x="4" y="16" font-size="16" fill="white">界é</text></svg>', 'href' => 'https://example.test/icon'];
        $renderer = new DisplayListRenderer();
        $lines = $renderer->render(new DisplayList([$op]), 8, 4);
        $this->assertStringContainsString('界é', $lines[1]);
        $this->assertStringContainsString('https://example.test/icon', $lines[1]);
        $this->assertSame(8, AnsiUtils::visibleWidth($lines[1]));
        $clip = ['type' => 'push-clip', 'x' => 16.0, 'y' => 0.0, 'width' => 32.0, 'height' => 64.0];
        $lines = $renderer->render(new DisplayList([$clip, $op, ['type' => 'pop-clip']]), 8, 4);
        $this->assertStringNotContainsString('界', $lines[1]);
        $this->assertStringContainsString('é', $lines[1]);
        $this->assertSame(8, AnsiUtils::visibleWidth($lines[1]));
    }

    public function testFractionalImageLinksSurviveFilterMaskAndOpacityCopies()
    {
        $axis = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
        $mask = ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'source' => ['mime-type' => 'image/svg+xml', 'data' => '<svg width="32" height="32"><rect width="32" height="32"/></svg>'], 'pattern' => ['x' => $axis, 'y' => $axis], 'clip' => ['x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0], 'mode' => 'alpha'];
        $op = ['type' => 'svg', 'x' => 1.0, 'y' => 8.0, 'width' => 16.0, 'height' => 16.0, 'data' => '<svg width="16" height="16"><rect width="16" height="16" fill="red"/></svg>', 'href' => 'https://example.test/icon'];
        foreach ([
            [[], []],
            [[['type' => 'push-filter', 'functions' => [['invert', 1.0]]]], [['type' => 'pop-filter']]],
            [[$mask], [['type' => 'pop-mask']]],
            [[['type' => 'push-opacity', 'opacity' => 0.5]], [['type' => 'pop-opacity']]],
            [[['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#0000ff']], [['type' => 'pop-drop-shadow']]],
        ] as [$open, $close]) {
            $lines = new DisplayListRenderer()->render(new DisplayList([...$open, $op, ...$close]), 4, 2);
            $buffer = new CellBuffer(4, 2, true);
            $buffer->writeAnsiLines($lines);
            $linked = array_values(array_filter(iterator_to_array($buffer->getCoveredCells()), static fn (array $cell): bool => '' !== $cell['link']));
            $this->assertSame([0, 1, 0, 1], array_column($linked, 'column'), json_encode($open));
            $this->assertSame([0, 0, 1, 1], array_column($linked, 'row'));
        }
    }

    public function testFractionalRasterHorizontalEdgesRetainTransparentHalves()
    {
        $op = ['type' => 'svg', 'x' => -4.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'data' => '<svg width="16" height="16"><rect width="8" height="8" fill="red"/><rect x="8" y="8" width="8" height="8" fill="blue"/></svg>'];
        $renderer = new DisplayListRenderer();
        $lines = $renderer->render(new DisplayList([$op]), 3, 1);
        $this->assertStringContainsString('0;0;255', $lines[0]);
        $this->assertStringNotContainsString('255;0;0', $lines[0]);
        $this->assertSame('▄  ', AnsiUtils::stripAnsiCodes($lines[0]));
        $op['x'] = 4.0;
        $lines = $renderer->render(new DisplayList([$op]), 3, 1);
        $this->assertSame('▀▄ ', AnsiUtils::stripAnsiCodes($lines[0]));
        $this->assertStringContainsString('255;0;0', $lines[0]);
        $this->assertStringContainsString('0;0;255', $lines[0]);
    }

    public function testCenteredOverflowKeepsTheOriginalIconsFirstVisibleHalf()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<div style="display: flex; align-items: center; height: 1"><svg width="8" height="32" viewBox="0 0 8 32"><rect width="8" height="16" fill="#ff0000"/><rect y="16" width="8" height="16" fill="#0000ff"/></svg><p>X</p></div>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $source = $view->getDocument()->saveHtml();
            $lines = $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(20, 6));
            $this->assertStringContainsString('38;2;255;0;0;48;2;0;0;255', $lines[0]);
            $this->assertSame(-8.0, $view->getSession()->render()->getBounds($view->querySelector('svg'))[0]->y);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    public static function provideProfiles(): iterable
    {
        yield 'regular' => [Density::Regular, 8, 16];
        yield 'condensed' => [Density::Condensed, 8, 16];
        yield 'custom double cell' => [Density::Regular, 16, 32];
    }
}
