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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class PositionedOverflowEscapeTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testAnAbsoluteElementInAFixedOneIsNotCutByABoxThatClipsAroundIt(Density $density)
    {
        $this->assertRow('<div style="overflow: hidden; height: 2"><div style="position: fixed; top: 0; left: 0; width: 10ch; height: 6"><span style="position: absolute; top: 4; left: 0">BADGE</span></div></div>', $density, 4, 'BADGE');
    }

    #[DataProvider('provideDensities')]
    public function testAnAbsoluteElementIsNotCutByABoxThatClipsInsideItsContainingBlock(Density $density)
    {
        $this->assertRow('<div style="position: relative"><div style="overflow: hidden; width: 10ch; height: 3; border: 1px solid"><div style="position: absolute; top: 0; left: 6; width: 12ch; background: blue">ESCAPES</div>card</div></div>', $density, 0, '┌─────ESCAPES');
    }

    #[DataProvider('provideEmptyPaths')]
    public function testEmptyPathKeepsPositionedInkAndHitsClipped(Density $density, string $position, string $path, string $layer)
    {
        $html = '<style>#outer{position:relative;width:160px;height:160px}#clip{clip-path:'.$path.';'.$layer.'width:80px;height:32px}#target{position:'.$position.';top:64px;left:0;width:64px;height:16px;background:red}</style><div id="outer"><p style="margin:0">SAFE</p><div id="clip"><div id="target">BADGE</div></div></div>';
        $this->assertRow($html, $density, 0, 'SAFE', true);
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    public static function provideEmptyPaths(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (['absolute', 'fixed'] as $position) {
                foreach (['inset(50%)', 'rect(0 0 0 0)'] as $path) {
                    foreach (['', 'opacity:.5;'] as $layer) {
                        yield [$density, $position, $path, $layer];
                    }
                }
            }
        }
    }

    private function assertRow(string $html, Density $density, int $row, string $expected, bool $empty = false): void
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        try {
            $view->mount($tui);
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 10);
            $screen->write($terminal->consumeOutput());
            $rows = explode("\n", $screen->getScreen());
            $this->assertArrayHasKey($row, $rows);
            $this->assertSame($expected, rtrim($rows[$row]));
            $this->assertSame($source, $view->getDocument()->saveHtml());
            if ($empty) {
                $this->assertStringNotContainsString('BADGE', implode("\n", $rows));
                $result = $view->getSession()->render();
                $this->assertSame(64.0, $result->getBounds($view->getById('target'))[0]->y);
                $this->assertSame($view->getById('outer'), $result->getElementAt(1, 65));
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
