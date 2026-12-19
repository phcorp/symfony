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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class StretchTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testShorterChildrenTakeTheHeightOfTheRow(Density $density, int $scale)
    {
        [$screen, $rects] = $this->render('stretch', $density, $scale);
        self::assertSame(['┌─┐tall', '│a│two', '│ │three', '└─┘four'], $screen);
        self::assertSame([4, 4], $rects);
    }

    #[DataProvider('profiles')]
    public function testTopKeepsTheNaturalHeight(Density $density, int $scale)
    {
        [$screen, $rects] = $this->render('flex-start', $density, $scale);
        self::assertSame(['┌─┐tall', '│a│two', '└─┘three', '   four'], $screen);
        self::assertSame([3, 4], $rects);
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function render(string $align, Density $density, int $scale): array
    {
        $terminal = new VirtualTerminal(10, 6);
        $tui = new Tui(null, $terminal);
        $text = "tall\ntwo\nthree\nfour";
        $view = new HtmlBuilder()->build('<div style="display:flex;align-items:'.$align.'"><div id="box" style="border:1px solid;max-width:5ch;flex:0 1 auto">a</div><div id="tall" style="flex:1 1 auto;white-space:pre">'.$text.'</div></div>');
        $view->getRoot()->setMediaContext(new MediaContext(10, 6)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(10, 6);
            $screen->write($terminal->getOutput());
            $result = $view->getSession()->render();
            $heights = [];
            foreach (['box', 'tall'] as $id) {
                $height = $result->getBounds($view->getById($id))[0]->height;
                self::assertSame(0.0, fmod($height, 16 * $scale));
                $heights[] = (int) ($height / (16 * $scale));
            }
            self::assertSame($source, $view->getDocument()->saveHtml());

            return [array_map(rtrim(...), \array_slice(explode("\n", $screen->getScreen()), 0, 4)), $heights];
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
