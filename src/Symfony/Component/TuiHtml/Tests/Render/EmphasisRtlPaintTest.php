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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('intl')]
final class EmphasisRtlPaintTest extends TestCase
{
    #[DataProvider('densities')]
    public function testEveryRtlGlyphKeepsOneMarkAtItsVisualCell(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>p{margin:0;width:3ch;text-emphasis:"*"}</style><p dir="rtl">אבג</p>');
        $view->getRoot()->setMediaContext((new MediaContext(10, 6))->withDensity($density));
        $tui = new Tui(null, $terminal = new VirtualTerminal(10, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $marks = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '*' === $operation['text']));
            $positions = array_column($marks, 'x');
            sort($positions);
            self::assertSame([0.0, 8.0, 16.0], $positions);
            $screen = new ScreenBuffer(10, 6);
            $screen->write($terminal->getOutput());
            self::assertSame(['***', 'גבא'], \array_slice(array_map('rtrim', explode("\n", $screen->getScreen())), 0, 2));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testRtlTrackingKeepsMarksAboveTheGlyphCells(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>p{margin:0;width:7ch;letter-spacing:2ch;text-emphasis:dot}</style><p dir="rtl">אבג</p>');
        $view->getRoot()->setMediaContext(new MediaContext(10, 6)->withDensity($density));
        $tui = new Tui(null, $terminal = new VirtualTerminal(10, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $marks = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '•' === $operation['text']));
            $positions = array_column($marks, 'x');
            sort($positions);
            self::assertSame([0.0, 24.0, 48.0], $positions);
            $screen = new ScreenBuffer(10, 6);
            $screen->write($terminal->getOutput());
            self::assertSame(['•  •  •', 'ג  ב  א'], \array_slice(array_map('rtrim', explode("\n", $screen->getScreen())), 0, 2));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
