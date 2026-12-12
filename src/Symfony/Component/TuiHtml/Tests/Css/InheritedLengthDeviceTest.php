<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class InheritedLengthDeviceTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testInheritancePreservesTheDeviceUnitPolicy(Density $density, int $cellWidth, int $cellHeight)
    {
        $metrics = new TerminalTextMeasurer($cellWidth, $cellHeight);
        $context = new RenderingContext(400, 300, $metrics, null, new TerminalLayoutMetrics($metrics));
        $view = new HtmlBuilder($context, new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics)->build('<!doctype html><style>body{margin:0}</style><div id="parent" style="font-size:20px;width:1em"><div id="child" style="font-size:10px;width:inherit">Text</div></div>');
        $view->getRoot()->setMediaContext(new MediaContext(50, 15, ColorScheme::Dark, $density, false, false, false, new CellSize($cellWidth, $cellHeight)));
        $source = $view->getDocument()->saveHtml();
        $tui = new Tui(null, new VirtualTerminal(50, 15));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $result = $session->render();
            self::assertSame($cellWidth, (int) $session->getContext()->textMeasurer->cellWidth);
            self::assertSame($cellHeight, (int) $session->getContext()->textMeasurer->cellHeight);
            self::assertSame(['value' => $density->value], $session->getContext()->mediaFeatures['tui-density']);
            self::assertSame((float) $cellHeight, $result->getBounds($view->getById('parent'))[0]->width);
            self::assertSame((float) $cellHeight, $result->getBounds($view->getById('child'))[0]->width);
            self::assertSame('calc(16 * 1px)', $result->getComputedStyle($view->getById('child'))['width']);
            self::assertSame('font-size:10px;width:inherit', $view->getById('child')->getAttribute('style'));
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideProfiles(): iterable
    {
        yield 'regular 8x16' => [Density::Regular, 8, 16];
        yield 'condensed 8x16' => [Density::Condensed, 8, 16];
        yield 'custom double-cell 16x32' => [Density::Regular, 16, 32];
    }
}
