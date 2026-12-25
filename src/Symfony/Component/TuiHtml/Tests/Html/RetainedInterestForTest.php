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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\ProfilesTrait;

final class RetainedInterestForTest extends TestCase
{
    use ProfilesTrait;

    private const HTML = '<style>#tip { position-area: bottom span-right; margin: 0 }</style><p><button id="save" interestfor="tip">Save</button></p>
        <p>Some text</p><input id="field" aria-label="Field">
        <div id="tip" popover="hint">Saves the file</div>
        <div id="menu" popover>A menu</div>';

    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testPointingAtItShowsTheHint(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $save = $view->getById('save');
        $tip = $view->getById('tip');
        $source = $view->getDocument()->saveHtml();
        $button = $session->render()->getBounds($save)[0];
        $row = (int) floor($button->y / (16 * $scale));
        $column = (int) floor($button->x / (8 * $scale)) + 1;
        $view->getRoot()->handlePointerAt($row, $column);
        $tui->processRender();
        $result = $session->render();
        $this->assertNotSame('none', $result->getComputedStyle($tip)['display']);
        $bounds = $result->getBounds($tip);
        $this->assertCount(1, $bounds);
        $this->assertSame($button->y / (16 * $scale) + 1, $bounds[0]->y / (16 * $scale));
        $this->assertSame($button->x, $bounds[0]->x);
        $view->getRoot()->handlePointerAt(1, 30);
        $tui->processRender();
        $this->assertSame([], $session->render()->getBounds($tip));
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $this->assertSame($save, $view->getById('save'));
    }

    #[DataProvider('profiles')]
    public function testFocusingItShowsTheHint(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $save = $view->getById('save');
        $field = $view->getById('field');
        $tip = $view->getById('tip');
        $session->focus($save);
        $tui->processRender();
        $this->assertSame($save, $session->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertNotEmpty($session->render()->getBounds($tip));
        $tui->handleInput("\t");
        $tui->processRender();
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertSame([], $session->render()->getBounds($tip));
    }

    #[DataProvider('profiles')]
    public function testAHintLeavesAutoPopoversOpen(Density $density, int $scale)
    {
        [$tui, $view] = $this->mount($density, $scale);
        $session = $view->getSession();
        $tip = $view->getById('tip');
        $menu = $view->getById('menu');
        $session->showPopover($menu);
        $session->focus($view->getById('save'));
        $tui->processRender();
        $this->assertNotEmpty($session->render()->getBounds($menu));
        $this->assertNotEmpty($session->render()->getBounds($tip));
        $tui->handleInput("\x1b");
        $tui->processRender();
        $this->assertSame([], $session->render()->getBounds($tip));
        $this->assertNotEmpty($session->render()->getBounds($menu));
        $tui->processRender();
        $this->assertSame([], $session->render()->getBounds($tip));
    }

    private function mount(Density $density, int $scale): array
    {
        $tui = new Tui(null, new VirtualTerminal(40, 12));
        $view = new HtmlBuilder()->build(self::HTML);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->setFocus(null);
        $view->getSession()->focus(null);
        $tui->processRender();

        return [$tui, $view];
    }
}
