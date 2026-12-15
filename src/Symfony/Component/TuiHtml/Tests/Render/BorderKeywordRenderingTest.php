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

final class BorderKeywordRenderingTest extends TestCase
{
    #[DataProvider('provideBorderWidths')]
    public function testMixedBorderWidthsKeepEachEdgesStrokeWeight(Density $density, string $border, string $stroke, bool $allSides)
    {
        $css = 'box-sizing:content-box;width:2ch;height:1lh;'.$border;
        $view = (new HtmlBuilder())->build('<div id="subject" style="'.$css.'">X</div>');
        $subject = $view->querySelector('#subject');
        $renderer = new Renderer();
        $tui = new Tui(null, new VirtualTerminal(8, 4), null, null, $renderer);
        $view->mount($tui);
        try {
            $view->getRoot()->setMediaContext(new MediaContext(8, 4, ColorScheme::Dark, $density, false, false))->setDensity($density);
            $screen = new ScreenBuffer(8, 4);
            $screen->write(implode("\r\n", $renderer->renderWidgetLines($view->getRoot(), new RenderContext(8, 4))->toArray()));
            $cells = $screen->getCells();
            self::assertSame($stroke, $cells[0][$allSides ? 1 : 0]['char']);
            self::assertSame('│', $cells[1][$allSides ? 3 : 2]['char']);
            self::assertSame('X', $cells[1][$allSides ? 1 : 0]['char']);
            $bounds = $view->getSession()->render()->getBounds($subject)[0];
            self::assertSame([0.0, 0.0, $allSides ? 32.0 : 24.0, $allSides ? 48.0 : 32.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
            self::assertSame($subject, $view->querySelector('#subject'));
            self::assertSame($css, $subject->getAttribute('style'));
        } finally {
            $view->unmount();
        }
    }

    public static function provideBorderWidths(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' keyword' => [$density, 'border-top:thick solid red;border-right:1px solid red', '━', false];
            yield $density->value.' numeric' => [$density, 'border-top:5px solid red;border-right:1px solid red', '─', false];
            yield $density->value.' original longhands' => [$density, 'border:1px solid;border-top-width:thick', '━', true];
            yield $density->value.' original numeric control' => [$density, 'border:1px solid;border-top-width:5px', '─', true];
        }
    }
}
