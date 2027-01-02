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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class DocumentTitleTest extends TestCase
{
    public function testMountUsesTheNativeDocumentTitleAndTerminalSanitization()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build("<!DOCTYPE html><html><head><title>  Release\n notes \x1b[2J</title></head><body><p>x</p></body></html>");
        $this->assertSame("Release notes \x1b[2J", $view->getDocument()->title);
        $view->mount($tui);
        $this->assertSame("\x1b[22;0t\x1b]0;Release notes [2J\x07", $terminal->consumeOutput());
        $view->mount($tui);
        $this->assertSame('', $terminal->consumeOutput());
        $view->unmount();
        $this->assertSame("\x1b]0;\x07\x1b[23;0t", $terminal->consumeOutput());
        $view->unmount();
        $this->assertSame('', $terminal->consumeOutput());
        $view->getDocument()->title = 'Updated';
        $view->mount($tui);
        $this->assertSame("\x1b[22;0t\x1b]0;Updated\x07", $terminal->consumeOutput());
        $view->unmount();
    }

    public function testEmbeddedAndUntitledDocumentsKeepTheTerminalTitle()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $host = new ContainerWidget();
        $tui->add($host);
        $part = new HtmlBuilder()->build('<title>Part</title><p>x</p>')->mount($tui, $host);
        $untitled = new HtmlBuilder()->build('<p>x</p>')->mount($tui);
        $part->unmount();
        $untitled->unmount();
        $this->assertSame('', $terminal->getOutput());
    }

    public function testUntitledReplacementRestoresTheTerminalTitle()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $titled = new HtmlBuilder()->build('<title>A</title>')->mount($tui);
        $terminal->consumeOutput();
        $untitled = new HtmlBuilder()->build('<p>B</p>')->mount($tui);
        $this->assertSame("\x1b]0;\x07\x1b[23;0t", $terminal->consumeOutput());
        $untitled->unmount();
        $titled->unmount();
        $this->assertSame('', $terminal->consumeOutput());
    }

    public function testDiscardedTitledViewReplacementRestoresTheTerminalTitle()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        new HtmlBuilder()->build('<title>A</title>')->mount($tui);
        $terminal->consumeOutput();
        $untitled = new HtmlBuilder()->build('<p>B</p>')->mount($tui);
        $this->assertSame("\x1b]0;\x07\x1b[23;0t", $terminal->consumeOutput());
        $untitled->unmount();
        $this->assertSame('', $terminal->consumeOutput());
    }

    public function testUnmountingAnOlderViewKeepsTheCurrentTitle()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $a = new HtmlBuilder()->build('<title>A</title>')->mount($tui);
        $b = new HtmlBuilder()->build('<title>B</title>')->mount($tui);
        $terminal->consumeOutput();
        $a->unmount();
        $this->assertSame('', $terminal->consumeOutput());
        $b->unmount();
        $this->assertSame("\x1b]0;\x07\x1b[23;0t", $terminal->consumeOutput());
    }

    public function testUnmountingReplacementDoesNotRestoreTheReplacedDocumentTitle()
    {
        $terminal = new VirtualTerminal(40, 5);
        $tui = new Tui(null, $terminal);
        $a = new HtmlBuilder()->build('<title>A</title>')->mount($tui);
        $b = new HtmlBuilder()->build('<title>B</title>')->mount($tui);
        $terminal->consumeOutput();
        $b->unmount();
        $this->assertSame("\x1b]0;\x07\x1b[23;0t", $terminal->consumeOutput());
        $a->unmount();
        $this->assertSame('', $terminal->consumeOutput());
    }
}
