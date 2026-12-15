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
use Symfony\Component\TuiHtml\Tests\DataProvider\ProfilesTrait;

final class NativeBlockDistributionTest extends TestCase
{
    use ProfilesTrait;

    #[DataProvider('profiles')]
    public function testAutoMarginsCenterTheHtmlBoxWithinItsNativeHost(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<div id="box" style="width:6ch;margin-inline:auto">box</div>', $density, $scale);
        try {
            $screen = new ScreenBuffer(20, 5);
            $screen->write($terminal->consumeOutput());
            $this->assertSame('       box', rtrim(explode("\n", $screen->getScreen())[0]));
            $this->assertSame(20, $tui->getWidgetRect($view->getRoot())->columns);
            $bounds = $view->getSession()->render()->getBounds($view->getById('box'))[0];
            $this->assertSame(7.0 * 8 * $scale, $bounds->x);
            $this->assertSame(6.0 * 8 * $scale, $bounds->width);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testASeparateFixedMarginUsesTheTerminalFractionalRoundingPolicy(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<div style="width:7ch;margin-inline:auto"><div id="box" style="width:6ch;margin-left:1ch">box</div></div>', $density, $scale);
        try {
            $screen = new ScreenBuffer(20, 5);
            $screen->write($terminal->consumeOutput());
            $this->assertSame('        box', rtrim(explode("\n", $screen->getScreen())[0]));
            $this->assertSame(20, $tui->getWidgetRect($view->getRoot())->columns);
            $bounds = $view->getSession()->render()->getBounds($view->getById('box'))[0];
            $this->assertSame(8.0 * 8 * $scale, $bounds->x);
            $this->assertSame(6.0 * 8 * $scale, $bounds->width);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testDistributionSurvivesUnrelatedDeclarationsAndExplicitlyResets(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>.row{display:flex;justify-content:space-around;gap:1ch}.row{color:red}</style><div id="row" class="row"><span id="a">a</span><span id="b">b</span></div>', $density, $scale);
        try {
            $session = $view->getSession();
            $row = $view->getById('row');
            $frame = $session->render();
            $this->assertSame('space-around', $frame->getComputedStyle($row)['justify-content']);
            $this->assertSame('red', $frame->getComputedStyle($row)['color']);
            $a = $frame->getBounds($view->getById('a'))[0];
            $b = $frame->getBounds($view->getById('b'))[0];
            $this->assertSame(4.0 * 8 * $scale, $a->x);
            $this->assertSame(15.0 * 8 * $scale, $b->x);
            $row->setAttribute('style', 'justify-content:initial');
            $frame = $session->render();
            $this->assertSame('normal', $frame->getComputedStyle($row)['justify-content'] ?? 'normal');
            $this->assertSame(0.0, $frame->getBounds($view->getById('a'))[0]->x);
            $row->removeAttribute('class');
            $row->removeAttribute('style');
            $frame = $session->render();
            $this->assertArrayNotHasKey('justify-content', $frame->getComputedStyle($row));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(string $html, Density $density, int $scale): array
    {
        $terminal = new VirtualTerminal(20, 5);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $terminal, $view];
    }
}
