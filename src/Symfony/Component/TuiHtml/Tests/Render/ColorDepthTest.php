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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\ColorDepth;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class ColorDepthTest extends TestCase
{
    use DensitiesTrait;

    public function testTrueColorsBecomeThePalette()
    {
        $depth = new ColorDepth(256);
        $this->assertSame("\x1b[1;38;5;196mred\x1b[0m", $depth->reduce("\x1b[1;38;2;255;0;0mred\x1b[0m"));
        $this->assertSame("\x1b[48;5;21m \x1b[0m", $depth->reduce("\x1b[48;2;0;0;250m \x1b[0m"));
        $this->assertSame("\x1b[38;5;244m", $depth->reduce("\x1b[38;2;128;128;128m"), 'Grays take the gray ramp.');
        $this->assertSame("\x1b[38;5;196;48;5;21m▀", $depth->reduce("\x1b[38;2;255;0;0;48;2;0;0;255m▀"), 'Both colors of a half block.');
        $this->assertSame("\x1b[4;58:5:46m", $depth->reduce("\x1b[4;58;2;0;255;0m"), 'The underline color too, in the colon form.');
        $this->assertSame("\x1b[4:3;58:5:46;1m", $depth->reduce("\x1b[4:3;58:2::0:255:0;1m"), 'Read in the colon form too.');
        $this->assertSame("\x1b[38;5;196;58:5:21m", $depth->reduce("\x1b[38:2:255:0:0;58:5:21m"));
        $this->assertSame("\x1b[38;5;196;58:5:46m", $depth->reduce("\x1b[38:2::255:0:0::0:0;58:2:7:0:255:0:1m"), 'What follows the channels is not read, like terminals do.');
        $this->assertSame("\x1b[38;5;100mkept", $depth->reduce("\x1b[38;5;100mkept"));
        $this->assertSame('plain', $depth->reduce('plain'));
    }

    public function testColorsBecomeTheBasicOnes()
    {
        $depth = new ColorDepth(16);
        $this->assertSame("\x1b[91m", $depth->reduce("\x1b[38;2;255;10;10m"));
        $this->assertSame("\x1b[44m", $depth->reduce("\x1b[48;2;0;0;200m"));
        $this->assertSame("\x1b[97m", $depth->reduce("\x1b[38;5;231m"), 'Palette colors too.');
        $this->assertSame("\x1b[38;5;9m", $depth->reduce("\x1b[38;5;9m"), 'Basic ones are kept.');
        $this->assertSame("\x1b[1;31m", $depth->reduce("\x1b[1;31m"));
        $this->assertSame("\x1b[31m", (new ColorDepth(8))->reduce("\x1b[38;2;255;0;0m"), 'Eight colors: no bright ones.');
        $this->assertSame("\x1b[4;58:5:9m", $depth->reduce("\x1b[4;58;2;255;10;10m"), 'The underline color has no basic form.');
        $this->assertSame("\x1b[4;58:5:9m", $depth->reduce("\x1b[4;58:2::255:10:10m"));
    }

    #[DataProvider('densities')]
    public function testTheScreenGetsTheColorsOfTheTerminal(Density $density)
    {
        $terminal = new VirtualTerminal(20, 3);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<span style="color:#ff0000">hi</span>')->mount($tui);
        $view->getRoot()->setMediaContext(new MediaContext(\Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $density, false, false, false, null, false, 256));
        try {
            $tui->start();
            $tui->processRender();
            $this->assertStringContainsString('38;5;196', $terminal->getOutput());
            $cells = TerminalCellSnapshot::normalize($terminal->getOutput(), 20, 3);
            $this->assertSame('hi', $cells[0][0][0].$cells[0][1][0]);
            $this->assertSame([[255, 0, 0], [255, 0, 0]], [$cells[0][0][1], $cells[0][1][1]]);
            $this->assertStringNotContainsString('38;2;', $terminal->getOutput());
            $terminal->clearOutput();
            $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
            $tui->processRender();
            $this->assertStringContainsString('38;2;255;0;0', $terminal->getOutput(), 'Back to true colors, the screen is drawn again.');
            $cells = TerminalCellSnapshot::normalize($terminal->getOutput(), 20, 3);
            $this->assertSame('hi', $cells[0][0][0].$cells[0][1][0]);
            $this->assertSame([[255, 0, 0], [255, 0, 0]], [$cells[0][0][1], $cells[0][1][1]]);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
