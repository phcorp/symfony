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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class GridTrackAllocationTest extends TestCase
{
    #[DataProvider('provideCells')]
    public function testRepeatedFractionalTracksKeepTheirTerminalRoom(float $cellWidth, float $cellHeight)
    {
        $tracks = GridGeometry::tracks('repeat(auto-fill,minmax(18px,1fr))', 60, 1, static fn (string $value): ?float => str_ends_with($value, 'px') ? (float) $value : null);
        $widths = GridGeometry::resolve($tracks, 60, 1, [], []);
        $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($cellWidth, $cellHeight));
        $cells = $metrics->distribute(\array_map(static fn (float $width): float => $width * $cellWidth, $widths), false);
        $this->assertSame([20.0 * $cellWidth, 19.0 * $cellWidth, 19.0 * $cellWidth], $cells);
        $this->assertSame(60.0 * $cellWidth, array_sum($cells) + 2 * $cellWidth);
    }

    #[DataProvider('provideCells')]
    public function testFractionalRemaindersGoToTheClosestWholeCells(float $cellWidth, float $cellHeight)
    {
        $tracks = GridGeometry::tracks('1fr 2fr', 10, 0, static fn (string $value): ?float => null);
        $widths = GridGeometry::resolve($tracks, 10, 0, [], []);
        $this->assertSame([10.0 / 3, 20.0 / 3], $widths);
        $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($cellWidth, $cellHeight));
        $cells = $metrics->distribute(\array_map(static fn (float $width): float => $width * $cellWidth, $widths), false);
        $this->assertSame([3.0 * $cellWidth, 7.0 * $cellWidth], $cells);
        $this->assertSame(10.0 * $cellWidth, array_sum($cells));
    }

    #[DataProvider('provideDensities')]
    public function testBothDensityProfilesAllocateTheSameDefaultCells(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<main style="display:grid;width:10ch;grid-template-columns:1fr 2fr"><i id="first" style="height:1lh"></i><i id="second" style="height:1lh"></i></main>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $view->getRoot()->render(new RenderContext(10, 2));
        $result = $view->getSession()->render();
        $this->assertSame([24.0, 56.0], [$result->getBounds($view->getById('first'))[0]->width, $result->getBounds($view->getById('second'))[0]->width]);
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    public static function provideCells(): iterable
    {
        yield 'default cell profile' => [8.0, 16.0];
        yield 'custom double cell profile' => [16.0, 32.0];
    }
}
