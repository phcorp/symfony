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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class UnsizedBrokenImageTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testIndicatorAndAlternativePaintInBothProfiles(Density $density)
    {
        $view = (new HtmlBuilder())->build('<p style="margin:0">Before <img id="image" src="missing.png" alt="broken"> After</p>');
        $image = $view->querySelector('#image');
        $source = $view->getDocument()->saveHtml();
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(32, 4), null, null, $renderer);
        $view->mount($tui);
        try {
            $view->getRoot()->setMediaContext(new MediaContext(32, 4, ColorScheme::Dark, $density, false, false))->setDensity($density);
            $lines = $renderer->renderWidgetLines($view->getRoot(), new RenderContext(32, 4))->toArray();
            $screen = new ScreenBuffer(32, 4);
            $screen->write(implode("\r\n", $lines));
            $cells = $screen->getCells();
            self::assertSame('B', $cells[0][0]['char']);
            self::assertSame('e', $cells[0][5]['char']);
            self::assertSame('b', $cells[0][9]['char']);
            self::assertSame('n', $cells[0][14]['char']);
            self::assertSame('A', $cells[0][16]['char']);
            $icons = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
            self::assertCount(1, $icons);
            self::assertSame([56.0, 0.0, 16.0, 16.0], [$icons[0]['x'], $icons[0]['y'], $icons[0]['width'], $icons[0]['height']]);
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($image)[0];
            self::assertSame([56.0, 0.0, 64.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
            self::assertSame([8.0, 16.0], [$view->getSession()->getContext()->textMeasurer->cellWidth, $view->getSession()->getContext()->textMeasurer->cellHeight]);
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($image, $view->querySelector('#image'));
        } finally {
            $view->unmount();
        }
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }
}
